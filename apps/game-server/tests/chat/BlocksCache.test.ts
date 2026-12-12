import { describe, it, expect, vi } from 'vitest'
import { BlocksCache } from '../../src/chat/BlocksCache'

function makeFetch(ret: unknown, status = 200) {
  return vi.fn(async () => new Response(JSON.stringify(ret), { status })) as unknown as typeof fetch
}

describe('BlocksCache', () => {
  it('fetches once per userId within TTL', async () => {
    const f = makeFetch({ blocked_or_blockers: ['u2', 'u3'] })
    const cache = new BlocksCache({ apiBase: 'http://x', ttlMs: 10_000, fetchImpl: f })

    const a = await cache.blocksOf('u1')
    const b = await cache.blocksOf('u1')
    expect(a).toEqual(new Set(['u2', 'u3']))
    expect(b).toBe(a)
    expect(f).toHaveBeenCalledTimes(1)
  })

  it('refreshes after TTL expiry', async () => {
    const f = makeFetch({ blocked_or_blockers: [] })
    const cache = new BlocksCache({ apiBase: 'http://x', ttlMs: 5, fetchImpl: f })
    await cache.blocksOf('u1')
    await new Promise((r) => setTimeout(r, 12))
    await cache.blocksOf('u1')
    expect(f).toHaveBeenCalledTimes(2)
  })

  it('single-flight: concurrent calls share the same request', async () => {
    let resolve!: (v: Response) => void
    const pending = new Promise<Response>((r) => {
      resolve = r
    })
    const f = vi.fn(() => pending) as unknown as typeof fetch
    const cache = new BlocksCache({ apiBase: 'http://x', ttlMs: 60_000, fetchImpl: f })

    const p1 = cache.blocksOf('u1')
    const p2 = cache.blocksOf('u1')
    expect(f).toHaveBeenCalledTimes(1)
    resolve(new Response(JSON.stringify({ blocked_or_blockers: ['u9'] }), { status: 200 }))
    const [a, b] = await Promise.all([p1, p2])
    expect(a).toBe(b)
    expect(a).toEqual(new Set(['u9']))
  })

  it('fail-open with empty set on non-2xx (short TTL)', async () => {
    const f = makeFetch('oops', 500)
    const cache = new BlocksCache({ apiBase: 'http://x', ttlMs: 60_000, fetchImpl: f })
    const set = await cache.blocksOf('u1')
    expect(set.size).toBe(0)
  })

  it('invalidate() forces refetch', async () => {
    let calls = 0
    const f = vi.fn(async () => {
      calls++
      return new Response(JSON.stringify({ blocked_or_blockers: [`u${calls}`] }), { status: 200 })
    }) as unknown as typeof fetch
    const cache = new BlocksCache({ apiBase: 'http://x', ttlMs: 60_000, fetchImpl: f })
    const a = await cache.blocksOf('u1')
    cache.invalidate('u1')
    const b = await cache.blocksOf('u1')
    expect(a).not.toBe(b)
  })
})
