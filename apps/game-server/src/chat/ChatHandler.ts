import { randomUUID } from 'node:crypto'
import type { ChatSendMessage } from '@arena/game-protocol'
import { CHAT_MESSAGE_MAX_LENGTH } from '@arena/game-protocol'
import type { BatchSender } from './BatchSender'
import { ChatRateLimiter, LOBBY_RATE, ROOM_RATE } from './ChatRateLimiter'

/**
 * Logica pura de procesamiento de un mensaje de chat recibido en un Room.
 * Independiente de Colyseus (mismo patron que RoomAuthorizer / MovementService).
 * El Room delega: valida, rate-limit, decide fan-out.
 *
 * SW-04.2 scope:
 *  - lobby: fan-out a todos, menos los que bloquean al sender.
 *  - room:  idem, pero solo entre miembros del room instance.
 *  - direct: NO se gestiona desde el Room del lobby; rechaza.
 */

export interface SessionPeerView {
  readonly sessionId: string
  readonly userId: string
  readonly username: string
}

export interface ChatAcceptedResult {
  readonly accepted: true
  readonly messageId: string
  readonly senderId: string
  readonly senderUsername: string
  readonly scope: 'lobby' | 'room'
  readonly body: string
  readonly sentAtMs: number
  /** session_ids que recibiran el mensaje tras filtro de bloqueos. */
  readonly recipients: ReadonlyArray<string>
}

export interface ChatRejectedResult {
  readonly accepted: false
  readonly reason:
    | 'invalid_body'
    | 'too_long'
    | 'rate_limited'
    | 'blocked'
    | 'invalid_scope'
    | 'not_authorized'
}

export type ChatResult = ChatAcceptedResult | ChatRejectedResult

export class ChatHandler {
  /** Un limiter por sesion. Se crea on-demand. */
  private readonly limiters = new Map<string, { lobby: ChatRateLimiter; room: ChatRateLimiter }>()

  constructor(
    private readonly batch: Pick<BatchSender, 'push'>,
    /** Devuelve set de user_ids que bloquean al sender. */
    private readonly blocksOf: (senderId: string) => Promise<ReadonlySet<string>>,
  ) {}

  async handle(args: {
    message: ChatSendMessage
    scope: 'lobby' | 'room'
    sender: SessionPeerView
    peers: ReadonlyArray<SessionPeerView>
    roomId: string | null
    nowMs?: number
    /**
     * Si es false, no se encola para persistencia asincrona (solo fan-out).
     * Util para scope=room en SW-04.3: la persistencia de salas requiere
     * resolver slug -> uuid; se implementa en SW-04.4.
     */
    persist?: boolean
  }): Promise<ChatResult> {
    const now = args.nowMs ?? Date.now()
    const { message, scope, sender, peers, roomId } = args

    if (message.type !== 'chat.send') {
      return { accepted: false, reason: 'invalid_body' }
    }
    if (message.scope !== scope) {
      return { accepted: false, reason: 'invalid_scope' }
    }
    if (scope === 'room' && roomId === null) {
      return { accepted: false, reason: 'not_authorized' }
    }

    const body = sanitizeBody(message.body)
    if (body === null || body === '') {
      return { accepted: false, reason: 'invalid_body' }
    }
    if (body.length > CHAT_MESSAGE_MAX_LENGTH) {
      return { accepted: false, reason: 'too_long' }
    }

    // Rate limit por sesion y por scope.
    const limiter = this.limiterFor(sender.sessionId, scope)
    if (!limiter.tryConsume(now)) {
      return { accepted: false, reason: 'rate_limited' }
    }

    // Fan-out filtrado. Precision §C.3: el receptor que bloquea al sender
    // no recibe el mensaje. El sender SI recibe eco (siempre se incluye el
    // propio session_id en los recipients).
    const blockers = await this.blocksOf(sender.userId)
    const recipients: string[] = []
    for (const p of peers) {
      if (p.userId === sender.userId) {
        recipients.push(p.sessionId)
        continue
      }
      if (blockers.has(p.userId)) continue
      recipients.push(p.sessionId)
    }

    const messageId = randomUUID()
    const sentAtMs = now

    // Enqueue para persistencia asincrona (salvo opt-out explicito).
    if (args.persist !== false) {
      this.batch.push({
        id: messageId,
        scope,
        sender_id: sender.userId,
        room_id: scope === 'room' ? roomId : null,
        recipient_id: null,
        body,
        sent_at_ms: sentAtMs,
      })
    }

    return {
      accepted: true,
      messageId,
      senderId: sender.userId,
      senderUsername: sender.username,
      scope,
      body,
      sentAtMs,
      recipients,
    }
  }

  dispose(sessionId: string): void {
    this.limiters.delete(sessionId)
  }

  private limiterFor(sessionId: string, scope: 'lobby' | 'room'): ChatRateLimiter {
    let pair = this.limiters.get(sessionId)
    if (!pair) {
      pair = {
        lobby: new ChatRateLimiter(LOBBY_RATE),
        room: new ChatRateLimiter(ROOM_RATE),
      }
      this.limiters.set(sessionId, pair)
    }
    return pair[scope]
  }
}

/** Trim + strip de control chars excepto \n. Idem a la sanitizacion de Laravel. */
export function sanitizeBody(raw: unknown): string | null {
  if (typeof raw !== 'string') return null
  // eslint-disable-next-line no-control-regex
  const stripped = raw.replace(/[\u0000-\u0009\u000B-\u001F\u007F-\u009F]+/gu, '')
  return stripped.trim()
}
