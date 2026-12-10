import { describe, it, expect, beforeAll } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { SignJWT, importPKCS8 } from 'jose'
import { JwtVerifier, AuthError } from '../../src/auth/jwt'

const REPO_ROOT = resolve(__dirname, '../../../..')
const PRIVATE_KEY_PATH = resolve(REPO_ROOT, 'infrastructure/secrets/jwt-private.pem')
const PUBLIC_KEY_PATH = resolve(REPO_ROOT, 'infrastructure/secrets/jwt-public.pem')

const ISSUER = 'https://api.thearena.local'
const AUDIENCE = 'the-arena-platform'
const KID = 'k1'

async function makeToken(
  opts: {
    sub?: string
    aud?: string
    iss?: string
    scope?: string[]
    expInSeconds?: number
    alg?: string
    kid?: string | null
    omitJti?: boolean
  } = {},
): Promise<string> {
  const privKey = await importPKCS8(readFileSync(PRIVATE_KEY_PATH, 'utf8'), 'RS256')
  const now = Math.floor(Date.now() / 1000)
  const exp = now + (opts.expInSeconds ?? 600)

  const builder = new SignJWT({ scope: opts.scope ?? ['player:read'] })
    .setProtectedHeader({
      alg: opts.alg ?? 'RS256',
      ...(opts.kid === null ? {} : { kid: opts.kid ?? KID }),
    })
    .setIssuer(opts.iss ?? ISSUER)
    .setAudience(opts.aud ?? AUDIENCE)
    .setSubject(opts.sub ?? '019372b0-0000-7000-8000-000000000001')
    .setIssuedAt(now)
    .setExpirationTime(exp)

  if (!opts.omitJti) {
    builder.setJti('019372b0-0000-7000-8000-00000000jtijti'.slice(0, 36))
  }

  return builder.sign(privKey)
}

describe('JwtVerifier', () => {
  let verifier: JwtVerifier

  beforeAll(() => {
    verifier = new JwtVerifier({
      issuer: ISSUER,
      audience: AUDIENCE,
      publicKeysByKid: { [KID]: PUBLIC_KEY_PATH },
      defaultKid: KID,
      leewaySeconds: 2,
    })
  })

  it('accepts a valid RS256 token and returns typed context', async () => {
    const token = await makeToken({ scope: ['player:read', 'lobby:join'] })
    const user = await verifier.verify(token)

    expect(user.sub).toBe('019372b0-0000-7000-8000-000000000001')
    expect(user.scope).toEqual(['player:read', 'lobby:join'])
    expect(user.exp).toBeGreaterThan(user.iat)
    expect(Object.isFrozen(user)).toBe(true)
  })

  it('rejects empty token', async () => {
    await expect(verifier.verify('')).rejects.toSatisfy(
      (e) => e instanceof AuthError && e.code === 'missing_token',
    )
  })

  it('rejects malformed token (not three segments)', async () => {
    await expect(verifier.verify('not.a.jwt.has.four.segments')).rejects.toSatisfy(
      (e) => e instanceof AuthError && e.code === 'malformed_token',
    )
  })

  it('rejects token with invalid signature', async () => {
    const token = await makeToken()
    const parts = token.split('.')
    parts[2] = Buffer.from('tampered').toString('base64url')
    await expect(verifier.verify(parts.join('.'))).rejects.toSatisfy(
      (e) => e instanceof AuthError && e.code === 'invalid_signature',
    )
  })

  it('rejects expired token', async () => {
    const expired = await makeToken({ expInSeconds: -10 })
    await expect(verifier.verify(expired)).rejects.toSatisfy(
      (e) => e instanceof AuthError && e.code === 'expired',
    )
  })

  it('rejects wrong issuer', async () => {
    const t = await makeToken({ iss: 'https://evil.example' })
    await expect(verifier.verify(t)).rejects.toSatisfy(
      (e) => e instanceof AuthError && e.code === 'invalid_issuer',
    )
  })

  it('rejects wrong audience', async () => {
    const t = await makeToken({ aud: 'some-other-platform' })
    await expect(verifier.verify(t)).rejects.toSatisfy(
      (e) => e instanceof AuthError && e.code === 'invalid_audience',
    )
  })

  it('rejects unsupported algorithm (HS256)', async () => {
    // Construir a mano un JWT con alg HS256; jwtVerify lo rechazaria pero nuestro
    // verifier debe rechazarlo antes, al leer el header.
    const header = Buffer.from(JSON.stringify({ alg: 'HS256', kid: KID })).toString('base64url')
    const payload = Buffer.from(JSON.stringify({ sub: 'x' })).toString('base64url')
    const sig = Buffer.from('anything').toString('base64url')
    const token = `${header}.${payload}.${sig}`

    await expect(verifier.verify(token)).rejects.toSatisfy(
      (e) => e instanceof AuthError && e.code === 'invalid_algorithm',
    )
  })

  it('rejects unknown kid', async () => {
    const token = await makeToken({ kid: 'nonexistent-kid' })
    await expect(verifier.verify(token)).rejects.toSatisfy(
      (e) => e instanceof AuthError && e.code === 'unknown_kid',
    )
  })

  it('rejects token missing jti claim', async () => {
    const token = await makeToken({ omitJti: true })
    await expect(verifier.verify(token)).rejects.toSatisfy(
      (e) => e instanceof AuthError && e.code === 'missing_claim',
    )
  })
})
