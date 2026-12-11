import { describe, it, expect, beforeAll, afterAll, beforeEach, afterEach } from 'vitest'
import type Redis from 'ioredis'
import { consumeTicket } from '../../src/auth/ticket'
import { cleanTestRedis, makeTestRedis } from '../_setup'

describe('consumeTicket', () => {
  let redis: Redis

  beforeAll(async () => {
    redis = makeTestRedis('ticket')
    await cleanTestRedis(redis)
  })

  beforeEach(async () => {
    await cleanTestRedis(redis)
  })

  afterEach(async () => {
    await cleanTestRedis(redis)
  })

  afterAll(async () => {
    await redis.quit()
  })

  async function placeTicket(
    scope: string,
    ticket: string,
    userId: string,
    ttl = 60,
  ): Promise<void> {
    await redis.set(`ws:ticket:${scope}:${ticket}`, userId, 'EX', ttl)
  }

  it('accepts a valid ticket and binds to the expected user', async () => {
    await placeTicket('lobby', 'tkt-1', 'user-123')

    const ok = await consumeTicket(redis, 'lobby', 'tkt-1', 'user-123')
    expect(ok).toBe(true)
  })

  it('rejects a ticket that does not exist', async () => {
    const ok = await consumeTicket(redis, 'lobby', 'does-not-exist', 'user-123')
    expect(ok).toBe(false)
  })

  it('rejects a ticket bound to a different user', async () => {
    await placeTicket('lobby', 'tkt-2', 'user-A')

    const ok = await consumeTicket(redis, 'lobby', 'tkt-2', 'user-B')
    expect(ok).toBe(false)
  })

  it('is single-use: second consume fails', async () => {
    await placeTicket('lobby', 'tkt-3', 'user-X')

    expect(await consumeTicket(redis, 'lobby', 'tkt-3', 'user-X')).toBe(true)
    expect(await consumeTicket(redis, 'lobby', 'tkt-3', 'user-X')).toBe(false)
  })

  it('is scope-bound: a lobby ticket does not validate for a room', async () => {
    await placeTicket('lobby', 'tkt-4', 'user-Z')

    expect(await consumeTicket(redis, 'room:private', 'tkt-4', 'user-Z')).toBe(false)
  })
})
