import Redis from 'ioredis'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { BlocksCache } from '../../src/chat/BlocksCache'
import {
  SOCIAL_EVENTS_CHANNEL,
  SocialEventsSubscriber,
} from '../../src/chat/SocialEventsSubscriber'

/**
 * Integration real contra Redis (no mocks). SW-05.2.
 *
 * Variables de entorno:
 *  - REDIS_HOST (default 127.0.0.1)
 *  - REDIS_PORT (default 6379)
 *  - REDIS_ARENA_DB (default 15; aislado de dev/prod)
 */

const host = process.env.REDIS_HOST ?? '127.0.0.1'
const port = Number(process.env.REDIS_PORT ?? '6379')
const db = Number(process.env.REDIS_ARENA_DB ?? '15')

function makeClient(): Redis {
  return new Redis({
    host,
    port,
    db,
    keyPrefix: 'arena:',
    enableReadyCheck: true,
    maxRetriesPerRequest: null, // required for subscribers
    lazyConnect: false,
  })
}

function makeSilentLogger(): Pick<Console, 'warn' | 'info' | 'error'> {
  return { warn: vi.fn(), info: vi.fn(), error: vi.fn() }
}

async function makeFetchStub(response: unknown) {
  return vi.fn(
    async () => new Response(JSON.stringify(response), { status: 200 }),
  ) as unknown as typeof fetch
}

async function waitFor(fn: () => boolean, timeoutMs = 2000): Promise<void> {
  const start = Date.now()
  while (!fn()) {
    if (Date.now() - start > timeoutMs) throw new Error('timed out')
    await new Promise((r) => setTimeout(r, 10))
  }
}

async function publish(publisher: Redis, payload: object): Promise<void> {
  // ioredis NO aplica keyPrefix a SUBSCRIBE/PUBLISH; usamos el nombre
  // literal completo que es el mismo al que llega phpredis-prefixado desde
  // Laravel.
  await publisher.publish(SOCIAL_EVENTS_CHANNEL, JSON.stringify(payload))
}

async function consumeAckOrSettle(ms = 50): Promise<void> {
  // Give the subscriber loop a tick to process a published message.
  await new Promise((r) => setTimeout(r, ms))
}

describe('SocialEventsSubscriber (integration)', () => {
  let subClient: Redis
  let pubClient: Redis
  let fetchImpl: typeof fetch
  let cache: BlocksCache
  let subscriber: SocialEventsSubscriber

  beforeEach(async () => {
    subClient = makeClient()
    pubClient = makeClient()
    await Promise.all([
      new Promise((r) => subClient.once('ready', r)),
      new Promise((r) => pubClient.once('ready', r)),
    ])
    fetchImpl = await makeFetchStub({ blocked_or_blockers: ['peer-known'] })
    cache = new BlocksCache({ apiBase: 'http://unused', ttlMs: 60_000, fetchImpl })
    subscriber = new SocialEventsSubscriber({
      subscriber: subClient,
      blocksCache: cache,
      logger: makeSilentLogger(),
    })
    await subscriber.start()
    // Wait until subscriber reports connected (post RESYNC_STABLE_MS timer).
    await waitFor(() => subscriber.getState() === 'connected', 2000)
  })

  afterEach(async () => {
    await subscriber.stop()
    subClient.disconnect()
    pubClient.disconnect()
  })

  it('invalida la cache de ambos participantes ante block.created', async () => {
    // Prime the cache for both users.
    await cache.blocksOf('alice')
    await cache.blocksOf('bob')
    const callsBeforeEvent = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls.length

    await publish(pubClient, {
      v: 1,
      event_id: '018f4b00-0000-7000-8000-000000000001',
      type: 'block.created',
      seq: 1,
      occurred_at: '2026-12-18T00:00:00+00:00',
      blocker_id: 'alice',
      blocked_id: 'bob',
    })
    await consumeAckOrSettle()

    // Both pairs' cache entries should be gone -> next lookup re-fetches.
    await cache.blocksOf('alice')
    await cache.blocksOf('bob')
    const callsAfterLookup = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls.length

    // Prime made 2 calls, invalidation removed both entries, 2 more fetches.
    expect(callsAfterLookup - callsBeforeEvent).toBe(2)
  })

  it('rechaza eventos con schema invalido sin tocar la cache', async () => {
    await cache.blocksOf('alice')
    const before = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls.length

    await publish(pubClient, { invalid: true })
    await publish(pubClient, { v: 2, type: 'block.created' })
    await consumeAckOrSettle()

    await cache.blocksOf('alice') // should hit cache, no fetch
    const after = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls.length
    expect(after).toBe(before)
  })

  it('ignora eventos out-of-order por seq (last-write-wins por par)', async () => {
    // seq 5 first, then stale seq 3 → stale is ignored.
    await publish(pubClient, {
      v: 1,
      event_id: 'e-5',
      type: 'block.created',
      seq: 5,
      occurred_at: '2026-12-18T00:00:00+00:00',
      blocker_id: 'u-x',
      blocked_id: 'u-y',
    })
    await consumeAckOrSettle()
    await cache.blocksOf('u-x') // repopulates cache
    const midCalls = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls.length

    await publish(pubClient, {
      v: 1,
      event_id: 'e-3',
      type: 'block.removed',
      seq: 3,
      occurred_at: '2026-12-18T00:00:00+00:00',
      blocker_id: 'u-x',
      blocked_id: 'u-y',
    })
    await consumeAckOrSettle()

    await cache.blocksOf('u-x') // should hit cache: event was ignored
    const endCalls = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls.length
    expect(endCalls).toBe(midCalls)
  })
})

describe('SocialEventsSubscriber state transitions', () => {
  it('arranca en degraded con cache en bypass; pasa a connected tras ready', async () => {
    const sub = makeClient()
    await new Promise((r) => sub.once('ready', r))
    const cache = new BlocksCache({
      apiBase: 'http://unused',
      ttlMs: 60_000,
      fetchImpl: await makeFetchStub({ blocked_or_blockers: [] }),
    })
    const subscriber = new SocialEventsSubscriber({
      subscriber: sub,
      blocksCache: cache,
      logger: makeSilentLogger(),
    })

    expect(cache.isBypassing()).toBe(true)
    expect(subscriber.getState()).toBe('degraded')

    await subscriber.start()
    // The 'ready' event was emitted before start(), so onReady may already
    // have fired. Trigger it synthetically by pretending reconnect.
    // Instead, wait for the natural flow: subscribe() resolves and the
    // subscriber will see 'ready' at next reconnect. For this test we
    // assert the terminal state after a short settle.
    await waitFor(() => subscriber.getState() !== 'degraded', 1500)

    // Tras la ventana de resync corta, llega a connected.
    await waitFor(() => subscriber.getState() === 'connected', 2000)
    expect(cache.isBypassing()).toBe(false)

    await subscriber.stop()
    sub.disconnect()
  })
})
