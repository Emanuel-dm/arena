import { describe, it, expect } from 'vitest'
import { spawnSync } from 'node:child_process'
import { existsSync } from 'node:fs'
import { resolve } from 'node:path'

/*
 * Real WebSocket integration test.
 *
 * El escenario completo vive en `tests/integration/harness.ts`:
 * arranca un ColyseusServer real + un cliente colyseus.js, ejecuta
 * handshake con JWT, send('move'), verifica sync bidireccional entre
 * dos clientes y leave.
 *
 * Vitest no puede cargar el ESM wrapper de Colyseus 0.16 directamente, por lo
 * que compilamos el harness a CJS y lo corremos como child process. Exit
 * code 0 = todos los escenarios pasaron.
 */

const GAME_SERVER_DIR = resolve(__dirname, '../..')
const HARNESS_JS = resolve(GAME_SERVER_DIR, 'dist/tests-integration/tests/integration/harness.js')

describe('Lobby WS integration (spawned harness)', () => {
  it('requires the harness to be pre-built (pnpm build:integration)', () => {
    if (!existsSync(HARNESS_JS)) {
      // No marcamos fail aqui: en CI corremos build:integration antes del test.
      // En local el developer debe correrlo una vez.
      console.warn(
        `[integration] harness no compilado en ${HARNESS_JS}. Correr 'pnpm --filter @arena/game-server build:integration' antes.`,
      )
    }
    expect(existsSync(HARNESS_JS)).toBe(true)
  })

  it('runs the full WS scenario end-to-end', () => {
    const result = spawnSync('node', [HARNESS_JS], {
      encoding: 'utf8',
      timeout: 30_000,
      cwd: GAME_SERVER_DIR,
      env: {
        ...process.env,
        NODE_ENV: 'test',
      },
    })

    if (result.status !== 0) {
      console.error('--- harness stdout ---')
      console.error(result.stdout)
      console.error('--- harness stderr ---')
      console.error(result.stderr)
    }

    expect(result.status).toBe(0)
    expect(result.stdout).toContain('[harness] PASS')
  }, 35_000)
})
