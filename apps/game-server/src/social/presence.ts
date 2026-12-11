import type Redis from 'ioredis'

/**
 * Tracker de presencia multi-sesion.
 *
 * Shape (prefijo 'arena:' aplicado por ioredis):
 *   presence:session:{session_id}        HASH   TTL 35s   {user_id, room_scope, state}
 *   presence:user:{user_id}:sessions     SET    TTL 45s   session_ids activos
 *   presence:user:{user_id}:state        STRING TTL 60s   online | idle
 *   presence:room:{slug}:members         SET    TTL 90s   user_ids presentes
 *
 * Reglas:
 * - online si alguna sesion esta active.
 * - idle si todas las sesiones son idle.
 * - offline si no quedan sesiones.
 * - heartbeat: el cliente envia ping cada 10s; el servidor extiende el TTL.
 * - cleanup pasivo: si todos los session hashes expiran, el user state cae a
 *   offline en la siguiente consulta.
 */

export type PresenceState = 'active' | 'idle'
export type AggregatedState = 'online' | 'idle' | 'offline'

const SESSION_TTL = 35
const USER_SESSIONS_TTL = 45
const USER_STATE_TTL = 60
const ROOM_MEMBERS_TTL = 90

export class PresenceTracker {
  constructor(private readonly redis: Redis) {}

  async sessionJoin(params: {
    sessionId: string
    userId: string
    roomScope: string
    state?: PresenceState
  }): Promise<void> {
    const { sessionId, userId, roomScope } = params
    const state: PresenceState = params.state ?? 'active'

    const pipeline = this.redis.pipeline()
    pipeline.hset(`presence:session:${sessionId}`, {
      user_id: userId,
      room_scope: roomScope,
      state,
    })
    pipeline.expire(`presence:session:${sessionId}`, SESSION_TTL)

    pipeline.sadd(`presence:user:${userId}:sessions`, sessionId)
    pipeline.expire(`presence:user:${userId}:sessions`, USER_SESSIONS_TTL)

    pipeline.sadd(`presence:room:${roomScope}:members`, userId)
    pipeline.expire(`presence:room:${roomScope}:members`, ROOM_MEMBERS_TTL)

    await pipeline.exec()
    await this.recomputeUserState(userId)
  }

  async sessionLeave(sessionId: string): Promise<void> {
    const data = await this.redis.hgetall(`presence:session:${sessionId}`)
    const userId = data['user_id']
    const roomScope = data['room_scope']

    const pipeline = this.redis.pipeline()
    pipeline.del(`presence:session:${sessionId}`)
    if (userId) {
      pipeline.srem(`presence:user:${userId}:sessions`, sessionId)
    }
    await pipeline.exec()

    if (userId) {
      const remaining = await this.redis.scard(`presence:user:${userId}:sessions`)
      if (remaining === 0) {
        await this.redis.del(`presence:user:${userId}:state`)
        if (roomScope) {
          await this.redis.srem(`presence:room:${roomScope}:members`, userId)
        }
      } else {
        await this.recomputeUserState(userId)
      }
    }
  }

  async setSessionState(sessionId: string, state: PresenceState): Promise<void> {
    const userId = await this.redis.hget(`presence:session:${sessionId}`, 'user_id')
    if (!userId) return

    await this.redis.hset(`presence:session:${sessionId}`, 'state', state)
    await this.redis.expire(`presence:session:${sessionId}`, SESSION_TTL)
    await this.recomputeUserState(userId)
  }

  async heartbeat(sessionId: string): Promise<void> {
    const userId = await this.redis.hget(`presence:session:${sessionId}`, 'user_id')
    if (!userId) return

    const pipeline = this.redis.pipeline()
    pipeline.expire(`presence:session:${sessionId}`, SESSION_TTL)
    pipeline.expire(`presence:user:${userId}:sessions`, USER_SESSIONS_TTL)
    pipeline.expire(`presence:user:${userId}:state`, USER_STATE_TTL)
    await pipeline.exec()
  }

  async userState(userId: string): Promise<AggregatedState> {
    const v = await this.redis.get(`presence:user:${userId}:state`)
    if (v === 'online' || v === 'idle') return v

    return 'offline'
  }

  async sessionsFor(userId: string): Promise<number> {
    return this.redis.scard(`presence:user:${userId}:sessions`)
  }

  async membersInRoom(roomScope: string): Promise<string[]> {
    return this.redis.smembers(`presence:room:${roomScope}:members`)
  }

  private async recomputeUserState(userId: string): Promise<void> {
    const sessionIds = await this.redis.smembers(`presence:user:${userId}:sessions`)
    if (sessionIds.length === 0) {
      await this.redis.del(`presence:user:${userId}:state`)
      return
    }

    // Si al menos una sesion esta active -> online. Si todas son idle -> idle.
    let hasActive = false
    let anyLive = false
    for (const sid of sessionIds) {
      const st = await this.redis.hget(`presence:session:${sid}`, 'state')
      if (st === null) continue
      anyLive = true
      if (st === 'active') {
        hasActive = true
        break
      }
    }

    if (!anyLive) {
      await this.redis.del(`presence:user:${userId}:state`)
      return
    }

    const state: AggregatedState = hasActive ? 'online' : 'idle'
    await this.redis.set(`presence:user:${userId}:state`, state, 'EX', USER_STATE_TTL)
  }
}
