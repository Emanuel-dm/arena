/*
 * Side-effect module: wraps globalThis.WebSocket BEFORE colyseus.js loads.
 *
 * colyseus.js captures `var WebSocket = globalThis.WebSocket || browser` at
 * module load (see colyseus.js dist line ~5234), so any monkey-patch after
 * that import is ineffective. This file must be imported FIRST in the
 * harness, before `import ... from 'colyseus.js'`, so that the wrapper is
 * already installed when colyseus.js captures the reference.
 *
 * At runtime, callers switch observation on/off via setWsObserver() with a
 * fresh { log, pending } state. When the state is null, the wrapper is a
 * transparent passthrough.
 */

export interface FrameRecord {
  atMs: number
  byte0: number
  length: number
  /** Copia de los bytes del frame, para inspeccionar payloads (ej: nombre de
   * mensaje ROOM_DATA o la razón embebida). Se guarda una copia porque el
   * buffer original puede reutilizarse por el runtime tras el handler. */
  bytes: Uint8Array
}

export interface WsObserverState {
  log: FrameRecord[]
  pending: Set<Promise<void>>
}

let _state: WsObserverState | null = null

export function setWsObserver(state: WsObserverState | null): void {
  _state = state
}

async function toBytes(data: unknown): Promise<Uint8Array | null> {
  if (data == null) return null
  if (data instanceof ArrayBuffer) return new Uint8Array(data)
  if (ArrayBuffer.isView(data)) return new Uint8Array(data.buffer, data.byteOffset, data.byteLength)
  if (typeof (data as { arrayBuffer?: unknown }).arrayBuffer === 'function') {
    const ab = await (data as { arrayBuffer: () => Promise<ArrayBuffer> }).arrayBuffer()
    return new Uint8Array(ab)
  }
  return null
}

type WsCtor = new (...args: unknown[]) => {
  binaryType: string
  addEventListener(event: 'message', listener: (ev: { data: unknown }) => void): void
}

const g = globalThis as unknown as { WebSocket: WsCtor }
const Original: WsCtor = g.WebSocket

function Observed(this: unknown, ...args: unknown[]): unknown {
  const inst = new Original(...args)
  const st = _state
  if (st) {
    try {
      inst.binaryType = 'arraybuffer'
    } catch {
      /* some impls freeze binaryType after first frame */
    }
    inst.addEventListener('message', (ev: { data: unknown }) => {
      const atMs = Date.now()
      const p = toBytes(ev.data)
        .then((bytes) => {
          if (bytes && bytes.length > 0) {
            // Copia defensiva: el runtime puede reusar el buffer subyacente.
            const copy = new Uint8Array(bytes.length)
            copy.set(bytes)
            st.log.push({ atMs, byte0: bytes[0]!, length: bytes.length, bytes: copy })
          }
        })
        .finally(() => {
          st.pending.delete(p)
        })
      st.pending.add(p)
    })
  }
  return inst
}
;(Observed as unknown as { prototype: unknown }).prototype = (
  Original as unknown as { prototype: unknown }
).prototype

// Replicar propiedades estáticas de la clase WebSocket. colyseus.js lee
// `WebSocket.OPEN` sobre la referencia capturada (dist línea 5258); sin esto,
// `Observed.OPEN` sería undefined y las comprobaciones `isOpen` del cliente
// fallarían. Se copian las cuatro constantes del protocolo WebSocket y
// cualquier otra propiedad enumerable que la implementación exponga.
for (const key of Object.getOwnPropertyNames(Original)) {
  if (key === 'length' || key === 'name' || key === 'prototype') continue
  const desc = Object.getOwnPropertyDescriptor(Original, key)
  if (desc) Object.defineProperty(Observed, key, desc)
}
// Fallback defensivo por si el runtime no expone las constantes como own
// properties (algunas impls las declaran sólo en el prototype del instance).
for (const [name, value] of [
  ['CONNECTING', 0],
  ['OPEN', 1],
  ['CLOSING', 2],
  ['CLOSED', 3],
] as const) {
  if ((Observed as unknown as Record<string, unknown>)[name] === undefined) {
    Object.defineProperty(Observed, name, { value, writable: false, enumerable: true })
  }
}

g.WebSocket = Observed as unknown as WsCtor
