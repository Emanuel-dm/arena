import type { Direction8, TilePos, WorldMap } from '@arena/game-protocol'
import {
  DESTINATION_RATE_PER_SEC,
  MAX_DESTINATION_DISTANCE,
  TILE_SPEED_MS,
  chebyshevDistance,
  tileInBounds,
  tileIsWalkable,
} from '@arena/game-protocol'
import { findPath } from './pathfinding'

export type MoveRejection =
  | 'out_of_bounds'
  | 'blocked'
  | 'no_path'
  | 'too_far'
  | 'rate_limited'
  | 'invalid_destination'

export interface MoveRequestOk {
  readonly ok: true
  readonly path: readonly TilePos[]
  /** Duracion total prevista en ms. */
  readonly totalMs: number
  /** Direccion inicial (al salir del tile actual). */
  readonly initialDirection: Direction8
}

export interface MoveRequestError {
  readonly ok: false
  readonly reason: MoveRejection
}

export type MoveRequestResult = MoveRequestOk | MoveRequestError

/**
 * Rate limiter por sesion.
 * Token bucket: capacidad = DESTINATION_RATE_PER_SEC, se recarga 1 token / (1000/rate) ms.
 */
export class DestinationRateLimiter {
  private tokens: number
  private readonly capacity: number
  private readonly refillMs: number
  private lastRefillAt: number

  constructor(ratePerSec: number = DESTINATION_RATE_PER_SEC, nowMs = Date.now()) {
    this.capacity = ratePerSec
    this.tokens = ratePerSec
    this.refillMs = 1000 / ratePerSec
    this.lastRefillAt = nowMs
  }

  tryConsume(nowMs: number = Date.now()): boolean {
    const elapsed = nowMs - this.lastRefillAt
    if (elapsed > 0) {
      const add = elapsed / this.refillMs
      this.tokens = Math.min(this.capacity, this.tokens + add)
      this.lastRefillAt = nowMs
    }
    if (this.tokens >= 1) {
      this.tokens -= 1
      return true
    }
    return false
  }
}

/**
 * Autoridad de movimiento del server. Sin estado global: cada llamada recibe
 * la posicion actual del avatar + el mapa + el rate limiter de la sesion.
 */
export class MovementService {
  constructor(private readonly map: WorldMap) {}

  /**
   * Procesa una peticion de destino del cliente y retorna la ruta autorizada
   * o una razon de rechazo. NO muta estado del avatar; el Room es quien
   * actualiza el Schema con el resultado.
   */
  request(args: {
    currentPos: TilePos
    destination: TilePos
    limiter: DestinationRateLimiter
    nowMs?: number
  }): MoveRequestResult {
    const now = args.nowMs ?? Date.now()

    if (!args.limiter.tryConsume(now)) {
      return { ok: false, reason: 'rate_limited' }
    }

    const { destination, currentPos } = args

    if (!Number.isInteger(destination.x) || !Number.isInteger(destination.y)) {
      return { ok: false, reason: 'invalid_destination' }
    }
    if (!tileInBounds(destination, this.map)) {
      return { ok: false, reason: 'out_of_bounds' }
    }
    if (!tileIsWalkable(destination, this.map)) {
      return { ok: false, reason: 'blocked' }
    }
    if (chebyshevDistance(currentPos, destination) > MAX_DESTINATION_DISTANCE) {
      return { ok: false, reason: 'too_far' }
    }

    // Si el destino coincide con la pos actual, no hay nada que hacer.
    if (destination.x === currentPos.x && destination.y === currentPos.y) {
      return { ok: true, path: [currentPos], totalMs: 0, initialDirection: 0 }
    }

    const path = findPath(currentPos, destination, this.map)
    if (path === null) {
      return { ok: false, reason: 'no_path' }
    }

    const totalMs = (path.length - 1) * TILE_SPEED_MS
    const initialDirection = directionBetween(path[0]!, path[1] ?? path[0]!)

    return { ok: true, path, totalMs, initialDirection }
  }
}

export function directionBetween(from: TilePos, to: TilePos): Direction8 {
  const dx = Math.sign(to.x - from.x)
  const dy = Math.sign(to.y - from.y)
  // Tabla: 0=N, 1=NE, 2=E, 3=SE, 4=S, 5=SW, 6=W, 7=NW
  if (dx === 0 && dy === -1) return 0
  if (dx === 1 && dy === -1) return 1
  if (dx === 1 && dy === 0) return 2
  if (dx === 1 && dy === 1) return 3
  if (dx === 0 && dy === 1) return 4
  if (dx === -1 && dy === 1) return 5
  if (dx === -1 && dy === 0) return 6
  if (dx === -1 && dy === -1) return 7
  return 0
}
