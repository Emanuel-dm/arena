import { describe, it, expect, vi } from 'vitest'
import type { Client } from '@colyseus/core'
import {
  installReauthGate,
  PROTOCOL_JOIN_ROOM,
  PROTOCOL_ROOM_DATA,
  PROTOCOL_ROOM_STATE,
  PROTOCOL_ROOM_STATE_PATCH,
  __REAUTH_GATE_BLOCKED_BYTES__,
} from '../../src/rooms/reauthGate'

/**
 * Prueba aislada del gate: no monta Colyseus. Valida la decisión del filtro
 * byte-a-byte y que `uninstall` restaura la referencia original cuando
 * nadie la ha vuelto a cambiar.
 */
function makeFakeClient(): { client: Client; sent: Uint8Array[]; restore: () => Client['raw'] } {
  const sent: Uint8Array[] = []
  const originalRaw = vi.fn((data: Uint8Array) => {
    sent.push(data)
  }) as unknown as Client['raw']
  const client = {
    sessionId: 's1',
    raw: originalRaw,
  } as unknown as Client

  return {
    client,
    sent,
    restore: () => originalRaw,
  }
}

describe('installReauthGate', () => {
  it('blocks ROOM_STATE and ROOM_STATE_PATCH bytes', () => {
    const { client, sent } = makeFakeClient()
    installReauthGate(client)

    client.raw(new Uint8Array([PROTOCOL_ROOM_STATE, 1, 2, 3]))
    client.raw(new Uint8Array([PROTOCOL_ROOM_STATE_PATCH, 4, 5]))

    expect(sent).toEqual([])
  })

  it('lets JOIN_ROOM handshake pass through (so client knows it reconnected)', () => {
    const { client, sent } = makeFakeClient()
    installReauthGate(client)

    const joinBytes = new Uint8Array([PROTOCOL_JOIN_ROOM, 0, 1, 2])
    client.raw(joinBytes)

    expect(sent).toHaveLength(1)
    expect(sent[0]).toBe(joinBytes)
  })

  it('lets ROOM_DATA (user-defined messages like unauthorized_now) pass through', () => {
    const { client, sent } = makeFakeClient()
    installReauthGate(client)

    // ROOM_DATA
    const dataBytes = new Uint8Array([PROTOCOL_ROOM_DATA, 99])
    client.raw(dataBytes)

    expect(sent).toEqual([dataBytes])
  })

  it('invokes the optional callback with no error when dropping a blocked packet', () => {
    const { client } = makeFakeClient()
    installReauthGate(client)

    const cb = vi.fn()
    client.raw(new Uint8Array([PROTOCOL_ROOM_STATE_PATCH]), undefined, cb)

    expect(cb).toHaveBeenCalledWith()
  })

  it('uninstall restores the original raw when nothing else changed it', () => {
    const { client, sent, restore } = makeFakeClient()
    const originalRaw = restore()
    const uninstall = installReauthGate(client)

    uninstall()
    expect(client.raw).toBe(originalRaw)

    // After uninstall, state patches DO go through again.
    client.raw(new Uint8Array([PROTOCOL_ROOM_STATE_PATCH, 1]))
    expect(sent).toHaveLength(1)
  })

  it('uninstall is a no-op if the room swapped raw to something else first', () => {
    const { client } = makeFakeClient()
    installReauthGate(client)

    const otherRaw = vi.fn() as unknown as Client['raw']
    client.raw = otherRaw

    // Call uninstall; should not revert over otherRaw.
    // (installReauthGate returned uninstall above — call it)
    // Re-install to capture a reference and then uninstall:
    const uninstall2 = installReauthGate(client)
    // Now client.raw is the new gated(otherRaw). Replace externally again:
    const yetAnotherRaw = vi.fn() as unknown as Client['raw']
    client.raw = yetAnotherRaw
    uninstall2()
    expect(client.raw).toBe(yetAnotherRaw)
  })

  it('internal constants list exactly ROOM_STATE and ROOM_STATE_PATCH', () => {
    expect(__REAUTH_GATE_BLOCKED_BYTES__.has(PROTOCOL_ROOM_STATE)).toBe(true)
    expect(__REAUTH_GATE_BLOCKED_BYTES__.has(PROTOCOL_ROOM_STATE_PATCH)).toBe(true)
    expect(__REAUTH_GATE_BLOCKED_BYTES__.has(PROTOCOL_JOIN_ROOM)).toBe(false)
    expect(__REAUTH_GATE_BLOCKED_BYTES__.size).toBe(2)
  })
})
