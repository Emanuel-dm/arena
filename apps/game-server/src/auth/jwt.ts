import { readFileSync } from 'node:fs'
import { importSPKI, jwtVerify, type JWTPayload, type KeyLike } from 'jose'

/**
 * Verifier RS256 independiente. Nunca ve la clave privada.
 *
 * - Rechaza algoritmos distintos a RS256 (jose exige el alg permitido).
 * - Valida iss, aud, exp con leeway configurable.
 * - Soporta multiples kid: resuelve la clave publica por kid en runtime.
 * - Devuelve un AuthedUser tipado o lanza AuthError.
 */

export interface AuthedUser {
  readonly sub: string
  readonly jti: string
  readonly scope: readonly string[]
  readonly exp: number
  readonly iat: number
}

export interface JwtVerifierConfig {
  readonly issuer: string
  readonly audience: string
  /** Mapa kid -> ruta absoluta del PEM con la clave publica. */
  readonly publicKeysByKid: Readonly<Record<string, string>>
  /** Clave activa cuando el token no trae kid (fallback). */
  readonly defaultKid?: string
  /** Tolerancia de reloj en segundos. */
  readonly leewaySeconds?: number
}

export class AuthError extends Error {
  constructor(
    public readonly code: AuthErrorCode,
    message?: string,
  ) {
    super(message ?? code)
    this.name = 'AuthError'
  }
}

export type AuthErrorCode =
  | 'missing_token'
  | 'malformed_token'
  | 'invalid_algorithm'
  | 'unknown_kid'
  | 'invalid_signature'
  | 'expired'
  | 'invalid_issuer'
  | 'invalid_audience'
  | 'missing_claim'

export class JwtVerifier {
  private readonly keyCache = new Map<string, Promise<KeyLike>>()

  constructor(private readonly config: JwtVerifierConfig) {}

  async verify(token: string): Promise<AuthedUser> {
    if (!token) {
      throw new AuthError('missing_token')
    }

    const parts = token.split('.')
    if (parts.length !== 3) {
      throw new AuthError('malformed_token')
    }

    let headerJson: Record<string, unknown>
    try {
      headerJson = JSON.parse(Buffer.from(parts[0]!, 'base64url').toString('utf8'))
    } catch {
      throw new AuthError('malformed_token')
    }

    const alg = typeof headerJson['alg'] === 'string' ? headerJson['alg'] : ''
    if (alg !== 'RS256') {
      throw new AuthError('invalid_algorithm', `unsupported alg: ${alg}`)
    }

    const kid =
      typeof headerJson['kid'] === 'string' ? headerJson['kid'] : (this.config.defaultKid ?? '')
    const keyPath = this.config.publicKeysByKid[kid]
    if (!keyPath) {
      throw new AuthError('unknown_kid', `kid=${kid}`)
    }

    const publicKey = await this.loadKey(kid, keyPath)

    let payload: JWTPayload
    try {
      const result = await jwtVerify(token, publicKey, {
        algorithms: ['RS256'],
        issuer: this.config.issuer,
        audience: this.config.audience,
        clockTolerance: this.config.leewaySeconds ?? 5,
      })
      payload = result.payload
    } catch (err) {
      throw this.mapJoseError(err)
    }

    const sub = payload.sub
    const jti = payload.jti
    const exp = payload.exp
    const iat = payload.iat

    if (typeof sub !== 'string' || typeof jti !== 'string') {
      throw new AuthError('missing_claim', 'sub or jti missing')
    }
    if (typeof exp !== 'number' || typeof iat !== 'number') {
      throw new AuthError('missing_claim', 'exp or iat missing')
    }

    const scopeRaw = (payload as Record<string, unknown>)['scope']
    const scope: readonly string[] = Array.isArray(scopeRaw)
      ? scopeRaw.filter((s): s is string => typeof s === 'string')
      : []

    return Object.freeze({ sub, jti, scope, exp, iat })
  }

  private loadKey(kid: string, path: string): Promise<KeyLike> {
    const cached = this.keyCache.get(kid)
    if (cached) return cached
    const promise = importSPKI(readFileSync(path, 'utf8'), 'RS256')
    this.keyCache.set(kid, promise)
    return promise
  }

  private mapJoseError(err: unknown): AuthError {
    const name = (err as { code?: string; name?: string } | null)?.code ?? ''
    if (name === 'ERR_JWT_EXPIRED') return new AuthError('expired')
    if (name === 'ERR_JWT_CLAIM_VALIDATION_FAILED') {
      const claim = (err as { claim?: string }).claim
      if (claim === 'iss') return new AuthError('invalid_issuer')
      if (claim === 'aud') return new AuthError('invalid_audience')
      return new AuthError('missing_claim', claim ?? 'claim invalid')
    }
    if (name === 'ERR_JWS_SIGNATURE_VERIFICATION_FAILED') return new AuthError('invalid_signature')
    return new AuthError('malformed_token', (err as Error).message)
  }
}

/**
 * Factory a partir de env vars. Diseñado para ser llamado una vez al boot.
 */
export function jwtVerifierFromEnv(
  env: Record<string, string | undefined> = process.env,
): JwtVerifier {
  const issuer = required(env, 'JWT_ISSUER')
  const audience = required(env, 'JWT_AUDIENCE')
  const kid = env.JWT_ACTIVE_KID ?? 'k1'
  const keyPath = required(env, 'JWT_PUBLIC_KEY_PATH')
  const leeway = env.JWT_LEEWAY ? Number(env.JWT_LEEWAY) : 5

  return new JwtVerifier({
    issuer,
    audience,
    publicKeysByKid: { [kid]: keyPath },
    defaultKid: kid,
    leewaySeconds: Number.isFinite(leeway) ? leeway : 5,
  })
}

function required(env: Record<string, string | undefined>, key: string): string {
  const v = env[key]
  if (!v) throw new Error(`Missing env ${key}`)
  return v
}
