import { readFileSync } from 'node:fs'
import type { TileCell, TilePos, WorldMap } from '@arena/game-protocol'

/**
 * Carga y valida mapas JSON. Mapas versionados por string semver interno;
 * cualquier incompatibilidad del shape lanza al cargar, no en runtime.
 */

const WALKABLE: TileCell = 0
const BLOCKED: TileCell = 1

export class MapValidationError extends Error {}

export function loadMapFromFile(path: string): WorldMap {
  const raw = readFileSync(path, 'utf8')
  const parsed = JSON.parse(raw) as unknown
  return validateMap(parsed)
}

export function validateMap(input: unknown): WorldMap {
  if (typeof input !== 'object' || input === null) {
    throw new MapValidationError('map must be an object')
  }
  const obj = input as Record<string, unknown>

  const name = obj['name']
  const version = obj['version']
  const width = obj['width']
  const height = obj['height']
  const tiles = obj['tiles']
  const spawnPoints = obj['spawnPoints']

  if (typeof name !== 'string' || name.length === 0) {
    throw new MapValidationError('name required')
  }
  if (typeof version !== 'string' || version.length === 0) {
    throw new MapValidationError('version required')
  }
  if (!Number.isInteger(width) || (width as number) < 1 || (width as number) > 128) {
    throw new MapValidationError('width must be an int 1..128')
  }
  if (!Number.isInteger(height) || (height as number) < 1 || (height as number) > 128) {
    throw new MapValidationError('height must be an int 1..128')
  }
  const w = width as number
  const h = height as number

  if (!Array.isArray(tiles) || tiles.length !== h) {
    throw new MapValidationError(`tiles must be an array of ${h} rows`)
  }
  for (let y = 0; y < h; y++) {
    const row = tiles[y]
    if (!Array.isArray(row) || row.length !== w) {
      throw new MapValidationError(`tiles row ${y} must have ${w} columns`)
    }
    for (let x = 0; x < w; x++) {
      const cell = row[x]
      if (cell !== WALKABLE && cell !== BLOCKED) {
        throw new MapValidationError(`tiles[${y}][${x}] must be 0 or 1`)
      }
    }
  }

  if (!Array.isArray(spawnPoints) || spawnPoints.length === 0) {
    throw new MapValidationError('spawnPoints must have at least one entry')
  }
  const sp: TilePos[] = []
  for (const s of spawnPoints) {
    if (
      typeof s !== 'object' ||
      s === null ||
      !Number.isInteger((s as { x?: unknown }).x) ||
      !Number.isInteger((s as { y?: unknown }).y)
    ) {
      throw new MapValidationError('spawnPoints entries must be {x,y} ints')
    }
    const p = { x: (s as TilePos).x, y: (s as TilePos).y }
    if (p.x < 0 || p.x >= w || p.y < 0 || p.y >= h) {
      throw new MapValidationError(`spawn (${p.x},${p.y}) out of bounds`)
    }
    if ((tiles[p.y] as TileCell[])[p.x] !== WALKABLE) {
      throw new MapValidationError(`spawn (${p.x},${p.y}) is on a blocked tile`)
    }
    sp.push(p)
  }

  return {
    name,
    version,
    width: w,
    height: h,
    tiles: tiles as readonly (readonly TileCell[])[],
    spawnPoints: sp,
  }
}
