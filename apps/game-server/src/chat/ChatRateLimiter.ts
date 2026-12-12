/**
 * Token-bucket por sesion, parametrizable por canal (SW-04.1 §C.2).
 *  - lobby: 5 msg / 10 s
 *  - room:  10 msg / 10 s
 *  - direct: 20 msg / 10 s por par de usuarios
 *
 * Usado por LobbyRoom.onMessage('chat'). Un limiter por sesion+scope.
 */

export interface RateConfig {
  readonly capacity: number
  readonly windowMs: number
}

export class ChatRateLimiter {
  private tokens: number
  private lastRefillMs: number

  constructor(
    private readonly config: RateConfig,
    nowMs: number = Date.now(),
  ) {
    this.tokens = config.capacity
    this.lastRefillMs = nowMs
  }

  tryConsume(nowMs: number = Date.now()): boolean {
    const refillPerMs = this.config.capacity / this.config.windowMs
    const elapsed = nowMs - this.lastRefillMs
    if (elapsed > 0) {
      this.tokens = Math.min(this.config.capacity, this.tokens + elapsed * refillPerMs)
      this.lastRefillMs = nowMs
    }
    if (this.tokens >= 1) {
      this.tokens -= 1
      return true
    }
    return false
  }
}

export const LOBBY_RATE: RateConfig = { capacity: 5, windowMs: 10_000 }
export const ROOM_RATE: RateConfig = { capacity: 10, windowMs: 10_000 }
export const DIRECT_RATE: RateConfig = { capacity: 20, windowMs: 10_000 }
