/**
 * Protocolo de chat realtime y batch persistence (SW-04.2).
 *
 * Mensajes WS entre cliente y servidor ademas del JSON payload que viaja de
 * Node -> Laravel por /internal/chat/batch (HMAC-firmado).
 */

export const CHAT_PROTOCOL_VERSION = '1.0.0'

export type ChatScope = 'lobby' | 'room' | 'direct'

/** Limite de longitud (coincide con CHECK de DB y con config PHP). */
export const CHAT_MESSAGE_MAX_LENGTH = 500

/** Max mentions resueltas (coincide con MentionsResolver en Laravel). */
export const CHAT_MAX_MENTIONS = 5

/*
 * ------------------- Cliente -> Server (WS) -------------------
 */

export interface ChatSendMessage {
  readonly type: 'chat.send'
  readonly scope: ChatScope
  readonly body: string
  /** Para scope=direct, username del destinatario. Para lobby/room null. */
  readonly recipientUsername?: string | null
  /** Nonce idempotency opcional: el server lo echo si lo quiere para dedupe UI. */
  readonly nonce?: string
}

/*
 * ------------------- Server -> Cliente (WS) -------------------
 */

export interface ChatMessageDelivered {
  readonly type: 'chat.message'
  readonly id: string // UUIDv7, uid del mensaje
  readonly scope: ChatScope
  readonly senderId: string
  readonly senderUsername: string
  readonly body: string
  /** Mentions ya resueltas por Node a user_ids. */
  readonly mentions: ReadonlyArray<ChatMention>
  readonly sentAtMs: number // unix ms UTC
}

export interface ChatRejected {
  readonly type: 'chat.rejected'
  readonly reason:
    | 'invalid_body'
    | 'too_long'
    | 'rate_limited'
    | 'blocked'
    | 'invalid_scope'
    | 'not_authorized'
  readonly nonce?: string
}

export interface ChatMention {
  readonly userId: string
  readonly username: string
  readonly start: number
  readonly length: number
}

/*
 * ------------------- Node -> Laravel (HMAC batch) -------------------
 */

export interface ChatBatchMessage {
  readonly id: string // UUIDv7
  readonly scope: ChatScope
  readonly sender_id: string
  readonly room_id: string | null
  readonly recipient_id: string | null
  readonly body: string
  readonly sent_at_ms: number
}

export interface ChatBatchPayload {
  readonly messages: ReadonlyArray<ChatBatchMessage>
}
