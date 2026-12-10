# THE ARENA

Social Skill Gaming PvP Platform. Mercado inicial: Colombia. Juego inicial: Chess Blitz.

## Estructura

Monorepo administrado con PNPM Workspaces (TS) y Composer (Laravel).

```
apps/web          Vue 3 + TS + Vite (puerto 5173)
apps/api          Laravel 12 + Filament (puerto 8000)
apps/game-server  Node.js 20 + Colyseus (puerto 2567)
packages/         contracts, game-protocol, chess-rules, shared-types
infrastructure/   docker, nginx, scripts, monitoring
docs/             architecture, rfcs, api, security, database, development
```

## Prerrequisitos

- Node 20+, PNPM 9.15 (recomendado vía `corepack enable`)
- PHP 8.3, Composer 2
- Docker + Docker Compose (opcional para dev local, requerido en CI)

## Puesta en marcha (dev)

```bash
# Dependencias
corepack enable && corepack prepare pnpm@9.15.0 --activate
pnpm install
(cd apps/api && composer install && cp .env.example .env && php artisan key:generate)

# Levantar servicios de datos
docker compose up -d postgres redis

# Levantar apps (en terminales separadas)
pnpm dev:web          # http://localhost:5173
pnpm dev:game         # http://localhost:2567/health
(cd apps/api && php artisan serve)  # http://localhost:8000
```

O todo junto vía Docker Compose: `docker compose up`.

## Scripts raíz

| Script           | Qué hace                             |
| ---------------- | ------------------------------------ |
| `pnpm install`   | Instala TS workspace completo        |
| `pnpm typecheck` | `tsc --noEmit` en todos los paquetes |
| `pnpm test`      | Vitest en todos los paquetes         |
| `pnpm build`     | Build de web y game-server           |
| `pnpm lint`      | ESLint                               |
| `pnpm format`    | Prettier --write                     |

## Documentos clave

- [Architecture Pack v1.0](docs/architecture/ARCHITECTURE-PACK-v1.0.md)
- [CLAUDE.md](CLAUDE.md) — reglas obligatorias para asistentes
- [docs/development/](docs/development/)

## Estado

**Fase 00 completada** — scaffolds funcionales de las 3 apps, 4 packages, Docker Compose completo, CI. Sin módulos de negocio. Siguiente: Fase 01 (identidad y JWT).

## Restricción financiera

La economía monetaria permanece DESHABILITADA (`MONETARY_ECONOMY_ENABLED=false`) hasta validación jurídica. Ver sección 9 del Architecture Pack.
