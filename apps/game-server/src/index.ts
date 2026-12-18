import { createServer } from 'node:http'
import { resolve } from 'node:path'
import { Server } from 'colyseus'
import { WebSocketTransport } from '@colyseus/ws-transport'
import { pino } from 'pino'
import { jwtVerifierFromEnv } from './auth/jwt'
import { BatchSender } from './chat/BatchSender'
import { BlocksCache } from './chat/BlocksCache'
import { SocialEventsSubscriber } from './chat/SocialEventsSubscriber'
import { redisFromEnv, redisSubscriberFromEnv } from './infrastructure/redis'
import { LobbyRoom, RoomRoom, type LobbyRoomDeps } from './rooms/LobbyRoom'
import { SessionAuthorizer } from './rooms/SessionAuthorizer'
import { HmacSigner } from './security/HmacSigner'
import { loadMapFromFile } from './world/MapLoader'

const log = pino({ name: 'arena-game-server' })

const port = Number(process.env.GAME_SERVER_PORT ?? 2567)
const host = process.env.GAME_SERVER_HOST ?? '0.0.0.0'

const httpServer = createServer((req, res) => {
  if (req.url === '/health') {
    res.writeHead(200, { 'content-type': 'application/json' })
    res.end(JSON.stringify({ status: 'ok', service: 'arena-game-server' }))
    return
  }
  res.writeHead(404)
  res.end()
})

export const gameServer = new Server({
  transport: new WebSocketTransport({ server: httpServer }),
})

if (process.env.NODE_ENV !== 'test') {
  const mapPath = resolve(__dirname, 'world/maps/lobby-v1.json')
  const map = loadMapFromFile(mapPath)

  const batch = BatchSender.fromEnv()
  batch.start()

  const blocks = new BlocksCache({
    apiBase: process.env.ARENA_INTERNAL_API_URL ?? 'http://127.0.0.1:8000',
    ttlMs: Number(process.env.ARENA_BLOCKS_TTL_MS ?? 60_000),
  })

  // Conexion dedicada para pub/sub (ioredis exige una conn separada con
  // maxRetriesPerRequest=null).
  const subscriberClient = redisSubscriberFromEnv()
  const socialEvents = new SocialEventsSubscriber({
    subscriber: subscriberClient,
    blocksCache: blocks,
    logger: {
      info: (msg) => log.info({ module: 'social-events' }, String(msg)),
      warn: (msg) => log.warn({ module: 'social-events' }, String(msg)),
      error: (msg) => log.error({ module: 'social-events' }, String(msg)),
    },
  })
  void socialEvents.start()

  const apiBase = process.env.ARENA_INTERNAL_API_URL ?? 'http://127.0.0.1:8000'
  const resolveRoomId = async (slug: string): Promise<string | null> => {
    try {
      const res = await fetch(`${apiBase}/internal/social/rooms/${encodeURIComponent(slug)}`)
      if (!res.ok) return null
      const payload = (await res.json()) as { id?: unknown }
      return typeof payload.id === 'string' ? payload.id : null
    } catch {
      return null
    }
  }

  // SW-05.3: cliente HMAC compartido para /internal/rooms/authorize.
  const hmacSigner = HmacSigner.fromEnv()
  const sessionAuthorizer = new SessionAuthorizer(
    hmacSigner,
    {
      apiUrl: apiBase,
      path: '/internal/rooms/authorize',
      timeoutMs: Number(process.env.ARENA_AUTHZ_TIMEOUT_MS ?? 2_000),
    },
    {
      warn: (obj, msg) => log.warn({ module: 'session-authz', ...obj }, msg),
      error: (obj, msg) => log.error({ module: 'session-authz', ...obj }, msg),
    },
  )

  const deps: LobbyRoomDeps = {
    verifier: jwtVerifierFromEnv(),
    redis: redisFromEnv(),
    map,
    chatBatch: batch,
    blocksOf: (userId) => blocks.blocksOf(userId),
    resolveRoomId,
    sessionAuthorizer,
  }

  gameServer.define('lobby', LobbyRoom, { deps })
  gameServer.define('room', RoomRoom, { deps }).filterBy(['slug'])

  httpServer.listen(port, host, () => {
    log.info(
      { host, port, mapName: map.name, mapVersion: map.version },
      'arena-game-server listening',
    )
  })
}
