import Phaser from 'phaser'
import type { WorldMap, PlayerSyncState } from '@arena/game-protocol'
import type { LobbyRoom } from '@/modules/world/services/realtime'
import { TILE_H, TILE_W, screenToTile, tileToScreen } from './isoCoords'

/**
 * Escena isometrica del lobby.
 *
 * - Fase de render: dibuja tiles como graficos (sin assets externos para v1).
 * - Fase de input: click-to-move. Envia MoveRequest via el realtime wrapper.
 * - Fase de sync: cada state change refresca posiciones y crea / elimina avatares.
 * - Interpolacion: avatars se mueven suavemente entre (x,y) y (targetX,targetY)
 *   usando el timestamp del server (tileArrivedAt - moveStartedAt).
 */
export class LobbyScene extends Phaser.Scene {
  private map!: WorldMap
  private room!: LobbyRoom
  private sendMove!: (dest: { x: number; y: number }) => void

  private originX = 0
  private originY = 0
  private tileLayer!: Phaser.GameObjects.Graphics
  private avatars = new Map<string, Phaser.GameObjects.Container>()

  constructor() {
    super({ key: 'LobbyScene' })
  }

  init(data: {
    map: WorldMap
    room: LobbyRoom
    sendMove: (dest: { x: number; y: number }) => void
  }): void {
    this.map = data.map
    this.room = data.room
    this.sendMove = data.sendMove
  }

  create(): void {
    this.originX = this.scale.width / 2
    this.originY = TILE_H * 2

    this.tileLayer = this.add.graphics()
    this.drawMap()

    this.input.on('pointerdown', (pointer: Phaser.Input.Pointer) => {
      const { tx, ty } = this.worldToTile(pointer.worldX, pointer.worldY)
      if (tx < 0 || tx >= this.map.width || ty < 0 || ty >= this.map.height) return
      this.sendMove({ x: tx, y: ty })
    })

    this.subscribeRoom()
  }

  update(_time: number, _delta: number): void {
    const now = Date.now()
    this.avatars.forEach((container, sessionId) => {
      const state = this.room.state.players.forEach
      void state
      const player = (
        this.room.state.players as unknown as { get(k: string): PlayerSyncState | undefined }
      ).get(sessionId)
      if (!player) return
      const { sx, sy } = this.interpolatedScreenPos(player, now)
      container.setPosition(this.originX + sx, this.originY + sy)
      container.setDepth(sy)
    })
  }

  private subscribeRoom(): void {
    const state = this.room.state as unknown as {
      players: {
        onAdd?: (cb: (p: PlayerSyncState, sid: string) => void) => void
        onRemove?: (cb: (p: PlayerSyncState, sid: string) => void) => void
      }
    }
    state.players.onAdd?.((player, sessionId) => {
      this.addAvatar(sessionId, player)
    })
    state.players.onRemove?.((_player, sessionId) => {
      const c = this.avatars.get(sessionId)
      c?.destroy()
      this.avatars.delete(sessionId)
    })
  }

  private addAvatar(sessionId: string, player: PlayerSyncState): void {
    const container = this.add.container(0, 0)
    const body = this.add.ellipse(0, -16, 24, 36, 0x4a9eff).setStrokeStyle(2, 0xffffff)
    const head = this.add.circle(0, -42, 10, 0xfaddad).setStrokeStyle(2, 0xffffff)
    const label = this.add
      .text(0, -62, player.username || player.userId, {
        fontFamily: 'monospace',
        fontSize: '12px',
        color: '#ffffff',
      })
      .setOrigin(0.5)
    container.add([body, head, label])

    const { sx, sy } = tileToScreen(player.x, player.y)
    container.setPosition(this.originX + sx, this.originY + sy)
    container.setDepth(sy)
    this.avatars.set(sessionId, container)
  }

  private interpolatedScreenPos(
    player: PlayerSyncState,
    nowMs: number,
  ): { sx: number; sy: number } {
    const fromX = player.x
    const fromY = player.y
    const toX = player.targetX
    const toY = player.targetY
    if (fromX === toX && fromY === toY) return tileToScreen(toX, toY)

    const total = Math.max(1, player.tileArrivedAt - player.moveStartedAt)
    const t = Math.min(1, Math.max(0, (nowMs - player.moveStartedAt) / total))
    const ix = fromX + (toX - fromX) * t
    const iy = fromY + (toY - fromY) * t
    return tileToScreen(ix, iy)
  }

  private drawMap(): void {
    const g = this.tileLayer
    g.clear()
    for (let y = 0; y < this.map.height; y++) {
      for (let x = 0; x < this.map.width; x++) {
        const { sx, sy } = tileToScreen(x, y)
        const px = this.originX + sx
        const py = this.originY + sy
        const blocked = this.map.tiles[y]![x] === 1
        g.lineStyle(1, 0x3a3a3a, 1)
        g.fillStyle(blocked ? 0x2a1a1a : 0x1a2a3a, 1)
        g.beginPath()
        g.moveTo(px, py)
        g.lineTo(px + TILE_W / 2, py + TILE_H / 2)
        g.lineTo(px, py + TILE_H)
        g.lineTo(px - TILE_W / 2, py + TILE_H / 2)
        g.closePath()
        g.fillPath()
        g.strokePath()
        if (blocked) {
          g.fillStyle(0x4a2020, 1)
          g.fillCircle(px, py + TILE_H / 2, 4)
        }
      }
    }
  }

  private worldToTile(wx: number, wy: number): { tx: number; ty: number } {
    const sx = wx - this.originX
    const sy = wy - this.originY - TILE_H / 2
    return screenToTile(sx, sy)
  }
}
