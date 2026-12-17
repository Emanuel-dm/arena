import { Client, type Room } from 'colyseus.js'
import type {
  ChatMessageDelivered,
  ChatRejected,
  ChatSendMessage,
  MoveRequest,
  PlayerSyncState,
} from '@arena/game-protocol'

/**
 * Thin wrapper sobre colyseus.js. Expone un API tipado, reconexion best-effort,
 * y helpers para que la escena Phaser suscriba callbacks de state.
 */

export interface RealtimeConfig {
  wsUrl: string
  token: string
}

type PlayersMapLike = {
  size: number
  forEach(cb: (p: PlayerSyncState, sessionId: string) => void): void
  onAdd?: (cb: (p: PlayerSyncState, sessionId: string) => void) => void
  onRemove?: (cb: (p: PlayerSyncState, sessionId: string) => void) => void
}
type LobbyRoomState = {
  players: PlayersMapLike
}
export type LobbyRoom = Room<LobbyRoomState>

export class RealtimeClient {
  private readonly client: Client
  private room: LobbyRoom | null = null
  private readonly listeners: Array<() => void> = []

  constructor(private readonly config: RealtimeConfig) {
    this.client = new Client(config.wsUrl)
  }

  async joinLobby(): Promise<LobbyRoom> {
    const room = (await this.client.joinOrCreate('lobby', {
      token: this.config.token,
    })) as LobbyRoom
    this.room = room
    return room
  }

  sendMove(destination: { x: number; y: number }): void {
    if (!this.room) throw new Error('not joined')
    const msg: MoveRequest = { type: 'move', destination }
    this.room.send('move', msg)
  }

  sendChat(msg: ChatSendMessage): void {
    if (!this.room) throw new Error('not joined')
    this.room.send('chat.send', msg)
  }

  onChatMessage(cb: (m: ChatMessageDelivered) => void): void {
    this.room?.onMessage('chat.message', cb)
  }

  onChatRejected(cb: (r: ChatRejected) => void): void {
    this.room?.onMessage('chat.rejected', cb)
  }

  async leave(): Promise<void> {
    if (this.room) {
      await this.room.leave()
      this.room = null
    }
    for (const dispose of this.listeners.splice(0)) dispose()
  }

  getSessionId(): string | null {
    return this.room?.sessionId ?? null
  }
}
