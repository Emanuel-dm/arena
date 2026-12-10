# Development

## Prerrequisitos

- Node 20+ y PNPM 9.15 (`corepack enable && corepack prepare pnpm@9.15.0 --activate`)
- PHP 8.3 y Composer 2
- Docker + Docker Compose

## Setup inicial

```bash
cp .env.example .env
pnpm install
(cd apps/api && composer install && cp .env.example .env && php artisan key:generate)
docker compose up -d postgres redis
```

## Arranque de apps

Tres formas:

### A. Procesos locales (desarrollo rápido)

```bash
pnpm dev:web                     # http://localhost:5173
pnpm dev:game                    # http://localhost:2567
(cd apps/api && php artisan serve)  # http://localhost:8000
```

### B. Docker Compose completo

```bash
docker compose up
# web via nginx: http://localhost:8080
# api:          http://localhost:8080/api/
# realtime:     ws://localhost:8080/realtime/
```

### C. Sólo servicios de datos

```bash
docker compose up -d postgres redis
```

## Comandos útiles

| Acción       | Comando                                 |
| ------------ | --------------------------------------- |
| Typecheck TS | `pnpm typecheck`                        |
| Tests TS     | `pnpm test`                             |
| Tests PHP    | `(cd apps/api && ./vendor/bin/phpunit)` |
| Build        | `pnpm build`                            |
| Lint         | `pnpm lint`                             |
| Format       | `pnpm format`                           |

## Health endpoints

- `GET http://localhost:5173/` — Vue (home)
- `GET http://localhost:8000/up` — Laravel health
- `GET http://localhost:2567/health` — Game server health

## Fases

Ver [roadmap](../architecture/ARCHITECTURE-PACK-v1.0.md#16-roadmap).

- **Fase 00** — fundación ✓
- Fase 01 — identidad y autenticación (Laravel + JWT RS256)
- Fase 02 — Game Server + chess
- …
