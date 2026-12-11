import { describe, it, expect } from 'vitest'
import { TILE_H, TILE_W, screenToTile, tileToScreen } from '@/game/isoCoords'

describe('isoCoords', () => {
  it('tile (0,0) maps to screen (0,0)', () => {
    expect(tileToScreen(0, 0)).toEqual({ sx: 0, sy: 0 })
  })

  it('tile (1,0) goes east+south', () => {
    expect(tileToScreen(1, 0)).toEqual({ sx: TILE_W / 2, sy: TILE_H / 2 })
  })

  it('tile (0,1) goes west+south', () => {
    expect(tileToScreen(0, 1)).toEqual({ sx: -TILE_W / 2, sy: TILE_H / 2 })
  })

  it('round-trip tile -> screen -> tile returns the same integer tile', () => {
    for (const p of [
      { x: 0, y: 0 },
      { x: 3, y: 5 },
      { x: 10, y: 1 },
      { x: 7, y: 12 },
    ]) {
      const { sx, sy } = tileToScreen(p.x, p.y)
      // Offset interno del renderer: screenToTile espera el "centro" del tile.
      // Para esta prueba usamos sx,sy directos (origen en esquina superior).
      const back = screenToTile(sx, sy)
      expect(back).toEqual({ tx: p.x, ty: p.y })
    }
  })
})
