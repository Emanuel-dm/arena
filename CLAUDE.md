# CLAUDE.md — THE ARENA

Antes de modificar código de este repo, lee [Architecture Pack v1.0](docs/architecture/architecture-pack-v1.0.md). Las 17 reglas de la sección 17 son obligatorias.

## Puntos críticos no negociables

- **Laravel = autoridad financiera.** Ninguna contabilidad en Node.js.
- **Node = autoridad de partida activa.** Ninguna decisión de partida en frontend.
- **Economía monetaria DESHABILITADA** hasta aprobación regulatoria. MVP = economía virtual no redimible.
- **JWT RS256**: Laravel emite, Node verifica con pública. No compartir claves privadas.
- **Contratos** viven en `packages/contracts` y `packages/game-protocol`. No duplicar.
- **Partida doble** en el ledger. Débitos = Créditos. Movimientos inmutables.
- **Sin versiones flotantes** en producción.
- Mantener el proyecto ejecutable al final de cada fase.

## Estado actual

Fase 0 (fundación y estructura). Apps aún no instaladas.

## Mercado y stack

Colombia · Vue 3 + Phaser 3 · Laravel + Filament · Node.js + Colyseus · PostgreSQL · Redis · Docker Compose.
