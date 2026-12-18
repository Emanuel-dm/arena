/*
 * SW-05.3 Fase 3 — Harness de integración del lifecycle de reconexión.
 *
 * Compila a CJS. Arranca:
 *   - Un ColyseusServer con RoomRoom (misma clase de producción).
 *   - Un stub HTTP local que implementa POST /internal/rooms/authorize con
 *     veredicto configurable + barrera para mantener la respuesta pendiente
 *     mientras el test observa la ventana. El stub valida método, ruta,
 *     presencia de los 4 headers HMAC (X-Arena-Kid/Timestamp/Nonce/Signature)
 *     y que el body tenga user_id + room_slug. La verificación criptográfica
 *     del HMAC se cubre en los unit tests de HmacSigner y VerifiesHmac.
 *   - Un cliente colyseus.js.
 *
 * Invocación:  node reauth-flow-harness.js <scenario>
 *   scenarios: happy-reconnect | denied-banned | observer-sensitivity
 *
 * Exit code:
 *   0 — todos los asserts pasaron.
 *   2 — mismatch del enum Protocol vs reauthGate (compat check al arrancar).
 *   1 — assert falló (mensaje en stderr) o excepción inesperada.
 *
 * Diseño de observación (owner cond. 2b, instalación pre-primer-frame):
 *   Se instala un wrapper sobre `globalThis.WebSocket` ANTES de llamar a
 *   `client.reconnect()`. Cada WebSocket que construye colyseus.js pasa por
 *   ese wrapper, que adjunta un listener `message` en el ctor — antes del
 *   primer frame. El listener convierte `event.data` a Uint8Array (undici
 *   entrega ArrayBuffer cuando `binaryType='arraybuffer'`; Blob por defecto)
 *   y registra { atMs, byte0, length }. En Colyseus 0.16 cada frame binario
 *   contiene exactamente un paquete cuyo primer byte es el Protocol code.
 *   `observer.flush()` espera a que todas las conversiones async terminen
 *   antes de contar, de modo que las aserciones son deterministas.
 */

// Bootstrap MUST be first: it wraps globalThis.WebSocket before colyseus.js
// captures the reference at module load. Any import below triggers that
// capture, so order matters.
import { setWsObserver, type FrameRecord, type WsObserverState } from './_wsObserverBootstrap'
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

// colyseus.js lee `globalThis.WebSocket` (undici en Node 22); el surface es la
// API browser (addEventListener/close), no el módulo `ws`. `terminate()` no
// existe; `close()` con código != 4000 → onLeave consented=false en Colyseus.
type ObservableWs = {
  addEventListener(event: 'message', listener: (ev: { data: unknown }) => void): void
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
  headers: Record<string, string | string[] | undefined>
  receivedAtMs: number
  /** null hasta que la barrera se libera y el stub responde. */
  releasedAtMs: number | null
}

type StubMode = 'respond' | 'destroy-socket'

class AuthzStub {
  private server = createHttpServer((req, res) => {
    void this.handle(req, res)
  })
  private _port = 0
  public nextResponse: StubResponse = { status: 200, body: { authorized: true, reason: 'ok' } }
  /**
   * Comportamiento al liberar la barrera:
   *  - 'respond': responde con nextResponse (default).
   *  - 'destroy-socket': destruye el socket TCP sin enviar respuesta, para
   *    simular un error de transporte observable por el fetch de Node. El
   *    SessionAuthorizer debe interpretarlo como transport_error (fail-closed).
   */
  public mode: StubMode = 'respond'
  /** Si está puesta, el stub espera esta promesa antes de responder/cortar. */
  public barrier: Promise<void> | null = null
  private releaseBarrier: (() => void) | null = null
  public readonly requests: StubRequestLog[] = []
  private receivedWaiters: Array<() => void> = []
  /** Errores de contrato observados (método, path, headers, body). */
  public readonly contractErrors: string[] = []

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

  /** Resuelve cuando llega la n-ésima solicitud (default: la primera). */
  waitForRequest(n = 1): Promise<void> {
    if (this.requests.length >= n) return Promise.resolve()
    return new Promise((resolveWait) => {
      const check = (): void => {
        if (this.requests.length >= n) resolveWait()
        else this.receivedWaiters.push(check)
      }
      this.receivedWaiters.push(check)
    })
  }

  private validateContract(req: IncomingMessage, parsed: unknown): void {
    if (req.method !== 'POST') this.contractErrors.push(`method=${req.method}`)
    if (req.url !== '/internal/rooms/authorize') this.contractErrors.push(`url=${req.url}`)
    for (const h of ['x-arena-kid', 'x-arena-timestamp', 'x-arena-nonce', 'x-arena-signature']) {
      if (!req.headers[h]) this.contractErrors.push(`missing header ${h}`)
    }
    if (!parsed || typeof parsed !== 'object') {
      this.contractErrors.push('body not object')
      return
    }
    const b = parsed as Record<string, unknown>
    if (typeof b.user_id !== 'string') this.contractErrors.push('body.user_id missing')
    if (typeof b.room_slug !== 'string') this.contractErrors.push('body.room_slug missing')
  }

  private async handle(req: IncomingMessage, res: ServerResponse): Promise<void> {
    if (req.method !== 'POST' || req.url !== '/internal/rooms/authorize') {
      res.statusCode = 404
      res.end('not found')
      return
    }

    const chunks: Buffer[] = []
    for await (const c of req) chunks.push(c as Buffer)
    const raw = Buffer.concat(chunks).toString('utf8')
    let parsed: unknown = null
    try {
      parsed = JSON.parse(raw)
    } catch {
      parsed = raw
    }

    this.validateContract(req, parsed)

    // Registrar la solicitud INMEDIATAMENTE al recibirla, no después de la
    // barrera. receivedAtMs marca la llegada; releasedAtMs queda en null
    // hasta que se responde. Esto permite aserciones como "la solicitud
    // llegó Y sigue pendiente".
    const entry: StubRequestLog = {
      body: parsed,
      headers: { ...req.headers },
      receivedAtMs: Date.now(),
      releasedAtMs: null,
    }
    this.requests.push(entry)
    const waiters = this.receivedWaiters.splice(0)
    for (const w of waiters) w()

    if (this.barrier) {
      await this.barrier
    }
    entry.releasedAtMs = Date.now()

    if (this.mode === 'destroy-socket') {
      // Corta la conexión TCP sin responder. undici fetch rechaza con error
      // de red (ECONNRESET / "socket hang up"). El SessionAuthorizer debe
      // tratarlo como transport_error — nunca autorizar por default.
      req.socket.destroy()
      return
    }

    res.statusCode = this.nextResponse.status
    res.setHeader('Content-Type', 'application/json')
    res.end(JSON.stringify(this.nextResponse.body))
  }
}

/**
 * ¿El frame contiene estos bytes UTF-8 en alguna posición? SANITY CHECK a
 * nivel de bytes, no una validación semántica del protocolo: en teoría dos
 * cadenas presentes en el mismo frame podrían no ser el nombre del mensaje
 * ni el valor de la reason. En Colyseus 0.16 msgpack-notepack el nombre del
 * mensaje se codifica como string UTF-8 con un prefijo de longitud (fixstr/
 * str8) y la reason igual, por lo que ambos subarrays UTF-8 aparecen
 * literalmente en el frame — pero esta función no verifica ese encuadre.
 *
 * La validación semántica completa requeriría importar el decodificador
 * msgpack interno de Colyseus, lo que acopla el test al runtime y ha sido
 * desaconsejado para mantener el harness legible. Como defensa, el harness
 * combina esta comprobación de bytes con otras aserciones estructurales
 * (byte0 === ROOM_DATA, 0 ROOM_STATE/PATCH, ws cerrado, reason+nombre del
 * mensaje presentes en el MISMO frame vía namedFrames.filter).
 */
function frameContainsText(frame: { bytes: Uint8Array }, text: string): boolean {
  const needle = new TextEncoder().encode(text)
  const hay = frame.bytes
  if (needle.length === 0 || needle.length > hay.length) return false
  outer: for (let i = 0; i <= hay.length - needle.length; i++) {
    for (let j = 0; j < needle.length; j++) {
      if (hay[i + j] !== needle[j]) continue outer
    }
    return true
  }
  return false
}

// ───────────────────── Frame observer (bootstrap-backed) ─────────────────────
interface Observer {
  log: FrameRecord[]
  /** Espera a que todas las conversiones async toBytes pendientes terminen. */
  flush: () => Promise<void>
}

/**
 * Activa la captura de frames para el siguiente scope. El wrapper de
 * globalThis.WebSocket ya está instalado por _wsObserverBootstrap y leído
 * por colyseus.js; aquí sólo intercambiamos el estado que el wrapper usa.
 * Cada WebSocket construido mientras el estado está activo adjunta su
 * listener en el ctor, antes del primer frame.
 */
function installWsObserver(): { observer: Observer; uninstall: () => void } {
  const state: WsObserverState = { log: [], pending: new Set() }
  setWsObserver(state)
  const observer: Observer = {
    log: state.log,
    flush: async () => {
      while (state.pending.size > 0) {
        await Promise.all([...state.pending])
      }
    },
  }
  return {
    observer,
    uninstall: () => setWsObserver(null),
  }
}

function countByByte(log: FrameRecord[], byte: number): number {
  return log.filter((f) => f.byte0 === byte).length
}

// ───────────────────── Colyseus bring-up ─────────────────────
interface BootOptions {
  /** Override de la ventana de reconexión (segundos). Default 15 (prod). */
  allowReconnectionSeconds?: number
}
async function bootColyseus(
  authzApiUrl: string,
  options: BootOptions = {},
): Promise<{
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
    chatBatch: { push: () => {} },
    blocksOf: async () => new Set<string>(),
    resolveRoomId: async (slug) => roomSlugToUuid.get(slug) ?? null,
    sessionAuthorizer,
    allowReconnectionSeconds: options.allowReconnectionSeconds,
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
  await redis.set(`ws:ticket:room:${slug}:${ticket}`, userId, 'EX', 60)
  return ticket
}

// ───────────────────── Scenario framework ─────────────────────
class AssertError extends Error {}
type AssertFn = (cond: unknown, msg: string) => asserts cond
const assert: AssertFn = (cond, msg) => {
  if (!cond) throw new AssertError(msg)
}

async function sleep(ms: number): Promise<void> {
  return new Promise((r) => setTimeout(r, ms))
}

function getUnderlyingWs(room: ClientRoom): ObservableWs {
  const conn = (room as unknown as { connection: { transport: { ws: ObservableWs } } }).connection
  return conn.transport.ws
}

/**
 * Verificación completa del cleanup de presencia según el schema real de
 * PresenceTracker (apps/game-server/src/social/presence.ts):
 *   - presence:room:room:{slug}:members    SREM del userId
 *   - presence:user:{userId}:sessions      SET vacío o inexistente
 *   - presence:session:{sessionId}         HASH eliminado por completo
 * La clave presence:user:{userId}:state es de duración por TTL y no se
 * asserta aquí (el contrato no exige limpieza inmediata).
 */
async function assertPresenceCleared(
  redis: Redis,
  scenarioName: string,
  userId: string,
  sessionId: string,
): Promise<void> {
  const inRoom = await redis.sismember('presence:room:room:arena-01:members', userId)
  assert(inRoom === 0, `${scenarioName}: user still in room presence set`)
  const sessionsCard = await redis.scard(`presence:user:${userId}:sessions`)
  assert(sessionsCard === 0, `${scenarioName}: user still has ${sessionsCard} presence sessions`)
  const sessionHashExists = await redis.exists(`presence:session:${sessionId}`)
  assert(
    sessionHashExists === 0,
    `${scenarioName}: presence:session:${sessionId} hash still exists`,
  )
}

// ───────────────────── Scenarios ─────────────────────

const USER_A = '00000000-0000-0000-0000-00000000aaaa'
const USER_B = '00000000-0000-0000-0000-00000000bbbb'
const USER_C = '00000000-0000-0000-0000-00000000cccc'

async function scenarioHappyReconnect(): Promise<void> {
  const stub = new AuthzStub()
  await stub.start()
  const srv = await bootColyseus(stub.url)
  try {
    const client = new ColyseusClient(`ws://127.0.0.1:${srv.port}`)
    const token = await mintJwt(USER_A)
    const ticket = await issueTicket(srv.redis, 'arena-01', USER_A)
    const room = await client.joinOrCreate('room', { slug: 'arena-01', token, ticket })
    const reconnectionToken = room.reconnectionToken
    assert(typeof reconnectionToken === 'string', 'reconnectionToken missing')

    const ws1 = getUnderlyingWs(room)
    await sleep(100)

    // Programar barrera y veredicto ANTES del drop, para que el primer
    // authorize del reconectado lo encuentre bloqueado.
    stub.openBarrier()
    stub.nextResponse = { status: 200, body: { authorized: true, reason: 'ok' } }

    // Drop NO consentido: Colyseus trata cualquier close code != 4000 como
    // non-consented y dispara allowReconnection. El código 1006 es reservado
    // (el peer no puede enviarlo), así que usamos 1000 — distinto de 4000.
    ws1.close(1000, 'drop')
    await sleep(50)

    // Instalar observer ANTES de reconnect() para que el listener quede
    // adjunto en el ctor del nuevo WebSocket, antes del primer frame.
    const { observer, uninstall } = installWsObserver()
    try {
      const reconnected: ClientRoom = await client.reconnect(reconnectionToken)
      const ws2 = getUnderlyingWs(reconnected)

      // Esperar explícitamente a que el stub reciba la solicitud → confirma
      // que entramos a la ventana de autorización.
      await stub.waitForRequest(1)
      assert(stub.barrier !== null, 'authorize barrier must still be pending')
      assert(stub.requests.length === 1, `expected 1 authorize request, got ${stub.requests.length}`)
      assert(
        stub.requests[0]!.releasedAtMs === null,
        'authorize response must NOT have been sent yet',
      )

      // Durante la ventana: observar frames. Dejamos tiempo para que
      // cualquier patch potencial ocurra, luego drenamos conversiones.
      await sleep(300)
      await observer.flush()
      const patchesDuring = countByByte(observer.log, Protocol.ROOM_STATE_PATCH)
      const statesDuring = countByByte(observer.log, Protocol.ROOM_STATE)
      assert(
        patchesDuring === 0,
        `during pending window: expected 0 ROOM_STATE_PATCH, got ${patchesDuring}`,
      )
      assert(
        statesDuring === 0,
        `during pending window: expected 0 ROOM_STATE, got ${statesDuring}`,
      )

      // Soltar barrera y esperar al full state post-auth.
      stub.release()
      await sleep(300)
      await observer.flush()

      const req = stub.requests[0]!
      assert(req.releasedAtMs !== null, 'authorize should have been released by now')
      assert(stub.contractErrors.length === 0, `stub contract errors: ${stub.contractErrors.join('; ')}`)
      const reqBody = req.body as { user_id?: string; room_slug?: string }
      assert(reqBody.user_id === USER_A, 'user_id mismatch (must come from JWT sub)')
      assert(reqBody.room_slug === 'arena-01', 'room_slug mismatch')

      const statesAfter = countByByte(observer.log, Protocol.ROOM_STATE)
      assert(statesAfter >= 1, `expected full state after approval, got ${statesAfter}`)

      reconnected.leave(true)
      await sleep(50)
      void ws2
    } finally {
      uninstall()
    }
    console.log('PASS: happy-reconnect')
  } finally {
    await srv.stop().catch((e) => console.error('[cleanup] srv.stop:', e))
    await stub.stop().catch((e) => console.error('[cleanup] stub.stop:', e))
  }
}

/**
 * Runner compartido para los escenarios de denegación. Todos cumplen las
 * mismas invariantes: barrera observada pendiente, cero ROOM_STATE/PATCH
 * antes y después, ROOM_DATA con nombre "unauthorized_now" y la razón
 * esperada, ws cerrado. Sólo difiere el comportamiento del stub.
 */
interface DenyScenarioConfig {
  name: string
  userId: string
  stubBehavior:
    | { kind: 'respond'; response: StubResponse }
    | { kind: 'destroy-socket' }
  expectedReason: string
  /** Si el stub va a romper el transporte, esperamos 0 requests completadas
   * (releasedAtMs se marca justo antes del destroy; aquí lo verificamos). */
  expectReleased: boolean
  /** Si no debe haber presencia del userId en Redis tras la denegación. */
  checkPresenceCleared?: boolean
}

async function runDenyScenario(cfg: DenyScenarioConfig): Promise<void> {
  const stub = new AuthzStub()
  await stub.start()
  const srv = await bootColyseus(stub.url)
  try {
    const client = new ColyseusClient(`ws://127.0.0.1:${srv.port}`)
    const token = await mintJwt(cfg.userId)
    const ticket = await issueTicket(srv.redis, 'arena-01', cfg.userId)
    const room = await client.joinOrCreate('room', { slug: 'arena-01', token, ticket })
    const reconnectionToken = room.reconnectionToken
    const ws1 = getUnderlyingWs(room)
    await sleep(100)

    stub.openBarrier()
    if (cfg.stubBehavior.kind === 'respond') {
      stub.mode = 'respond'
      stub.nextResponse = cfg.stubBehavior.response
    } else {
      stub.mode = 'destroy-socket'
    }

    ws1.close(1000, 'drop')
    await sleep(50)

    const { observer, uninstall } = installWsObserver()
    let ws2: ObservableWs
    try {
      const reconnected: ClientRoom = await client.reconnect(reconnectionToken)
      ws2 = getUnderlyingWs(reconnected)

      await stub.waitForRequest(1)
      assert(stub.barrier !== null, `${cfg.name}: authorize barrier must be pending`)
      assert(
        stub.requests[0]!.releasedAtMs === null,
        `${cfg.name}: response must not be sent yet`,
      )
      // El user_id del body viene del JWT (sub) validado por Node.
      const bodyNow = stub.requests[0]!.body as { user_id?: string; room_slug?: string }
      assert(bodyNow.user_id === cfg.userId, `${cfg.name}: user_id must come from JWT sub`)
      assert(bodyNow.room_slug === 'arena-01', `${cfg.name}: room_slug mismatch`)

      // Ventana controlada: cero estado protegido.
      await sleep(300)
      await observer.flush()
      const patchesDuring = countByByte(observer.log, Protocol.ROOM_STATE_PATCH)
      const statesDuring = countByByte(observer.log, Protocol.ROOM_STATE)
      assert(patchesDuring === 0, `${cfg.name}: ${patchesDuring} patches during window (expected 0)`)
      assert(statesDuring === 0, `${cfg.name}: ${statesDuring} states during window (expected 0)`)

      // Soltar barrera: el stub responde o rompe el transporte según modo.
      stub.release()
      await sleep(400)
      await observer.flush()

      // Invariante global: cero estado protegido en TODO el escenario.
      const patchesEver = countByByte(observer.log, Protocol.ROOM_STATE_PATCH)
      const statesEver = countByByte(observer.log, Protocol.ROOM_STATE)
      assert(patchesEver === 0, `${cfg.name}: ${patchesEver} patches EVER (expected 0)`)
      assert(statesEver === 0, `${cfg.name}: ${statesEver} states EVER (expected 0)`)

      // ROOM_DATA debe ser "unauthorized_now" con la razón esperada.
      const dataFrames = observer.log.filter((f) => f.byte0 === Protocol.ROOM_DATA)
      assert(
        dataFrames.length >= 1,
        `${cfg.name}: expected at least 1 ROOM_DATA, got ${dataFrames.length}`,
      )
      const namedFrames = dataFrames.filter((f) => frameContainsText(f, 'unauthorized_now'))
      assert(
        namedFrames.length >= 1,
        `${cfg.name}: no ROOM_DATA contained "unauthorized_now" (got ${dataFrames.length} ROOM_DATA frames)`,
      )
      const reasonedFrames = namedFrames.filter((f) => frameContainsText(f, cfg.expectedReason))
      assert(
        reasonedFrames.length >= 1,
        `${cfg.name}: no "unauthorized_now" frame carried reason "${cfg.expectedReason}"`,
      )

      // Socket cerrado tras la denegación.
      assert(
        ws2.readyState === ws2.CLOSED || ws2.readyState === ws2.CLOSING,
        `${cfg.name}: ws should be closed after deny, state=${ws2.readyState}`,
      )

      // Para las denegaciones de HTTP exitoso debe quedar registrado el release;
      // para destroy-socket el release ocurre justo antes del destroy, por lo
      // que releasedAtMs también se marca (verificamos ambos casos uniformes).
      if (cfg.expectReleased) {
        assert(
          stub.requests[0]!.releasedAtMs !== null,
          `${cfg.name}: expected releasedAtMs to be set`,
        )
      }

      // Contrato respetado en todos los casos (incluso en transport-error el
      // stub recibió la solicitud bien formada antes del corte).
      assert(
        stub.contractErrors.length === 0,
        `${cfg.name}: stub contract errors: ${stub.contractErrors.join('; ')}`,
      )

      // Presencia Redis: tras denegar, el cleanup del servidor debe haber
      // retirado al usuario de la sala Y de su sesión. Verificamos las
      // claves específicas del schema PresenceTracker (apps/game-server/
      // src/social/presence.ts):
      //   - presence:room:room:{slug}:members        SREM del userId
      //   - presence:user:{userId}:sessions          SET vacío o inexistente
      //   - presence:user:{userId}:state             (TTL; no se asserta)
      //   - presence:session:{sessionId}             HDEL completo
      // No usamos `keys('*userId*')` porque podría no capturar claves cuyo
      // nombre no contenga el UUID (la clave del hash de sesión está
      // indexada por sessionId, no por userId).
      if (cfg.checkPresenceCleared) {
        await sleep(200)
        await assertPresenceCleared(srv.redis, cfg.name, cfg.userId, room.sessionId)
      }
    } finally {
      uninstall()
    }
    console.log(`PASS: ${cfg.name}`)
  } finally {
    await srv.stop().catch((e) => console.error('[cleanup] srv.stop:', e))
    await stub.stop().catch((e) => console.error('[cleanup] stub.stop:', e))
  }
}

async function scenarioDeniedBanned(): Promise<void> {
  return runDenyScenario({
    name: 'denied-banned',
    userId: USER_B,
    stubBehavior: {
      kind: 'respond',
      response: { status: 200, body: { authorized: false, reason: 'banned' } },
    },
    expectedReason: 'banned',
    expectReleased: true,
    checkPresenceCleared: true,
  })
}

async function scenarioDeniedSuspended(): Promise<void> {
  return runDenyScenario({
    name: 'denied-suspended',
    userId: '00000000-0000-0000-0000-00000000dddd',
    stubBehavior: {
      kind: 'respond',
      response: { status: 200, body: { authorized: false, reason: 'suspended' } },
    },
    expectedReason: 'suspended',
    expectReleased: true,
    checkPresenceCleared: true,
  })
}

async function scenarioDeniedNotAMember(): Promise<void> {
  return runDenyScenario({
    name: 'denied-not-a-member',
    userId: '00000000-0000-0000-0000-00000000eeee',
    stubBehavior: {
      kind: 'respond',
      response: { status: 200, body: { authorized: false, reason: 'not_a_member' } },
    },
    expectedReason: 'not_a_member',
    expectReleased: true,
    checkPresenceCleared: true,
  })
}

async function scenarioDeniedTransportError(): Promise<void> {
  // El stub rompe el socket TCP tras recibir la solicitud. El fetch de Node
  // debe fallar; el SessionAuthorizer debe devolver transport_error sin
  // fallback permisivo. La reconexión acaba en unauthorized_now reason=
  // transport_error con el ws cerrado.
  return runDenyScenario({
    name: 'denied-transport-error',
    userId: '00000000-0000-0000-0000-00000000ffff',
    stubBehavior: { kind: 'destroy-socket' },
    expectedReason: 'transport_error',
    expectReleased: true, // releasedAtMs se marca justo antes de destroy().
    checkPresenceCleared: true,
  })
}

async function scenarioObserverSensitivity(): Promise<void> {
  // Sensibilidad del observer: un join FRESCO (sin gate) debe emitir
  // JOIN_ROOM (byte 10) y ROOM_STATE (byte 14). Si el observer no los
  // captura, los otros escenarios no pueden afirmar que detectarían una
  // fuga del gate. Esta prueba falla si el mecanismo de observación está
  // roto, con independencia de si el gate de producción funciona.
  //
  // Justificación owner: "introducir deliberadamente un frame de tipo
  // protegido durante una ventana controlada y comprobar que el mecanismo
  // de observación lo detecta". Aquí el "frame protegido" es un ROOM_STATE
  // real emitido por Colyseus en un join normal — no una fixture — y la
  // "ventana controlada" es el período pre-handshake donde el observer
  // ya está instalado vía wrapper de constructor.
  const stub = new AuthzStub()
  await stub.start()
  const srv = await bootColyseus(stub.url)
  const { observer, uninstall } = installWsObserver()
  try {
    const client = new ColyseusClient(`ws://127.0.0.1:${srv.port}`)
    const token = await mintJwt(USER_C)
    const ticket = await issueTicket(srv.redis, 'arena-01', USER_C)
    const room = await client.joinOrCreate('room', { slug: 'arena-01', token, ticket })
    await sleep(200)
    await observer.flush()

    const joinFrames = countByByte(observer.log, Protocol.JOIN_ROOM)
    const stateFrames = countByByte(observer.log, Protocol.ROOM_STATE)
    assert(
      joinFrames >= 1,
      `observer failed to capture JOIN_ROOM (byte ${Protocol.JOIN_ROOM}): got ${joinFrames}`,
    )
    assert(
      stateFrames >= 1,
      `observer failed to capture ROOM_STATE (byte ${Protocol.ROOM_STATE}): got ${stateFrames}`,
    )

    room.leave(true)
    await sleep(50)
    console.log(
      `PASS: observer-sensitivity (captured JOIN_ROOM×${joinFrames} + ROOM_STATE×${stateFrames})`,
    )
  } finally {
    uninstall()
    await srv.stop().catch((e) => console.error('[cleanup] srv.stop:', e))
    await stub.stop().catch((e) => console.error('[cleanup] stub.stop:', e))
  }
}

async function scenarioExpiredNoReconnect(): Promise<void> {
  // Chunk C: expiración de la ventana sin reconexión.
  //
  // Setup: ventana reducida a 1s para no inflar la suite. Es una inyección
  // vía LobbyRoomDeps.allowReconnectionSeconds; el default en producción
  // sigue siendo 15s. El contrato que se prueba — expiración → cleanup —
  // es independiente del número concreto de segundos.
  //
  // Invariantes:
  //   - Drop no consentido dispara allowReconnection(1s).
  //   - Nadie reconecta en ese intervalo.
  //   - El timeout de Colyseus rechaza el Deferred → nuestro catch ejecuta
  //     cleanup() → state.players eliminado, presencia limpia.
  //   - NO se llamó al endpoint /internal/rooms/authorize (no hay reconexión
  //     que autorizar): stub.requests.length === 0.
  //   - El usuario puede volver a entrar con un flujo de autenticación
  //     normal (nuevo ticket + joinOrCreate) → prueba que no quedan
  //     recursos bloqueados.
  const WINDOW_SECONDS = 1
  const USER = '00000000-0000-0000-0000-000000000001'
  const stub = new AuthzStub()
  await stub.start()
  const srv = await bootColyseus(stub.url, { allowReconnectionSeconds: WINDOW_SECONDS })
  try {
    const client = new ColyseusClient(`ws://127.0.0.1:${srv.port}`)
    const token = await mintJwt(USER)
    const ticket1 = await issueTicket(srv.redis, 'arena-01', USER)
    const room = await client.joinOrCreate('room', { slug: 'arena-01', token, ticket: ticket1 })
    const sessionId = room.sessionId
    const ws1 = getUnderlyingWs(room)
    await sleep(100)

    // Drop no consentido y NO reconectar.
    ws1.close(1000, 'drop')

    // Esperar a que la ventana expire con margen (1s + 500ms de buffer).
    await sleep(WINDOW_SECONDS * 1000 + 500)

    // Invariante 1: nunca se llamó al authorize (nadie reconectó).
    assert(
      stub.requests.length === 0,
      `expected 0 authorize requests when no reconnect happens, got ${stub.requests.length}`,
    )
    assert(
      stub.contractErrors.length === 0,
      `stub contract errors: ${stub.contractErrors.join('; ')}`,
    )

    // Invariante 2: presencia limpia (sala, sesiones del user, hash de sesión).
    await assertPresenceCleared(srv.redis, 'expired-no-reconnect', USER, sessionId)

    // Invariante 3: el usuario puede volver a entrar con un flujo nuevo.
    // Si quedaran recursos bloqueados (p. ej. ticket consumido pero sesión
    // fantasma), este join fallaría. Un ticket nuevo + joinOrCreate deben
    // completar el handshake como una sesión completamente fresca.
    const ticket2 = await issueTicket(srv.redis, 'arena-01', USER)
    const freshClient = new ColyseusClient(`ws://127.0.0.1:${srv.port}`)
    const freshRoom = await freshClient.joinOrCreate('room', {
      slug: 'arena-01',
      token,
      ticket: ticket2,
    })
    assert(
      typeof freshRoom.sessionId === 'string' && freshRoom.sessionId.length > 0,
      'fresh re-entry must produce a new sessionId',
    )
    assert(
      freshRoom.sessionId !== sessionId,
      `fresh re-entry sessionId should differ from the expired one (${freshRoom.sessionId} vs ${sessionId})`,
    )
    // Y debe tener reconnectionToken propio (es una nueva sesión, no un restore).
    assert(
      typeof freshRoom.reconnectionToken === 'string',
      'fresh re-entry must get a fresh reconnectionToken',
    )
    freshRoom.leave(true)
    await sleep(50)

    console.log(`PASS: expired-no-reconnect (window=${WINDOW_SECONDS}s)`)
  } finally {
    await srv.stop().catch((e) => console.error('[cleanup] srv.stop:', e))
    await stub.stop().catch((e) => console.error('[cleanup] stub.stop:', e))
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
    case 'denied-suspended':
      await scenarioDeniedSuspended()
      break
    case 'denied-not-a-member':
      await scenarioDeniedNotAMember()
      break
    case 'denied-transport-error':
      await scenarioDeniedTransportError()
      break
    case 'expired-no-reconnect':
      await scenarioExpiredNoReconnect()
      break
    case 'observer-sensitivity':
    case 'window-observed': // alias de compat con el chunk A
      await scenarioObserverSensitivity()
      break
    default:
      console.error(`unknown scenario: ${scenario}`)
      process.exit(1)
  }
}

void main().then(
  () => process.exit(0),
  (err: unknown) => {
    if (err instanceof AssertError) {
      console.error(`[reauth-harness] ASSERT FAIL: ${err.message}`)
    } else {
      console.error('[reauth-harness] UNCAUGHT:', err)
    }
    process.exit(1)
  },
)
