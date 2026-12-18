import { createHash, createHmac, randomBytes } from 'node:crypto'
import { readFileSync } from 'node:fs'

/**
 * Firma HMAC-SHA-256 compartida para endpoints internos Laravel.
 *
 * Canonical = METHOD + "\n" + PATH + "\n" + TS + "\n" + NONCE + "\n" + HEX(SHA256(body))
 * Signature = HEX(HMAC-SHA-256(secretHex, canonical)) lowercase.
 *
 * PATH incluye query string si existe (en el orden ya normalizado por Symfony).
 */
export interface HmacSignerConfig {
  readonly kid: string
  readonly secretHex: string
}

export interface SignedHeaders {
  'X-Arena-Kid': string
  'X-Arena-Timestamp': string
  'X-Arena-Nonce': string
  'X-Arena-Signature': string
}

export class HmacSigner {
  constructor(private readonly config: HmacSignerConfig) {
    if (!/^[0-9a-f]{64}$/.test(config.secretHex)) {
      throw new Error('HMAC secret must be 64 hex chars')
    }
  }

  static fromEnv(env: Record<string, string | undefined> = process.env): HmacSigner {
    const kid = env.ARENA_HMAC_ACTIVE_KID ?? 'k1'
    const keyPath = env.ARENA_HMAC_KEY_PATH
    if (!keyPath) throw new Error('ARENA_HMAC_KEY_PATH required')
    const secretHex = readFileSync(keyPath, 'utf8').trim()

    return new HmacSigner({ kid, secretHex })
  }

  sign(method: string, path: string, body: string): SignedHeaders {
    const nonce = randomBytes(16).toString('hex')
    const timestamp = String(Math.floor(Date.now() / 1000))

    return this.signWith(method, path, timestamp, nonce, body)
  }

  /** Expuesto para tests reproducibles. */
  signWith(
    method: string,
    path: string,
    timestamp: string,
    nonce: string,
    body: string,
  ): SignedHeaders {
    const bodyHash = createHash('sha256').update(body).digest('hex')
    const canonical = `${method.toUpperCase()}\n${path}\n${timestamp}\n${nonce}\n${bodyHash}`
    const signature = createHmac('sha256', this.config.secretHex).update(canonical).digest('hex')

    return {
      'X-Arena-Kid': this.config.kid,
      'X-Arena-Timestamp': timestamp,
      'X-Arena-Nonce': nonce,
      'X-Arena-Signature': signature,
    }
  }
}
