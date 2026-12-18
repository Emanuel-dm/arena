import { describe, it, expect, vi } from 'vitest'
import { HmacSigner } from '../../src/security/HmacSigner'
import { SessionAuthorizer, type SessionAuthorizerLogger } from '../../src/rooms/SessionAuthorizer'

const SECRET = 'c'.repeat(64)
const silentLog: SessionAuthorizerLogger = { warn() {}, error() {} }

function makeAuthorizer(fetchImpl: typeof fetch): SessionAuthorizer {
  const signer = new HmacSigner({ kid: 'k1', secretHex: SECRET })
  return new SessionAuthorizer(
    signer,
    { apiUrl: 'http://api.test', path: '/internal/rooms/authorize', timeoutMs: 1_000 },
    silentLog,
    fetchImpl,
  )
}

const UUID_U = '11111111-1111-1111-1111-111111111111'
const UUID_R = '22222222-2222-2222-2222-222222222222'

describe('SessionAuthorizer', () => {
  it('returns ok on a 200 authorized=true response', async () => {
    const fetchMock = vi.fn(
      async () => new Response(JSON.stringify({ authorized: true, reason: 'ok' }), { status: 200 }),
    )
    const sa = makeAuthorizer(fetchMock as unknown as typeof fetch)
    const res = await sa.authorizeRoom(UUID_U, 'room-x', UUID_R)
    expect(res).toEqual({ authorized: true, reason: 'ok' })
    expect(fetchMock).toHaveBeenCalledTimes(1)
  })

  it('signs the request with HMAC headers', async () => {
    let seenHeaders: Record<string, string> = {}
    const fetchMock = vi.fn(async (_url: unknown, init?: unknown) => {
      const r = init as { headers: Record<string, string>; body: string }
      seenHeaders = r.headers
      return new Response(JSON.stringify({ authorized: true, reason: 'ok' }), { status: 200 })
    })
    const sa = makeAuthorizer(fetchMock as unknown as typeof fetch)
    await sa.authorizeRoom(UUID_U, 'r', UUID_R)
    expect(seenHeaders['X-Arena-Kid']).toBe('k1')
    expect(seenHeaders['X-Arena-Nonce']).toHaveLength(32)
    expect(seenHeaders['X-Arena-Signature']).toMatch(/^[0-9a-f]{64}$/)
    expect(seenHeaders['Content-Type']).toBe('application/json')
  })

  it.each([
    ['banned' as const],
    ['suspended' as const],
    ['not_a_member' as const],
    ['room_closed' as const],
  ])('surfaces reason=%s from a 200 authorized=false response', async (reason) => {
    const fetchMock = vi.fn(
      async () =>
        new Response(JSON.stringify({ authorized: false, reason }), { status: 200 }),
    )
    const sa = makeAuthorizer(fetchMock as unknown as typeof fetch)
    const res = await sa.authorizeRoom(UUID_U, 'r', UUID_R)
    expect(res).toEqual({ authorized: false, reason })
  })

  it('treats 401 as transport_error (fail-closed)', async () => {
    const fetchMock = vi.fn(
      async () => new Response(JSON.stringify({ message: 'bad_signature' }), { status: 401 }),
    )
    const sa = makeAuthorizer(fetchMock as unknown as typeof fetch)
    const res = await sa.authorizeRoom(UUID_U, 'r', UUID_R)
    expect(res.authorized).toBe(false)
    expect(res.reason).toBe('transport_error')
  })

  it('treats 500 as transport_error (fail-closed)', async () => {
    const fetchMock = vi.fn(async () => new Response('oops', { status: 500 }))
    const sa = makeAuthorizer(fetchMock as unknown as typeof fetch)
    const res = await sa.authorizeRoom(UUID_U, 'r', UUID_R)
    expect(res.authorized).toBe(false)
    expect(res.reason).toBe('transport_error')
  })

  it('treats network errors as transport_error (fail-closed)', async () => {
    const fetchMock = vi.fn(async () => {
      throw new TypeError('ECONNREFUSED')
    })
    const sa = makeAuthorizer(fetchMock as unknown as typeof fetch)
    const res = await sa.authorizeRoom(UUID_U, 'r', UUID_R)
    expect(res.authorized).toBe(false)
    expect(res.reason).toBe('transport_error')
  })

  it('aborts on timeout and reports transport_error', async () => {
    const fetchMock = vi.fn(async (_url: unknown, init?: unknown) => {
      const signal = (init as { signal: AbortSignal }).signal
      await new Promise<void>((_resolve, reject) => {
        signal.addEventListener('abort', () => reject(new Error('aborted')))
      })
      return new Response('', { status: 200 }) // unreachable
    })
    const signer = new HmacSigner({ kid: 'k1', secretHex: SECRET })
    const sa = new SessionAuthorizer(
      signer,
      { apiUrl: 'http://api.test', path: '/internal/rooms/authorize', timeoutMs: 30 },
      silentLog,
      fetchMock as unknown as typeof fetch,
    )
    const res = await sa.authorizeRoom(UUID_U, 'r', UUID_R)
    expect(res.authorized).toBe(false)
    expect(res.reason).toBe('transport_error')
  })

  it('rejects malformed JSON bodies as bad_response', async () => {
    const fetchMock = vi.fn(
      async () => new Response('not json at all', { status: 200 }),
    )
    const sa = makeAuthorizer(fetchMock as unknown as typeof fetch)
    const res = await sa.authorizeRoom(UUID_U, 'r', UUID_R)
    expect(res.authorized).toBe(false)
    expect(res.reason).toBe('bad_response')
  })

  it('rejects payloads whose shape violates the contract', async () => {
    const bads = [
      {},
      { authorized: 'true', reason: 'ok' },
      { authorized: true },
      { authorized: true, reason: 'banned' }, // authorized=true + non-ok
      { authorized: false, reason: 'ok' }, // authorized=false + ok
      { authorized: false, reason: 'transport_error' }, // server-side reason not valid from server
      { authorized: false, reason: 'unknown_reason' },
    ]
    for (const bad of bads) {
      const fetchMock = vi.fn(async () => new Response(JSON.stringify(bad), { status: 200 }))
      const sa = makeAuthorizer(fetchMock as unknown as typeof fetch)
      const res = await sa.authorizeRoom(UUID_U, 'r', UUID_R)
      expect(res.authorized).toBe(false)
      expect(res.reason).toBe('bad_response')
    }
  })

  it('does not leak userId from the client payload: caller provides identity', async () => {
    // The authorizer takes userId as parameter — it never reads anything
    // from the client. This test documents the contract: whatever string
    // callers pass becomes the user_id in the body, and the body is HMAC-signed
    // over that exact user_id. The authorizer is the enforcement point that
    // callers must pass the JWT-validated identity.
    let seenBody = ''
    const fetchMock = vi.fn(async (_url: unknown, init?: unknown) => {
      seenBody = (init as { body: string }).body
      return new Response(JSON.stringify({ authorized: true, reason: 'ok' }), { status: 200 })
    })
    const sa = makeAuthorizer(fetchMock as unknown as typeof fetch)
    await sa.authorizeRoom(UUID_U, 'room-x', UUID_R)
    const parsed = JSON.parse(seenBody)
    expect(parsed).toEqual({ user_id: UUID_U, room_slug: 'room-x', room_id: UUID_R })
  })
})
