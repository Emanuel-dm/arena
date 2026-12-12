import { describe, it, expect } from 'vitest'
import { ChatRateLimiter, LOBBY_RATE, ROOM_RATE } from '../../src/chat/ChatRateLimiter'

describe('ChatRateLimiter', () => {
  it('lobby: 5 msg immediate then blocks until window refills', () => {
    const now = 1_000_000
    const l = new ChatRateLimiter(LOBBY_RATE, now)
    for (let i = 0; i < 5; i++) expect(l.tryConsume(now)).toBe(true)
    expect(l.tryConsume(now)).toBe(false)
    // tras la ventana completa, se recupera.
    expect(l.tryConsume(now + 10_000)).toBe(true)
  })

  it('room: 10 msg burst capacity', () => {
    const now = 0
    const l = new ChatRateLimiter(ROOM_RATE, now)
    for (let i = 0; i < 10; i++) expect(l.tryConsume(now)).toBe(true)
    expect(l.tryConsume(now)).toBe(false)
  })

  it('refills proportionally over time', () => {
    const now = 0
    const l = new ChatRateLimiter(LOBBY_RATE, now)
    // Agotar el bucket
    for (let i = 0; i < 5; i++) l.tryConsume(now)
    expect(l.tryConsume(now)).toBe(false)
    // Avanzar la mitad de la ventana: bucket recupera ~2.5 tokens.
    expect(l.tryConsume(now + 5_000)).toBe(true)
    expect(l.tryConsume(now + 5_000)).toBe(true)
    expect(l.tryConsume(now + 5_000)).toBe(false)
  })
})
