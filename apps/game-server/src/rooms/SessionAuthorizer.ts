import type { HmacSigner } from '../security/HmacSigner'

/**
 * SW-05.3 §A: cliente HMAC de `/internal/rooms/authorize`.
 *
 * Node llama este authorizer cuando una sesión Colyseus reconecta dentro
 * de la ventana de `allowReconnection(15)` para re-evaluar la política de
 * acceso en Laravel (identity + membership + room state).
 *
 * Contrato (owner-approved):
 *   POST /internal/rooms/authorize
 *   200 + { authorized: boolean, reason: 'ok'|'banned'|'suspended'|'not_a_member'|'room_closed' }
 *   401/400/500: tratados como denegación por el llamador.
 *
 * Fail-closed: cualquier error de transporte, status no-200, body inválido,
 * o payload que no cumpla el contrato → { authorized: false, reason:
 * 'transport_error' | 'bad_response' }. Nunca restaurar la sesión bajo
 * fallo de comunicación.
 *
 * Identity: el `userId` viene del JWT ya validado por Node, NUNCA del payload
 * del cliente. Esta clase no conoce JWT; recibe el userId ya resuelto.
 */
export type AuthorizeReason =
  | 'ok'
  | 'banned'
  | 'suspended'
  | 'not_a_member'
  | 'room_closed'
  | 'transport_error'
  | 'bad_response'

export interface AuthorizeResult {
  readonly authorized: boolean
  readonly reason: AuthorizeReason
}

export interface SessionAuthorizerConfig {
  readonly apiUrl: string
  readonly path: string // typically '/internal/rooms/authorize'
  readonly timeoutMs: number
}

export interface SessionAuthorizerLogger {
  warn(obj: Record<string, unknown>, msg?: string): void
  error(obj: Record<string, unknown>, msg?: string): void
}

const VALID_SERVER_REASONS = new Set<AuthorizeReason>([
  'ok',
  'banned',
  'suspended',
  'not_a_member',
  'room_closed',
])

export class SessionAuthorizer {
  constructor(
    private readonly signer: HmacSigner,
    private readonly config: SessionAuthorizerConfig,
    private readonly log: SessionAuthorizerLogger,
    private readonly fetchImpl: typeof fetch = fetch,
  ) {}

  /**
   * @param userId identidad validada por Node (del JWT), no del cliente.
   */
  async authorizeRoom(
    userId: string,
    roomSlug: string,
    roomId: string,
  ): Promise<AuthorizeResult> {
    const body = JSON.stringify({ user_id: userId, room_slug: roomSlug, room_id: roomId })
    const headers = this.signer.sign('POST', this.config.path, body)

    const controller = new AbortController()
    const timer = setTimeout(() => controller.abort(), this.config.timeoutMs)

    let status = 0
    let raw: unknown = null
    try {
      const res = await this.fetchImpl(this.config.apiUrl + this.config.path, {
        method: 'POST',
        headers: { ...headers, 'Content-Type': 'application/json' },
        body,
        signal: controller.signal,
      })
      status = res.status
      try {
        raw = await res.json()
      } catch {
        raw = null
      }
    } catch (err) {
      this.log.warn(
        { err: String(err), userId, roomSlug, roomId },
        'session.authorize.transport_failed',
      )
      return { authorized: false, reason: 'transport_error' }
    } finally {
      clearTimeout(timer)
    }

    if (status !== 200) {
      this.log.warn(
        { status, userId, roomSlug, roomId },
        'session.authorize.non_200',
      )
      return { authorized: false, reason: 'transport_error' }
    }

    if (!this.isValidResponse(raw)) {
      this.log.error({ userId, roomSlug, roomId }, 'session.authorize.bad_response')
      return { authorized: false, reason: 'bad_response' }
    }

    return { authorized: raw.authorized, reason: raw.reason }
  }

  private isValidResponse(
    raw: unknown,
  ): raw is { authorized: boolean; reason: AuthorizeReason } {
    if (typeof raw !== 'object' || raw === null) return false
    const r = raw as Record<string, unknown>
    if (typeof r.authorized !== 'boolean') return false
    if (typeof r.reason !== 'string') return false
    if (!VALID_SERVER_REASONS.has(r.reason as AuthorizeReason)) return false
    // Si authorized=true, reason debe ser 'ok'; si false, no debe ser 'ok'.
    if (r.authorized && r.reason !== 'ok') return false
    if (!r.authorized && r.reason === 'ok') return false
    return true
  }
}
