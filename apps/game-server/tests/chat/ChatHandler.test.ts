import { describe, it, expect } from 'vitest'
import { ChatHandler, sanitizeBody } from '../../src/chat/ChatHandler'
import type { ChatBatchMessage } from '@arena/game-protocol'

/**
 * Tests unitarios del ChatHandler: fan-out con filtro de bloqueos, rate limit,
 * sanitizacion del body, rechazo por scope invalido.
 */

function makeHandler(blocks: Set<string> = new Set()) {
  const pushed: ChatBatchMessage[] = []
  const batch = { push: (m: ChatBatchMessage) => pushed.push(m) }
  const h = new ChatHandler(batch, async () => blocks)
  return { h, pushed }
}

const sender = { sessionId: 's1', userId: 'u1', username: 'alice' }
const peers = [
  { sessionId: 's1', userId: 'u1', username: 'alice' },
  { sessionId: 's2', userId: 'u2', username: 'bob' },
  { sessionId: 's3', userId: 'u3', username: 'carol' },
]

describe('ChatHandler', () => {
  it('accepts a valid lobby message and broadcasts to all peers', async () => {
    const { h, pushed } = makeHandler()
    const r = await h.handle({
      message: { type: 'chat.send', scope: 'lobby', body: 'hola gente' },
      scope: 'lobby',
      sender,
      peers,
      roomId: null,
    })
    expect(r.accepted).toBe(true)
    if (r.accepted) {
      expect(r.recipients.sort()).toEqual(['s1', 's2', 's3'])
      expect(r.body).toBe('hola gente')
    }
    expect(pushed).toHaveLength(1)
    expect(pushed[0]!.scope).toBe('lobby')
  })

  it('omits peers that block the sender; sender still receives echo', async () => {
    const { h } = makeHandler(new Set(['u2'])) // u2 bloquea a u1
    const r = await h.handle({
      message: { type: 'chat.send', scope: 'lobby', body: 'hola' },
      scope: 'lobby',
      sender,
      peers,
      roomId: null,
    })
    if (!r.accepted) throw new Error('should accept')
    expect(r.recipients.sort()).toEqual(['s1', 's3'])
  })

  it('rejects empty body', async () => {
    const { h, pushed } = makeHandler()
    const r = await h.handle({
      message: { type: 'chat.send', scope: 'lobby', body: '   ' },
      scope: 'lobby',
      sender,
      peers,
      roomId: null,
    })
    expect(r.accepted).toBe(false)
    if (!r.accepted) expect(r.reason).toBe('invalid_body')
    expect(pushed).toHaveLength(0)
  })

  it('rejects body > 500 chars', async () => {
    const { h } = makeHandler()
    const r = await h.handle({
      message: { type: 'chat.send', scope: 'lobby', body: 'x'.repeat(501) },
      scope: 'lobby',
      sender,
      peers,
      roomId: null,
    })
    if (r.accepted) throw new Error('should reject')
    expect(r.reason).toBe('too_long')
  })

  it('rate-limits at the 6th message in <10s window (lobby capacity 5)', async () => {
    const { h } = makeHandler()
    const now = 1_700_000_000_000
    for (let i = 0; i < 5; i++) {
      const r = await h.handle({
        message: { type: 'chat.send', scope: 'lobby', body: `msg ${i}` },
        scope: 'lobby',
        sender,
        peers,
        roomId: null,
        nowMs: now,
      })
      expect(r.accepted).toBe(true)
    }
    const blocked = await h.handle({
      message: { type: 'chat.send', scope: 'lobby', body: 'msg 6' },
      scope: 'lobby',
      sender,
      peers,
      roomId: null,
      nowMs: now,
    })
    if (blocked.accepted) throw new Error('should be rate limited')
    expect(blocked.reason).toBe('rate_limited')
  })

  it('rejects scope=room when roomId is null', async () => {
    const { h } = makeHandler()
    const r = await h.handle({
      message: { type: 'chat.send', scope: 'room', body: 'x' },
      scope: 'room',
      sender,
      peers,
      roomId: null,
    })
    if (r.accepted) throw new Error('should reject')
    expect(r.reason).toBe('not_authorized')
  })

  it('rejects when message.scope differs from room scope', async () => {
    const { h } = makeHandler()
    const r = await h.handle({
      message: { type: 'chat.send', scope: 'direct', body: 'x' },
      scope: 'lobby',
      sender,
      peers,
      roomId: null,
    })
    if (r.accepted) throw new Error('should reject')
    expect(r.reason).toBe('invalid_scope')
  })

  it('sanitizes control chars but preserves newlines', () => {
    expect(sanitizeBody('hello\u0000\u0001 world')).toBe('hello world')
    expect(sanitizeBody('line1\nline2')).toBe('line1\nline2')
    expect(sanitizeBody(123 as unknown as string)).toBeNull()
  })
})
