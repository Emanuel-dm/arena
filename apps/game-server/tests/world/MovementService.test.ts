import { describe, it, expect } from 'vitest'
import type { WorldMap } from '@arena/game-protocol'
import { TILE_SPEED_MS } from '@arena/game-protocol'
import {
  DestinationRateLimiter,
  MovementService,
  directionBetween,
} from '../../src/world/MovementService'
import { validateMap } from '../../src/world/MapLoader'

function map(rows: string[]): WorldMap {
  const tiles = rows.map((row) => row.split('').map((c) => (c === '#' ? 1 : 0)))
  return validateMap({
    name: 't',
    version: '1',
    width: rows[0]!.length,
    height: rows.length,
    tiles,
    spawnPoints: [{ x: 0, y: 0 }],
  })
}

describe('MovementService.request', () => {
  const m = map(['........', '....#...', '....#...', '........'])
  const svc = new MovementService(m)

  function limiter() {
    return new DestinationRateLimiter(100) // sin estorbar
  }

  it('accepts a reachable destination and returns a path', () => {
    const r = svc.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 7, y: 0 },
      limiter: limiter(),
    })
    expect(r.ok).toBe(true)
    if (r.ok) {
      expect(r.path.at(-1)).toEqual({ x: 7, y: 0 })
      expect(r.totalMs).toBe((r.path.length - 1) * TILE_SPEED_MS)
    }
  })

  it('rejects out of bounds destination', () => {
    const r = svc.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 99, y: 99 },
      limiter: limiter(),
    })
    expect(r.ok).toBe(false)
    if (!r.ok) expect(r.reason).toBe('out_of_bounds')
  })

  it('rejects non-integer destination', () => {
    const r = svc.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 1.5, y: 2 },
      limiter: limiter(),
    })
    expect(r.ok).toBe(false)
    if (!r.ok) expect(r.reason).toBe('invalid_destination')
  })

  it('rejects destination on blocked tile', () => {
    const r = svc.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 4, y: 1 },
      limiter: limiter(),
    })
    expect(r.ok).toBe(false)
    if (!r.ok) expect(r.reason).toBe('blocked')
  })

  it('rejects too-far destination (chebyshev > 15)', () => {
    const big = map(Array.from({ length: 20 }, () => '....................'))
    const svcB = new MovementService(big)
    const r = svcB.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 18, y: 0 },
      limiter: limiter(),
    })
    expect(r.ok).toBe(false)
    if (!r.ok) expect(r.reason).toBe('too_far')
  })

  it('rejects when there is no path', () => {
    const m2 = map(['..#..', '..#..', '..#..'])
    const svc2 = new MovementService(m2)
    const r = svc2.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 4, y: 0 },
      limiter: limiter(),
    })
    expect(r.ok).toBe(false)
    if (!r.ok) expect(r.reason).toBe('no_path')
  })

  it('rate limiter rejects when bucket empty', () => {
    const lim = new DestinationRateLimiter(1, 1000)
    const svc2 = new MovementService(m)

    // El limiter arranca con tokens == capacity, asi que el primero pasa.
    const a = svc2.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 1, y: 0 },
      limiter: lim,
      nowMs: 1001,
    })
    expect(a.ok).toBe(true)
    // Segundo request inmediato, misma marca de tiempo -> rate_limited
    const b = svc2.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 2, y: 0 },
      limiter: lim,
      nowMs: 1001,
    })
    expect(b.ok).toBe(false)
    if (!b.ok) expect(b.reason).toBe('rate_limited')
    // Un segundo despues ya tiene token (rate = 1/s)
    const c = svc2.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 2, y: 0 },
      limiter: lim,
      nowMs: 2002,
    })
    expect(c.ok).toBe(true)
  })

  it('same tile destination is a no-op OK', () => {
    const r = svc.request({
      currentPos: { x: 2, y: 0 },
      destination: { x: 2, y: 0 },
      limiter: limiter(),
    })
    expect(r.ok).toBe(true)
    if (r.ok) expect(r.totalMs).toBe(0)
  })

  it('direction between tiles maps to 8-dir', () => {
    expect(directionBetween({ x: 1, y: 1 }, { x: 1, y: 0 })).toBe(0) // N
    expect(directionBetween({ x: 1, y: 1 }, { x: 2, y: 0 })).toBe(1) // NE
    expect(directionBetween({ x: 1, y: 1 }, { x: 2, y: 1 })).toBe(2) // E
    expect(directionBetween({ x: 1, y: 1 }, { x: 2, y: 2 })).toBe(3) // SE
    expect(directionBetween({ x: 1, y: 1 }, { x: 1, y: 2 })).toBe(4) // S
    expect(directionBetween({ x: 1, y: 1 }, { x: 0, y: 2 })).toBe(5) // SW
    expect(directionBetween({ x: 1, y: 1 }, { x: 0, y: 1 })).toBe(6) // W
    expect(directionBetween({ x: 1, y: 1 }, { x: 0, y: 0 })).toBe(7) // NW
  })

  it('path length determines totalMs with TILE_SPEED_MS', () => {
    const r = svc.request({
      currentPos: { x: 0, y: 0 },
      destination: { x: 3, y: 0 },
      limiter: limiter(),
    })
    expect(r.ok).toBe(true)
    if (r.ok) {
      expect(r.totalMs).toBe((r.path.length - 1) * TILE_SPEED_MS)
    }
  })
})
