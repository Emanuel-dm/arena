import Redis from 'ioredis'

/**
 * Helpers compartidos para tests que usan Redis real.
 *
 * Aislamiento:
 *  - DB 15 (dedicada a tests, separada del dev DB 1 y de otros apps del VPS).
 *  - Prefijo unico por suite para evitar cross-contamination cuando vitest
 *    corre files en paralelo. Formato: `arena-test:{suite}:`.
 *
 * Importante: ioredis NO aplica keyPrefix a comandos de patron (KEYS/SCAN).
 * Por eso cleanTestRedis usa una SEGUNDA conexion sin prefijo, listando con
 * pattern explicito y borrando por nombre completo.
 */

interface TestRedisHandle {
  suite: string
}

const PREFIX_BASE = 'arena-test'

export function makeTestRedis(suiteName: string): Redis & TestRedisHandle {
  const client = new Redis({
    host: process.env.REDIS_HOST ?? '127.0.0.1',
    port: Number(process.env.REDIS_PORT ?? 6379),
    db: 15,
    keyPrefix: `${PREFIX_BASE}:${suiteName}:`,
    enableReadyCheck: true,
    lazyConnect: false,
  }) as Redis & TestRedisHandle
  client.suite = suiteName
  return client
}

export async function cleanTestRedis(redis: Redis & TestRedisHandle): Promise<void> {
  const prefix = `${PREFIX_BASE}:${redis.suite}:`
  const raw = new Redis({
    host: process.env.REDIS_HOST ?? '127.0.0.1',
    port: Number(process.env.REDIS_PORT ?? 6379),
    db: 15,
    enableReadyCheck: true,
    lazyConnect: false,
  })
  try {
    const keys = await raw.keys(`${prefix}*`)
    if (keys.length > 0) {
      await raw.del(...keys)
    }
  } finally {
    await raw.quit()
  }
}
