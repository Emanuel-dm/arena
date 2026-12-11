/**
 * Mundo isometrico + protocolo de movimiento.
 *
 * Fuente unica de verdad entre @arena/game-server (Node), @arena/web (Vue+Phaser)
 * y los tests. Toda forma de mensaje o shape de mapa cruza por aqui.
 */

export const WORLD_PROTOCOL_VERSION = '1.0.0'

export interface TilePos {
  readonly x: number
  readonly y: number
}

/** 0 = walkable, 1 = blocked (obstaculo / colision). */
export type TileCell = 0 | 1

export interface WorldMap {
  readonly name: string
  readonly version: string
  /** Numero de columnas (eje X). */
  readonly width: number
  /** Numero de filas (eje Y). */
  readonly height: number
  /**
   * Grid[y][x] = TileCell. y crece hacia abajo en coordenadas de array;
   * el isometrico lo renderiza como profundidad.
   */
  readonly tiles: readonly (readonly TileCell[])[]
  /** Puntos donde los avatares pueden aparecer al conectarse. */
  readonly spawnPoints: readonly TilePos[]
}

/**
 * Direccion cardinal/diagonal (indices 0..7).
 * 0=N, 1=NE, 2=E, 3=SE, 4=S, 5=SW, 6=W, 7=NW.
 * Permite 8 direcciones de sprite para el avatar.
 */
export type Direction8 = 0 | 1 | 2 | 3 | 4 | 5 | 6 | 7

/** Velocidad del avatar en ms por tile. Autoridad del server. */
export const TILE_SPEED_MS = 200

/**
 * Rate limit de destination requests cliente -> server (por sesion).
 *
 * El cliente solo envia DESTINOS (clicks). El servidor genera N position updates
 * mientras el avatar atraviesa tiles — esos NO cuentan contra este limite.
 * 4 destinations/segundo es generoso para click-to-move y permite redireccionar
 * mientras el avatar esta en camino.
 */
export const DESTINATION_RATE_PER_SEC = 4

/** Distancia maxima (Chebyshev tiles) para un solo destination request. */
export const MAX_DESTINATION_DISTANCE = 15

/*
 * ------------------- Mensajes cliente -> servidor -------------------
 */

export interface MoveRequest {
  readonly type: 'move'
  readonly destination: TilePos
}

export type ClientMessage = MoveRequest

/*
 * ------------------- Mensajes servidor -> cliente -------------------
 * (Ademas de la sincronizacion de schema binaria de Colyseus.)
 */

export interface MoveRejected {
  readonly type: 'move_rejected'
  readonly reason:
    | 'out_of_bounds'
    | 'blocked'
    | 'no_path'
    | 'too_far'
    | 'rate_limited'
    | 'invalid_destination'
}

export interface Pong {
  readonly type: 'pong'
  readonly nonce: number
  readonly serverTime: number
}

export type ServerMessage = MoveRejected | Pong

/*
 * ------------------- Shape del schema sincronizado -------------------
 * Para documentacion; el schema real es MapSchema<PlayerSyncState> en Node.
 */

export interface PlayerSyncState {
  userId: string
  username: string
  /** Posicion nominal actual (donde "vive" logicamente). */
  x: number
  y: number
  direction: Direction8
  /** Si hay path en curso, destino final. Si no, igual a x,y. */
  targetX: number
  targetY: number
  /** Timestamp server (ms unix) en el que comenzo el ultimo movimiento. */
  moveStartedAt: number
  /** Timestamp server en el que llega al tile actual. Cliente interpola hacia allá. */
  tileArrivedAt: number
}

/*
 * ------------------- Helpers de validacion compartidos -------------------
 */

export function tileInBounds(pos: TilePos, map: WorldMap): boolean {
  return pos.x >= 0 && pos.x < map.width && pos.y >= 0 && pos.y < map.height
}

export function tileIsWalkable(pos: TilePos, map: WorldMap): boolean {
  if (!tileInBounds(pos, map)) return false
  return map.tiles[pos.y]![pos.x] === 0
}

/** Distancia Chebyshev (8-dir), minima en movimiento con diagonales. */
export function chebyshevDistance(a: TilePos, b: TilePos): number {
  return Math.max(Math.abs(a.x - b.x), Math.abs(a.y - b.y))
}
