import { describe, it, expect } from 'vitest'
import { resolve } from 'node:path'
import { loadMapFromFile, MapValidationError, validateMap } from '../../src/world/MapLoader'

const REPO_ROOT = resolve(__dirname, '../../../..')
const LOBBY_MAP = resolve(REPO_ROOT, 'apps/game-server/src/world/maps/lobby-v1.json')

describe('MapLoader', () => {
  it('loads and validates the shipped lobby map', () => {
    const map = loadMapFromFile(LOBBY_MAP)
    expect(map.name).toBe('lobby')
    expect(map.width).toBe(20)
    expect(map.height).toBe(15)
    expect(map.spawnPoints.length).toBeGreaterThan(0)
    // Cada spawn debe ser walkable (tile 0).
    for (const s of map.spawnPoints) {
      expect(map.tiles[s.y]![s.x]).toBe(0)
    }
  })

  it('rejects when tiles rows have wrong length', () => {
    expect(() =>
      validateMap({
        name: 't',
        version: '1',
        width: 3,
        height: 2,
        tiles: [
          [0, 0],
          [0, 0, 0],
        ],
        spawnPoints: [{ x: 0, y: 0 }],
      }),
    ).toThrow(MapValidationError)
  })

  it('rejects out-of-bounds spawn', () => {
    expect(() =>
      validateMap({
        name: 't',
        version: '1',
        width: 2,
        height: 2,
        tiles: [
          [0, 0],
          [0, 0],
        ],
        spawnPoints: [{ x: 5, y: 1 }],
      }),
    ).toThrow(/out of bounds/)
  })

  it('rejects spawn on blocked tile', () => {
    expect(() =>
      validateMap({
        name: 't',
        version: '1',
        width: 2,
        height: 2,
        tiles: [
          [1, 0],
          [0, 0],
        ],
        spawnPoints: [{ x: 0, y: 0 }],
      }),
    ).toThrow(/blocked/)
  })

  it('rejects tile cells other than 0 or 1', () => {
    expect(() =>
      validateMap({
        name: 't',
        version: '1',
        width: 2,
        height: 2,
        tiles: [
          [0, 2],
          [0, 0],
        ],
        spawnPoints: [{ x: 0, y: 1 }],
      }),
    ).toThrow(/must be 0 or 1/)
  })

  it('requires at least one spawn point', () => {
    expect(() =>
      validateMap({
        name: 't',
        version: '1',
        width: 2,
        height: 2,
        tiles: [
          [0, 0],
          [0, 0],
        ],
        spawnPoints: [],
      }),
    ).toThrow()
  })
})
