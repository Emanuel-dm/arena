/**
 * Conversion entre coordenadas de tile y pantalla isometrica (2:1).
 * Formato: tile (tx, ty) -> pantalla (sx, sy) con tile ancho=TILE_W, alto=TILE_H.
 */

export const TILE_W = 64
export const TILE_H = 32

export function tileToScreen(tx: number, ty: number): { sx: number; sy: number } {
  const sx = (tx - ty) * (TILE_W / 2)
  const sy = (tx + ty) * (TILE_H / 2)
  return { sx, sy }
}

export function screenToTile(sx: number, sy: number): { tx: number; ty: number } {
  const tx = (sx / (TILE_W / 2) + sy / (TILE_H / 2)) / 2
  const ty = (sy / (TILE_H / 2) - sx / (TILE_W / 2)) / 2
  return { tx: Math.floor(tx), ty: Math.floor(ty) }
}
