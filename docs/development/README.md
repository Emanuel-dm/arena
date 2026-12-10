# Development

## Prerrequisitos

- Docker + Docker Compose
- Node.js 20+ y PNPM 9+
- PHP 8.3+ y Composer (desde Fase 01)

## Arranque local (Fase 00)

```bash
cp .env.example .env
docker compose up -d postgres redis
```

Verifica salud:

```bash
docker compose ps
```

## Fases

Ver [roadmap](../architecture/ARCHITECTURE-PACK-v1.0.md#16-roadmap).

- Fase 00 — fundación (actual).
- Fase 01 — identidad y autenticación (Laravel + JWT RS256).
- Fase 02 — Game Server + chess.
- …

## CI

El workflow en `.github/workflows/ci.yml` verifica estructura, docker-compose, y correrá tests TS/PHP a medida que cada app aparezca.
