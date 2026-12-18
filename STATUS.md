# THE ARENA — STATUS

| Fecha                | 2026-12-18                                                                        |
| -------------------- | --------------------------------------------------------------------------------- |
| Rama estable         | `main` ≡ `develop` ≡ `c36bf84`                                                    |
| Último hito mergeado | SW-05.1 RFC (v3) + docs cleanup                                                   |
| En curso             | SW-05.2 — Pub/sub `arena:social:events` + SocialEventsSubscriber en `feature/sw-05.2` |
| Esperando            | Review y merge de SW-05.2 para seguir con SW-05.3 (reconexión WS)                |

> Este archivo es la vista rápida del estado del proyecto. Para el detalle de cada hito, ver los RFCs en [`docs/rfcs/`](docs/rfcs/) y los commits del merge correspondiente.

---

## 1. Hitos entregados

| Hito                            | Fecha de merge                    | Commit                | Resumen                                                                                                                                                                                                                                                                                                                               |
| ------------------------------- | --------------------------------- | --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Phase 00 — Bootstrap            | 2026-12-10                        | `995e02b` / `0956ba8` | Monorepo, Vue+Vite, Laravel 12, Node+Colyseus, PNPM, Docker Compose, CI                                                                                                                                                                                                                                                               |
| Identity Core v1.0 — Schema     | 2026-12-11                        | `2f217e2`             | users, refresh_tokens (par ordenado, token_hash SHA-256), UUID v7, UserStatus enum, soft deletes                                                                                                                                                                                                                                      |
| Identity Core v1.1 — JWT + Auth | 2026-12-11                        | `50da89a` / `f12dbfc` | RS256 (lcobucci/jwt), 5 endpoints `/api/v1/auth/*`, Node JwtVerifier (jose), refresh rotation con `family_id` y detección de reuso; grace window de 10 s para rotaciones concurrentes; TTL de access 600 s                                                                                                                            |
| SW-01 — Social Foundation       | 2026-12-11 (merge PR #1 contexto) | `c5e29f1`             | Perfiles públicos, amistades (par ordenado), bloqueos, salas, invitaciones, reports — todo REST + policies                                                                                                                                                                                                                            |
| SW-02 — Game Server & Presence  | 2026-12-11 (merge PR #1)          | `44cd7d9`             | WS handshake con JWT, tickets single-use (SET NX EX 60 s), PresenceTracker multi-sesión, Redis compartido (DB 1, prefix `arena:`)                                                                                                                                                                                                     |
| SW-03 — World & Movement        | 2026-12-11 (merge PR #1)          | `087331f`             | Lobby isométrico 20×15, A\* server-authoritative 8-dir, Phaser 3 client, click-to-move con interpolación, rate limit 4 destinos/s, map validado + versionado                                                                                                                                                                          |
| SW-04.1 — Security review       | 2026-12-11/17 (PRs #2 + #3)       | `a34cc8d` / `e80d8a7` | RFC con 8 decisiones y 4 precisiones (A SET NX, B reports bloquean purga, C mentions sin enumeración, D UTC)                                                                                                                                                                                                                          |
| SW-04.2 — Chat core + HMAC      | 2026-12-17 (PR #3)                | `b2fb7ee`             | HMAC `/internal/chat/batch` (SET NX EX nonce, UTC tolerance 300 s), MentionsResolver server-side con filtros, ChatHandler lobby con fan-out y bloqueos, retention workers (`chat:prune-lobby`, `chat:prune-direct`, `rooms:purge-expired`) con doble guarda (hold + NOT IN reports abiertos), ChatPanel.vue con v-text safe rendering |
| SW-04.3 — Blocks + DM + history | 2026-12-17 (PR #3)                | `a93319b`             | BlocksCache (Node) con TTL 60 s y single-flight, chat en RoomRoom, POST `/api/v1/chat/direct` con 403 blocked bidireccional, históricos paginados por cursor                                                                                                                                                                          |
| SW-04.4 — Room persist + E2E    | 2026-12-17 (PR #3)                | `87c5022`             | `/internal/social/rooms/{slug}` para resolver slug→UUID y habilitar persistencia de room chat; integration test real con dos clientes WebSocket enviando chat verificando schema sync + batch sink                                                                                                                                    |
| SW-05.1 — RFC QA & Ops v3       | 2026-12-18 (PR #6)                | `c36bf84`             | RFC completo con 14 decisiones, 2 precisiones (identidad vs orden por cursor `(created_at, id)`, pub/sub no durable + resync), plan en 7 sub-fases, exclusiones explícitas                                                                                                                                                             |

---

## 2. Qué corre hoy

### Servicios

| Servicio                              | Estado       | Puerto dev | Observaciones                                                                               |
| ------------------------------------- | ------------ | ---------- | ------------------------------------------------------------------------------------------- |
| Laravel API (`apps/api`)              | ✅ booteable | 8000       | `php artisan serve`; PG `arena_dev`/`arena_test` nativo; scheduler activo (hourly/6h/daily) |
| Node game-server (`apps/game-server`) | ✅ booteable | 2567       | Colyseus 0.16 (CJS por ESM wrapper roto); health en `/health`                               |
| Vue + Phaser (`apps/web`)             | ✅ booteable | 5173       | `/lobby` renderiza mundo isométrico + ChatPanel                                             |
| PostgreSQL 16                         | ✅ nativo    | 5432       | `arena_dev`, `arena_test`, `arena_test` (phpunit) usa DB 15 Redis para aislar               |
| Redis 7                               | ✅ nativo    | 6379       | Compartido con `gliiphs`, `pos-saas`; aislado por DB index + prefix `arena:`                |

### CI

GitHub Actions (`.github/workflows/ci.yml`): services `postgres:16-alpine` + `redis:7-alpine`, jobs `structure`, `node` (typecheck + lint + test + build), `php` (phpunit contra Postgres).

### Tests verdes en `feature/sw-05.2`

| Suite                       | Count                                                                                                                           |
| --------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| phpunit                     | 199 tests / 455 assertions / 0 failures (+3 `SocialEventPublisherTest` real contra Redis)                                      |
| vitest `@arena/game-server` | 88 tests (+4 `SocialEventsSubscriber` integration real, +1 E2E real Laravel→Node vía `php artisan tinker`)                      |
| vitest `@arena/web`         | 5 tests                                                                                                                         |
| typecheck                   | 6/6 clean                                                                                                                       |
| lint                        | 0 errors (warnings de formato tolerados)                                                                                        |
| prettier                    | clean                                                                                                                           |
| build                       | clean                                                                                                                           |

---

## 3. Deuda técnica conocida (anotada, no blocker)

1. ~~**Invalidación push de `BlocksCache`**~~ — resuelto en SW-05.2: publisher Laravel + `SocialEventsSubscriber` Node con estados `connected`/`degraded`/`resyncing`, resync completo desde Postgres al reconectar.
2. **Admin UI Filament** para moderación de `retention_hold_until` (extend/release) y gestión de reports. Mientras tanto, se opera por SQL directo + `admin_actions` logs. Owner opcional.
3. **Mentions inline en payload WS**: hoy el broadcast realtime envía `mentions: []`; las resueltas viven en `chat_messages.mentions_resolved` y el cliente las obtiene del histórico REST. Si se quiere en realtime, hay que resolverlas inline en Node (requiere cache de usernames).
4. **Reconexión del cliente** (pérdida de red < 10 s) sin test explícito. SW-05 QA.
5. **Load test**: el objetivo del RFC es 100 clientes simultáneos con p95 move→broadcast < 250 ms y CPU Node < 60%. No ejecutado todavía.
6. **Colyseus 0.16 ESM wrapper** sigue roto para vitest: integration test corre vía harness spawned (CJS build + child_process). Un upgrade de Colyseus limpia el workaround.
7. **mentions_resolved** no tiene índice GIN hoy. Si en el futuro hay búsqueda por mention, agregar.

---

## 4. Decisiones pendientes (owner)

Nada bloqueando hoy. Los puntos abajo son preguntas para abrir la siguiente fase:

| #   | Pregunta                                                                               | Default propuesto                                                                                    |
| --- | -------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------- |
| 1   | ¿Se abre **SW-05 QA & Ops** antes de Chess Engine?                                     | Sí — cierra las 7 deudas del §3 y deja el Social World listo para dog-fooding.                       |
| 2   | ¿Linkificar URLs en el chat?                                                           | Mantener en NO. Si se activa, hay que armar mini-RFC de SSRF preview + open redirect + rel noopener. |
| 3   | ¿Agregar reportes por evidencia de movimiento o solo chat?                             | Solo chat en v1.                                                                                     |
| 4   | ¿Admin UI vía Filament o scripts CLI ad-hoc al principio?                              | Filament para resolver reports + holds; CLI para rotaciones de keys.                                 |
| 5   | ¿Chess Engine v1.0 arranca con RFC propio o como extensión del Architecture Pack v1.0? | RFC propio en `docs/rfcs/CHESS-ENGINE-ARCHITECTURE-v1.0.md`.                                         |

---

## 5. Opciones para el próximo paso

### Opción A — SW-05: Social World QA & Ops (recomendada)

**Objetivo**: cerrar el Social World con dog-fooding, carga y operación.

**Alcance**:

- Reconexión transparente del cliente (ping + reconnect flow en colyseus.js).
- Pub/sub `arena:social:events` para invalidar `BlocksCache` on write.
- Admin UI mínima en Filament: resolver reports, extend/release holds, ban/unban.
- Observabilidad: métricas Prometheus (`arena_ws_connections`, `arena_chat_messages_total`, `arena_move_rtt_p95`), logs estructurados.
- Load test con script Node: 100 clientes, 10 min, reportar p95/p99 de move→broadcast y chat→broadcast, CPU y memoria del Node.
- Runbook de operación en `docs/development/social-world-ops.md`: deploy, rollback, rotación de keys, flush selectivo de Redis.
- Checklist de seguridad de todo el Social World cumplido.

**No implementa**: chess, matchmaking, finanzas.

### Opción B — Chess Engine v1.0

Requiere RFC nuevo (`docs/rfcs/CHESS-ENGINE-ARCHITECTURE-v1.0.md`) antes de código. Alcance esperado: motor de ajedrez con chess.js, clocks autoritativos, PGN persistence, matchmaking Blitz 3+0 / 5+0, ELO con K configurable, spectator mode.

### Opción C — Bugfixes / deuda técnica

Trabajar los 7 ítems de §3 en orden de impacto.

**Mi recomendación**: A, luego RFC de Chess, luego B.

---

## 6. Esperas activas

| Esperando                                                               | De quién                | Desde      | Impacto si se demora                                                                                  |
| ----------------------------------------------------------------------- | ----------------------- | ---------- | ----------------------------------------------------------------------------------------------------- |
| Decisión sobre SW-05 vs Chess Engine                                    | Owner                   | 2026-12-17 | Ninguno operativo; sin esto no arranco la próxima fase.                                               |
| Wire required status checks (CI) sobre `main`                           | Owner / GitHub Settings | —          | Hoy branch protection ya exige PR + 1 review (verificado 2026-12-17). Falta que GitHub exija CI verde como gate antes del merge.                              |
| Instalación de Docker en el VPS (opcional)                              | Owner                   | 2026-12-10 | Hoy el dev se hace con PG/Redis nativos; solo afecta reproducibilidad en onboarding.                  |

---

## 7. Cómo retomar rápido

```bash
cd /var/www/studio-gliiphs
git switch main && git pull --ff-only

# full suite
(cd apps/api && ./vendor/bin/phpunit)                # 196/196
pnpm --filter @arena/game-protocol build             # prepara dist para runtime
pnpm -r --if-present typecheck                       # 6/6
pnpm -r --if-present lint                            # 0 errors
pnpm -r --if-present test                            # vitest 83 + 5
pnpm -r --if-present build

# scheduler local (opcional, en otro proceso)
(cd apps/api && php artisan schedule:work)

# levantar los 3 servicios
pnpm dev:web                                         # http://localhost:5173
pnpm dev:game                                        # ws://localhost:2567
(cd apps/api && php artisan serve)                   # http://localhost:8000
```

---

**Última actualización**: 2026-12-17 tras merge del PR #3 (SW-04 remainder) en `main` (commit `e947bdc`).
