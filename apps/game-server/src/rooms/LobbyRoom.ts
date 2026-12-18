import type { AuthContext, Client } from '@colyseus/core'
import { Room } from '@colyseus/core'
import type Redis from 'ioredis'
import { Schema, MapSchema, type } from '@colyseus/schema'
import type {
  ChatMessageDelivered,
  ChatRejected,
  ChatSendMessage,
  ClientMessage,
  Direction8,
  TilePos,
  WorldMap,
} from '@arena/game-protocol'
import type { JwtVerifier, AuthedUser } from '../auth/jwt'
import type { BatchSender } from '../chat/BatchSender'
import { ChatHandler, type SessionPeerView } from '../chat/ChatHandler'
import { PresenceTracker } from '../social/presence'
import { DestinationRateLimiter, MovementService, directionBetween } from '../world/MovementService'
import { RoomAuthorizer } from './RoomAuthorizer'
import { installReauthGate } from './reauthGate'
import type { SessionAuthorizer } from './SessionAuthorizer'

// SW-05.3: ventana de reconexión. Colyseus 0.16 emite reconnection token nativo.
export const ALLOW_RECONNECTION_SECONDS = 15

export class PlayerState extends Schema {
  @type('string') public userId = ''
  @type('string') public username = ''
  @type('number') public x = 0
  @type('number') public y = 0
  @type('number') public direction: Direction8 = 4
  @type('number') public targetX = 0
  @type('number') public targetY = 0
  @type('number') public moveStartedAt = 0
  @type('number') public tileArrivedAt = 0
}

export class LobbyState extends Schema {
  @type({ map: PlayerState }) public players = new MapSchema<PlayerState>()
}

export interface LobbyRoomDeps {
  verifier: JwtVerifier
  redis: Redis
  map: WorldMap
  presence?: PresenceTracker
  usernameLoader?: (userId: string) => Promise<string>
  /** Chat: sink hacia Laravel + resolver de bloqueos. Opcional para no romper tests antiguos. */
  chatBatch?: Pick<BatchSender, 'push'>
  blocksOf?: (senderId: string) => Promise<ReadonlySet<string>>
  /** Resuelve slug -> uuid consultando /internal/social/rooms/{slug}. Para RoomRoom. */
  resolveRoomId?: (slug: string) => Promise<string | null>
  /**
   * SW-05.3: cliente HMAC de /internal/rooms/authorize para RoomRoom al
   * reconectar dentro de allowReconnection(15). LobbyRoom no lo usa por
   * ahora porque el lobby no tiene canJoin.
   */
  sessionAuthorizer?: SessionAuthorizer
  /**
   * SW-05.3: ventana de reconexión en segundos. Default 15s (contrato
   * owner-approved). Parametrizable únicamente para los tests de integración
   * que deben esperar la expiración sin inflar el tiempo de la suite.
   * Producción NO debe pasar este parámetro.
   */
  allowReconnectionSeconds?: number
}

/**
 * Lobby central. Server-authoritative movement sobre un mapa isometrico.
 */
export class LobbyRoom extends Room<LobbyState> {
  public static readonly ROOM_SCOPE = 'lobby'
  public static readonly MAX_CLIENTS = 200

  private deps!: LobbyRoomDeps
  private presenceTracker!: PresenceTracker
  private authorizer!: RoomAuthorizer
  private movement!: MovementService
  private limiters = new Map<string, DestinationRateLimiter>()
  private spawnCursor = 0
  private chat: ChatHandler | null = null

  public async onCreate(options: { deps: LobbyRoomDeps }): Promise<void> {
    this.deps = options.deps
    this.presenceTracker = this.deps.presence ?? new PresenceTracker(this.deps.redis)
    this.authorizer = new RoomAuthorizer(this.deps.verifier, this.deps.redis)
    this.movement = new MovementService(this.deps.map)
    this.maxClients = LobbyRoom.MAX_CLIENTS
    this.state = new LobbyState()

    if (this.deps.chatBatch && this.deps.blocksOf) {
      this.chat = new ChatHandler(this.deps.chatBatch, this.deps.blocksOf)
    }

    this.onMessage('move', (client, message: ClientMessage) => {
      void this.handleMove(client, message)
    })

    this.onMessage('chat.send', (client, message: ChatSendMessage) => {
      void this.handleChat(client, message)
    })
  }

  public async onAuth(
    _client: Client,
    options: { token?: string },
    _context?: AuthContext,
  ): Promise<AuthedUser> {
    return this.authorizer.authorizeLobby(options)
  }

  public async onJoin(client: Client, _options: unknown, auth: AuthedUser): Promise<void> {
    await this.presenceTracker.sessionJoin({
      sessionId: client.sessionId,
      userId: auth.sub,
      roomScope: LobbyRoom.ROOM_SCOPE,
    })

    const username = this.deps.usernameLoader
      ? await this.deps.usernameLoader(auth.sub).catch(() => auth.sub)
      : auth.sub

    const spawn = this.pickSpawn()
    const player = new PlayerState()
    const now = Date.now()
    player.userId = auth.sub
    player.username = username
    player.x = spawn.x
    player.y = spawn.y
    player.targetX = spawn.x
    player.targetY = spawn.y
    player.direction = 4
    player.moveStartedAt = now
    player.tileArrivedAt = now
    this.state.players.set(client.sessionId, player)

    this.limiters.set(client.sessionId, new DestinationRateLimiter())
  }

  public async onLeave(client: Client, consented: boolean): Promise<void> {
    // SW-05.3: allowReconnection(15) para desconexiones NO consentidas.
    // Lobby no tiene canJoin: la identidad fue validada por el JWT (RS256)
    // en onAuth; dentro de la ventana de 15s Colyseus 0.16 usa su token de
    // reconexión nativo (no Redis) para restaurar la sesión. Ban/suspend
    // detectado al próximo refresh del JWT (TTL 600s).
    if (!consented) {
      try {
        await this.allowReconnection(
          client,
          this.deps.allowReconnectionSeconds ?? ALLOW_RECONNECTION_SECONDS,
        )
        // Reconectó: conservar player state tal como está.
        return
      } catch {
        // timeout o cierre explícito: continuar con el cleanup.
      }
    }
    this.state.players.delete(client.sessionId)
    this.limiters.delete(client.sessionId)
    this.chat?.dispose(client.sessionId)
    await this.presenceTracker.sessionLeave(client.sessionId)
  }

  private async handleChat(client: Client, message: ChatSendMessage): Promise<void> {
    if (!this.chat) return
    const player = this.state.players.get(client.sessionId)
    if (!player) return

    const peers: SessionPeerView[] = []
    this.state.players.forEach((p, sid) => {
      peers.push({ sessionId: sid, userId: p.userId, username: p.username })
    })

    const result = await this.chat.handle({
      message,
      scope: 'lobby',
      sender: { sessionId: client.sessionId, userId: player.userId, username: player.username },
      peers,
      roomId: null,
    })

    if (!result.accepted) {
      const rej: ChatRejected = {
        type: 'chat.rejected',
        reason: result.reason,
        nonce: message.nonce,
      }
      client.send('chat.rejected', rej)
      return
    }

    const delivered: ChatMessageDelivered = {
      type: 'chat.message',
      id: result.messageId,
      scope: result.scope,
      senderId: result.senderId,
      senderUsername: result.senderUsername,
      body: result.body,
      // Mentions resueltas server-side por Laravel; el broadcast realtime
      // no las carga aun (seria otra round-trip). El cliente puede hacer
      // fetch de ultimos mensajes al API para obtenerlas.
      mentions: [],
      sentAtMs: result.sentAtMs,
    }
    for (const sessionId of result.recipients) {
      const target = this.clients.find((c) => c.sessionId === sessionId)
      target?.send('chat.message', delivered)
    }
  }

  private handleMove(client: Client, message: ClientMessage): void {
    if (message?.type !== 'move') return
    const player = this.state.players.get(client.sessionId)
    if (!player) return

    const limiter = this.limiters.get(client.sessionId)
    if (!limiter) return

    const result = this.movement.request({
      currentPos: { x: player.x, y: player.y },
      destination: message.destination,
      limiter,
    })

    if (!result.ok) {
      client.send('move_rejected', { type: 'move_rejected', reason: result.reason })
      return
    }

    // Autoridad: fijamos el path final en el state. El cliente interpola.
    const now = Date.now()
    const dest = result.path[result.path.length - 1]!
    player.targetX = dest.x
    player.targetY = dest.y
    player.moveStartedAt = now
    // Para v1 el "tileArrivedAt" se aproxima como now + tile_speed por el primer paso.
    const firstStep = result.path[1] ?? result.path[0]!
    player.tileArrivedAt = now + 200
    player.direction = directionBetween(result.path[0]!, firstStep)

    // Nota: el schema Colyseus se sincroniza automaticamente. Avanzar la posicion
    // nominal (x, y) hacia el target lo hace un timer del server (clock.setInterval)
    // en SW-03.1; para esta primera entrega, el server fija posicion final
    // despues de totalMs usando setTimeout. Cliente interpola suave entre tiles.
    this.clock.setTimeout(() => {
      // Si el jugador sigue en la sala y no fue reemplazado por otro move intermedio.
      if (player.moveStartedAt === now) {
        player.x = dest.x
        player.y = dest.y
        player.tileArrivedAt = Date.now()
      }
    }, result.totalMs)
  }

  private pickSpawn(): TilePos {
    const list = this.deps.map.spawnPoints
    if (list.length === 0) return { x: 1, y: 1 }
    const i = this.spawnCursor % list.length
    this.spawnCursor++
    return list[i]!
  }
}

/**
 * Sala instanciada por slug. Requiere ticket + chat propio dentro del scope.
 * Un roomId nominal se usa en la persistencia: en v1 es el slug (SW-04.3 lo
 * puede reemplazar por el uuid real del Room si es necesario, pero el slug
 * es unique por diseño).
 */
export class RoomRoom extends Room<LobbyState> {
  public static readonly MAX_CLIENTS = 20

  private deps!: LobbyRoomDeps
  private presenceTracker!: PresenceTracker
  private authorizer!: RoomAuthorizer
  private roomSlug!: string
  private dbRoomId: string | null = null
  private chat: ChatHandler | null = null
  /**
   * SW-05.3: sessionIds en ventana de reauthorización post-reconexión.
   * Mientras un sessionId esté aquí, TODOS los `onMessage` lo tratan como
   * no autorizado y rechazan el comando. Previene que mensajes/movimientos
   * se ejecuten entre la resolución del Deferred de allowReconnection y
   * la respuesta de Laravel.
   */
  private pendingReauth = new Set<string>()

  public async onCreate(options: {
    deps: LobbyRoomDeps
    slug?: string
    roomId?: string
  }): Promise<void> {
    this.deps = options.deps
    this.presenceTracker = this.deps.presence ?? new PresenceTracker(this.deps.redis)
    this.authorizer = new RoomAuthorizer(this.deps.verifier, this.deps.redis)
    this.roomSlug = options.slug ?? ''
    this.dbRoomId = options.roomId ?? null
    this.maxClients = RoomRoom.MAX_CLIENTS
    this.state = new LobbyState()

    // Resolver UUID del slug para habilitar persistencia (SW-04.4).
    if (this.dbRoomId === null && this.roomSlug !== '' && this.deps.resolveRoomId) {
      this.dbRoomId = await this.deps.resolveRoomId(this.roomSlug).catch(() => null)
    }

    if (this.deps.chatBatch && this.deps.blocksOf) {
      this.chat = new ChatHandler(this.deps.chatBatch, this.deps.blocksOf)
    }

    this.onMessage('chat.send', (client, message: ChatSendMessage) => {
      // SW-05.3: bloquear durante reautorización pendiente.
      if (this.pendingReauth.has(client.sessionId)) {
        client.send('chat.rejected', {
          type: 'chat.rejected',
          reason: 'unauthorized_now',
          nonce: message.nonce,
        })
        return
      }
      void this.handleChat(client, message)
    })
  }

  public async onAuth(
    _client: Client,
    options: { token?: string; ticket?: string },
    _context?: AuthContext,
  ): Promise<AuthedUser> {
    return this.authorizer.authorizeRoom(this.roomSlug, options)
  }

  public async onJoin(client: Client, _options: unknown, auth: AuthedUser): Promise<void> {
    await this.presenceTracker.sessionJoin({
      sessionId: client.sessionId,
      userId: auth.sub,
      roomScope: `room:${this.roomSlug}`,
    })

    const username = this.deps.usernameLoader
      ? await this.deps.usernameLoader(auth.sub).catch(() => auth.sub)
      : auth.sub

    const player = new PlayerState()
    player.userId = auth.sub
    player.username = username
    this.state.players.set(client.sessionId, player)
  }

  public async onLeave(client: Client, consented: boolean): Promise<void> {
    const sessionId = client.sessionId
    const cleanup = async (): Promise<void> => {
      this.pendingReauth.delete(sessionId)
      this.state.players.delete(sessionId)
      this.chat?.dispose(sessionId)
      await this.presenceTracker.sessionLeave(sessionId)
    }

    // Desconexión consentida: cleanup normal, sin reconexión.
    if (consented) {
      await cleanup()
      return
    }

    // SW-05.3: fail-closed completo. Cualquier imposibilidad de verificar
    // la autorización implica denegar la reconexión.
    //
    // Identidad: EXCLUSIVAMENTE del JWT validado y almacenado en
    // PlayerState.userId. Si no existe, no hay identidad confiable.
    const player = this.state.players.get(sessionId)
    if (!player || !player.userId) {
      await cleanup()
      return
    }
    const userId = player.userId

    if (!this.deps.sessionAuthorizer) {
      // Sin cliente de autorización, no hay forma de verificar → denegar.
      await cleanup()
      return
    }
    if (this.dbRoomId === null) {
      // Sin room_id resuelto, el endpoint no puede evaluar policy → denegar.
      await cleanup()
      return
    }
    const sessionAuthorizer = this.deps.sessionAuthorizer
    const roomSlug = this.roomSlug
    const roomId = this.dbRoomId

    // Esperar reconexión dentro de la ventana. Colyseus 0.16 retorna el
    // Deferred<Client> (el NUEVO Client al reconectar) o rechaza en timeout.
    let reconnectedClient: Client
    try {
      reconnectedClient = await this.allowReconnection(
        client,
        this.deps.allowReconnectionSeconds ?? ALLOW_RECONNECTION_SECONDS,
      )
    } catch {
      // Timeout a los 15s o cierre explícito.
      await cleanup()
      return
    }

    // CRÍTICO: marcar pendingReauth e instalar el gate de salida ANTES
    // del primer `await`. Todas las continuaciones posteriores a
    // .resolve(client) del Deferred son microtasks; esta corre antes de
    // que Colyseus retome `_onJoin` (JOIN_ROOM bytes) y de cualquier tick
    // de setPatchRate. El gate filtra Protocol.ROOM_STATE (14) y
    // ROOM_STATE_PATCH (15); deja pasar JOIN_ROOM, ROOM_DATA (para
    // `unauthorized_now`) y ERROR.
    this.pendingReauth.add(sessionId)
    let uninstallGate: (() => void) | null = null
    try {
      uninstallGate = installReauthGate(reconnectedClient)
    } catch {
      // Defensa en profundidad: si por algún motivo no podemos instalar el
      // gate (p.ej. client.raw no es escribible), denegamos inmediatamente
      // para no permitir exposición de patches.
      this.pendingReauth.delete(sessionId)
      try {
        reconnectedClient.send('unauthorized_now', { reason: 'transport_error' })
      } catch {
        // socket pudo cerrarse mientras tanto
      }
      try {
        reconnectedClient.leave(4401, 'unauthorized_now')
      } catch {
        // idem
      }
      await cleanup()
      return
    }

    let result
    try {
      result = await sessionAuthorizer.authorizeRoom(userId, roomSlug, roomId)
    } catch {
      // Defensa en profundidad: si authorizer lanza (no debería, retorna
      // transport_error), tratar como denegación.
      result = { authorized: false, reason: 'transport_error' as const }
    }

    // Limpiar flag de reauth siempre; el gate se maneja según el outcome.
    this.pendingReauth.delete(sessionId)

    if (!result.authorized) {
      // Mantener el gate ACTIVO hasta cerrar el socket, para que patches
      // en curso no se filtren mientras cerramos la conexión.
      try {
        reconnectedClient.send('unauthorized_now', { reason: result.reason })
      } catch {
        // socket pudo cerrarse mientras tanto
      }
      try {
        reconnectedClient.leave(4401, 'unauthorized_now')
      } catch {
        // idem
      }
      // No llamamos uninstallGate(): la conexión se cierra, no se recupera.
      await cleanup()
      return
    }

    // Autorizado: retirar gate y mandar full state para que el cliente se
    // sincronice con los deltas que recibió (bloqueados) durante la ventana.
    uninstallGate()
    try {
      this.sendFullState(reconnectedClient)
    } catch {
      // defensa: si falla, el próximo patch delta eventualmente alineará.
    }
  }


  private async handleChat(client: Client, message: ChatSendMessage): Promise<void> {
    if (!this.chat) return
    const player = this.state.players.get(client.sessionId)
    if (!player) return

    const peers: SessionPeerView[] = []
    this.state.players.forEach((p, sid) => {
      peers.push({ sessionId: sid, userId: p.userId, username: p.username })
    })

    // Si resolvimos el UUID de la sala, la persistencia funciona con FK valida.
    // Si no (deps.resolveRoomId no provisto o resolucion fallo), seguimos con
    // chat realtime pero sin persist, para no romper el batch con FK errors.
    const canPersist = this.dbRoomId !== null
    const result = await this.chat.handle({
      message,
      scope: 'room',
      sender: { sessionId: client.sessionId, userId: player.userId, username: player.username },
      peers,
      roomId: this.dbRoomId,
      persist: canPersist,
    })

    if (!result.accepted) {
      client.send('chat.rejected', {
        type: 'chat.rejected',
        reason: result.reason,
        nonce: message.nonce,
      })
      return
    }

    const delivered: ChatMessageDelivered = {
      type: 'chat.message',
      id: result.messageId,
      scope: result.scope,
      senderId: result.senderId,
      senderUsername: result.senderUsername,
      body: result.body,
      mentions: [],
      sentAtMs: result.sentAtMs,
    }
    for (const sessionId of result.recipients) {
      // SW-05.3: no entregar a sesiones pendientes de reautorización.
      if (this.pendingReauth.has(sessionId)) continue
      const target = this.clients.find((c) => c.sessionId === sessionId)
      target?.send('chat.message', delivered)
    }
  }
}
