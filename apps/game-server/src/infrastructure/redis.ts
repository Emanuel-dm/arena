import Redis, { type RedisOptions } from 'ioredis'

/**
 * Cliente Redis singleton para THE ARENA.
 *
 * - Se conecta a la instancia compartida del VPS.
 * - Seleccion EXPLICITA de DB index (default 1) via env ARENA_REDIS_DB.
 * - Prefijo 'arena:' aplicado por ioredis `keyPrefix`. Todas las keys que
 *   usamos aqui se escriben SIN el prefijo; ioredis lo agrega automaticamente.
 * - NO exponemos helpers FLUSHDB/FLUSHALL desde la aplicacion: la DB se
 *   comparte con otros procesos del VPS.
 *
 * El aislamiento por DB index no es seguridad real contra otros clientes de
 * la misma instancia; es buena practica operacional. Considerar instancia
 * dedicada antes de produccion.
 */

export interface ArenaRedisConfig {
  host: string
  port: number
  db: number
  password?: string
}

export function createArenaRedis(config: ArenaRedisConfig): Redis {
  const opts: RedisOptions = {
    host: config.host,
    port: config.port,
    db: config.db,
    keyPrefix: 'arena:',
    enableReadyCheck: true,
    maxRetriesPerRequest: 3,
    lazyConnect: false,
  }
  if (config.password) {
    opts.password = config.password
  }

  return new Redis(opts)
}

export function redisFromEnv(env: Record<string, string | undefined> = process.env): Redis {
  const host = env.REDIS_HOST ?? '127.0.0.1'
  const port = Number(env.REDIS_PORT ?? '6379')
  const db = Number(env.REDIS_ARENA_DB ?? '1')

  return createArenaRedis({ host, port, db, password: env.REDIS_PASSWORD })
}

/**
 * Cliente dedicado a pub/sub. ioredis requiere conexion aparte para subscribers,
 * y recomienda maxRetriesPerRequest=null para que no aborte comandos durante
 * la ventana de reconexion. Mismo prefix y DB que `redisFromEnv`.
 */
export function redisSubscriberFromEnv(
  env: Record<string, string | undefined> = process.env,
): Redis {
  const host = env.REDIS_HOST ?? '127.0.0.1'
  const port = Number(env.REDIS_PORT ?? '6379')
  const db = Number(env.REDIS_ARENA_DB ?? '1')

  const opts: RedisOptions = {
    host,
    port,
    db,
    keyPrefix: 'arena:',
    enableReadyCheck: true,
    maxRetriesPerRequest: null,
    lazyConnect: false,
  }
  if (env.REDIS_PASSWORD) {
    opts.password = env.REDIS_PASSWORD
  }

  return new Redis(opts)
}
