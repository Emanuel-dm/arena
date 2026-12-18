import type Redis from 'ioredis'
import type { BlocksCache } from './BlocksCache'

/**
 * Suscriptor al canal `arena:social:events` (Redis pub/sub).
 *
 * SW-05.2. Alcance: eventos block.created / block.removed. Otros tipos
 * (friendship.*, user.banned, user.muted) llegan en sus propias fases.
 *
 * Modelo de confianza:
 *  - Redis Pub/Sub NO es durable. Un evento publicado mientras el subscriber
 *    esta desconectado se pierde sin reintento.
 *  - INCR y PUBLISH en el publisher son dos round-trips distintos: saltos
 *    de seq ante crashes son esperables y no son inconsistencia.
 *  - La durabilidad se obtiene reconstruyendo desde Postgres (el endpoint
 *    interno /internal/social/blocks/:user_id) al reconectar.
 *
 * Estado:
 *  - connected:  recibiendo eventos; la cache sirve normalmente.
 *  - degraded:   socket caido; la cache entra en bypass hasta reconnectar.
 *  - resyncing:  reconectado; la cache fue vaciada y toda lectura va al API.
 *                Pasa a connected cuando se completa el primer ciclo sin
 *                error (primer evento recibido o timeout de estabilizacion).
 *
 * Mientras state != connected la cache ignora sus entradas previas y toda
 * lectura resuelve contra Laravel con single-flight.
 *
 * Idempotencia por par ordenado: las cache invalidations son no-op si no
 * habia entrada. Ignorar saltos de seq es seguro por eso.
 */

export type SubscriberState = 'connected' | 'degraded' | 'resyncing'

/**
 * Nombre literal del canal en el cable. Laravel (phpredis con OPT_PREFIX
 * 'arena:') prefixea sus publishes al publicar en 'social:events'. ioredis,
 * en cambio, NO aplica keyPrefix a SUBSCRIBE/PUBLISH (verificado contra
 * PUBSUB CHANNELS en el servidor), por lo que el subscriber Node debe pasar
 * el nombre literal completo.
 */
export const SOCIAL_EVENTS_CHANNEL = 'arena:social:events'

/** Tiempo tras `ready` que esperamos un primer evento antes de declarar `connected`. */
const RESYNC_STABLE_MS = 500

export interface SocialEventsLogger {
  info(msg: unknown): void
  warn(msg: unknown): void
  error(msg: unknown): void
}

export interface SocialEventsSubscriberDeps {
  /**
   * Suscriptor dedicado. ioredis exige una conexion separada para pub/sub.
   * Nota: ioredis NO aplica keyPrefix a SUBSCRIBE/PUBLISH, por eso se pasa
   * el nombre literal `arena:social:events` (SOCIAL_EVENTS_CHANNEL) en el
   * subscribe. phpredis desde Laravel si lo prefixea, con lo cual ambos
   * lados terminan en el mismo canal en el cable.
   */
  readonly subscriber: Redis
  readonly blocksCache: BlocksCache
  readonly logger?: SocialEventsLogger
  /** Para tests deterministicos. */
  readonly nowMs?: () => number
}

interface BlockEvent {
  v: number
  event_id: string
  type: 'block.created' | 'block.removed'
  seq: number
  occurred_at: string
  blocker_id: string
  blocked_id: string
}

export class SocialEventsSubscriber {
  private state: SubscriberState = 'degraded'
  private resyncTimer?: ReturnType<typeof setTimeout>
  private readonly logger: SocialEventsLogger
  // Highest seq applied per ordered pair for last-write-wins against
  // out-of-order arrivals. Keyed by `${blocker}:${blocked}`.
  private readonly lastSeqByPair = new Map<string, number>()

  constructor(private readonly deps: SocialEventsSubscriberDeps) {
    this.logger = deps.logger ?? console
    this.deps.blocksCache.setBypass(true)
  }

  async start(): Promise<void> {
    const sub = this.deps.subscriber

    sub.on('message', (_channel, raw) => this.onMessage(raw))

    sub.on('ready', () => this.onReady())

    // 'end' is emitted when ioredis gives up reconnecting (manual quit) or
    // when the socket is torn down. 'reconnecting' fires during back-off.
    sub.on('reconnecting', () => this.enterDegraded('reconnecting'))
    sub.on('end', () => this.enterDegraded('end'))
    sub.on('error', (err: Error) => {
      this.logger.warn(
        JSON.stringify({ event: 'social.pubsub.error', reason: err.message }),
      )
    })

    // ioredis NO aplica keyPrefix a SUBSCRIBE/PUBLISH; usamos el nombre
    // literal completo en el cable.
    await sub.subscribe(SOCIAL_EVENTS_CHANNEL)

    // ioredis only emits 'ready' at (re)connect; if the client was already
    // ready when we attached the listener we would miss the initial
    // transition. Fire the onReady path explicitly after the first
    // successful subscribe so the state machine starts in `resyncing` and
    // settles into `connected` after the stability window.
    this.onReady()
  }

  async stop(): Promise<void> {
    if (this.resyncTimer) clearTimeout(this.resyncTimer)
    try {
      await this.deps.subscriber.unsubscribe(SOCIAL_EVENTS_CHANNEL)
    } catch {
      /* ignore: socket may already be down */
    }
  }

  getState(): SubscriberState {
    return this.state
  }

  // ---------- internals ----------

  private onReady(): void {
    // Just reconnected (or first connection). We cannot trust anything that
    // might have been in-flight during the degradation window: clear caches
    // and force every lookup to go to Laravel via single-flight.
    this.deps.blocksCache.clear()
    this.deps.blocksCache.setBypass(true)
    this.state = 'resyncing'
    this.logger.info(JSON.stringify({ event: 'social.pubsub.resyncing' }))

    if (this.resyncTimer) clearTimeout(this.resyncTimer)
    // The RFC says we pass to 'connected' on the first successful event or
    // heartbeat. Since block events are sparse we also arm a short stability
    // timer so `connected` is reachable in quiet periods.
    this.resyncTimer = setTimeout(() => this.enterConnected('timer'), RESYNC_STABLE_MS)
  }

  private enterConnected(reason: string): void {
    if (this.state === 'connected') return
    if (this.resyncTimer) {
      clearTimeout(this.resyncTimer)
      this.resyncTimer = undefined
    }
    this.state = 'connected'
    this.deps.blocksCache.setBypass(false)
    this.logger.info(JSON.stringify({ event: 'social.pubsub.connected', reason }))
  }

  private enterDegraded(reason: string): void {
    if (this.state === 'degraded') return
    if (this.resyncTimer) {
      clearTimeout(this.resyncTimer)
      this.resyncTimer = undefined
    }
    this.state = 'degraded'
    this.deps.blocksCache.setBypass(true)
    this.logger.warn(JSON.stringify({ event: 'social.pubsub.degraded', reason }))
  }

  private onMessage(raw: string): void {
    const ev = this.parse(raw)
    if (!ev) return

    const pair = `${ev.blocker_id}:${ev.blocked_id}`
    const last = this.lastSeqByPair.get(pair) ?? 0
    if (ev.seq <= last) {
      // Out-of-order o duplicado. Idempotente: nada que hacer.
      return
    }
    this.lastSeqByPair.set(pair, ev.seq)

    // El invalidar por userId cubre ambos lados del par ordenado: tanto el
    // bloqueador como el bloqueado forman parte de `blocked_or_blockers` del
    // peer, asi que invalidamos los dos para que el siguiente lookup refetche.
    this.deps.blocksCache.invalidate(ev.blocker_id)
    this.deps.blocksCache.invalidate(ev.blocked_id)

    // Un evento aplicado con exito es evidencia de que el canal esta sano.
    if (this.state === 'resyncing') this.enterConnected('first-event')
  }

  private parse(raw: string): BlockEvent | null {
    try {
      const parsed = JSON.parse(raw) as Partial<BlockEvent>
      if (
        parsed.v !== 1 ||
        typeof parsed.event_id !== 'string' ||
        typeof parsed.seq !== 'number' ||
        typeof parsed.blocker_id !== 'string' ||
        typeof parsed.blocked_id !== 'string' ||
        (parsed.type !== 'block.created' && parsed.type !== 'block.removed')
      ) {
        this.logger.warn(JSON.stringify({ event: 'social.pubsub.rejected', reason: 'schema' }))
        return null
      }
      return parsed as BlockEvent
    } catch {
      this.logger.warn(JSON.stringify({ event: 'social.pubsub.rejected', reason: 'json' }))
      return null
    }
  }
}
