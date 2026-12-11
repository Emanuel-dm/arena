import type { AuthContext, Client } from '@colyseus/core'
import { Room } from '@colyseus/core'
import type Redis from 'ioredis'
import { Schema, MapSchema, type } from '@colyseus/schema'
import type { JwtVerifier, AuthedUser } from '../auth/jwt'
import { PresenceTracker } from '../social/presence'
import { RoomAuthorizer } from './RoomAuthorizer'

export class PlayerState extends Schema {
  @type('string') public userId = ''
  @type('string') public username = ''
}

export class LobbyState extends Schema {
  @type({ map: PlayerState }) public players = new MapSchema<PlayerState>()
}

export interface LobbyRoomDeps {
  verifier: JwtVerifier
  redis: Redis
  presence?: PresenceTracker
  usernameLoader?: (userId: string) => Promise<string>
}

/**
 * Lobby central. Un unico room instance en v1. Thin adapter sobre
 * RoomAuthorizer + PresenceTracker; la logica testable vive ahi.
 */
export class LobbyRoom extends Room<LobbyState> {
  public static readonly ROOM_SCOPE = 'lobby'
  public static readonly MAX_CLIENTS = 200

  private deps!: LobbyRoomDeps
  private presenceTracker!: PresenceTracker
  private authorizer!: RoomAuthorizer

  public async onCreate(options: { deps: LobbyRoomDeps }): Promise<void> {
    this.deps = options.deps
    this.presenceTracker = this.deps.presence ?? new PresenceTracker(this.deps.redis)
    this.authorizer = new RoomAuthorizer(this.deps.verifier, this.deps.redis)
    this.maxClients = LobbyRoom.MAX_CLIENTS
    this.state = new LobbyState()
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

    const player = new PlayerState()
    player.userId = auth.sub
    player.username = username
    this.state.players.set(client.sessionId, player)
  }

  public async onLeave(client: Client): Promise<void> {
    this.state.players.delete(client.sessionId)
    await this.presenceTracker.sessionLeave(client.sessionId)
  }
}

/**
 * Sala instanciada por slug. Requiere ticket emitido por Laravel.
 */
export class RoomRoom extends Room<LobbyState> {
  public static readonly MAX_CLIENTS = 20

  private deps!: LobbyRoomDeps
  private presenceTracker!: PresenceTracker
  private authorizer!: RoomAuthorizer
  private roomSlug!: string

  public async onCreate(options: { deps: LobbyRoomDeps; slug?: string }): Promise<void> {
    this.deps = options.deps
    this.presenceTracker = this.deps.presence ?? new PresenceTracker(this.deps.redis)
    this.authorizer = new RoomAuthorizer(this.deps.verifier, this.deps.redis)
    this.roomSlug = options.slug ?? ''
    this.maxClients = RoomRoom.MAX_CLIENTS
    this.state = new LobbyState()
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

  public async onLeave(client: Client): Promise<void> {
    this.state.players.delete(client.sessionId)
    await this.presenceTracker.sessionLeave(client.sessionId)
  }
}
