import { describe, it, expect } from 'vitest'
import { spawnSync } from 'node:child_process'
import { existsSync } from 'node:fs'
import { resolve } from 'node:path'

/*
 * SW-05.3 Fase 3 — wrapper vitest de los escenarios de reconexión.
 *
 * Cada escenario se ejecuta en un proceso aparte invocando el harness CJS
 * compilado. Vitest no puede cargar @colyseus/core en ESM directo (igual
 * limitación que lobby-ws.test.ts). El exit code del proceso determina el
 * veredicto: 0 = pass, 1 = assert fail, 2 = Protocol compat mismatch.
 */

const GAME_SERVER_DIR = resolve(__dirname, '../..')
const HARNESS_JS = resolve(
  GAME_SERVER_DIR,
  'dist/tests-integration/tests/integration/reauth-flow-harness.js',
)

function runScenario(name: string): { status: number; stdout: string; stderr: string } {
  const result = spawnSync('node', [HARNESS_JS, name], {
    encoding: 'utf8',
    timeout: 30_000,
    cwd: GAME_SERVER_DIR,
    env: {
      ...process.env,
      NODE_ENV: 'test',
    },
  })
  return {
    status: typeof result.status === 'number' ? result.status : -1,
    stdout: result.stdout ?? '',
    stderr: result.stderr ?? '',
  }
}

describe('SW-05.3 reauth flow integration (spawned harness)', () => {
  it('requires the harness to be pre-built (pnpm build:integration)', () => {
    if (!existsSync(HARNESS_JS)) {
      console.warn(
        `[integration] harness no compilado en ${HARNESS_JS}. Correr 'pnpm --filter @arena/game-server build:integration' antes.`,
      )
    }
    expect(existsSync(HARNESS_JS)).toBe(true)
  })

  it.each([
    'happy-reconnect',
    'denied-banned',
    'denied-suspended',
    'denied-not-a-member',
    'denied-transport-error',
    'expired-no-reconnect',
    'observer-sensitivity',
  ])(
    'scenario: %s',
    (scenario) => {
      const { status, stdout, stderr } = runScenario(scenario)
      if (status !== 0) {
        console.error(`[scenario ${scenario}] stdout:\n${stdout}\nstderr:\n${stderr}`)
      }
      expect(status).toBe(0)
      expect(stdout).toContain(`PASS: ${scenario}`)
    },
    30_000,
  )
})
