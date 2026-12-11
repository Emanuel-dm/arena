import type Redis from 'ioredis'
import { AuthError, type JwtVerifier, type AuthedUser } from '../auth/jwt'
import { consumeTicket } from '../auth/ticket'

/**
 * Logica de autorizacion de salas, independiente de Colyseus.
 *
 * Esta pieza es la que importa auditar: el JWT debe ser valido, y para
 * salas privadas ademas debe haber un ticket emitido por Laravel, vivo,
 * bound al usuario, y se consume atomicamente (single-use).
 */

export interface AuthorizeOptions {
  token?: string
  ticket?: string
}

export class RoomAuthorizer {
  constructor(
    private readonly verifier: JwtVerifier,
    private readonly redis: Redis,
  ) {}

  /**
   * Para el Lobby. No requiere ticket — basta con un JWT valido.
   */
  async authorizeLobby(opts: AuthorizeOptions): Promise<AuthedUser> {
    return this.verify(opts.token ?? '')
  }

  /**
   * Para salas privadas. Requiere JWT + ticket consumido con exito.
   * Lanza Error('missing_ticket') o Error('invalid_or_consumed_ticket').
   */
  async authorizeRoom(roomSlug: string, opts: AuthorizeOptions): Promise<AuthedUser> {
    const auth = await this.verify(opts.token ?? '')

    const ticket = opts.ticket ?? ''
    if (!ticket) {
      throw new Error('missing_ticket')
    }

    const ok = await consumeTicket(this.redis, `room:${roomSlug}`, ticket, auth.sub)
    if (!ok) {
      throw new Error('invalid_or_consumed_ticket')
    }

    return auth
  }

  private async verify(token: string): Promise<AuthedUser> {
    try {
      return await this.verifier.verify(token)
    } catch (err) {
      const code = err instanceof AuthError ? err.code : 'invalid_token'
      throw new Error(code)
    }
  }
}
