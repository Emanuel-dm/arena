import type { Client } from '@colyseus/core'

/**
 * Byte 0 de los paquetes Colyseus wire. Constantes estables del enum
 * Protocol en @colyseus/core 0.16 (ver node_modules/@colyseus/core/build/
 * Protocol.js). No importamos Protocol directamente porque el ESM wrapper
 * de Colyseus no se resuelve en vitest; en compilación TS las referencias
 * se validan porque este módulo no depende del enum, solo de valores wire.
 */
export const PROTOCOL_JOIN_ROOM = 10
export const PROTOCOL_ROOM_DATA = 13
export const PROTOCOL_ROOM_STATE = 14
export const PROTOCOL_ROOM_STATE_PATCH = 15

/**
 * SW-05.3 — Cierra el gap de exposición de state patches durante la ventana
 * de reautorización post-reconexión en Colyseus 0.16.
 *
 * Contexto:
 *   Colyseus publica state patches llamando a `client.raw(bytes)` a través
 *   del serializer (`SchemaSerializer.applyPatches`) y para el handshake
 *   JOIN_ROOM + full state al resolver `_onJoin`. El serializer sólo omite
 *   clientes cuyo `state !== JOINED`, lo cual NO cubre nuestra ventana de
 *   reauth (el cliente queda en JOINING o pasa a JOINED antes de que
 *   Laravel responda).
 *
 * Mecanismo:
 *   Reemplaza `client.raw` por un wrapper que filtra por el primer byte
 *   del payload (el tipo Protocol). Bloquea ROOM_STATE y ROOM_STATE_PATCH
 *   hacia el cliente mientras la reauth está pendiente. Deja pasar el resto
 *   (JOIN_ROOM handshake, ROOM_DATA, ERROR) para que el protocolo siga
 *   funcionando (p.ej. para enviar `unauthorized_now` + close).
 *
 * Al cerrar:
 *   - Si la reauth aprueba: llamador invoca `uninstall()` y luego
 *     `room.sendFullState(client)` para que el cliente reciba el estado
 *     completo actual (recuperación idempotente).
 *   - Si deniega: llamador cierra la sesión; el gate queda activo hasta
 *     que el socket se cierre (no se restaura).
 *
 * El gate es idempotente: si `client.raw` cambia por otro camino antes de
 * uninstall, no sobrescribe esa referencia.
 */

type RawFn = Client['raw']

const BLOCKED_BYTES = new Set<number>([PROTOCOL_ROOM_STATE, PROTOCOL_ROOM_STATE_PATCH])

export function installReauthGate(client: Client): () => void {
  // Guardar la REFERENCIA original sin re-bindear, para que uninstall la
  // restaure idéntica. En producción, el método vive en el prototype de
  // WebSocketClient y usa `this.ref`; invocarlo con .call(client, ...)
  // preserva `this`.
  const originalRaw = client.raw

  const gatedRaw: RawFn = (data, options, cb) => {
    if (data.length > 0 && BLOCKED_BYTES.has(data[0]!)) {
      if (typeof cb === 'function') cb()
      return
    }
    originalRaw.call(client, data, options, cb)
  }

  client.raw = gatedRaw

  return function uninstall(): void {
    if (client.raw === gatedRaw) {
      client.raw = originalRaw
    }
  }
}

/** Testing helper: expone las constantes bloqueadas. */
export const __REAUTH_GATE_BLOCKED_BYTES__ = BLOCKED_BYTES
