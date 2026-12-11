import { describe, it, expect, beforeAll, afterAll, beforeEach, afterEach } from 'vitest'
import type Redis from 'ioredis'
import { PresenceTracker } from '../../src/social/presence'
import { cleanTestRedis, makeTestRedis } from '../_setup'

describe('PresenceTracker', () => {
  let redis: Redis
  let tracker: PresenceTracker

  beforeAll(async () => {
    redis = makeTestRedis('presence')
    tracker = new PresenceTracker(redis)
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

  it('single session puts user online', async () => {
    await tracker.sessionJoin({ sessionId: 's1', userId: 'u1', roomScope: 'lobby' })

    expect(await tracker.userState('u1')).toBe('online')
    expect(await tracker.sessionsFor('u1')).toBe(1)
    expect(await tracker.membersInRoom('lobby')).toEqual(['u1'])
  })

  it('leaving the only session turns user offline', async () => {
    await tracker.sessionJoin({ sessionId: 's1', userId: 'u1', roomScope: 'lobby' })
    await tracker.sessionLeave('s1')

    expect(await tracker.userState('u1')).toBe('offline')
    expect(await tracker.sessionsFor('u1')).toBe(0)
  })

  it('multi-session: one leaves, user stays online', async () => {
    await tracker.sessionJoin({ sessionId: 's1', userId: 'u1', roomScope: 'lobby' })
    await tracker.sessionJoin({ sessionId: 's2', userId: 'u1', roomScope: 'lobby' })

    expect(await tracker.sessionsFor('u1')).toBe(2)
    expect(await tracker.userState('u1')).toBe('online')

    await tracker.sessionLeave('s1')
    expect(await tracker.sessionsFor('u1')).toBe(1)
    expect(await tracker.userState('u1')).toBe('online')

    await tracker.sessionLeave('s2')
    expect(await tracker.userState('u1')).toBe('offline')
  })

  it('all sessions idle => user is idle', async () => {
    await tracker.sessionJoin({ sessionId: 's1', userId: 'u1', roomScope: 'lobby', state: 'idle' })
    await tracker.sessionJoin({ sessionId: 's2', userId: 'u1', roomScope: 'lobby', state: 'idle' })

    expect(await tracker.userState('u1')).toBe('idle')
  })

  it('one active among idles => user is online', async () => {
    await tracker.sessionJoin({ sessionId: 's1', userId: 'u1', roomScope: 'lobby', state: 'idle' })
    await tracker.sessionJoin({
      sessionId: 's2',
      userId: 'u1',
      roomScope: 'lobby',
      state: 'active',
    })

    expect(await tracker.userState('u1')).toBe('online')
  })

  it('setSessionState downgrades from active to idle', async () => {
    await tracker.sessionJoin({ sessionId: 's1', userId: 'u1', roomScope: 'lobby' })
    expect(await tracker.userState('u1')).toBe('online')

    await tracker.setSessionState('s1', 'idle')
    expect(await tracker.userState('u1')).toBe('idle')
  })

  it('heartbeat keeps session alive', async () => {
    await tracker.sessionJoin({ sessionId: 's1', userId: 'u1', roomScope: 'lobby' })
    await tracker.heartbeat('s1')

    // No crashea y la sesion sigue viva
    expect(await tracker.sessionsFor('u1')).toBe(1)
  })

  it('leaving unknown session is a no-op', async () => {
    await expect(tracker.sessionLeave('never-existed')).resolves.not.toThrow()
  })

  it('two users in same room both in members set', async () => {
    await tracker.sessionJoin({ sessionId: 's1', userId: 'u1', roomScope: 'lobby' })
    await tracker.sessionJoin({ sessionId: 's2', userId: 'u2', roomScope: 'lobby' })

    const members = await tracker.membersInRoom('lobby')
    expect(members.sort()).toEqual(['u1', 'u2'])
  })

  it('prune removes ghost users whose sessions all expired', async () => {
    await tracker.sessionJoin({ sessionId: 's1', userId: 'u1', roomScope: 'lobby' })
    await tracker.sessionJoin({ sessionId: 's2', userId: 'u2', roomScope: 'lobby' })

    // Simular que las sesiones de u1 "expiraron por TTL" sin leave explicito.
    // Sesiones hash y set van. Pero el SET de miembros de la sala sigue teniendo u1.
    await (tracker as unknown as { redis: { del: (k: string) => Promise<number> } }).redis.del(
      'presence:session:s1',
    )
    await (tracker as unknown as { redis: { del: (k: string) => Promise<number> } }).redis.del(
      'presence:user:u1:sessions',
    )

    const dirty = await tracker.membersInRoom('lobby')
    expect(dirty.sort()).toEqual(['u1', 'u2'])

    const pruned = await tracker.membersInRoom('lobby', { prune: true })
    expect(pruned).toEqual(['u2'])

    // Y despues del prune, el set en Redis refleja la realidad.
    const after = await tracker.membersInRoom('lobby')
    expect(after).toEqual(['u2'])
  })
})
