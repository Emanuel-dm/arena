# SW-05 — Social World QA & Ops

Written for: THE ARENA architecture reviewer (owner).

| Propiedad | Definición                                                                                 |
| --------- | ------------------------------------------------------------------------------------------ |
| Hito      | Social World — SW-05 QA & Ops                                                              |
| Base      | SW-04.4 mergeado en `main` (`e947bdc`), 196 phpunit / 83+5 vitest / typecheck + lint green |
| Estado    | **Borrador para revisión** — sin código hasta aprobación                                   |
| Alcance   | Reconexión, pub/sub blocks, admin UI, observabilidad, load test, runbook, checklist        |
| **Fuera** | Chess Engine, matchmaking, finance, nuevas features sociales, mobile nativa                |

> Este PR es **solo documentación**. La implementación arranca en SW-05.2 con PR propio tras autorización expresa. Las 7 decisiones de §D deben ser aprobadas antes de codificar; las marcadas con **precision** admiten ajuste inline por el owner.
>
> **Principio transversal**: todos los timestamps persistidos, ventanas de observabilidad y cálculos de retención usan **UTC** (hereda de SW-04.1 §H). Los TTLs y time budgets de Redis se expresan como duraciones.

---

## 1. Scope

Siete temas a cerrar para dejar el Social World listo para dog-fooding sostenido antes de abrir Chess Engine v1.0:

- **A** — Reconexión transparente del cliente Phaser/Colyseus.
- **B** — Invalidación push de `BlocksCache` vía pub/sub Redis.
- **C** — Admin UI mínima en Filament (reports, holds, ban/unban).
- **D** — Observabilidad: métricas Prometheus + logs estructurados.
- **E** — Load test: 100 clientes concurrentes, 10 min, con SLOs explícitos.
- **F** — Runbook operativo del Social World.
- **G** — Checklist de seguridad cerrado para todo el dominio social.

Fuera: cualquier cambio al protocolo WS de SW-03, al esquema de chat de SW-04.2–SW-04.4 o al modelo de retención. Si durante SW-05 aparece un bug de diseño, se extrae a su propio RFC (SW-05.x) antes de tocar código.

---

## A. Reconexión transparente

### A.1 Problema

Hoy el cliente colyseus.js abre un WS limpio por sesión. Una pérdida de red < 10 s cae a "disconnected" y fuerza relogin + repintado del lobby. Esto rompe la ilusión de mundo persistente y descarta el chat `lobby:hist` paginado que el cliente ya tenía en memoria.

### A.2 Diseño propuesto

- Habilitar `allowReconnection` en `LobbyRoom` y `RoomRoom` de Colyseus 0.16 con ventana de **15 s** (grace holdover similar al `refresh_grace_window` de Identity Core).
- Durante la ventana, la session permanece en `PresenceTracker` (`arena:presence:*`); no se emite `user_left` al resto.
- Si vence sin reconexión, se emite `user_left` normal y el slot queda libre.
- Cliente: envoltorio `ReconnectingColyseusClient` con backoff exponencial 250 ms → 2 s, máximo 5 intentos; recupera `reconnectionToken` del `Room` y lo reinyecta.
- Al reconectar, el cliente **no** repite `lobby:hist`: el server reemite snapshot (`world:snapshot` + `chat:catchup` con últimos N=50 mensajes) si el client envía `since_seq` mayor que el último conocido.

### A.3 Qué pedir al owner

| # | Pregunta                                                           | Default propuesto                                                                 |
| - | ------------------------------------------------------------------ | --------------------------------------------------------------------------------- |
| 1 | Ventana de `allowReconnection`.                                    | **15 s**. Por debajo rompe redes móviles; por encima retiene slots indebidamente. |
| 2 | ¿`chat:catchup` server-side o cliente-pide-histórico explícito?    | **Server-side** con N=50; cliente puede pedir más vía REST paginado existente.    |
| 3 | ¿Métrica dedicada `arena_ws_reconnect_success_ratio`?              | Sí — gating del load test (ver §E).                                               |

---

## B. Invalidación push de `BlocksCache`

### B.1 Problema

`BlocksCache` (Node) tiene TTL 60 s + single-flight. Un bloqueo creado desde Laravel tarda hasta 60 s en propagarse al game-server. Dentro de esa ventana un bloqueado puede seguir viendo chat del bloqueador, o iniciar DM que el Node fan-out hasta chocar con la validación REST.

### B.2 Diseño propuesto

- Introducir canal Redis `arena:social:events` (DB 1, prefix `arena:`).
- Laravel publica eventos canónicos en write:
  - `block.created` — `{ blocker_id, blocked_id, created_at }`
  - `block.removed` — `{ blocker_id, blocked_id, removed_at }`
  - `friendship.removed` — `{ a_id, b_id, removed_at }` (afecta visibilidad en rooms privados).
- Node se suscribe desde un `SocialEventsSubscriber` singleton. Al recibir evento, invalida la entrada del par ordenado en `BlocksCache`, no la cache completa.
- Formato de evento: JSON UTF-8, versionado con `v: 1` (regla transversal de CLAUDE.md §9 — events must be versioned).
- Idempotencia: Node ignora eventos con `created_at` más viejo que el valor cacheado (last-write-wins por timestamp, no por orden de llegada).

### B.3 Qué pedir al owner

| # | Pregunta                                                      | Default propuesto                                                                                                  |
| - | ------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ |
| 4 | ¿Un único canal `arena:social:events` o uno por evento?       | **Uno solo**, discriminado por `type`. Simplifica el subscriber y mantiene orden total por conexión.               |
| 5 | ¿Qué pasa si Node se desconecta de Redis pub/sub?             | Degrade a TTL 60 s (comportamiento actual). Reconnect con backoff; log estructurado `social.pubsub.reconnected`.   |
| 6 | ¿Persistimos los eventos (replay al reconectar) o fire-forget? | **Fire-forget** en v1. Cualquier evento perdido se corrige en ≤60 s por TTL. Replay requiere Streams, fuera de SW-05. |

---

## C. Admin UI (Filament)

### C.1 Alcance mínimo

Tres flujos administrativos:

1. **Reports** — listar pendientes, ver mensaje reportado con contexto (±5 msgs), resolver con decisión (`dismiss`, `warn`, `mute_24h`, `ban`), registrar `admin_actions`.
2. **Retention holds** — listar mensajes con `retention_hold_until` activo, extender o liberar, ver reports asociados.
3. **Ban/Unban** — cambiar `UserStatus` con motivo obligatorio; revoca todos los refresh tokens del usuario (familia → reused).

### C.2 Diseño

- Panel Filament en `/admin` (Laravel), protegido por policy `AdminAccessPolicy` (users con `role = admin`, nuevo campo nullable en `users`).
- Autenticación: session cookie Laravel estándar + 2FA TOTP (fuera de SW-05, se contempla en SW-06 Security Hardening si se quiere).
- Auditoría: cada acción crea fila en `admin_actions` con `actor_id`, `action`, `target_type`, `target_id`, `payload_json`, `created_at` UTC.
- Sin edición masiva en v1; una acción = una fila de audit log.

### C.3 Qué pedir al owner

| # | Pregunta                                                            | Default propuesto                                                                                     |
| - | ------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------- |
| 7 | ¿Introducimos `users.role` enum ahora o diferimos a SW-06?          | **Ahora**, enum `{user, admin}` con CHECK constraint, default `user`. Requisito para proteger `/admin`. |
| 8 | ¿Ban permanente borra PII o solo desactiva?                         | **Solo desactiva** (`status = banned`). Borrado por GDPR es flujo separado y requiere consentimiento documentado. |
| 9 | ¿2FA para admin en SW-05 o SW-06?                                   | **SW-06**. Hoy admin se protege por policy + password robusto; 2FA requiere su propio RFC.            |

---

## D. Observabilidad

### D.1 Métricas Prometheus

Endpoints `/metrics` en Laravel y Node separados, scrapeados por el Prometheus del VPS (compartido con otros proyectos del server — namespacing por `arena_` prefix, no por isolation).

Mínimo set:

**Node (`arena_` prefix)**

- `arena_ws_connections_total{room_type}` — gauge (lobby / room).
- `arena_ws_handshake_duration_seconds` — histogram.
- `arena_ws_reconnect_success_ratio` — gauge calculado sobre ventana 1 min.
- `arena_chat_messages_total{scope,direction}` — counter (`scope` ∈ lobby|room|direct; `direction` ∈ in|out).
- `arena_chat_broadcast_latency_seconds` — histogram (ingest → fan-out).
- `arena_move_broadcast_latency_seconds` — histogram (req → broadcast).
- `arena_batch_sender_queue_depth` — gauge.
- `arena_batch_sender_failures_total{reason}` — counter.
- `arena_blocks_cache_hit_ratio` — gauge.
- `arena_social_pubsub_events_total{type}` — counter.

**Laravel (`arena_api_` prefix)**

- `arena_api_http_requests_total{route,status}` — counter.
- `arena_api_http_duration_seconds` — histogram por grupo de rutas.
- `arena_api_retention_purged_total{scope}` — counter (lobby|direct|rooms).
- `arena_api_retention_held_total` — counter.
- `arena_api_reports_open` — gauge.
- `arena_api_hmac_rejections_total{reason}` — counter (timestamp|nonce|signature|kid).

### D.2 Logs estructurados

- Node: ya usa `pino`. Añadir `trace_id` (ULID por conexión) y `session_id` en todos los logs del lifecycle del cliente.
- Laravel: migrar `Log::info` sueltos a channel `structured` con `monolog/processor` que inyecta `request_id`, `user_id` (si aplica), `route`, `method`, `duration_ms`.
- Formato: JSON una línea, UTC ISO 8601 en `@timestamp`.
- PII en logs: nunca loguear email, password hash, refresh token, access token ni body completo de `/internal/chat/batch`. Mensajes de chat: solo `scope`, `author_id`, `len`, nunca el `body`.

### D.3 Qué pedir al owner

| #  | Pregunta                                                      | Default propuesto                                                                                      |
| -- | ------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------ |
| 10 | ¿Dashboard Grafana versionado en el repo?                     | Sí, JSON en `infrastructure/grafana/arena-social-world.json`, importable manual o vía provisioning.     |
| 11 | ¿Alertas Prometheus incluidas en SW-05?                       | Set mínimo: `arena_batch_sender_failures_total` rate > 0.1/s por 5 min; `arena_api_hmac_rejections_total{reason!="nonce"}` > 0 por 1 min. |
| 12 | ¿Retención de logs?                                           | 30 días rotación local; agregador externo fuera de alcance en SW-05.                                    |

---

## E. Load test

### E.1 Objetivos y SLOs

Harness: script Node ad-hoc en `tools/load/social-world.ts` que spawnea N clientes `colyseus.js` contra lobby + rooms.

Perfil v1:

- **100 clientes concurrentes**, 10 minutos.
- 70 % en lobby (movement + chat), 30 % distribuidos en 10 rooms privadas (10 clientes/room).
- Cada cliente: 1 click-to-move cada 3–7 s (jitter aleatorio), 1 chat cada 20–40 s.
- 10 % de los clientes simulan pérdida de red (disconnect + reconnect) cada 60–120 s para ejercitar §A.

SLOs a verificar:

| Métrica                               | Objetivo       | Fuente                                   |
| ------------------------------------- | -------------- | ---------------------------------------- |
| `arena_move_broadcast_latency_seconds` p95 | < 250 ms       | Prometheus, ventana 5 min stable         |
| `arena_chat_broadcast_latency_seconds` p95 | < 300 ms       | Prometheus                               |
| `arena_ws_reconnect_success_ratio`    | ≥ 0.99         | Prometheus                               |
| CPU Node                              | < 60 %         | `pidstat` / `node_exporter`              |
| CPU Laravel (todos los workers)       | < 50 %         | idem                                     |
| Errores HMAC                          | 0              | `arena_api_hmac_rejections_total`        |
| Mensajes perdidos (fan-out)           | 0              | harness check: counter cliente vs server |

### E.2 Reportable

Al cierre del load test se publica `docs/development/social-world-load-test-{fecha}.md` con: comando ejecutado, versión de los binarios, especs del VPS, resultados numéricos y gráficos exportados de Grafana.

### E.3 Qué pedir al owner

| #  | Pregunta                                                   | Default propuesto                                                                 |
| -- | ---------------------------------------------------------- | --------------------------------------------------------------------------------- |
| 13 | ¿100 clientes es el target real o conservador para v1?     | **100 clientes** cierra el objetivo del Social World Pack. 200+ se evalúa en SW-06. |
| 14 | ¿Corremos el load test contra staging o prod-equivalente?  | VPS prod-equivalente aislado, PG y Redis dedicados al test; no tocar DBs live.    |

---

## F. Runbook operativo

Nuevo documento: `docs/development/social-world-ops.md`. Cubre:

1. **Deploy**
   - Pull en VPS, `pnpm install`, `pnpm -r build`, migrate con `--force`, reiniciar supervisord del game-server, reload PHP-FPM.
   - Verificación post-deploy: health `GET /api/v1/health`, `GET /health` del Node, suite smoke (5 asserts).
2. **Rollback**
   - Un commit atrás en `main`, `migrate:rollback --step=N` si hubo migración, restart servicios. SLA interno: < 10 min desde el page.
3. **Rotación de claves**
   - JWT: `docs/security/jwt-key-rotation.md` ya existe; linkear.
   - HMAC: documentar flow `ARENA_HMAC_ACTIVE_KID` dual-kid durante 24 h, flip, retirar vieja a los 7 días.
4. **Flush selectivo de Redis**
   - `redis-cli --scan --pattern 'arena:*'` para auditar; nunca `FLUSHDB` ciego por el namespacing compartido con otros proyectos (gliiphs, pos-saas).
   - Comandos idempotentes documentados para: clear cache de blocks, re-set tickets, limpiar nonces (nunca en caliente — rompe idempotencia).
5. **Resolución de incidentes frecuentes**
   - Game-server no acepta conexiones → check Redis presence + JWT public key.
   - Chat batch failing → inspeccionar `arena_batch_sender_failures_total`, dead letter en memoria del Node.
   - Admin UI 500 → logs estructurados + `admin_actions` recientes.
6. **Procedimiento de incident response**
   - On-call playbook: severidad, comunicación (fuera de alcance — placeholder), postmortem template.

---

## G. Checklist de seguridad cerrado

Al final de SW-05 se tilda la lista completa en `docs/security/social-world-checklist.md`:

- [ ] JWT RS256, access TTL 600 s, refresh TTL 30 d, rotación con `family_id` y reuse detection.
- [ ] HMAC `/internal/chat/batch` con tolerance 300 s, nonce SET NX EX 360 atomic, kid rotation documentada.
- [ ] Rate limits: 4 move req/s por sesión; chat 5 msg/5s por usuario; DM 10 msg/min por par ordenado.
- [ ] Safe rendering: `v-text`, no `v-html`, no URL auto-linkify, mentions resueltas server-side.
- [ ] Reports bloquean purga (retention_hold_until + NOT IN reports abiertos).
- [ ] Blocks bidireccionales en DM y en fan-out WS.
- [ ] CHECK constraints en `users.status`, `chat_messages.scope`, `reports.status`, `admin_actions.action`.
- [ ] CORS limitado al origen del Vue app en prod.
- [ ] Secrets: `.env*` y `*.pem` gitignored; secret manager en prod; nunca en logs.
- [ ] Headers: `Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Content-Security-Policy` sin `unsafe-inline` ni `unsafe-eval`.
- [ ] Policies de autorización en toda ruta mutante.
- [ ] Logs sin PII ni bodies de chat.
- [ ] Pub/sub `arena:social:events` versionado (`v:1`) e idempotente por timestamp.
- [ ] Admin UI detrás de policy + password robusto (2FA en SW-06).
- [ ] CI con Postgres 16 + Redis 7, lint 0 errors, typecheck clean, suites verdes.

---

## H. Plan de ejecución

Sub-fases ordenadas (una PR por sub-fase, cada una con pruebas y actualización de `STATUS.md`):

| Sub-fase  | Entregable                                                             | Tests mínimos                                                           |
| --------- | ---------------------------------------------------------------------- | ----------------------------------------------------------------------- |
| **SW-05.1** | Este RFC aprobado. **Esta PR.**                                      | —                                                                       |
| SW-05.2   | Pub/sub `arena:social:events` + SocialEventsSubscriber en Node          | vitest subscriber + integration con Redis real                          |
| SW-05.3   | Reconnection flow (server + cliente)                                    | vitest `allowReconnection` + integration dos clientes drop/reconnect    |
| SW-05.4   | `/metrics` en Node y Laravel + logs estructurados                       | phpunit `/metrics` 200, vitest counters, assertion de no-PII en logs    |
| SW-05.5   | Admin UI Filament (reports + holds + ban) + `users.role` + audit log    | phpunit policies + feature tests                                        |
| SW-05.6   | Load test harness + primer run documentado                              | run manual, resultados firmados en `docs/development/social-world-load-test-*.md` |
| SW-05.7   | Runbook `social-world-ops.md` + checklist §G tildado                    | review documental                                                       |

Cada sub-fase pasa por `main` con PR propio, 1 review y suite verde. SW-05 se da por cerrado cuando SW-05.7 mergea y STATUS.md marca las 7 deudas técnicas como resueltas o reclasificadas.

---

## I. Fuera de alcance explícito

- Horizontal scaling del game-server.
- 2FA para admins (SW-06).
- GDPR/DSR flow completo (fuera del Social World).
- Chess Engine, matchmaking, finance.
- Mobile nativa.
- Internacionalización del chat (filtrado de palabras por idioma).

---

## J. Preguntas abiertas al owner (resumen)

Listadas inline en §A–E. Consolidadas:

1. Ventana de `allowReconnection` = 15 s.
2. `chat:catchup` server-side con N=50 al reconectar.
3. Métrica `arena_ws_reconnect_success_ratio` como SLI.
4. Canal único `arena:social:events`, type-tagged.
5. Degradación a TTL 60 s si pub/sub cae.
6. Pub/sub fire-forget (no Streams en v1).
7. `users.role` enum ahora, `{user, admin}`.
8. Ban = desactiva, no borra PII.
9. 2FA admin se difiere a SW-06.
10. Grafana dashboard versionado en el repo.
11. Alertas mínimas: batch failures + HMAC rejections.
12. Retención de logs 30 d local.
13. Target load test = 100 clientes.
14. Load test contra VPS prod-equivalente, nunca contra DBs live.

Owner firma inline (OK / ajuste) y SW-05.2 arranca.
