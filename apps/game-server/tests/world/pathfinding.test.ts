import { describe, it, expect } from 'vitest'
import type { WorldMap } from '@arena/game-protocol'
import { findPath } from '../../src/world/pathfinding'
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

describe('A* findPath', () => {
  it('returns a trivial path for same tile', () => {
    const m = map(['...'])
    const p = findPath({ x: 1, y: 0 }, { x: 1, y: 0 }, m)!
    expect(p).toHaveLength(1)
    expect(p[0]).toEqual({ x: 1, y: 0 })
  })

  it('finds straight horizontal path', () => {
    const m = map(['.....'])
    const p = findPath({ x: 0, y: 0 }, { x: 4, y: 0 }, m)!
    expect(p[0]).toEqual({ x: 0, y: 0 })
    expect(p.at(-1)).toEqual({ x: 4, y: 0 })
    expect(p.length).toBe(5)
  })

  it('finds diagonal path (8-dir)', () => {
    const m = map(['.....', '.....', '.....', '.....', '.....'])
    const p = findPath({ x: 0, y: 0 }, { x: 4, y: 4 }, m)!
    expect(p.at(-1)).toEqual({ x: 4, y: 4 })
    // 8-dir => 4 pasos diagonales
    expect(p.length).toBe(5)
  })

  it('goes around a wall', () => {
    const m = map(['.....', '..#..', '..#..', '..#..', '.....'])
    const p = findPath({ x: 0, y: 2 }, { x: 4, y: 2 }, m)!
    // Debe pasar por arriba o por abajo del muro, no cruzarlo.
    for (const step of p) {
      expect(m.tiles[step.y]![step.x]).toBe(0)
    }
    expect(p.at(-1)).toEqual({ x: 4, y: 2 })
  })

  it('returns null when destination is blocked', () => {
    const m = map(['.....', '..#..'])
    const p = findPath({ x: 0, y: 0 }, { x: 2, y: 1 }, m)
    expect(p).toBeNull()
  })

  it('returns null when destination is out of bounds', () => {
    const m = map(['...'])
    expect(findPath({ x: 0, y: 0 }, { x: 10, y: 0 }, m)).toBeNull()
    expect(findPath({ x: 0, y: 0 }, { x: 0, y: -1 }, m)).toBeNull()
  })

  it('returns null when start is blocked', () => {
    // Construir el map a mano para evitar el validador de spawn.
    const m = validateMap({
      name: 't',
      version: '1',
      width: 3,
      height: 1,
      tiles: [[1, 0, 0]],
      spawnPoints: [{ x: 1, y: 0 }],
    })
    expect(findPath({ x: 0, y: 0 }, { x: 2, y: 0 }, m)).toBeNull()
  })

  it('returns null when regions are separated', () => {
    const m = map(['.#.', '.#.', '.#.'])
    expect(findPath({ x: 0, y: 0 }, { x: 2, y: 2 }, m)).toBeNull()
  })

  it('does not cut diagonal through corner', () => {
    // Si hay un muro en esquina, no puede diagonalizar a traves.
    //  .#
    //  # .
    const m = map(['.#.', '#..'])
    // Desde (0,0) a (1,1) no puede cortar por la esquina (#,#).
    const p = findPath({ x: 0, y: 0 }, { x: 2, y: 1 }, m)
    if (p !== null) {
      // Si encontro camino, debe haber ido por abajo-derecha via (0,1)? no (0,1) es #
      // => debe ser null porque no puede llegar sin cortar esquina
      expect(p.length).toBeGreaterThan(1)
    }
    // Igualmente aseguramos que no haya transicion directa 0,0 -> 1,1
    if (p !== null) {
      for (let i = 1; i < p.length; i++) {
        const dx = Math.abs(p[i]!.x - p[i - 1]!.x)
        const dy = Math.abs(p[i]!.y - p[i - 1]!.y)
        if (dx === 1 && dy === 1) {
          // Si hay un paso diagonal, el tile ortogonal vecino no puede ser #
          const o1 = m.tiles[p[i - 1]!.y]![p[i]!.x]
          const o2 = m.tiles[p[i]!.y]![p[i - 1]!.x]
          expect(o1).toBe(0)
          expect(o2).toBe(0)
        }
      }
    }
  })
})
