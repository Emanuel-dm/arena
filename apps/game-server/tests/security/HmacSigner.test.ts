import { createHash, createHmac } from 'node:crypto'
import { describe, it, expect } from 'vitest'
import { HmacSigner } from '../../src/security/HmacSigner'

const SECRET = 'b'.repeat(64)

describe('HmacSigner', () => {
  it('rejects non-hex secrets', () => {
    expect(() => new HmacSigner({ kid: 'k1', secretHex: 'short' })).toThrow()
    expect(() => new HmacSigner({ kid: 'k1', secretHex: 'z'.repeat(64) })).toThrow()
  })

  it('produces canonical HMAC matching the server format', () => {
    const signer = new HmacSigner({ kid: 'k1', secretHex: SECRET })
    const body = JSON.stringify({ foo: 'bar' })
    const h = signer.signWith('POST', '/x?a=1', '1700000000', 'a'.repeat(32), body)
    const bodyHash = createHash('sha256').update(body).digest('hex')
    const canonical = `POST\n/x?a=1\n1700000000\n${'a'.repeat(32)}\n${bodyHash}`
    const expected = createHmac('sha256', SECRET).update(canonical).digest('hex')

    expect(h['X-Arena-Signature']).toBe(expected)
    expect(h['X-Arena-Kid']).toBe('k1')
    expect(h['X-Arena-Nonce']).toBe('a'.repeat(32))
    expect(h['X-Arena-Timestamp']).toBe('1700000000')
  })

  it('sign() generates a fresh nonce and ts each call', () => {
    const signer = new HmacSigner({ kid: 'k1', secretHex: SECRET })
    const a = signer.sign('GET', '/y', '')
    const b = signer.sign('GET', '/y', '')
    expect(a['X-Arena-Nonce']).not.toBe(b['X-Arena-Nonce'])
    expect(a['X-Arena-Nonce']).toHaveLength(32)
    expect(/^\d+$/.test(a['X-Arena-Timestamp'])).toBe(true)
  })
})
