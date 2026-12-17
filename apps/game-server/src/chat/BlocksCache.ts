/**
 * Cache local in-memory del fan-out blocks por usuario.
 *
 * Fuente: GET /internal/social/blocks/:user_id -> { blocked_or_blockers: string[] }.
 *
 * - TTL default 60s por entry.
 * - Refresca on-demand: la primera llamada por userId hace fetch; las siguientes
 *   dentro del TTL devuelven el valor cacheado.
 * - Si la fetch falla, retorna set vacio (fail-open hacia privacidad: el peer
 *   no recibe mensaje si no sabemos si bloquea? NO: mejor fail-open hacia
 *   entrega para no silenciar chat del lobby por una caida del API. El block
 *   sigue aplicando al siguiente refresh).
 *
 * Para v1 hay solo un Node, asi que la cache es consistente. SW-04.4 puede
 * añadir invalidation push via Redis pub/sub cuando haya multi-nodo.
 */

export interface BlocksCacheConfig {
  readonly apiBase: string
  readonly ttlMs: number
  readonly fetchImpl?: typeof fetch
}

interface Entry {
  set: ReadonlySet<string>
  expiresAtMs: number
}

export class BlocksCache {
  private readonly cache = new Map<string, Entry>()
  private readonly inflight = new Map<string, Promise<ReadonlySet<string>>>()
  private readonly fetchImpl: typeof fetch

  constructor(private readonly config: BlocksCacheConfig) {
    this.fetchImpl = config.fetchImpl ?? fetch
  }

  async blocksOf(userId: string): Promise<ReadonlySet<string>> {
    const now = Date.now()
    const hit = this.cache.get(userId)
    if (hit && hit.expiresAtMs > now) return hit.set

    // Single-flight: si ya hay un fetch en curso para este userId, esperarlo.
    const pending = this.inflight.get(userId)
    if (pending) return pending

    const promise = this.load(userId, now)
    this.inflight.set(userId, promise)
    try {
      return await promise
    } finally {
      this.inflight.delete(userId)
    }
  }

  invalidate(userId: string): void {
    this.cache.delete(userId)
  }

  private async load(userId: string, nowMs: number): Promise<ReadonlySet<string>> {
    try {
      const url = `${this.config.apiBase}/internal/social/blocks/${encodeURIComponent(userId)}`
      const res = await this.fetchImpl(url, { method: 'GET' })
      if (!res.ok) {
        return this.failOpen(userId, nowMs)
      }
      const payload = (await res.json()) as { blocked_or_blockers?: unknown }
      const arr = Array.isArray(payload.blocked_or_blockers) ? payload.blocked_or_blockers : []
      const ids = arr.filter((v): v is string => typeof v === 'string')
      const set: ReadonlySet<string> = new Set(ids)
      this.cache.set(userId, { set, expiresAtMs: nowMs + this.config.ttlMs })
      return set
    } catch {
      return this.failOpen(userId, nowMs)
    }
  }

  /**
   * Ante fallo del API, cacheamos un set vacio por un periodo corto (10% del TTL)
   * para no martillar al API caido y permitir que el chat siga fluyendo.
   */
  private failOpen(userId: string, nowMs: number): ReadonlySet<string> {
    const set: ReadonlySet<string> = new Set()
    this.cache.set(userId, { set, expiresAtMs: nowMs + Math.max(1_000, this.config.ttlMs * 0.1) })
    return set
  }
}
