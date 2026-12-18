/**
 * Cache local in-memory del fan-out blocks por usuario.
 *
 * Fuente: GET /internal/social/blocks/:user_id -> { blocked_or_blockers: string[] }.
 *
 * - TTL default 60s por entry.
 * - Refresca on-demand: la primera llamada por userId hace fetch; las siguientes
 *   dentro del TTL devuelven el valor cacheado.
 * - Si la fetch falla, retorna set vacio (fail-open hacia entrega para no
 *   silenciar chat del lobby por una caida del API; el block vuelve a aplicar
 *   al siguiente refresh).
 *
 * SW-05.2: invalidation push via Redis pub/sub `arena:social:events`:
 * - El SocialEventsSubscriber llama invalidate() ante block.created/removed.
 * - Ante caida del pub/sub, el subscriber marca la cache en bypass y toda
 *   lectura va directo al API con single-flight. El flag se limpia al volver
 *   a `connected` tras resync.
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
  private bypass = false

  constructor(private readonly config: BlocksCacheConfig) {
    this.fetchImpl = config.fetchImpl ?? fetch
  }

  async blocksOf(userId: string): Promise<ReadonlySet<string>> {
    const now = Date.now()
    if (!this.bypass) {
      const hit = this.cache.get(userId)
      if (hit && hit.expiresAtMs > now) return hit.set
    }

    // Single-flight: si ya hay un fetch en curso para este userId, esperarlo.
    // Se mantiene incluso en bypass, para no martillar al API con llamadas
    // concurrentes para el mismo usuario durante un resync.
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

  /**
   * Vacia toda la cache. Usado por el subscriber al reconectar tras una
   * caida del pub/sub: no sabemos que eventos se perdieron, reconstruimos
   * on-demand desde la fuente persistente (Laravel).
   */
  clear(): void {
    this.cache.clear()
  }

  /**
   * Activa el modo bypass: toda lectura ignora la cache y va al API. El
   * single-flight sigue activo para no amplificar carga. Usado mientras el
   * pub/sub esta en estado degraded o resyncing.
   */
  setBypass(value: boolean): void {
    this.bypass = value
  }

  isBypassing(): boolean {
    return this.bypass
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
