import type { TilePos, WorldMap } from '@arena/game-protocol'
import { tileInBounds, tileIsWalkable } from '@arena/game-protocol'

/**
 * A* 8-dir sobre WorldMap. Costo 10 ortogonal, 14 diagonal. Heuristica octile.
 *
 * - Movimiento permitido en 8 direcciones.
 * - Para diagonales exige que AMBOS vecinos ortogonales sean walkable
 *   (evita cortar esquinas a traves de paredes).
 * - Tope por nodos expandidos para no colgar el loop en busquedas imposibles.
 *
 * Retorna la ruta como lista de tiles incluyendo origen y destino, o null si
 * no hay path (destino bloqueado, fuera de bounds, isla aislada).
 */

const MAX_EXPANDED = 2048

interface Node {
  pos: TilePos
  g: number
  f: number
  parent: Node | null
}

const DIRS = [
  { dx: 0, dy: -1, cost: 10 }, // N
  { dx: 1, dy: -1, cost: 14 }, // NE
  { dx: 1, dy: 0, cost: 10 }, // E
  { dx: 1, dy: 1, cost: 14 }, // SE
  { dx: 0, dy: 1, cost: 10 }, // S
  { dx: -1, dy: 1, cost: 14 }, // SW
  { dx: -1, dy: 0, cost: 10 }, // W
  { dx: -1, dy: -1, cost: 14 }, // NW
] as const

function octileHeuristic(a: TilePos, b: TilePos): number {
  const dx = Math.abs(a.x - b.x)
  const dy = Math.abs(a.y - b.y)
  return 10 * (dx + dy) + (14 - 2 * 10) * Math.min(dx, dy)
}

function keyOf(p: TilePos): string {
  return `${p.x},${p.y}`
}

export function findPath(start: TilePos, goal: TilePos, map: WorldMap): TilePos[] | null {
  if (!tileInBounds(start, map) || !tileInBounds(goal, map)) return null
  if (!tileIsWalkable(start, map) || !tileIsWalkable(goal, map)) return null
  if (start.x === goal.x && start.y === goal.y) return [{ x: start.x, y: start.y }]

  const open: Node[] = []
  const openByKey = new Map<string, Node>()
  const closed = new Set<string>()

  const startNode: Node = { pos: start, g: 0, f: octileHeuristic(start, goal), parent: null }
  open.push(startNode)
  openByKey.set(keyOf(start), startNode)

  let expanded = 0
  while (open.length > 0) {
    if (expanded++ > MAX_EXPANDED) return null

    // Priority queue naive: scan por el f mas bajo.
    let bestIdx = 0
    for (let i = 1; i < open.length; i++) {
      if (open[i]!.f < open[bestIdx]!.f) bestIdx = i
    }
    const current = open.splice(bestIdx, 1)[0]!
    const k = keyOf(current.pos)
    openByKey.delete(k)

    if (current.pos.x === goal.x && current.pos.y === goal.y) {
      return reconstruct(current)
    }

    closed.add(k)

    for (const d of DIRS) {
      const next = { x: current.pos.x + d.dx, y: current.pos.y + d.dy }
      const nkey = keyOf(next)
      if (closed.has(nkey)) continue
      if (!tileInBounds(next, map) || !tileIsWalkable(next, map)) continue

      // Evitar cortar esquinas en diagonal.
      if (d.dx !== 0 && d.dy !== 0) {
        if (!tileIsWalkable({ x: current.pos.x + d.dx, y: current.pos.y }, map)) continue
        if (!tileIsWalkable({ x: current.pos.x, y: current.pos.y + d.dy }, map)) continue
      }

      const tentativeG = current.g + d.cost
      const existing = openByKey.get(nkey)
      if (existing && existing.g <= tentativeG) continue

      const node: Node = {
        pos: next,
        g: tentativeG,
        f: tentativeG + octileHeuristic(next, goal),
        parent: current,
      }
      if (existing) {
        // reemplazar: quitar la version anterior de la lista
        const i = open.indexOf(existing)
        if (i >= 0) open.splice(i, 1)
      }
      open.push(node)
      openByKey.set(nkey, node)
    }
  }

  return null
}

function reconstruct(end: Node): TilePos[] {
  const out: TilePos[] = []
  let cur: Node | null = end
  while (cur) {
    out.push(cur.pos)
    cur = cur.parent
  }
  return out.reverse()
}
