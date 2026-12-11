import type Redis from 'ioredis'

/**
 * Consumo atomico del ticket de autorizacion emitido por Laravel.
 *
 * Contrato con Laravel:
 * - Clave: `ws:ticket:{roomScope}:{ticket}` (prefijo 'arena:' ya aplicado por keyPrefix).
 * - Valor: user_id del dueno del ticket.
 * - TTL: 60s por defecto.
 * - Single-use: consumimos con GETDEL (Redis 6.2+), atomico read+delete.
 */

export async function consumeTicket(
  redis: Redis,
  roomScope: string,
  ticket: string,
  expectedUserId: string,
): Promise<boolean> {
  const key = `ws:ticket:${roomScope}:${ticket}`
  // GETDEL devuelve el valor previo y borra la clave en un comando.
  const value = await redis.getdel(key)
  if (value === null) {
    return false
  }

  return value === expectedUserId
}
