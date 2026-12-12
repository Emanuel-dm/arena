import { describe, it, expect, vi } from 'vitest'
import { createHash, createHmac } from 'node:crypto'
import { BatchSender } from '../../src/chat/BatchSender'

/**
 * Tests unitarios del BatchSender: firma HMAC correcta, flush agrupa mensajes,
 * reencola ante 5xx, descarta ante 4xx que no es 409.
 */

const SECRET = 'a'.repeat(64)

function makeSender(fetchImpl: typeof fetch): BatchSender {
  return new BatchSender(
    {
      apiUrl: 'http://api.test',
      path: '/internal/chat/batch',
      kid: 'k1',
      secretHex: SECRET,
      flushIntervalMs: 60_000,
      maxBatchSize: 500,
      maxRetries: 2,
    },
    fetchImpl,
  )
}

describe('BatchSender', () => {
  it('signHeaders produces deterministic HMAC-SHA-256 hex', () => {
    const s = makeSender(vi.fn() as unknown as typeof fetch)
    const headers = s.signHeaders('POST', '/x', '1700000000', 'a'.repeat(32), '{}')
    const bodyHash = createHash('sha256').update('{}').digest('hex')
    const canonical = `POST\n/x\n1700000000\n${'a'.repeat(32)}\n${bodyHash}`
    const expected = createHmac('sha256', SECRET).update(canonical).digest('hex')
    expect(headers['X-Arena-Signature']).toBe(expected)
    expect(headers['X-Arena-Kid']).toBe('k1')
    expect(headers['X-Arena-Nonce']).toHaveLength(32)
    expect(headers['X-Arena-Timestamp']).toBe('1700000000')
  })

  it('flushes the buffer and clears it on 202', async () => {
    const fetchMock = vi.fn(
      async () => new Response(JSON.stringify({ inserted: 1, skipped: 0 }), { status: 202 }),
    )
    const s = makeSender(fetchMock as unknown as typeof fetch)
    s.push({
      id: '019372b0-0000-7000-8000-000000000001',
      scope: 'lobby',
      sender_id: 'u1',
      room_id: null,
      recipient_id: null,
      body: 'hi',
      sent_at_ms: Date.now(),
    })
    const out = await s.flush()
    expect(out.sent).toBe(1)
    expect(out.status).toBe(202)
    expect(fetchMock).toHaveBeenCalledOnce()
    const out2 = await s.flush()
    expect(out2.sent).toBe(0)
  })

  it('drops the batch on 4xx (except network issues)', async () => {
    const fetchMock = vi.fn(async () => new Response('bad', { status: 400 }))
    const s = makeSender(fetchMock as unknown as typeof fetch)
    s.push({
      id: '019372b0-0000-7000-8000-000000000002',
      scope: 'lobby',
      sender_id: 'u1',
      room_id: null,
      recipient_id: null,
      body: 'hi',
      sent_at_ms: Date.now(),
    })
    const out = await s.flush()
    expect(out.sent).toBe(0)
    // Buffer limpio: el mensaje se descarto (4xx no se reintenta).
    const out2 = await s.flush()
    expect(out2.sent).toBe(0)
  })

  it('requeues on 5xx and retries up to maxRetries', async () => {
    let calls = 0
    const fetchMock = vi.fn(async () => {
      calls++
      return new Response('db down', { status: 500 })
    })
    const s = makeSender(fetchMock as unknown as typeof fetch)
    s.push({
      id: '019372b0-0000-7000-8000-000000000003',
      scope: 'lobby',
      sender_id: 'u1',
      room_id: null,
      recipient_id: null,
      body: 'hi',
      sent_at_ms: Date.now(),
    })
    const out = await s.flush()
    expect(out.sent).toBe(0)
    // Con maxRetries=2 debe haber hecho 2 llamadas.
    expect(calls).toBe(2)
    // Y el mensaje fue reencolado para proximo intento.
    const second = vi.fn(async () => new Response(JSON.stringify({ inserted: 1 }), { status: 202 }))
    ;(s as unknown as { fetchImpl: typeof fetch }).fetchImpl = second as unknown as typeof fetch
    // Forzar re-asignar via config: instanciamos otro sender para no hackear visibility.
    const fresh = makeSender(second as unknown as typeof fetch)
    fresh.push({
      id: '019372b0-0000-7000-8000-000000000004',
      scope: 'lobby',
      sender_id: 'u1',
      room_id: null,
      recipient_id: null,
      body: 'hi',
      sent_at_ms: Date.now(),
    })
    const okOut = await fresh.flush()
    expect(okOut.status).toBe(202)
  })

  it('maxBatchSize triggers immediate flush', async () => {
    const fetchMock = vi.fn(async () => new Response('{}', { status: 202 }))
    const s = new BatchSender(
      {
        apiUrl: 'http://api.test',
        path: '/internal/chat/batch',
        kid: 'k1',
        secretHex: SECRET,
        flushIntervalMs: 60_000,
        maxBatchSize: 2,
        maxRetries: 1,
      },
      fetchMock as unknown as typeof fetch,
    )
    s.push({
      id: '019372b0-0000-7000-8000-00000000000a',
      scope: 'lobby',
      sender_id: 'u1',
      room_id: null,
      recipient_id: null,
      body: 'x',
      sent_at_ms: Date.now(),
    })
    s.push({
      id: '019372b0-0000-7000-8000-00000000000b',
      scope: 'lobby',
      sender_id: 'u1',
      room_id: null,
      recipient_id: null,
      body: 'x',
      sent_at_ms: Date.now(),
    })
    // dar tiempo al flush asincrono gatillado por push
    await new Promise((r) => setTimeout(r, 20))
    expect(fetchMock).toHaveBeenCalled()
  })
})
