/*
 * Integration harness — compila a CJS como el resto del game-server.
 *
 * Arranca un ColyseusServer en un puerto aleatorio con la LobbyRoom real y
 * ejecuta un escenario de cliente autentico (joinOrCreate, send move,
 * verificar sync). Exit code != 0 = test fallo.
 *
 * Se invoca desde un vitest test con child_process.spawn. Esto nos permite
 * validar el runtime WS real sin que el ESM wrapper de Colyseus 0.16 moleste.
 */

import { createServer } from 'node:http'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { SignJWT, importPKCS8 } from 'jose'
import { Server as ColyseusServer, Protocol } from 'colyseus'
import { WebSocketTransport } from '@colyseus/ws-transport'
import { Client as ColyseusClient, type Room as ClientRoom } from 'colyseus.js'
import Redis from 'ioredis'
import {
  PROTOCOL_JOIN_ROOM,
  PROTOCOL_ROOM_DATA,
  PROTOCOL_ROOM_STATE,
  PROTOCOL_ROOM_STATE_PATCH,
} from '../../src/rooms/reauthGate'

// SW-05.3: contrast reauthGate wire constants against the live Colyseus
// Protocol enum. If @colyseus/core ever renumbers these, the gate would
// stop filtering state bytes silently — fail the harness loudly instead.
function assertProtocolCompat(): void {
  const mismatches: string[] = []
  if (Protocol.JOIN_ROOM !== PROTOCOL_JOIN_ROOM)
    mismatches.push(`JOIN_ROOM: colyseus=${Protocol.JOIN_ROOM} gate=${PROTOCOL_JOIN_ROOM}`)
  if (Protocol.ROOM_DATA !== PROTOCOL_ROOM_DATA)
    mismatches.push(`ROOM_DATA: colyseus=${Protocol.ROOM_DATA} gate=${PROTOCOL_ROOM_DATA}`)
  if (Protocol.ROOM_STATE !== PROTOCOL_ROOM_STATE)
    mismatches.push(`ROOM_STATE: colyseus=${Protocol.ROOM_STATE} gate=${PROTOCOL_ROOM_STATE}`)
  if (Protocol.ROOM_STATE_PATCH !== PROTOCOL_ROOM_STATE_PATCH)
    mismatches.push(
      `ROOM_STATE_PATCH: colyseus=${Protocol.ROOM_STATE_PATCH} gate=${PROTOCOL_ROOM_STATE_PATCH}`,
    )
  if (mismatches.length > 0) {
    console.error('[harness] Protocol constant mismatch between reauthGate and Colyseus:')
    for (const m of mismatches) console.error('  - ' + m)
    process.exit(2)
  }
}
assertProtocolCompat()

interface SchemaPlayer {
  userId: string
  username: string
  x: number
  y: number
  targetX: number
  targetY: number
}
interface SchemaLobby {
  players: {
    size: number
    get(key: string): SchemaPlayer | undefined
    values(): Iterable<SchemaPlayer>
  }
}
type LobbyClientRoom = ClientRoom<SchemaLobby>
import { JwtVerifier } from '../../src/auth/jwt'
import { BatchSender } from '../../src/chat/BatchSender'
import { LobbyRoom, type LobbyRoomDeps } from '../../src/rooms/LobbyRoom'
import { PresenceTracker } from '../../src/social/presence'
import { loadMapFromFile } from '../../src/world/MapLoader'

interface ChatMsgSchema {
  type: string
  senderId: string
  body: string
  id: string
}

// Permitir override por env; default: resolver desde cwd del proceso.
// El vitest runner spawnea con cwd = apps/game-server/, por lo que process.cwd()
// apunta ahi y REPO_ROOT queda dos niveles arriba.
const REPO_ROOT = process.env.ARENA_REPO_ROOT ?? resolve(process.cwd(), '../..')
const PRIVATE_KEY_PATH =
  process.env.ARENA_JWT_PRIVATE_KEY_PATH ??
  resolve(REPO_ROOT, 'infrastructure/secrets/jwt-private.pem')
const PUBLIC_KEY_PATH =
  process.env.ARENA_JWT_PUBLIC_KEY_PATH ??
  resolve(REPO_ROOT, 'infrastructure/secrets/jwt-public.pem')
const LOBBY_MAP_PATH =
  process.env.ARENA_LOBBY_MAP_PATH ??
  resolve(REPO_ROOT, 'apps/game-server/src/world/maps/lobby-v1.json')

const ISSUER = 'https://api.thearena.local'
const AUDIENCE = 'the-arena-platform'
const KID = 'k1'

function fail(msg: string, err?: unknown): never {
  console.error('[harness] FAIL:', msg, err ?? '')
  process.exit(1)
}

async function makeToken(sub: string): Promise<string> {
  const privKey = await importPKCS8(readFileSync(PRIVATE_KEY_PATH, 'utf8'), 'RS256')
  const now = Math.floor(Date.now() / 1000)
  return new SignJWT({ scope: ['player:read', 'lobby:join'] })
    .setProtectedHeader({ alg: 'RS256', kid: KID })
    .setIssuer(ISSUER)
    .setAudience(AUDIENCE)
    .setSubject(sub)
    .setIssuedAt(now)
    .setJti(`jti-${sub}-${now}`)
    .setExpirationTime(now + 600)
    .sign(privKey)
}

async function cleanIntegrationKeys(): Promise<void> {
  const raw = new Redis({ host: '127.0.0.1', port: 6379, db: 15 })
  try {
    const keys = await raw.keys('arena-test:integration:*')
    if (keys.length > 0) await raw.del(...keys)
  } finally {
    await raw.quit()
  }
}

async function waitFor<T>(cond: () => T | null | undefined, timeoutMs: number): Promise<T> {
  const deadline = Date.now() + timeoutMs
  while (Date.now() < deadline) {
    try {
      const v = cond()
      if (v !== null && v !== undefined && v !== false) return v as T
    } catch {
      // Esquema todavia no sincronizado; reintentar.
    }
    await new Promise((r) => setTimeout(r, 25))
  }
  throw new Error(`waitFor timed out after ${timeoutMs}ms`)
}

async function main(): Promise<void> {
  await cleanIntegrationKeys()

  const verifier = new JwtVerifier({
    issuer: ISSUER,
    audience: AUDIENCE,
    publicKeysByKid: { [KID]: PUBLIC_KEY_PATH },
    defaultKid: KID,
    leewaySeconds: 2,
  })

  const map = loadMapFromFile(LOBBY_MAP_PATH)
  const redis = new Redis({
    host: '127.0.0.1',
    port: 6379,
    db: 15,
    keyPrefix: 'arena-test:integration:',
  })
  // BatchSender espia: push() mete en pushed[] sin hablar con Laravel.
  const pushed: unknown[] = []
  const fakeBatch: Pick<BatchSender, 'push'> = {
    push: (m) => pushed.push(m),
  }

  const deps: LobbyRoomDeps = {
    verifier,
    redis,
    map,
    presence: new PresenceTracker(redis),
    chatBatch: fakeBatch,
    // Para integration v1, nadie bloquea a nadie.
    blocksOf: async () => new Set<string>(),
  }

  const httpServer = createServer()
  const gameServer = new ColyseusServer({
    transport: new WebSocketTransport({ server: httpServer }),
  })
  gameServer.define('lobby', LobbyRoom, { deps })

  const port = await new Promise<number>((res) => {
    httpServer.listen(0, '127.0.0.1', () => {
      const addr = httpServer.address()
      res(typeof addr === 'object' && addr ? addr.port : 0)
    })
  })

  try {
    // ---- Scenario A: handshake + move + schema sync ----
    {
      const token = await makeToken('user-integration-1')
      const client = new ColyseusClient(`ws://127.0.0.1:${port}`)
      const room = (await client.joinOrCreate('lobby', { token })) as LobbyClientRoom

      // Esperar a que state.players exista y la entrada propia este sincronizada.
      const me = await waitFor(() => room.state?.players?.get?.(room.sessionId), 5000)
      if (!me) fail('player not in schema')
      if (me.userId !== 'user-integration-1') fail(`wrong userId: ${me.userId}`)

      const dest = { x: me.x + 2, y: me.y }
      room.send('move', { type: 'move', destination: dest })

      await waitFor(() => {
        const p = room.state?.players?.get?.(room.sessionId)
        return p && p.targetX === dest.x && p.targetY === dest.y
      }, 3000)

      await room.leave()
    }

    // ---- Scenario B: invalid JWT rejected ----
    {
      const client = new ColyseusClient(`ws://127.0.0.1:${port}`)
      try {
        await client.joinOrCreate('lobby', { token: 'not.a.valid.jwt' })
        fail('invalid JWT should have been rejected')
      } catch {
        // esperado
      }
    }

    // ---- Scenario C: two clients see each other ----
    {
      const t1 = await makeToken('user-two-1')
      const t2 = await makeToken('user-two-2')
      const c1 = new ColyseusClient(`ws://127.0.0.1:${port}`)
      const c2 = new ColyseusClient(`ws://127.0.0.1:${port}`)

      const room1 = (await c1.joinOrCreate('lobby', { token: t1 })) as LobbyClientRoom
      const room2 = (await c2.joinOrCreate('lobby', { token: t2 })) as LobbyClientRoom

      await waitFor(
        () => (room1.state?.players?.size ?? 0) >= 2 && (room2.state?.players?.size ?? 0) >= 2,
        5000,
      )

      const ids = Array.from(room1.state.players.values())
        .map((p) => p.userId)
        .sort()
      if (!ids.includes('user-two-1') || !ids.includes('user-two-2')) {
        fail('both users should be visible to each other: ' + JSON.stringify(ids))
      }

      await room1.leave()
      await room2.leave()
    }

    // ---- Scenario D: chat real via WS + batch encolado ----
    {
      const t1 = await makeToken('user-chat-a')
      const t2 = await makeToken('user-chat-b')
      const c1 = new ColyseusClient(`ws://127.0.0.1:${port}`)
      const c2 = new ColyseusClient(`ws://127.0.0.1:${port}`)

      const room1 = (await c1.joinOrCreate('lobby', { token: t1 })) as LobbyClientRoom
      const room2 = (await c2.joinOrCreate('lobby', { token: t2 })) as LobbyClientRoom

      const received: ChatMsgSchema[] = []
      ;(
        room2 as unknown as {
          onMessage(name: string, cb: (m: unknown) => void): void
        }
      ).onMessage('chat.message', (m: unknown) => {
        received.push(m as ChatMsgSchema)
      })

      // Esperar a que ambos esten en el schema (handshake completo).
      await waitFor(
        () => (room1.state?.players?.size ?? 0) >= 2 && (room2.state?.players?.size ?? 0) >= 2,
        5000,
      )

      const pushedBefore = pushed.length
      ;(room1 as unknown as { send(name: string, data: unknown): void }).send('chat.send', {
        type: 'chat.send',
        scope: 'lobby',
        body: 'hola room2!',
      })

      await waitFor(
        () => received.some((m) => m.body === 'hola room2!' && m.senderId === 'user-chat-a'),
        3000,
      )
      if (pushed.length <= pushedBefore) {
        fail('batch sink no recibio el mensaje')
      }

      await room1.leave()
      await room2.leave()
    }

    console.log('[harness] PASS: all scenarios succeeded')
  } finally {
    await gameServer.gracefullyShutdown(false)
    await new Promise<void>((r) => httpServer.close(() => r()))
    await cleanIntegrationKeys()
    await redis.quit()
  }
}

main().catch((err) => fail('uncaught error', err))
