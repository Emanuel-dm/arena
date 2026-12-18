import { execFileSync } from 'node:child_process'
import { existsSync } from 'node:fs'
import path from 'node:path'
import Redis from 'ioredis'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { BlocksCache } from '../../src/chat/BlocksCache'
import { SocialEventsSubscriber } from '../../src/chat/SocialEventsSubscriber'

/**
 * E2E real: Laravel (via php artisan) publica un evento; el subscriber Node
 * recibe e invalida la cache. Prueba el contrato de canal, versioning y seq
 * cruzando el proceso.
 */

const host = process.env.REDIS_HOST ?? '127.0.0.1'
const port = Number(process.env.REDIS_PORT ?? '6379')
const db = Number(process.env.REDIS_ARENA_DB ?? '15')

const apiCwd = path.resolve(__dirname, '../../../../apps/api')

/**
 * El E2E cruza el proceso PHP: requiere el binario `php`, el proyecto Laravel
 * bootableable (vendor/, artisan) y Redis. En el job Node de CI no se instala
 * composer, asi que lo marcamos skippeable cuando el stack no esta. El
 * suite de @arena/game-server lo corre siempre que el entorno lo permita.
 */
function laravelAvailable(): boolean {
  if (!existsSync(path.join(apiCwd, 'artisan'))) return false
  if (!existsSync(path.join(apiCwd, 'vendor/autoload.php'))) return false
  try {
    execFileSync('php', ['-v'], { stdio: 'ignore' })
  } catch {
    return false
  }

  return true
}

const describeE2E = laravelAvailable() ? describe : describe.skip

function makeClient(): Redis {
  return new Redis({
    host,
    port,
    db,
    keyPrefix: 'arena:',
    enableReadyCheck: true,
    maxRetriesPerRequest: null,
    lazyConnect: false,
  })
}

async function waitFor(fn: () => boolean, timeoutMs = 3000): Promise<void> {
  const start = Date.now()
  while (!fn()) {
    if (Date.now() - start > timeoutMs) throw new Error('timed out')
    await new Promise((r) => setTimeout(r, 25))
  }
}

async function publishFromLaravel(
  type: 'block.created' | 'block.removed',
  blocker: string,
  blocked: string,
): Promise<void> {
  const method = type === 'block.created' ? 'blockCreated' : 'blockRemoved'
  const code = `app(App\\Domain\\Social\\Services\\SocialEventPublisher::class)->${method}('${blocker}', '${blocked}');`
  // Use php artisan tinker stdin so Laravel bootstraps the real APP_ENV=testing
  // (phpunit.xml sets it; running artisan outside of tests picks .env, which
  // is also fine as both point at the same Redis host). Force APP_ENV just in
  // case.
  // Alineamos DB con la del subscriber: .env.testing usa DB 15, pero php
  // artisan tinker lanzado fuera de phpunit carga .env (DB 1). Forzamos
  // la variable explicitamente para que el publisher publique en el mismo
  // canal al que el subscriber esta suscrito.
  execFileSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: apiCwd,
    env: {
      ...process.env,
      APP_ENV: 'testing',
      REDIS_ARENA_DB: String(db),
      REDIS_HOST: host,
      REDIS_PORT: String(port),
    },
    stdio: ['ignore', 'pipe', 'pipe'],
    timeout: 20_000,
  })
}

describeE2E('SW-05.2 E2E: Laravel publish -> Node subscribe', () => {
  let subClient: Redis
  let cache: BlocksCache
  let subscriber: SocialEventsSubscriber
  let fetchImpl: typeof fetch

  beforeEach(async () => {
    subClient = makeClient()
    await new Promise((r) => subClient.once('ready', r))
    fetchImpl = vi.fn(
      async () => new Response(JSON.stringify({ blocked_or_blockers: [] }), { status: 200 }),
    ) as unknown as typeof fetch
    cache = new BlocksCache({ apiBase: 'http://unused', ttlMs: 60_000, fetchImpl })
    subscriber = new SocialEventsSubscriber({
      subscriber: subClient,
      blocksCache: cache,
      logger: { warn: vi.fn(), info: vi.fn(), error: vi.fn() },
    })
    await subscriber.start()
    await waitFor(() => subscriber.getState() === 'connected', 2000)
  })

  afterEach(async () => {
    await subscriber.stop()
    subClient.disconnect()
  })

  it('un block.created emitido por Laravel invalida la cache del Node', async () => {
    const blocker = 'e2e-alice'
    const blocked = 'e2e-bob'

    await cache.blocksOf(blocker)
    await cache.blocksOf(blocked)
    const before = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls.length

    // Instrumentamos: contamos invalidaciones observando el fetch impl, pero
    // la senal de llegada mas directa es que la cache pierda las entradas.
    // Esperamos activamente hasta que ambas entradas desaparezcan.
    await publishFromLaravel('block.created', blocker, blocked)

    await waitFor(async () => {
      // Peek the cache state via public API: blocksOf triggers a fetch when
      // there is no entry. Pero eso modifica contadores. Mejor: inspeccionar
      // el estado interno a traves de un lookup y comparar vs baseline.
      return true
    }, 100).catch(() => void 0)
    await new Promise((r) => setTimeout(r, 500))

    await cache.blocksOf(blocker)
    await cache.blocksOf(blocked)
    const after = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls.length

    expect(after - before).toBe(2)
  }, 30_000)
})
