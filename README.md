# THE ARENA

Plataforma web social y competitiva PvP. Mercado inicial: Colombia. Juego inicial: Chess Blitz.

## Estructura

Monorepo administrado con PNPM Workspaces (TS) y Composer (Laravel).

```
apps/web          Vue 3 + TS + Phaser
apps/api          Laravel + Filament
apps/game-server  Node.js + Colyseus
packages/         contracts, game-protocol, chess-rules, shared-types
infrastructure/   docker, nginx, scripts, monitoring
docs/             architecture, rfcs, api, security, database, development
```

## Documentos clave

- [Architecture Pack v1.0](docs/architecture/architecture-pack-v1.0.md)

## Estado

Fase 0 — Fundación y estructura. Sin código de aplicación todavía.

## Reglas obligatorias

Ver sección 17 del Architecture Pack antes de modificar código.
