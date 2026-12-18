# SW-05 — Social World QA & Ops

Written for: THE ARENA architecture reviewer (owner).

| Propiedad | Definición                                                                                 |
| --------- | ------------------------------------------------------------------------------------------ |
| Hito      | Social World — SW-05 QA & Ops                                                              |
| Base      | SW-04.4 mergeado en `main` (`e947bdc`), 196 phpunit / 83+5 vitest / typecheck + lint green |
| Estado    | **Revisión v3 — 2 precisiones finales del owner integradas (2026-12-18); aprobado para merge** |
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

**Consistencia entre snapshot y catchup (precisión v3 del owner — crítica)**

> UUID v7 identifica un mensaje, **no define orden estricto**. El `time_low` de un UUID v7 refleja la hora de generación del lado que lo crea (hoy Laravel, podría ser Node en el futuro), **no** el orden de commit en Postgres. Dos inserts concurrentes pueden terminar con `id_a < id_b` pero `created_at_a > created_at_b`, o incluso con el mismo `created_at` al microsegundo. Por eso `message_id` sirve para **idempotencia e identidad**, y el **orden** se decide por otra columna.

Separación de identidad y orden:

| Rol        | Campo                      | Tipo             | Propiedad                                                                                         |
| ---------- | -------------------------- | ---------------- | ------------------------------------------------------------------------------------------------- |
| Identidad  | `chat_messages.id`         | UUID v7          | Globalmente único. Idempotencia. No se usa para ordenar.                                          |
| Orden      | `(created_at, id)`         | `(TIMESTAMPTZ, UUID)` | Cursor compuesto. `created_at` es el `now()` UTC de la tx que inserta; `id` es tie-breaker determinístico lexicográfico. La monotonía es **persistida por tx**, no por generación. |

Esto no requiere nueva columna ni dependencia: `created_at` ya está en `chat_messages` y es rellenado por Laravel en `BatchChatController` dentro de la tx.

Cliente mantiene **por scope** (lobby, por room, por DM pair): `last_seen_cursor = { created_at, id }` — se actualiza cada vez que el cliente procesa un mensaje en vivo y al final de cada `chat:catchup`.

Al reconectar:

1. Server recupera el `reconnectionToken`, valida que la autorización original del scope siga vigente antes de restaurar la sesión:
   - Lobby: `UserStatus != banned` y JWT no revocado (chequeo contra `refresh_tokens` family).
   - Room privada: re-ejecutar `RoomPolicy::canJoin($user, $room)` — si el usuario fue expulsado, bloqueado por el dueño, o la room expiró, la reconexión se rechaza con `reason: unauthorized_now` y el cliente cae al flujo de login normal.
2. Server envía `world:snapshot` (entidades + posiciones actuales) **sin** chat.
3. Server envía `chat:catchup` con los mensajes del scope. El filtro por scope se resuelve contra el esquema real de `chat_messages` (SW-01, migración `2026_12_11_100006`), que **no** tiene una columna `scope_key` sino que discrimina por columnas específicas según el scope:

   | scope    | Discriminador real                                                                              |
   | -------- | ----------------------------------------------------------------------------------------------- |
   | `lobby`  | ninguno — todo `scope='lobby'` es un único canal                                                |
   | `room`   | `room_id = :room_id`                                                                            |
   | `direct` | `((sender_id = :a AND recipient_id = :b) OR (sender_id = :b AND recipient_id = :a))` (par ordenado) |

   Ejemplo para `scope='room'`:

   ```sql
   SELECT id, created_at, sent_at, sender_id, recipient_id, room_id, body, mentions_resolved
   FROM chat_messages
   WHERE scope = 'room'
     AND room_id = :room_id
     AND (created_at, id) > (:since_created_at, :since_id)
   ORDER BY created_at ASC, id ASC
   LIMIT 50;
   ```

   Si el resultado trae 50 filas y existe al menos una más, el payload incluye `has_more: true` y `next_cursor = (created_at, id)` de la última fila devuelta, para que el cliente pida el resto por el REST paginado existente usando el mismo cursor compuesto.
4. Si el cliente nunca procesó un mensaje del scope, `last_seen_cursor` es `null` y se usa el histórico REST normal — `chat:catchup` solo opera en reconexión.
5. Los mensajes publicados durante la ventana de 15 s se persisten vía el batch sender dentro de una tx Postgres con `created_at = now() at time zone 'utc'`; el fan-out al cliente que estaba caído se omite en vivo y se cubre por `chat:catchup`.

Garantías:

- **No duplicados**: filtrado por `(created_at, id) > since_cursor` — el tie-breaker `id` resuelve empates de microsegundo sin ambigüedad.
- **No pérdida**: el batch sender persiste todo lo que pasó por el server; si `has_more` es true, el REST paginado cubre el gap con el mismo cursor.
- **No autorización stale**: `canJoin` se re-ejecuta en cada reconexión, incluso dentro de la ventana de 15 s.
- **Monotonía persistida, no generada**: el cursor se mueve adelante solo cuando la tx del server commitea; no asumimos monotonía global de UUID v7 entre procesos concurrentes.

Si el cliente pierde `last_seen_cursor` (recarga de página) la reconexión no aplica: sesión nueva + histórico REST desde el principio.

**Índices de soporte**: la migración de SW-05.3 (cuando se implemente la reconexión) debe incluir, si aún no existen:

- Para rooms: `CREATE INDEX idx_chat_messages_room_cursor ON chat_messages (room_id, created_at, id) WHERE scope = 'room'`.
- Para lobby: `CREATE INDEX idx_chat_messages_lobby_cursor ON chat_messages (created_at, id) WHERE scope = 'lobby'`.
- Para DM: `CREATE INDEX idx_chat_messages_direct_pair_cursor ON chat_messages (LEAST(sender_id, recipient_id), GREATEST(sender_id, recipient_id), created_at, id) WHERE scope = 'direct'` para que el cursor compuesto no degrade bajo carga.

El índice existente `(scope, room_id, sent_at)` no sirve para este cursor porque usa `sent_at`, no `created_at`. SW-05.3 revisa si se mantiene o se reemplaza según el perfil de queries real.

### A.3 Qué pedir al owner

| # | Pregunta                                                           | Decisión (v2)                                                                      |
| - | ------------------------------------------------------------------ | ---------------------------------------------------------------------------------- |
| 1 | Ventana de `allowReconnection`.                                    | **15 s**. Aprobado.                                                                |
| 2 | ¿`chat:catchup` server-side o cliente-pide-histórico explícito?    | **Server-side** con N=50 + `since_msg_id`; cliente paginado REST para `has_more`.  |
| 3 | Métrica de reconexión.                                             | Counter `arena_ws_reconnect_attempts_total{outcome}`; ratio derivado PromQL.       |

---

## B. Invalidación push de `BlocksCache`

### B.1 Problema

`BlocksCache` (Node) tiene TTL 60 s + single-flight. Un bloqueo creado desde Laravel tarda hasta 60 s en propagarse al game-server. Dentro de esa ventana un bloqueado puede seguir viendo chat del bloqueador, o iniciar DM que el Node fan-out hasta chocar con la validación REST.

### B.2 Diseño propuesto

- Introducir canal Redis `arena:social:events` (DB 1, prefix `arena:`).
- **Modelo de confianza (precisión v3 del owner)**: Redis Pub/Sub **no garantiza entrega durable**. Un suscriptor que no está conectado en el momento del `PUBLISH` pierde ese evento; no hay reintento ni persistencia. El diseño de SW-05 no intenta convertir Pub/Sub en durable (sin Streams, sin outbox, sin nuevas dependencias). La consistencia se recupera por reconstrucción desde Postgres (§B.2 resync).
- Laravel publica eventos canónicos en write. Cada evento incluye `event_id` (UUID v7 — identidad e idempotencia, **no** orden), `v: 1`, `type`, `occurred_at` UTC ISO 8601, y una `seq` bigint obtenida con `INCR arena:social:events:seq`. `seq` es orden **best-effort** para resolver llegadas fuera de orden entre eventos con `occurred_at` idéntico.
- **`INCR` y `PUBLISH` no son atómicos (precisión v3 del owner)**: son dos round-trips distintos a Redis. Un fallo entre ambos (crash del proceso Laravel, pérdida de red, Redis OOM) puede dejar `seq` incrementado sin evento publicado. **Saltos en `seq` son esperables** y no se tratan como inconsistencia; el subscriber nunca asume que recibió todos los `seq` consecutivos. La única garantía es orden por `seq` entre los eventos que **sí** llegaron.

Tipos:

- `block.created` — `{ event_id, v, type, seq, occurred_at, blocker_id, blocked_id }`
- `block.removed` — idem con `removed_at` en lugar de `created_at`
- `friendship.removed` — `{ event_id, v, type, seq, occurred_at, a_id, b_id }`
- Node se suscribe desde un `SocialEventsSubscriber` singleton y despacha a:
  - `BlocksCache` para `block.*`
  - `FriendshipsCache` (nuevo, análogo pero para visibilidad de rooms privadas) para `friendship.*`

  **Las dos caches viven separadas**; un solo canal multiplexa, el subscriber enruta por `type`.
- Al recibir evento, se invalida la entrada del par ordenado en la cache correspondiente, no la cache completa.
- Formato de evento: JSON UTF-8. Regla transversal de CLAUDE.md §9 — events must be versioned.
- Idempotencia y orden:
  - Si `type == x.created` y la cache tiene un `created` con `seq` mayor, se ignora (out-of-order).
  - Si la cache tiene `removed` con `seq` mayor que el `created` entrante, el estado final sigue siendo `removed`.
  - Las caches guardan el último `seq` aplicado por par para resolver llegadas fuera de orden sin consultar Postgres.

**Resync post-desconexión (precisión v3 del owner)**

Si `SocialEventsSubscriber` pierde conexión con Redis:

1. Se marca `socialEvents.state = degraded` y se emite métrica `arena_social_pubsub_state{state="degraded"}`.
2. Durante la degradación, **las caches no pueden servir entradas previas**:
   - En cuanto el estado cambia a `degraded`, `BlocksCache` y `FriendshipsCache` se marcan como `invalid` (no `clear` todavía — ver siguiente punto).
   - **Prohibido devolver valores cacheados anteriores a la caída** aunque su TTL siga vigente: el subscriber no puede probar que esos valores sigan reflejando el estado de Postgres.
   - Toda lectura mientras `state = degraded` o `state = resyncing` consulta Laravel directamente vía el endpoint interno con single-flight; nunca al cache.
3. Al reconectar el socket pub/sub:
   - El subscriber vacía `BlocksCache` y `FriendshipsCache` por completo (`cache.clear()`), pasa a `state = resyncing`.
   - Cada lookup subsiguiente hace single-flight contra Laravel vía `/internal/social/blocks/{a}/{b}` (y el análogo para friendships), reconstruyendo cache on-demand desde la fuente persistente.
   - Solo cuando se completa el primer ciclo de eventos recibidos sin error (p. ej. recibir un heartbeat o el primer evento de la ventana post-reconexión) el estado pasa a `connected` y la cache vuelve a servir resultados.
   - Se loguea `social.pubsub.resync` estructurado con duración de la degradación.
4. Backoff de reconnect: 250 ms → 5 s exponencial, sin techo (reconexión eventual).

Esto garantiza que cualquier evento perdido durante la caída queda cubierto por reconstrucción desde Postgres, no por espera al TTL ni por servir valores potencialmente stale.

> **Explícito**: SW-05 no introduce Redis Streams, outbox pattern ni ninguna dependencia nueva. La durabilidad se obtiene exclusivamente desde Postgres como fuente de verdad.

### B.3 Qué pedir al owner

| # | Pregunta                                                      | Default propuesto                                                                                                  |
| - | ------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ |
| 4 | ¿Un único canal `arena:social:events` o uno por evento?       | **Uno solo**, discriminado por `type`. Simplifica el subscriber y mantiene orden total por conexión.               |
| 5 | ¿Qué pasa si Node se desconecta de Redis pub/sub?             | **Resync completo** al reconectar: `cache.clear()` + reconstrucción on-demand desde Laravel (no depender del TTL). Backoff 250 ms → 5 s.  |
| 6 | ¿Persistimos los eventos (replay al reconectar) o fire-forget? | **Fire-forget** en v1. La consistencia post-caída se recupera por §B.2 resync, no por replay. Streams queda fuera de SW-05.              |

---

## C. Admin UI (Filament)

### C.1 Alcance mínimo

Tres flujos administrativos:

1. **Reports** — listar pendientes de `user_reports` (nombre real del esquema), ver mensaje reportado con contexto (±5 msgs), resolver con decisión (`dismiss`, `warn`, `mute_24h`, `ban`), registrar `admin_actions`.
2. **Retention holds** — listar mensajes con `retention_hold_until` activo, extender o liberar, ver reports asociados.
3. **Ban/Unban** — cambiar `UserStatus` con motivo obligatorio. Al banear:
   - Marcar la fila `users` como `banned` con razón y timestamp UTC.
   - Revocar **todas** las filas de `refresh_tokens` del usuario marcando la familia como `reused` (invalida rotación futura).
   - Publicar evento `user.banned` en `arena:social:events` (versionado, con `event_id` y `seq` como §B.2) para que el game-server cierre todas las sesiones WS activas del usuario inmediatamente (`client.leave(4001)` con razón `banned`).
   - El access JWT vigente del usuario expira a lo sumo en 600 s (TTL del access). **Durante esos ≤600 s**, cualquier request a Laravel pasa por un middleware `EnsureUserIsActive` que consulta la columna `users.status` y rechaza con 401 si es `banned`. Esto corta el access JWT stale para la API; el WS ya fue cerrado por el paso anterior.
4. **Mute temporal** — `mute_24h` persiste en columna `users.muted_until TIMESTAMPTZ NULL` (nueva, con CHECK `muted_until > created_at OR muted_until IS NULL`). Enforcement:
   - Laravel al ingresar un mensaje por `/internal/chat/batch`: si `muted_until > now()` UTC, el server del chat (Node) rechaza el `chat:send` **antes** de batch, con `reason: muted` y `until` UTC. Esto requiere que Node conozca `muted_until`; se propaga por el mismo canal pub/sub `arena:social:events` con evento `user.muted` / `user.unmuted` (ajuste a §B.2).
   - Si Node no se enteró del mute (pub/sub degradado), Laravel rechaza el batch con `409 muted_user` y Node descarta el mensaje al retry.

### C.2 Diseño

- Panel Filament en `/admin` (Laravel), protegido por policy `AdminAccessPolicy` (users con `role = admin`, nuevo campo nullable en `users` con CHECK enum).
- **Superficie privada (ajuste del owner)**: `/admin` no se publica en el host principal. Se sirve bajo un hostname separado (`admin.arena.local` en dev, `admin.<dominio>` en prod) con:
  - Nginx vhost dedicado con allowlist de IPs del equipo + Basic Auth adicional (defensa en profundidad previa al login Laravel).
  - HSTS, `X-Frame-Options: DENY`, CSP estricto.
  - Sin rutas públicas: la raíz `/` del host devuelve 404.
- Autenticación aplicación: session cookie Laravel estándar + 2FA TOTP (fuera de SW-05, se contempla en SW-06 Security Hardening). Mientras tanto, la combinación allowlist IP + Basic Auth + policy cubre el gap.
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

**Acceso al endpoint (ajuste del owner)**: `/metrics` **no** se publica en el host principal. Nginx lo expone solo en la interfaz privada del VPS (loopback / tailnet) con allowlist por IP del scraper. Si no es posible aislar por red, se protege con Basic Auth (`METRICS_BASIC_USER` + `METRICS_BASIC_PASS` en env del VPS, nunca en repo). Scraping desde Internet público está prohibido.

**Cardinalidad (ajuste del owner)**: **prohibido** usar como label `user_id`, `session_id`, `trace_id`, `request_id`, UUIDs, IPs, user agents o cualquier atributo por-usuario. Los labels permitidos son enumeraciones chicas y bounded. Si un atributo high-cardinality es necesario para diagnóstico, va a logs estructurados (§D.2), no a métricas.

Mínimo set con tipos corregidos:

**Node (`arena_` prefix)**

| Métrica                                             | Tipo       | Labels permitidos                       | Comentario                                              |
| --------------------------------------------------- | ---------- | --------------------------------------- | ------------------------------------------------------- |
| `arena_ws_connections`                              | gauge      | `room_type` ∈ {lobby, room}             | Conexiones activas ahora (no `_total`).                 |
| `arena_ws_connections_opened_total`                 | counter    | `room_type`                             | Conexiones abiertas acumuladas.                         |
| `arena_ws_connections_closed_total`                 | counter    | `room_type`, `reason` ∈ enum bounded    | Cerradas acumuladas.                                    |
| `arena_ws_handshake_duration_seconds`               | histogram  | —                                       | Duración del handshake JWT.                             |
| `arena_ws_reconnect_attempts_total`                 | counter    | `outcome` ∈ {success, failed, timeout}  | Suma de intentos; el ratio se deriva en Grafana.        |
| `arena_chat_messages_total`                         | counter    | `scope` ∈ {lobby,room,direct}, `direction` ∈ {in,out} | Mensajes procesados.                        |
| `arena_chat_broadcast_latency_seconds`              | histogram  | `scope`                                 | Ingest → fan-out.                                        |
| `arena_move_broadcast_latency_seconds`              | histogram  | —                                       | Req → broadcast.                                         |
| `arena_batch_sender_queue_depth`                    | gauge      | —                                       | Mensajes en buffer.                                      |
| `arena_batch_sender_failures_total`                 | counter    | `reason` ∈ enum bounded                 | Fallos del POST interno.                                 |
| `arena_blocks_cache_hits_total`                     | counter    | —                                       | Hits; el ratio se deriva (hits / (hits+miss)) en PromQL. |
| `arena_blocks_cache_misses_total`                   | counter    | —                                       | Misses.                                                  |
| `arena_social_pubsub_events_total`                  | counter    | `type` ∈ enum bounded                   | Eventos recibidos por tipo.                              |
| `arena_social_pubsub_state`                         | gauge      | `state` ∈ {connected, degraded, resyncing} | 1/0 por estado.                                        |

**Laravel (`arena_api_` prefix)**

| Métrica                                        | Tipo       | Labels permitidos                             | Comentario                              |
| ---------------------------------------------- | ---------- | --------------------------------------------- | --------------------------------------- |
| `arena_api_http_requests_total`                | counter    | `route_group` ∈ enum bounded, `status_class` ∈ {2xx,3xx,4xx,5xx} | `route` completo y `status` exacto van a logs, no acá. |
| `arena_api_http_duration_seconds`              | histogram  | `route_group`                                 | Latencia por grupo.                     |
| `arena_api_retention_purged_total`             | counter    | `scope` ∈ {lobby, direct, rooms}              | Purgas acumuladas.                      |
| `arena_api_retention_held_total`               | counter    | —                                             | Holds aplicados acumulados.             |
| `arena_api_reports_open`                       | gauge      | —                                             | `user_reports.status = open`.           |
| `arena_api_hmac_rejections_total`              | counter    | `reason` ∈ {timestamp, nonce, signature, kid} | Fallos de validación.                   |

### D.2 Logs estructurados

- Node: ya usa `pino`. Añadir `trace_id` (ULID por conexión) y `session_id` en todos los logs del lifecycle del cliente.
- Laravel: migrar `Log::info` sueltos a channel `structured` con `monolog/processor` que inyecta `request_id`, `user_id` (si aplica), `route`, `method`, `duration_ms`.
- Formato: JSON una línea, UTC ISO 8601 en `@timestamp`.
- PII en logs: nunca loguear email, password hash, refresh token, access token ni body completo de `/internal/chat/batch`. Mensajes de chat: solo `scope`, `sender_id`, `len`, nunca el `body`.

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

Perfil v1 (ajuste del owner):

- **100 clientes concurrentes**, 10 min **de periodo estable** más una fase de **warm-up de 2 min** no considerada para los SLOs. Rampa-up lineal 100 → 100 en 60 s dentro del warm-up.
- 70 % en lobby (movement + chat), 30 % distribuidos en 10 rooms privadas (10 clientes/room).
- Cada cliente: 1 click-to-move cada 3–7 s (jitter aleatorio), 1 chat cada 20–40 s.
- 10 % de los clientes simulan pérdida de red (disconnect + reconnect) cada 60–120 s para ejercitar §A.
- Rate limits respetados por diseño del harness: no inyectar más mensajes de los que SW-04 permite (lobby 5/10s, room 10/10s, direct 20/10s por par).

SLOs a verificar (sobre el periodo estable, no sobre warm-up):

| Métrica                                    | p50       | p95      | p99      | Fuente                                   |
| ------------------------------------------ | --------- | -------- | -------- | ---------------------------------------- |
| `arena_move_broadcast_latency_seconds`     | < 120 ms  | < 250 ms | < 500 ms | Prometheus                               |
| `arena_chat_broadcast_latency_seconds`     | < 150 ms  | < 300 ms | < 600 ms | Prometheus                               |
| `arena_ws_reconnect_attempts_total` ratio success | ≥ 0.99 (derivado PromQL) | — | — | Prometheus  |
| CPU Node                                   | < 60 % avg | —       | —        | `pidstat` / `node_exporter`              |
| CPU Laravel (todos los workers)            | < 50 % avg | —       | —        | idem                                     |
| Errores HMAC                               | 0         | 0        | 0        | `arena_api_hmac_rejections_total`        |
| Mensajes perdidos / duplicados (fan-out)   | 0         | —        | —        | harness: verificación por `message_id`   |

**Verificación de pérdida (ajuste del owner)**: el harness no se queda en comparar contadores. Cada cliente envía mensajes con un `client_seq` incremental y guarda el `message_id` que el server asigna. Un `verifier` consume los fan-outs recibidos por otros clientes y asserts:

- Para cada `message_id` enviado, al menos los destinatarios del scope lo recibieron (según bloqueos y rate limits aplicados).
- Ningún `message_id` se recibió dos veces por el mismo destinatario.
- La secuencia de `message_id` recibidos por un destinatario es monotónica (UUID v7 lo garantiza por tiempo).

**Entorno documentado (ajuste del owner)**: el reporte post-run obligatoriamente incluye:

- Versión exacta de `@arena/game-server`, `@arena/api`, `@arena/web`, Node, PHP, Postgres, Redis (commits + `pnpm -v`, `php -v`).
- Specs del VPS (CPU model, cores, RAM, disco, kernel).
- Latencia red entre el load client y el server (ping p50/p95).
- Comando exacto y variables de entorno.
- Export de dashboards Grafana del periodo estable (JSON + PNGs).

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
2. **Recuperación / rollback (ajuste del owner)**
   - **No** se aplica rollback automático de migraciones. Una migración mergeada en `main` se trata como forward-only.
   - Playbook:
     1. Diagnóstico: identificar si el problema es de código (no toca esquema) o involucra una migración recién aplicada.
     2. **Si no toca esquema**: `git revert` del commit en `main`, nuevo PR, merge, deploy. SLA < 15 min desde el page.
     3. **Si involucra esquema**:
        - Validar compatibilidad del código anterior con el esquema nuevo (una migración aditiva compatible — nuevas columnas nullable, nuevos índices — permite el revert de código sin tocar DB).
        - Si el esquema cambió de forma destructiva (drop/rename/NOT NULL), **no hacer `migrate:rollback`** en prod. Decidir entre: parche forward sobre el esquema actual, o restore desde backup (pg_basebackup + WAL replay al punto previo).
        - El restore desde backup es manual, requiere autorización del owner, y tiene SLA propio (depende del tamaño de la DB; hoy ≤ 30 min).
     4. Postmortem obligatorio en `docs/postmortems/{fecha}-{slug}.md`.
   - Backups: `pg_basebackup` diario a storage externo + WAL archiving continuo. Verificación de restore mensual. Documentar comando + ubicación en el runbook.
3. **Rotación de claves**
   - JWT: `docs/security/jwt-key-rotation.md` ya existe; linkear.
   - HMAC: documentar flow `ARENA_HMAC_ACTIVE_KID` dual-kid durante 24 h, flip, retirar vieja a los 7 días.
4. **Flush selectivo de Redis**
   - `redis-cli --scan --pattern 'arena:*'` para auditar; nunca `FLUSHDB` ciego por el namespacing compartido con otros proyectos (gliiphs, pos-saas).
   - Comandos idempotentes documentados para: clear cache de blocks, re-set tickets, limpiar nonces (nunca en caliente — rompe idempotencia).
5. **Resolución de incidentes frecuentes**
   - Game-server no acepta conexiones → check Redis presence + JWT public key.
   - Chat batch failing → inspeccionar `arena_batch_sender_failures_total`. **Importante (ajuste del owner)**: la cola interna del `BatchSender` y su dead letter viven **en memoria del proceso Node y no son durables**. Un restart del game-server o un crash pierden los mensajes que no alcanzaron a persistirse vía `/internal/chat/batch`. El runbook documenta esto como limitación conocida del Social World v1; la mitigación es un reinicio controlado que drene primero (SIGTERM esperando 10 s el flush del batch) y, en incidente duro, aceptar la pérdida localizada y comunicar.
   - Admin UI 500 → logs estructurados + `admin_actions` recientes.
6. **Procedimiento de incident response**
   - On-call playbook: severidad, comunicación (fuera de alcance — placeholder), postmortem template.

---

## G. Checklist de seguridad cerrado

Al final de SW-05 se tilda la lista completa en `docs/security/social-world-checklist.md`:

- [ ] JWT RS256, access TTL 600 s, refresh TTL 30 d, rotación con `family_id` y reuse detection.
- [ ] HMAC `/internal/chat/batch` con tolerance 300 s, nonce SET NX EX 360 atomic, kid rotation documentada.
- [ ] Rate limits **tal como quedaron aprobados en SW-04** (sin cambiarlos en SW-05, ajuste del owner):
  - Movement: 4 destinos/s por sesión.
  - Chat lobby: 5 msg / 10 s por sesión (token-bucket, [`ChatRateLimiter`](apps/game-server/src/chat/ChatRateLimiter.ts) `LOBBY_RATE`).
  - Chat room: 10 msg / 10 s por sesión (`ROOM_RATE`).
  - Chat direct: 20 msg / 10 s por par de usuarios (`DIRECT_RATE`).
- [ ] Safe rendering: `v-text`, no `v-html`, no URL auto-linkify, mentions resueltas server-side.
- [ ] Reports (`user_reports`) bloquean purga (retention_hold_until + NOT IN `user_reports` abiertos).
- [ ] Blocks bidireccionales en DM y en fan-out WS.
- [ ] CHECK constraints en `users.status`, `users.role`, `chat_messages.scope`, `user_reports.status`, `admin_actions.action`.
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

## J. Decisiones del owner — firmadas 2026-12-18 (v3, final)

Las 14 decisiones del borrador inicial quedan aprobadas; los ajustes de v2 y las 2 precisiones finales de v3 se integran en §A–G como cambios normativos. Resumen consolidado:

| #  | Decisión                                                                                                                                                      | Estado    |
| -- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------- |
| 1  | Ventana de `allowReconnection` = **15 s**.                                                                                                                    | Aprobado  |
| 2  | `chat:catchup` server-side con N=50 + `since_msg_id`; autorización `canJoin` re-ejecutada en cada reconexión; sin duplicados por filtrado por `id`.           | Aprobado  |
| 3  | Métricas de reconexión expresadas como counter `arena_ws_reconnect_attempts_total{outcome}`; el ratio success se deriva en PromQL.                            | Ajustado  |
| 4  | Canal único `arena:social:events`, discriminado por `type`, con `event_id` UUID v7 y `seq` monotónico global (`INCR` antes de `PUBLISH`).                    | Ajustado  |
| 5  | Si pub/sub cae: `BlocksCache` y `FriendshipsCache` se vacían al reconectar y se reconstruyen desde Laravel. **No** se depende del TTL de 60 s.                | Ajustado  |
| 6  | Pub/sub fire-forget en v1 (sin Streams). Caches separadas para blocks y friendships.                                                                          | Ajustado  |
| 7  | `users.role` enum `{user, admin}` con CHECK, nullable → default `user`.                                                                                       | Aprobado  |
| 8  | Ban = `status = banned` + revoca refresh tokens + publica `user.banned` para cerrar WS vivos + middleware `EnsureUserIsActive` tapa el access JWT stale (≤600 s). | Ajustado  |
| 9  | `mute_24h` persiste en columna `users.muted_until TIMESTAMPTZ`; enforcement en Node vía pub/sub + guard en Laravel (`409 muted_user`).                        | Nuevo     |
| 10 | 2FA admin se difiere a SW-06. Mitigación v1: `/admin` sobre hostname privado con allowlist de IP + Basic Auth + policy.                                        | Ajustado  |
| 11 | Grafana dashboard versionado en el repo (`infrastructure/grafana/arena-social-world.json`).                                                                   | Aprobado  |
| 12 | Alertas mínimas: `arena_batch_sender_failures_total` rate > 0.1/s por 5 min; `arena_api_hmac_rejections_total{reason!="nonce"}` > 0 por 1 min.                | Aprobado  |
| 13 | Retención de logs 30 d local; agregador externo fuera de SW-05.                                                                                               | Aprobado  |
| 14 | Load test: 100 clientes, warm-up 2 min + 10 min estables, reportar p50/p95/p99, verificación por `message_id`, entorno completamente documentado.             | Ajustado  |

**Ajustes transversales integrados (v2 + v3)**:

- `/metrics` protegido: sin exponer en Internet, allowlist IP + Basic Auth. Prohibidos labels de alta cardinalidad (`user_id`, `session_id`, `trace_id`).
- Semántica de métricas corregida: `arena_ws_connections` gauge, `_opened_total` / `_closed_total` counters; cache hit ratio derivado de dos counters.
- Rate limits **no se tocan** en SW-05; se citan los de SW-04 verbatim (lobby 5/10s, room 10/10s, direct 20/10s, movement 4/s).
- Tabla real `user_reports` (no `reports`).
- Rollback de migraciones sustituido por procedimiento de recuperación con backups y análisis de compatibilidad de esquema.
- Dead letter del `BatchSender` documentado como no durable.
- `/admin` sobre hostname privado con allowlist de IP + Basic Auth.

**Precisiones v3 (finales)**:

- **Identidad vs orden**: `message_id` (UUID v7) sirve para idempotencia/identidad; **el orden de mensajes se decide por el cursor compuesto `(created_at, id)`** sobre la tx commit time de Postgres. No se asume monotonía global de UUID v7 entre procesos concurrentes. Índices de soporte: uno parcial por scope sobre las columnas reales del esquema (`chat_messages` no tiene `scope_key`; discrimina por `room_id` en rooms y `(sender_id, recipient_id)` par ordenado en DM) — detalle en §A.2.
- **Pub/Sub no durable**: Redis Pub/Sub es best-effort. `INCR` y `PUBLISH` **no son atómicos** — saltos de `seq` son esperables ante crashes entre ambos y no se tratan como inconsistencia. Durante `degraded` / `resyncing` **las caches quedan inválidas**: toda lectura va directo a Laravel con single-flight; prohibido servir valores cacheados anteriores a la caída aunque el TTL siga vigente. La durabilidad se obtiene exclusivamente desde Postgres. **No se introducen Streams, outbox ni nuevas dependencias.**

**Gate para abrir SW-05.2**

Owner aprueba esta versión del RFC con firma expresa. Al mergear PR #6:

1. `develop` sincroniza con `main` por fast-forward.
2. Se corta `feature/sw-05.2` desde `main`.
3. **Alcance autorizado de SW-05.2 — exclusivamente**:
   - Canal pub/sub `arena:social:events` (publisher en Laravel, suscriptor `SocialEventsSubscriber` en Node).
   - `BlocksCache` invalidation vía evento.
   - Reglas de resync §B.2 (caches inválidas durante `degraded`/`resyncing`, reconstrucción desde Postgres).
   - Pruebas reales contra Redis (no mocks).
4. **Fuera de SW-05.2**: reconexión WS (SW-05.3), observabilidad (SW-05.4), admin UI (SW-05.5), load test (SW-05.6), runbook (SW-05.7), Chess Engine.
