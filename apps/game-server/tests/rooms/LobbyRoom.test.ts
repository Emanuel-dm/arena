import { describe, it, expect, beforeAll, afterAll, beforeEach, afterEach } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { SignJWT, importPKCS8 } from 'jose'
import type Redis from 'ioredis'
import { JwtVerifier } from '../../src/auth/jwt'
import { RoomAuthorizer } from '../../src/rooms/RoomAuthorizer'
import { PresenceTracker } from '../../src/social/presence'
import { cleanTestRedis, makeTestRedis } from '../_setup'

/*
 * Tests del handshake de salas (lobby + privadas).
 *
 * NOTA sobre Colyseus: el ESM wrapper de @colyseus/core 0.16 es incompatible
 * con la resolucion nativa de Node (import sin extension). Evitamos importar
 * LobbyRoom/RoomRoom aqui y en su lugar testeamos RoomAuthorizer y
 * PresenceTracker directamente — son los dos componentes donde vive toda la
 * logica relevante. Las clases LobbyRoom/RoomRoom son adaptadores delgados
 * que delegan en ambos. El build de produccion (CJS) y el boot en runtime
 * los valida CI con `pnpm -r build` y el health endpoint.
 */

const REPO_ROOT = resolve(__dirname, '../../../..')
const PRIVATE_KEY_PATH = resolve(REPO_ROOT, 'infrastructure/secrets/jwt-private.pem')
const PUBLIC_KEY_PATH = resolve(REPO_ROOT, 'infrastructure/secrets/jwt-public.pem')

const ISSUER = 'https://api.thearena.local'
const AUDIENCE = 'the-arena-platform'
const KID = 'k1'

async function makeToken(
  sub: string,
  overrides: { exp?: number; scope?: string[] } = {},
): Promise<string> {
  const privKey = await importPKCS8(readFileSync(PRIVATE_KEY_PATH, 'utf8'), 'RS256')
  const now = Math.floor(Date.now() / 1000)
  const exp = overrides.exp ?? now + 600

  return new SignJWT({ scope: overrides.scope ?? ['player:read', 'lobby:join'] })
    .setProtectedHeader({ alg: 'RS256', kid: KID })
    .setIssuer(ISSUER)
    .setAudience(AUDIENCE)
    .setSubject(sub)
    .setIssuedAt(now)
    .setJti(`jti-${sub}-${now}`)
    .setExpirationTime(exp)
    .sign(privKey)
}

describe('RoomAuthorizer + PresenceTracker (handshake e2e)', () => {
  let redis: Redis
  let presence: PresenceTracker
  let verifier: JwtVerifier
  let authorizer: RoomAuthorizer

  beforeAll(async () => {
    redis = makeTestRedis('rooms')
    presence = new PresenceTracker(redis)
    verifier = new JwtVerifier({
      issuer: ISSUER,
      audience: AUDIENCE,
      publicKeysByKid: { [KID]: PUBLIC_KEY_PATH },
      defaultKid: KID,
      leewaySeconds: 2,
    })
    authorizer = new RoomAuthorizer(verifier, redis)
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

  describe('authorizeLobby (JWT-only)', () => {
    it('accepts a valid JWT and returns AuthedUser', async () => {
      const token = await makeToken('user-alice')
      const authed = await authorizer.authorizeLobby({ token })
      expect(authed.sub).toBe('user-alice')
    })

    it('rejects a missing token', async () => {
      await expect(authorizer.authorizeLobby({})).rejects.toThrow()
    })

    it('rejects an expired token', async () => {
      const token = await makeToken('user-x', { exp: Math.floor(Date.now() / 1000) - 10 })
      await expect(authorizer.authorizeLobby({ token })).rejects.toThrow()
    })

    it('rejects a malformed token', async () => {
      await expect(authorizer.authorizeLobby({ token: 'not.a.jwt' })).rejects.toThrow()
    })
  })

  describe('authorizeRoom (requires ticket)', () => {
    async function placeTicket(slug: string, ticket: string, userId: string): Promise<void> {
      await redis.set(`ws:ticket:room:${slug}:${ticket}`, userId, 'EX', 60)
    }

    it('rejects missing ticket even with valid JWT', async () => {
      const token = await makeToken('user-private')
      await expect(authorizer.authorizeRoom('priv', { token })).rejects.toThrow('missing_ticket')
    })

    it('rejects unknown ticket', async () => {
      const token = await makeToken('user-private')
      await expect(authorizer.authorizeRoom('priv', { token, ticket: 'bogus' })).rejects.toThrow(
        'invalid_or_consumed_ticket',
      )
    })

    it('rejects ticket bound to a different user', async () => {
      await placeTicket('priv', 'tkt-A', 'user-OTHER')
      const token = await makeToken('user-NOT-OWNER')
      await expect(authorizer.authorizeRoom('priv', { token, ticket: 'tkt-A' })).rejects.toThrow(
        'invalid_or_consumed_ticket',
      )
    })

    it('accepts ticket bound to the authenticated user and is single-use', async () => {
      await placeTicket('priv', 'tkt-B', 'user-ok')
      const token = await makeToken('user-ok')

      const authed = await authorizer.authorizeRoom('priv', { token, ticket: 'tkt-B' })
      expect(authed.sub).toBe('user-ok')

      await expect(authorizer.authorizeRoom('priv', { token, ticket: 'tkt-B' })).rejects.toThrow(
        'invalid_or_consumed_ticket',
      )
    })
  })

  describe('presence integration after authorization', () => {
    it('two sessions of same user: one disconnects, user stays online', async () => {
      const userId = 'user-multi'
      const token = await makeToken(userId)

      // Simular dos sesiones concurrentes
      await authorizer.authorizeLobby({ token })
      await presence.sessionJoin({ sessionId: 's1', userId, roomScope: 'lobby' })

      await authorizer.authorizeLobby({ token })
      await presence.sessionJoin({ sessionId: 's2', userId, roomScope: 'lobby' })

      expect(await presence.sessionsFor(userId)).toBe(2)
      expect(await presence.userState(userId)).toBe('online')

      await presence.sessionLeave('s1')

      expect(await presence.sessionsFor(userId)).toBe(1)
      expect(await presence.userState(userId)).toBe('online')
    })
  })
})
