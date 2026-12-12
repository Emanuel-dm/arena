import { createHash, createHmac, randomBytes } from 'node:crypto'
import { readFileSync } from 'node:fs'
import type { ChatBatchMessage, ChatBatchPayload } from '@arena/game-protocol'

/**
 * Ring buffer + flush HMAC-firmado contra Laravel /internal/chat/batch.
 *
 * SW-04.1 §A: cada POST lleva headers X-Arena-{Kid, Timestamp, Nonce, Signature}.
 * Canonical = METHOD + "\n" + PATH + "\n" + TS + "\n" + NONCE + "\n" + HEX(SHA256(body))
 * Firma = HEX(HMAC-SHA-256(secret, canonical)) en lowercase.
 *
 * SW-04.1 §H: timestamps son unix segundos UTC; sent_at_ms del mensaje es
 * unix ms UTC (Date.now() por naturaleza).
 *
 * Diseño:
 *  - push() agrega mensajes al buffer. Si llega al cap, hace flush sincrono.
 *  - Timer periodico hace flush de lo que haya cada flushIntervalMs.
 *  - Flush: snapshot del buffer, limpia buffer, envia. Si falla con 5xx
 *    recuperable, Laravel libera el nonce y podemos reintentar con el mismo
 *    (rolling de 3 intentos en el mismo batch).
 */

export interface BatchSenderConfig {
  readonly apiUrl: string
  readonly path: string // typicamente '/internal/chat/batch'
  readonly kid: string
  readonly secretHex: string
  readonly flushIntervalMs: number
  readonly maxBatchSize: number
  readonly maxRetries: number
}

export interface BatchSenderStats {
  flushes: number
  lastFlushAtMs: number
  lastFlushSize: number
  lastStatus: number | null
  failures: number
}

export class BatchSender {
  private buffer: ChatBatchMessage[] = []
  private timer: ReturnType<typeof setInterval> | null = null
  public stats: BatchSenderStats = {
    flushes: 0,
    lastFlushAtMs: 0,
    lastFlushSize: 0,
    lastStatus: null,
    failures: 0,
  }

  constructor(
    private readonly config: BatchSenderConfig,
    private readonly fetchImpl: typeof fetch = fetch,
  ) {}

  static fromEnv(env: Record<string, string | undefined> = process.env): BatchSender {
    const apiUrl = env.ARENA_INTERNAL_API_URL ?? 'http://127.0.0.1:8000'
    const kid = env.ARENA_HMAC_ACTIVE_KID ?? 'k1'
    const keyPath = env.ARENA_HMAC_KEY_PATH
    if (!keyPath) throw new Error('ARENA_HMAC_KEY_PATH required')
    const secretHex = readFileSync(keyPath, 'utf8').trim()
    if (!/^[0-9a-f]{64}$/.test(secretHex)) {
      throw new Error('HMAC key must be 64 hex chars')
    }

    return new BatchSender({
      apiUrl,
      path: '/internal/chat/batch',
      kid,
      secretHex,
      flushIntervalMs: Number(env.ARENA_CHAT_FLUSH_MS ?? 5_000),
      maxBatchSize: Number(env.ARENA_CHAT_MAX_BATCH ?? 200),
      maxRetries: Number(env.ARENA_CHAT_MAX_RETRIES ?? 3),
    })
  }

  start(): void {
    if (this.timer) return
    this.timer = setInterval(() => void this.flush(), this.config.flushIntervalMs)
  }

  async stop(): Promise<void> {
    if (this.timer) clearInterval(this.timer)
    this.timer = null
    await this.flush()
  }

  push(message: ChatBatchMessage): void {
    this.buffer.push(message)
    if (this.buffer.length >= this.config.maxBatchSize) {
      void this.flush()
    }
  }

  async flush(): Promise<{ sent: number; status: number | null }> {
    if (this.buffer.length === 0) return { sent: 0, status: null }

    const snapshot = this.buffer.splice(0, this.buffer.length)
    const payload: ChatBatchPayload = { messages: snapshot }
    const body = JSON.stringify(payload)

    for (let attempt = 0; attempt < this.config.maxRetries; attempt++) {
      const nonce = randomBytes(16).toString('hex')
      const timestamp = String(Math.floor(Date.now() / 1000))
      const headers = this.signHeaders('POST', this.config.path, timestamp, nonce, body)

      let status = 0
      try {
        const res = await this.fetchImpl(this.config.apiUrl + this.config.path, {
          method: 'POST',
          headers: { ...headers, 'Content-Type': 'application/json' },
          body,
        })
        status = res.status
      } catch {
        status = 0
      }

      this.stats.flushes++
      this.stats.lastFlushAtMs = Date.now()
      this.stats.lastFlushSize = snapshot.length
      this.stats.lastStatus = status

      if (status >= 200 && status < 300) {
        return { sent: snapshot.length, status }
      }

      // 409 nonce_replay = problema de implementacion aqui (reusar nonce). No reintentar.
      // 4xx de validacion = no reintentar; descarta el batch.
      if (status >= 400 && status < 500) {
        this.stats.failures++
        return { sent: 0, status }
      }

      // 5xx o network error: reintentar.
      this.stats.failures++
      await new Promise((r) => setTimeout(r, 150 * (attempt + 1)))
    }

    // Tras agotar retries, volvemos a poner los mensajes al frente para no
    // perderlos. El proximo flush los intentara otra vez.
    this.buffer.unshift(...snapshot)
    return { sent: 0, status: this.stats.lastStatus }
  }

  /**
   * Construye los headers HMAC. Expuesto para tests.
   */
  signHeaders(
    method: string,
    path: string,
    timestamp: string,
    nonce: string,
    body: string,
  ): Record<string, string> {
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
