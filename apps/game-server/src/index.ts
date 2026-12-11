import { createServer } from 'node:http'
import { Server } from 'colyseus'
import { WebSocketTransport } from '@colyseus/ws-transport'
import { pino } from 'pino'
import { jwtVerifierFromEnv } from './auth/jwt'
import { redisFromEnv } from './infrastructure/redis'
import { LobbyRoom, RoomRoom, type LobbyRoomDeps } from './rooms/LobbyRoom'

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
  const deps: LobbyRoomDeps = {
    verifier: jwtVerifierFromEnv(),
    redis: redisFromEnv(),
  }

  gameServer.define('lobby', LobbyRoom, { deps })
  gameServer.define('room', RoomRoom, { deps }).filterBy(['slug'])

  httpServer.listen(port, host, () => {
    log.info({ host, port }, 'arena-game-server listening')
  })
}
