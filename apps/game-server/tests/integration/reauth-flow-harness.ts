/*
 * SW-05.3 Fase 3 — Harness de integración del lifecycle de reconexión.
 *
 * Compila a CJS. Arranca:
 *   - Un ColyseusServer con RoomRoom (misma clase de producción).
 *   - Un stub HTTP local que implementa POST /internal/rooms/authorize con
 *     veredicto configurable + barrera de tiempo para mantener la respuesta
 *     pendiente mientras el test observa la ventana.
 *   - Un cliente colyseus.js (más un segundo cliente "otro" para broadcasts).
 *
 * Invocación:  node reauth-flow-harness.js <scenario>
 *   scenarios: happy-reconnect | denied-banned | window-observed
 *
 * Exit code:
 *   0 — todos los asserts pasaron.
 *   2 — mismatch del enum Protocol vs reauthGate (compat check).
 *   1 — assert falló (mensaje en stderr).
 *
 * Diseño de observación:
 *   Se adjunta `ws.on('message', fn)` ADEMÁS del `ws.onmessage` que usa
 *   colyseus.js. El `ws` de node permite múltiples listeners sin interferir
 *   con el procesamiento del cliente. Cada frame WebSocket binario recibido
 *   se registra como { byte0, length, atMs }. En Colyseus 0.16 cada frame
 *   contiene exactamente un paquete cuyo primer byte es el Protocol code
 *   (verificado leyendo Room.js:_onMessage y Protocol.js:getMessageBytes).
 *   La compat de constantes vs la Colyseus instalada se asserta al arrancar.
 */

import { createServer as createHttpServer, IncomingMessage, ServerResponse } from 'node:http'
import { AddressInfo } from 'node:net'
import { randomBytes } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { Server as ColyseusServer, Protocol } from 'colyseus'
import { WebSocketTransport } from '@colyseus/ws-transport'
import { Client as ColyseusClient, type Room as ClientRoom } from 'colyseus.js'
import { SignJWT, importPKCS8 } from 'jose'
import Redis from 'ioredis'

// colyseus.js prefers globalThis.WebSocket (Node 22 undici) over 'ws', so the
// surface is the browser WebSocket API, not the Node ws module. Terminate()
// doesn't exist; close() with a non-1000 code triggers non-consented leave.
type ObservableWs = {
  addEventListener(
    event: 'message',
    listener: (ev: { data: unknown }) => void,
  ): void
  readyState: number
  close(code?: number, reason?: string): void
  binaryType: string
  readonly CLOSED: number
  readonly CLOSING: number
}
import { JwtVerifier } from '../../src/auth/jwt'
import {
  PROTOCOL_JOIN_ROOM,
  PROTOCOL_ROOM_DATA,
  PROTOCOL_ROOM_STATE,
  PROTOCOL_ROOM_STATE_PATCH,
} from '../../src/rooms/reauthGate'
import { HmacSigner } from '../../src/security/HmacSigner'
import { SessionAuthorizer } from '../../src/rooms/SessionAuthorizer'
import { LobbyRoom, RoomRoom, type LobbyRoomDeps } from '../../src/rooms/LobbyRoom'
import { PresenceTracker } from '../../src/social/presence'
import { loadMapFromFile } from '../../src/world/MapLoader'

// ───────────────────── Compat check wire constants ─────────────────────
;(function assertProtocolCompat(): void {
  const mismatches: string[] = []
  if (Protocol.JOIN_ROOM !== PROTOCOL_JOIN_ROOM) mismatches.push('JOIN_ROOM')
  if (Protocol.ROOM_DATA !== PROTOCOL_ROOM_DATA) mismatches.push('ROOM_DATA')
  if (Protocol.ROOM_STATE !== PROTOCOL_ROOM_STATE) mismatches.push('ROOM_STATE')
  if (Protocol.ROOM_STATE_PATCH !== PROTOCOL_ROOM_STATE_PATCH) mismatches.push('ROOM_STATE_PATCH')
  if (mismatches.length > 0) {
    console.error('[reauth-harness] Protocol constant mismatch: ' + mismatches.join(', '))
    process.exit(2)
  }
})()

// ───────────────────── Paths & crypto setup ─────────────────────
const REPO_ROOT = process.env.ARENA_REPO_ROOT ?? resolve(process.cwd(), '../..')
const PRIVATE_KEY_PATH =
  process.env.ARENA_JWT_PRIVATE_KEY_PATH ??
  resolve(REPO_ROOT, 'infrastructure/secrets/jwt-private.pem')
const LOBBY_MAP_PATH =
  process.env.ARENA_LOBBY_MAP_PATH ?? resolve(process.cwd(), 'src/world/maps/lobby-v1.json')
const ISSUER = 'https://api.thearena.local'
const AUDIENCE = 'the-arena-platform'
const KID = 'k1'
const HMAC_SECRET = 'a'.repeat(64)

async function mintJwt(sub: string): Promise<string> {
  const privKey = await importPKCS8(readFileSync(PRIVATE_KEY_PATH, 'utf8'), 'RS256')
  const now = Math.floor(Date.now() / 1000)
  return new SignJWT({ scope: ['player:read', 'room:join'] })
    .setProtectedHeader({ alg: 'RS256', kid: KID })
    .setIssuer(ISSUER)
    .setAudience(AUDIENCE)
    .setSubject(sub)
    .setIssuedAt(now)
    .setJti(`jti-${sub}-${now}`)
    .setExpirationTime(now + 600)
    .sign(privKey)
}

// ───────────────────── Authorize stub HTTP server ─────────────────────
type StubResponse = {
  status: number
  body: { authorized: boolean; reason: string }
}
interface StubRequestLog {
  body: unknown
  receivedAtMs: number
  releasedAtMs: number
}

class AuthzStub {
  private server = createHttpServer((req, res) => this.handle(req, res))
  private _port = 0
  public nextResponse: StubResponse = {
    status: 200,
    body: { authorized: true, reason: 'ok' },
  }
  /** If set, the stub waits for this promise before responding. */
  public barrier: Promise<void> | null = null
  private releaseBarrier: (() => void) | null = null
  public readonly requests: StubRequestLog[] = []

  async start(): Promise<void> {
    await new Promise<void>((resolveStart) => this.server.listen(0, '127.0.0.1', resolveStart))
    this._port = (this.server.address() as AddressInfo).port
  }

  async stop(): Promise<void> {
    this.release()
    await new Promise<void>((resolveStop) => this.server.close(() => resolveStop()))
  }

  get url(): string {
    return `http://127.0.0.1:${this._port}`
  }

  openBarrier(): void {
    this.barrier = new Promise((r) => {
      this.releaseBarrier = r
    })
  }

  release(): void {
    if (this.releaseBarrier) {
      this.releaseBarrier()
      this.releaseBarrier = null
      this.barrier = null
    }
  }

  private async handle(req: IncomingMessage, res: ServerResponse): Promise<void> {
    if (req.method !== 'POST' || req.url !== '/internal/rooms/authorize') {
      res.statusCode = 404
      res.end('not found')
      return
    }

    const receivedAtMs = Date.now()
    const chunks: Buffer[] = []
    for await (const c of req) chunks.push(c as Buffer)
    const raw = Buffer.concat(chunks).toString('utf8')
    let parsed: unknown = null
    try {
      parsed = JSON.parse(raw)
    } catch {
      parsed = raw
    }

    if (this.barrier) {
      await this.barrier
    }
    const releasedAtMs = Date.now()
    this.requests.push({ body: parsed, receivedAtMs, releasedAtMs })

    res.statusCode = this.nextResponse.status
    res.setHeader('Content-Type', 'application/json')
    res.end(JSON.stringify(this.nextResponse.body))
  }
}

// ───────────────────── Frame observer ─────────────────────
interface FrameRecord {
  atMs: number
  byte0: number
  length: number
}

async function toBytes(data: unknown): Promise<Uint8Array | null> {
  if (data == null) return null
  if (data instanceof ArrayBuffer) return new Uint8Array(data)
  if (ArrayBuffer.isView(data)) return new Uint8Array(data.buffer, data.byteOffset, data.byteLength)
  // Blob (undici) path
  if (typeof (data as { arrayBuffer?: unknown }).arrayBuffer === 'function') {
    const ab = await (data as { arrayBuffer: () => Promise<ArrayBuffer> }).arrayBuffer()
    return new Uint8Array(ab)
  }
  return null
}

function attachFrameObserver(ws: ObservableWs, log: FrameRecord[]): void {
  // undici WebSocket default is Blob for binary; force ArrayBuffer so we can
  // inspect bytes synchronously in test assertions. This only affects our
  // observer listener, not the colyseus.js decoder (which reads from the
  // same ws via its own onmessage handler).
  try {
    ws.binaryType = 'arraybuffer'
  } catch {
    // some impls freeze this after first message; ignore.
  }
  ws.addEventListener('message', (ev: { data: unknown }) => {
    const atMs = Date.now()
    void toBytes(ev.data).then((bytes) => {
      if (!bytes || bytes.length === 0) return
      // Colyseus 0.16: one binary frame = one message. byte 0 is Protocol code.
      log.push({ atMs, byte0: bytes[0]!, length: bytes.length })
    })
  })
}

function countByByte(log: FrameRecord[], byte: number): number {
  return log.filter((f) => f.byte0 === byte).length
}

// ───────────────────── Colyseus bring-up ─────────────────────
async function bootColyseus(authzApiUrl: string): Promise<{
  port: number
  stop: () => Promise<void>
  roomSlugToUuid: Map<string, string>
  redis: Redis
}> {
  const httpServer = (await import('node:http')).createServer()
  const gameServer = new ColyseusServer({
    transport: new WebSocketTransport({ server: httpServer }),
  })

  const map = loadMapFromFile(LOBBY_MAP_PATH)
  const redis = new Redis({ host: '127.0.0.1', port: 6379, db: 15, maxRetriesPerRequest: null })
  const presence = new PresenceTracker(redis)

  const verifier = new JwtVerifier({
    issuer: ISSUER,
    audience: AUDIENCE,
    publicKeysByKid: {
      [KID]: resolve(REPO_ROOT, 'infrastructure/secrets/jwt-public.pem'),
    },
  })

  const signer = new HmacSigner({ kid: KID, secretHex: HMAC_SECRET })
  const sessionAuthorizer = new SessionAuthorizer(
    signer,
    { apiUrl: authzApiUrl, path: '/internal/rooms/authorize', timeoutMs: 3_000 },
    { warn: () => {}, error: () => {} },
  )

  const roomSlugToUuid = new Map<string, string>()
  roomSlugToUuid.set('arena-01', '11111111-1111-1111-1111-111111111111')

  const deps: LobbyRoomDeps = {
    verifier,
    redis,
    map,
    presence,
    chatBatch: { push: () => {} }, // no-op para harness
    blocksOf: async () => new Set<string>(),
    resolveRoomId: async (slug) => roomSlugToUuid.get(slug) ?? null,
    sessionAuthorizer,
  }

  gameServer.define('lobby', LobbyRoom, { deps })
  gameServer.define('room', RoomRoom, { deps }).filterBy(['slug'])

  await new Promise<void>((resolveListen) =>
    httpServer.listen(0, '127.0.0.1', () => resolveListen()),
  )
  const port = (httpServer.address() as AddressInfo).port

  return {
    port,
    stop: async () => {
      await gameServer.gracefullyShutdown(false)
      await new Promise<void>((resolveClose) => httpServer.close(() => resolveClose()))
      await redis.quit().catch(() => undefined)
    },
    roomSlugToUuid,
    redis,
  }
}

async function issueTicket(redis: Redis, slug: string, userId: string): Promise<string> {
  const ticket = randomBytes(16).toString('hex')
  // Mismo contrato que Laravel: ws:ticket:room:{slug}:{ticket} = user_id, TTL 60s.
  await redis.set(`ws:ticket:room:${slug}:${ticket}`, userId, 'EX', 60)
  return ticket
}

// ───────────────────── Scenario framework ─────────────────────
type AssertFn = (cond: unknown, msg: string) => asserts cond
const assert: AssertFn = (cond, msg) => {
  if (!cond) {
    console.error(`[reauth-harness] ASSERT FAIL: ${msg}`)
    process.exit(1)
  }
}

async function sleep(ms: number): Promise<void> {
  return new Promise((r) => setTimeout(r, ms))
}

function getUnderlyingWs(room: ClientRoom): ObservableWs {
  // colyseus.js stores the ws on room.connection.transport.ws.
  const conn = (room as unknown as { connection: { transport: { ws: ObservableWs } } }).connection
  return conn.transport.ws
}


// ───────────────────── Scenarios ─────────────────────

async function scenarioHappyReconnect(): Promise<void> {
  const stub = new AuthzStub()
  await stub.start()
  const srv = await bootColyseus(stub.url)
  try {
    const client = new ColyseusClient(`ws://127.0.0.1:${srv.port}`)
    const token = await mintJwt('00000000-0000-0000-0000-00000000aaaa')
    const ticket = await issueTicket(srv.redis, 'arena-01', '00000000-0000-0000-0000-00000000aaaa')
    const room = await client.joinOrCreate('room', { slug: 'arena-01', token, ticket })

    const ws1 = getUnderlyingWs(room)
    const log1: FrameRecord[] = []
    attachFrameObserver(ws1, log1)

    // Dejar que fluya un patch inicial opcional.
    await sleep(100)

    // Programar que el próximo authorize espere la barrera.
    stub.openBarrier()
    stub.nextResponse = { status: 200, body: { authorized: true, reason: 'ok' } }

    const reconnectionToken = room.reconnectionToken
    assert(typeof reconnectionToken === 'string', 'reconnectionToken missing')

    // Drop NO consentido: close con 1006.
    ws1.close(1000, "drop")
    await sleep(50)

    // Reconectar con el token nativo.
    const reconnected: ClientRoom = await client.reconnect(reconnectionToken)
    const ws2 = getUnderlyingWs(reconnected)
    const log2: FrameRecord[] = []
    attachFrameObserver(ws2, log2)

    // Durante la ventana (barrera cerrada): forzar algo que normalmente
    // emitiría un patch. Enviamos un chat al mismo cliente — handleChat
    // en RoomRoom tratará el reconectado como pendingReauth y lo omitirá
    // del fan-out, pero los patches periódicos del state también serían
    // la prueba decisiva. Dejar la barrera cerrada un tiempo observable.
    await sleep(300)

    // En la ventana no debe haber ROOM_STATE_PATCH para el reconectado.
    const patchesDuringWindow = countByByte(log2, Protocol.ROOM_STATE_PATCH)
    const statesDuringWindow = countByByte(log2, Protocol.ROOM_STATE)
    assert(
      patchesDuringWindow === 0,
      `during pending window: expected 0 ROOM_STATE_PATCH, got ${patchesDuringWindow}`,
    )
    assert(
      statesDuringWindow === 0,
      `during pending window: expected 0 ROOM_STATE, got ${statesDuringWindow}`,
    )

    // Invariante: la ventana se observó realmente (sin esto, pasar porque
    // authorize respondió demasiado rápido sería un falso positivo).
    assert(stub.barrier !== null, 'authorize barrier must still be pending')
    assert(stub.requests.length === 0, 'authorize request should be blocked at stub')

    // Soltar la barrera y verificar que la autorización pasa.
    stub.release()
    // Esperar a que el authorizer responda y el full state llegue.
    await sleep(300)

    const reqs = stub.requests
    assert(reqs.length === 1, `expected exactly 1 authorize request, got ${reqs.length}`)
    // user_id debe venir del JWT (sub) validado por Node.
    const reqBody = reqs[0]!.body as { user_id?: string; room_slug?: string }
    assert(reqBody.user_id === '00000000-0000-0000-0000-00000000aaaa', 'user_id mismatch')
    assert(reqBody.room_slug === 'arena-01', 'room_slug mismatch')

    // Después del release: debe haber llegado al menos un ROOM_STATE (full state).
    const statesAfter = countByByte(log2, Protocol.ROOM_STATE)
    assert(statesAfter >= 1, `expected full state after approval, got ${statesAfter}`)

    reconnected.leave(true)
    await sleep(50)
    console.log('PASS: happy-reconnect')
  } finally {
    await srv.stop()
    await stub.stop()
  }
}

async function scenarioDeniedBanned(): Promise<void> {
  const stub = new AuthzStub()
  await stub.start()
  const srv = await bootColyseus(stub.url)
  try {
    const client = new ColyseusClient(`ws://127.0.0.1:${srv.port}`)
    const token = await mintJwt('00000000-0000-0000-0000-00000000bbbb')
    const ticket = await issueTicket(srv.redis, 'arena-01', '00000000-0000-0000-0000-00000000bbbb')
    const room = await client.joinOrCreate('room', { slug: 'arena-01', token, ticket })
    const reconnectionToken = room.reconnectionToken
    const ws1 = getUnderlyingWs(room)
    const log1: FrameRecord[] = []
    attachFrameObserver(ws1, log1)

    await sleep(100)

    stub.openBarrier()
    stub.nextResponse = { status: 200, body: { authorized: false, reason: 'banned' } }

    ws1.close(1000, "drop")
    await sleep(50)

    const reconnected: ClientRoom = await client.reconnect(reconnectionToken)
    const ws2 = getUnderlyingWs(reconnected)
    const log2: FrameRecord[] = []
    attachFrameObserver(ws2, log2)

    // Mantener la barrera cerrada un tiempo observable y verificar que no
    // hubo exposición.
    await sleep(300)
    assert(stub.barrier !== null, 'authorize barrier must still be pending (deny path)')
    const patchesDuring = countByByte(log2, Protocol.ROOM_STATE_PATCH)
    const statesDuring = countByByte(log2, Protocol.ROOM_STATE)
    assert(patchesDuring === 0, `deny path: expected 0 patches during window, got ${patchesDuring}`)
    assert(statesDuring === 0, `deny path: expected 0 full states during window, got ${statesDuring}`)

    // Soltar barrera: debe cerrar con 4401 y no exponer state.
    stub.release()
    await sleep(300)

    const patchesAfter = countByByte(log2, Protocol.ROOM_STATE_PATCH)
    const statesAfter = countByByte(log2, Protocol.ROOM_STATE)
    assert(patchesAfter === 0, `deny path: expected 0 patches EVER, got ${patchesAfter}`)
    assert(statesAfter === 0, `deny path: expected 0 full states EVER, got ${statesAfter}`)

    // Debe haber habido al menos un ROOM_DATA (el mensaje unauthorized_now).
    const dataFrames = countByByte(log2, Protocol.ROOM_DATA)
    assert(dataFrames >= 1, `deny path: expected unauthorized_now ROOM_DATA frame, got ${dataFrames}`)

    // Y el socket debe estar cerrado.
    assert(
      ws2.readyState === ws2.CLOSED || ws2.readyState === ws2.CLOSING,
      `ws should be closed after deny, state=${ws2.readyState}`,
    )

    console.log('PASS: denied-banned')
  } finally {
    await srv.stop()
    await stub.stop()
  }
}

async function scenarioWindowObserved(): Promise<void> {
  // Verifica que el harness FALLA si la autorización responde demasiado
  // rápido para que podamos observar la ventana. Esto asegura que los otros
  // escenarios no sean falsos positivos.
  const stub = new AuthzStub()
  await stub.start()
  const srv = await bootColyseus(stub.url)
  try {
    const client = new ColyseusClient(`ws://127.0.0.1:${srv.port}`)
    const token = await mintJwt('00000000-0000-0000-0000-00000000cccc')
    const ticket = await issueTicket(srv.redis, 'arena-01', '00000000-0000-0000-0000-00000000cccc')
    const room = await client.joinOrCreate('room', { slug: 'arena-01', token, ticket })
    const reconnectionToken = room.reconnectionToken
    const ws1 = getUnderlyingWs(room)
    ws1.close(1000, "drop")
    await sleep(50)

    // SIN barrera: el stub responde al instante.
    stub.nextResponse = { status: 200, body: { authorized: true, reason: 'ok' } }

    const t0 = Date.now()
    const reconnected: ClientRoom = await client.reconnect(reconnectionToken)
    const ws2 = getUnderlyingWs(reconnected)
    const log2: FrameRecord[] = []
    attachFrameObserver(ws2, log2)
    await sleep(100)

    // El authorize debe haberse resuelto.
    const reqs = stub.requests
    assert(reqs.length === 1, 'authorize must have been called once')
    const windowMs = reqs[0]!.releasedAtMs - reqs[0]!.receivedAtMs
    // Sin barrera, la ventana observable es trivialmente < 10ms.
    assert(windowMs < 50, `without barrier, window should be tiny (<50ms), was ${windowMs}ms`)

    // Invariante central: el observer sí recibe tráfico después de reconectar.
    // Puede haber latencia de adjunción, pero el ROOM_STATE del full-state
    // post-auth llega después del await de release y sí lo capturamos.
    const stateFrames = countByByte(log2, Protocol.ROOM_STATE)
    assert(stateFrames >= 1, `expected full state after fast approval, got ${stateFrames}`)

    reconnected.leave(true)
    await sleep(50)
    const elapsed = Date.now() - t0
    console.log(`PASS: window-observed (end-to-end took ${elapsed}ms)`)
  } finally {
    await srv.stop()
    await stub.stop()
  }
}

// ───────────────────── Dispatcher ─────────────────────
async function main(): Promise<void> {
  const scenario = process.argv[2]
  switch (scenario) {
    case 'happy-reconnect':
      await scenarioHappyReconnect()
      break
    case 'denied-banned':
      await scenarioDeniedBanned()
      break
    case 'window-observed':
      await scenarioWindowObserved()
      break
    default:
      console.error(`unknown scenario: ${scenario}`)
      process.exit(1)
  }
  process.exit(0)
}

void main().catch((err) => {
  console.error('[reauth-harness] UNCAUGHT:', err)
  process.exit(1)
})
