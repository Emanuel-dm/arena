# THE ARENA — Social World Architecture Pack v1.0

| Propiedad      | Definición                                          |
| -------------- | --------------------------------------------------- |
| Documento      | RFC / Technical Architecture                        |
| Hito           | Social World v1.0                                   |
| Fecha          | 2026-12-11                                          |
| Estado         | **Propuesto** — pendiente aprobación arquitectónica |
| Dependencias   | Identity Core v1.1 (aprobado)                       |
| Siguiente hito | Chess Engine v1.0 (no incluido)                     |

> Este RFC se lee **antes** de escribir código del Social World. Rige el diseño; cualquier desviación requiere RFC suplementario.

---

## 1. Scope

### 1.1 Incluido

| Módulo            | Responsabilidad                                                                  |
| ----------------- | -------------------------------------------------------------------------------- |
| Social Foundation | Perfiles públicos, amistades, bloqueos                                           |
| Presence          | Online / offline / idle efímero, multi-sesión                                    |
| Lobby             | Mundo central isométrico persistente (lógicamente), capacidad limitada por shard |
| Private Rooms     | Instancias efímeras con permisos propios                                         |
| Movement          | Avatares isométricos validados por servidor                                      |
| Chat              | Global del lobby, de sala y privado (1:1)                                        |
| Invitations       | Entre amigos o directas                                                          |
| WebSocket Auth    | JWT RS256 en el handshake de Colyseus                                            |

### 1.2 Excluido explícitamente

- Partidas de ajedrez y matchmaking (Chess Engine v1.0, próximo hito).
- Economía monetaria, apuestas, premios en COP (sigue DESHABILITADA — ver Architecture Pack §9).
- Verificación de edad (Compliance, Fase 05 del plan global).
- Verificación de email (ya hay columna, workflow pendiente).
- Cosméticos, marketplace, inventario.
- Moderación automática de chat (detectores de spam/toxicidad): reportes manuales + rate limits son el MVP.
- Push notifications / mobile.
- Horizontal scaling: **un** proceso Node por entorno (Architecture Pack §10).
- Voz / audio.

### 1.3 Restricciones heredadas

- Backend autoritativo (principio §3 del Architecture Pack).
- Laravel = única fuente de verdad de identidad y datos sociales persistentes.
- Node + Colyseus = autoridad sobre estado efímero del mundo.
- No duplicar contratos (packages/contracts, packages/game-protocol).
- Sin Kubernetes, sin sharding horizontal en v1.

---

## 2. Decisión arquitectónica central

Mantener la **separación Laravel / Node / Redis / PG** del Architecture Pack, aplicada al Social World:

| Sistema              | Qué posee                                                                                                              |
| -------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| Laravel (PostgreSQL) | Perfiles públicos, amistades, bloqueos, invitaciones persistentes, historial de reportes, auditoría social.            |
| Node + Colyseus      | Estado efímero del lobby y salas: posición del avatar, chat en tiempo real, presencia con heartbeat, matching de sala. |
| Redis                | Presencia coalesced, coordinación entre API y Game Server (pub/sub), rate limits por canal.                            |
| Vue + Phaser         | Render isométrico, input de usuario, chat UI; nunca decide autoridad.                                                  |

**Flujo de verdad** para un dato social:

1. Mutación persistente → Laravel REST (ej. aceptar solicitud de amistad).
2. Laravel publica evento interno → Redis pub/sub canal `arena:social:events`.
3. Game Server suscripto → actualiza su cache en memoria si afecta a una sesión activa (ej. añadir amigo a lista online) y notifica al cliente via WebSocket.
4. El cliente recibe la verdad vía WS si está conectado, o la lee de REST en la próxima carga.

Los eventos realtime "puros" (posición, chat de sala) jamás pasan por Laravel: viven en Colyseus y se persisten solo si hay auditoría obligatoria (chat se persiste de forma asíncrona vía Laravel desde un worker).

---

## 3. Dominios Laravel

### 3.1 Módulos del namespace `App\Domain\Social\`

```
App\Domain\Social\
  Profiles\        Perfil publico sobre User
  Relationships\   Friendships + Blocks
  Invitations\     Invitaciones a salas / amistad
  Rooms\           Metadata persistente de salas privadas
  Chat\            Persistencia historica (asincrona) y moderacion
  Reports\         Reportes de usuarios
  Presence\        Lectura de Redis (no autoridad)
```

### 3.2 Esquema PostgreSQL

Nuevas tablas (UUID v7 en todas las PK). Convención: `created_at`, `updated_at` en todo lo mutable; `deleted_at` solo donde haya histórico necesario.

#### `player_profiles`

Perfil público. **1:1 con users**. Se crea al registrarse.

| col                    | tipo               | notas                                       |
| ---------------------- | ------------------ | ------------------------------------------- |
| user_id                | uuid PK            | FK → users.id ON DELETE CASCADE             |
| avatar_seed            | string(64)         | semilla determinista para generar el sprite |
| bio                    | text nullable      | 0..280 chars, moderación en write           |
| banner_color           | string(7)          | `#RRGGBB`, CHECK regex                      |
| xp_total               | int default 0      | XP acumulado (no monetario)                 |
| level                  | int default 1      | derivable de xp_total pero cacheado         |
| last_seen_at           | timestamp nullable | actualizado al desconectar                  |
| created_at, updated_at |                    |                                             |

Índices: `(level)` para leaderboards sociales futuros, `(last_seen_at)` para "jugadores activos".

#### `friendships`

Relación simétrica almacenada como **par ordenado** (user_a_id < user_b_id lexicográficamente) para evitar duplicación.

| col                    | tipo               | notas                               |
| ---------------------- | ------------------ | ----------------------------------- |
| id                     | uuid v7 PK         |                                     |
| user_a_id              | uuid               | FK users CASCADE, CHECK < user_b_id |
| user_b_id              | uuid               | FK users CASCADE                    |
| requested_by           | uuid               | FK users, must be a o b             |
| status                 | enum               | `pending` / `accepted` / `declined` |
| accepted_at            | timestamp nullable |                                     |
| created_at, updated_at |                    |                                     |

UNIQUE `(user_a_id, user_b_id)`. CHECK `user_a_id < user_b_id`. CHECK `requested_by IN (user_a_id, user_b_id)`.

#### `blocks`

Direccional: `blocker_id` bloquea a `blocked_id`. No es simétrico.

| col        | tipo                 | notas            |
| ---------- | -------------------- | ---------------- |
| id         | uuid v7 PK           |                  |
| blocker_id | uuid                 | FK users CASCADE |
| blocked_id | uuid                 | FK users CASCADE |
| reason     | string(140) nullable |                  |
| created_at |                      |                  |

UNIQUE `(blocker_id, blocked_id)`. CHECK `blocker_id != blocked_id`.

#### `rooms`

Metadatos persistentes de salas privadas. El estado runtime vive en Node; esto es la "definición" (nombre, dueño, capacidad).

| col                                | tipo                 | notas                             |
| ---------------------------------- | -------------------- | --------------------------------- |
| id                                 | uuid v7 PK           |                                   |
| owner_id                           | uuid                 | FK users CASCADE                  |
| name                               | string(60)           |                                   |
| slug                               | string(32)           | UNIQUE, `[a-z0-9-]{3,32}`         |
| visibility                         | enum                 | `public` / `unlisted` / `private` |
| capacity                           | smallint             | CHECK BETWEEN 2 AND 20 (v1)       |
| join_code                          | char(8) nullable     | solo para visibility=unlisted     |
| topic                              | string(100) nullable |                                   |
| created_at, updated_at, deleted_at |                      |                                   |

Índices: `(owner_id)`, `(visibility)`.

#### `room_memberships`

Participación persistente (whitelist / banlist). El "estar actualmente en la sala" vive en Node.

| col                    | tipo       | notas                                       |
| ---------------------- | ---------- | ------------------------------------------- |
| id                     | uuid v7 PK |                                             |
| room_id                | uuid       | FK rooms CASCADE                            |
| user_id                | uuid       | FK users CASCADE                            |
| role                   | enum       | `owner` / `moderator` / `member` / `banned` |
| created_at, updated_at |            |                                             |

UNIQUE `(room_id, user_id)`.

#### `invitations`

Invitaciones genéricas (amistad, sala, futuro: partida).

| col                    | tipo          | notas                                                       |
| ---------------------- | ------------- | ----------------------------------------------------------- |
| id                     | uuid v7 PK    |                                                             |
| kind                   | enum          | `friendship` / `room`                                       |
| sender_id              | uuid          | FK users CASCADE                                            |
| recipient_id           | uuid          | FK users CASCADE                                            |
| room_id                | uuid nullable | FK rooms CASCADE (sólo kind=room)                           |
| status                 | enum          | `pending` / `accepted` / `declined` / `expired` / `revoked` |
| expires_at             | timestamp     |                                                             |
| created_at, updated_at |               |                                                             |

CHECK `sender_id != recipient_id`. CHECK `(kind = 'room') = (room_id IS NOT NULL)`.

#### `chat_messages`

**Histórico asíncrono** del chat del lobby y de salas. El chat realtime vive en Node; un worker lo persiste en batch cada N segundos para auditoría y moderación.

| col          | tipo          | notas                                               |
| ------------ | ------------- | --------------------------------------------------- |
| id           | uuid v7 PK    |                                                     |
| scope        | enum          | `lobby` / `room` / `direct`                         |
| room_id      | uuid nullable | para scope=room                                     |
| sender_id    | uuid          | FK users SET NULL (para dejar historia tras delete) |
| recipient_id | uuid nullable | para scope=direct                                   |
| body         | text          | 1..500 chars                                        |
| sent_at      | timestamp     | timestamp del evento realtime, no inserted_at       |
| created_at   |               | insert time                                         |

Índices: `(scope, room_id, sent_at)`, `(sender_id, sent_at)`, `(recipient_id, sent_at)` para DMs.

> Los mensajes directos tienen retención 30 días (tabla con partición futura); los de sala persisten mientras exista la sala; los del lobby se podan a 24h.

#### `user_reports`

| col                    | tipo          | notas                                                            |
| ---------------------- | ------------- | ---------------------------------------------------------------- |
| id                     | uuid v7 PK    |                                                                  |
| reporter_id            | uuid          | FK users SET NULL                                                |
| reported_id            | uuid          | FK users CASCADE                                                 |
| category               | enum          | `chat_abuse` / `harassment` / `impersonation` / `spam` / `other` |
| evidence_message_id    | uuid nullable | FK chat_messages SET NULL                                        |
| notes                  | text nullable |                                                                  |
| status                 | enum          | `open` / `in_review` / `resolved` / `rejected`                   |
| resolved_by            | uuid nullable | FK admin user                                                    |
| created_at, updated_at |               |                                                                  |

### 3.3 Enums centralizados (PHP)

En `App\Domain\Social\Enums\`:

- `FriendshipStatus`: `pending|accepted|declined`
- `BlockDirection` (sólo helpers, no es enum de DB)
- `RoomVisibility`: `public|unlisted|private`
- `RoomRole`: `owner|moderator|member|banned`
- `InvitationKind`, `InvitationStatus`
- `ChatScope`
- `ReportCategory`, `ReportStatus`

Todos con `values()` para CHECK constraints como en Identity.

---

## 4. REST — Laravel API

Prefijo: `/api/v1/`. Todas las rutas autenticadas con el middleware `jwt` de Identity Core salvo las marcadas públicas.

### 4.1 Perfiles

| Verbo | Ruta                              | Descripción                                             |
| ----- | --------------------------------- | ------------------------------------------------------- |
| GET   | `/api/v1/players/:username`       | Perfil público por username. Sin auth → vista reducida. |
| GET   | `/api/v1/players/:username/stats` | Stats sociales (amigos, presencia última)               |
| PATCH | `/api/v1/me/profile`              | Actualiza avatar_seed, bio, banner_color                |

### 4.2 Amistades

| Verbo  | Ruta                              | Descripción                       |
| ------ | --------------------------------- | --------------------------------- |
| GET    | `/api/v1/me/friends`              | Lista de amistades aceptadas      |
| GET    | `/api/v1/me/friend-requests`      | Entrantes pendientes              |
| POST   | `/api/v1/friendships`             | Body: `{username}` → crea pending |
| POST   | `/api/v1/friendships/:id/accept`  |                                   |
| POST   | `/api/v1/friendships/:id/decline` |                                   |
| DELETE | `/api/v1/friendships/:id`         | Unfriend o cancelar request       |

### 4.3 Bloqueos

| Verbo  | Ruta                 | Descripción                 |
| ------ | -------------------- | --------------------------- |
| GET    | `/api/v1/me/blocks`  |                             |
| POST   | `/api/v1/blocks`     | Body: `{username, reason?}` |
| DELETE | `/api/v1/blocks/:id` |                             |

### 4.4 Salas (metadata)

| Verbo  | Ruta                                         | Descripción                                  |
| ------ | -------------------------------------------- | -------------------------------------------- |
| GET    | `/api/v1/rooms?visibility=public&cursor=...` | Listado paginado por cursor                  |
| GET    | `/api/v1/rooms/:slug`                        | Detalles de sala                             |
| POST   | `/api/v1/rooms`                              | Crea sala (devuelve `ws_ticket` para entrar) |
| PATCH  | `/api/v1/rooms/:slug`                        | Dueño/moderador; nombre, topic, capacidad    |
| DELETE | `/api/v1/rooms/:slug`                        | Soft delete; expulsa del runtime             |
| POST   | `/api/v1/rooms/:slug/members`                | Promover/degradar/banear                     |

### 4.5 Invitaciones

| Verbo | Ruta                              | Descripción                                    |
| ----- | --------------------------------- | ---------------------------------------------- |
| GET   | `/api/v1/me/invitations?kind=...` |                                                |
| POST  | `/api/v1/invitations`             | Body: `{kind, recipient_username, room_slug?}` |
| POST  | `/api/v1/invitations/:id/accept`  |                                                |
| POST  | `/api/v1/invitations/:id/decline` |                                                |
| POST  | `/api/v1/invitations/:id/revoke`  | Solo emisor                                    |

### 4.6 WS Ticket (handshake)

**Decisión clave**: Node no habla directamente con la DB de users; el handshake usa **el access token JWT** de Identity Core como credencial. No se emite otro token por sala — se autoriza por scope y pertenencia consultada a Redis.

| Verbo | Ruta                            | Descripción                                                                                                                                                 |
| ----- | ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------- |
| POST  | `/api/v1/ws/lobby/ticket`       | Devuelve `{ws_url, authorization_hint}`. No emite nuevo secreto; el cliente simplemente usa su access_token en el handshake.                                |
| POST  | `/api/v1/ws/rooms/:slug/ticket` | Igual, pero valida pertenencia primero y publica en Redis `arena:room:{slug}:allowed:{user_id}` con TTL de 60s para que Node confirme autorización en O(1). |

> Rationale: evitamos emitir y rotar un segundo token. Node verifica RS256 (ya implementado), y consulta Redis para autorización fine-grained por sala.

### 4.7 Chat (histórico)

| Verbo | Ruta                                                | Descripción                           |
| ----- | --------------------------------------------------- | ------------------------------------- |
| GET   | `/api/v1/chat/direct/:username?before=...&limit=50` | DMs paginados                         |
| GET   | `/api/v1/rooms/:slug/chat?before=...`               | Chat de sala                          |
| POST  | `/api/v1/chat/direct`                               | DM via REST (fallback cuando WS down) |

### 4.8 Reports

| Verbo | Ruta                 | Descripción          |
| ----- | -------------------- | -------------------- |
| POST  | `/api/v1/reports`    | Crea reporte         |
| GET   | `/api/v1/me/reports` | Mis reportes creados |

### 4.9 Formatos y errores

- **API Resources** (JsonResource) para toda respuesta pública.
- Paginación: cursor-based (`?cursor=<opaque>&limit=`), nunca offset en listas grandes.
- Errores: `{"message": "...", "errors": {...}}` (formato Laravel estándar).
- Rate limits: register/login ya definidos; añadir aquí → `friendships POST`: 20/hora/user. `rooms POST`: 10/hora/user. `chat/direct POST`: 60/min/user.

---

## 5. WebSocket protocol — game-server (Colyseus)

### 5.1 Handshake

```
Client → wss://api.thearena.local/realtime/<room-type>?token=<access_jwt>
          (o via Nginx: wss://thearena.com/realtime/...)

Server (Node) → verifyToken(jwt) [ya implementado en apps/game-server/src/auth/jwt.ts]
              → extrae sub = user_id
              → según room-type:
                   lobby       → autoriza por scope 'lobby:join'
                   room:<slug> → consulta Redis `arena:room:{slug}:allowed:{user_id}`
                                 (set por Laravel al emitir ticket)
              → onJoin  → cargar perfil mínimo de Redis (o solicitar a Laravel vía GET /internal/profiles/:id)
```

Si el token es inválido, expirado o el usuario no está autorizado → close code `4401`. El cliente nunca recibe mensajes antes del handshake completo.

### 5.2 Tipos de sala Colyseus

```
LobbyRoom              — una sola instancia global en v1 (capacidad ~200)
RoomRoom (naming TBD)  — una instancia por slug de sala privada
```

Capacidad del Lobby en v1: 200 usuarios concurrentes. Al exceder → `4409 Lobby full` + sugerencia al cliente de reintentar en Nms.

### 5.3 Vocabulario de mensajes (versionado)

Declarado en `packages/game-protocol` para que Vue y Node compartan los tipos.

```ts
// packages/game-protocol/src/social.ts
export const SOCIAL_PROTOCOL_VERSION = '1.0.0'

// Cliente → Servidor
export type ClientMessage =
  | { t: 'move'; x: number; y: number; dir: 0 | 1 | 2 | 3 | 4 | 5 | 6 | 7 } // target tile
  | { t: 'chat'; body: string } // chat del canal actual
  | { t: 'wave'; target_user_id?: string } // emote basico
  | { t: 'presence'; state: 'active' | 'idle' } // cliente notifica idle
  | { t: 'ping'; nonce: number }

// Servidor → Cliente (patches de estado)
export type ServerMessage =
  | { t: 'hello'; you: SelfSnapshot; room: RoomSnapshot }
  | { t: 'presence'; user_id: string; state: PresenceState }
  | { t: 'move'; user_id: string; from: Tile; to: Tile; started_at: number }
  | { t: 'chat'; message_id: string; sender_id: string; body: string; sent_at: number }
  | { t: 'joined'; user: PlayerPublic }
  | { t: 'left'; user_id: string }
  | { t: 'error'; code: string; detail?: string }
  | { t: 'pong'; nonce: number; server_time: number }
```

El estado sincronizado del Colyseus Schema vive aparte de estos mensajes (schema binario). Los mensajes anteriores son el canal de comandos; el Schema es el canal de estado continuo.

### 5.4 Reglas de contrato

- **Toda clave de mensaje es corta** (`t`, `x`, `y`) para reducir bytes bajo serialización MsgPack.
- **Versionado** en el handshake: cliente envía `protocol_version` en query; si mayor difiere → `4426 Protocol version mismatch`.
- **Idempotencia** en writes del cliente (`chat` carga `nonce` para que el servidor descarte duplicados).
- **Sin PII** en mensajes salvo username público; nunca email, nunca hash.

---

## 6. Modelo de presencia

### 6.1 Estados

- `online` — hay al menos una sesión WebSocket viva con heartbeat dentro de los últimos 30s.
- `idle` — el cliente notificó `{t:'presence', state:'idle'}` (tab background o input mouseless >5min).
- `offline` — no hay sesión viva.

### 6.2 Multi-sesión

Un usuario puede tener varias sesiones simultáneas (móvil + desktop). Cada conexión obtiene un `session_id` (ULID generado por Node). La presencia agregada del usuario es:

- `online` si alguna sesión está active.
- `idle` si todas las sesiones son idle.
- `offline` si no quedan sesiones.

### 6.3 Almacenamiento Redis

```
Clave                                          Tipo    TTL     Contenido
arena:presence:session:{session_id}            HASH    35s     user_id, state, room_type, room_id, last_heartbeat_ms
arena:presence:user:{user_id}:sessions         SET     45s     session_ids activos
arena:presence:user:{user_id}:state            STRING  60s     online|idle (derivado, cached)
arena:presence:room:{slug}:members             SET     90s     user_ids presentes
arena:room:{slug}:allowed:{user_id}            STRING  60s     ticket de entrada otorgado por Laravel
```

Heartbeat cliente: 10s. Node extiende TTL con `EXPIRE`. Si el TTL expira en session key, Node lo detecta en su barrido de limpieza cada 5s (o por Keyspace notifications si están disponibles) y propaga `left`/`presence:offline`.

### 6.4 Propagación

Cambios de presencia se publican por Redis pub/sub en `arena:presence:events`. El único suscriptor es Node mismo (otros procesos de Node en el futuro). Laravel no se suscribe: lee presencia del endpoint `GET /api/v1/players/:username/stats` que consulta `arena:presence:user:{user_id}:state`.

---

## 7. Movement protocol

### 7.1 Representación del mundo

- Tile isométrico 64×32 px (ratio 2:1), ver referencias en `docs/design/references/`.
- Mundo: grid cartesiano `WxH` tiles. Para el lobby v1: 40×30 tiles. Salas privadas: configurable (10×10 a 32×32).
- Mapa definido como JSON con capas: `terrain[ ]`, `collision[ ]` (bool), `spawn_points[ ]`, `interact[ ]` (futuro).
- Mapas versionados: en `apps/game-server/src/world/maps/lobby-v1.json` + checksum publicado al handshake para que el cliente valide.

### 7.2 Protocolo

Cliente envía intención de destino:

```
{ t: 'move', x: 12, y: 7 }
```

Servidor:

1. Valida `collision[x][y] == false`.
2. Calcula ruta A\* desde posición actual del usuario a destino. Si no hay ruta → `error { code: 'no_path' }`.
3. Calcula tiempo estimado por tramo (`tile_speed_ms = 200ms` por tile adyacente).
4. Guarda ruta en el schema del jugador: `{ from, path: Tile[], started_at }`.
5. Broadcast `move` a todos los peers en la sala.
6. El cliente interpola; el servidor actualiza posición **nominal** a cada tile tocado.

### 7.3 Antiabuso

- Rate limit: 2 moves/segundo por sesión. Más → silenciosamente descarta.
- Distancia máxima por request: 15 tiles (pathfinding pesado si no).
- Tiles de "colisión social": sillas, mesas — ocupables uno a la vez. Primero en llegar gana el slot; el resto rebota.

### 7.4 Interacciones futuras (fuera de scope v1)

- Sentarse en sofás con animación.
- Emotes contextuales (bailar junto a jukebox).
- Minijuegos contextuales.

v1 implementa solo movement + chat; interactuables quedan para Social World v1.1.

---

## 8. Chat

### 8.1 Canales

- **Lobby**: todos los que están en el LobbyRoom. Rate limit: 5 msg / 10s por usuario.
- **Room**: miembros de una sala. Rate limit: 10 msg / 10s por usuario.
- **Direct (DM)**: 1:1. Usa un "canal virtual" `arena:dm:{min_uid}:{max_uid}` para pub/sub entre sesiones del par. Rate limit: 20 msg / 10s por par.

### 8.2 Validación server-side

- `body` trim + `mb_strlen` ≤ 500.
- Rechazar mensajes vacíos tras trim.
- Mutear a bloqueados: si `sender_id` está en los blocks del receptor, el mensaje nunca se le entrega. El sender igual recibe eco (no se le filtra el saber que fue bloqueado explícitamente, pero tampoco se avisa).
- Antiflood: rate limits + un `nonce` por mensaje (cliente lo incluye; servidor descarta si repetido en 10s).

### 8.3 Persistencia asíncrona

Node mantiene un ring buffer in-memory de los últimos N mensajes por canal. Cada 5s, un worker en Node envía un batch al endpoint interno `POST /internal/chat/batch` de Laravel (autenticado con HMAC compartido entre API y Game Server). Laravel escribe en `chat_messages`.

Pérdida de batch = pérdida de histórico, no de entrega. El mensaje llega en realtime; la persistencia es best-effort para UI de histórico y moderación.

### 8.4 Moderación

v1: sólo reportes manuales (`POST /api/v1/reports`). Los admins reciben `evidence_message_id` → joinean a `chat_messages`. Sin ML de toxicidad en v1.

---

## 9. Seguridad y aislamiento

### 9.1 Autorización por sala (defensa en profundidad)

| Capa                         | Mecanismo                                                                                    |
| ---------------------------- | -------------------------------------------------------------------------------------------- |
| L1 — WS handshake            | JWT RS256 válido + scope correcto                                                            |
| L2 — Ticket Redis            | `arena:room:{slug}:allowed:{user_id}` emitido por Laravel al autorizar la entrada            |
| L3 — Runtime check en onJoin | Node re-consulta Redis antes de añadir al Schema                                             |
| L4 — Mensajes                | Cada `t: 'chat'`, `t: 'move'` se valida contra el jugador que mandó (no se puede impersonar) |

Un cliente no puede entrar a una sala privada sin un ticket vivo en Redis. Los tickets caducan a 60s; si el cliente demora en conectar, Laravel re-emite.

### 9.2 Prevención de leakage cross-room

Cada `Room` Colyseus tiene su `clients[]` aislado. Un mensaje emitido en `Room A` NUNCA se broadcast a `Room B` porque los `Schema` y los `clients` son por instancia.

### 9.3 Trust boundaries

- **Cliente ↔ Game Server**: cliente no confiable. Toda posición, todo chat, toda acción se valida server-side.
- **Game Server ↔ Laravel**: comunicación interna vía HMAC o VPN internal (según infra). Endpoint `/internal/*` no expuesto al público (Nginx lo filtra).
- **Game Server ↔ Redis**: Redis en localhost, protegido por `bind 127.0.0.1` + password si está expuesto. Nunca directo desde cliente.
- **Laravel ↔ Redis**: idem.

### 9.4 Rate limits por conexión

| Evento                      | Límite                           |
| --------------------------- | -------------------------------- |
| `move`                      | 2/s                              |
| `chat`                      | 5/10s (lobby) o 10/10s (sala)    |
| `presence`                  | 1/5s                             |
| `ping`                      | 1/s                              |
| mensajes totales por sesión | 20/s hard cap → desconexión 4429 |

### 9.5 Reportes y bloqueos

- Bloquear a alguien: filtra chats, oculta su avatar en el lobby (opcional v1.1), oculta sus invitaciones.
- Reportar: genera registro en `user_reports`, incluye opcionalmente `message_id` del evento. El moderador en Filament ve la evidencia.

### 9.6 Economía monetaria

Confirmación: el Social World no toca el ledger. Invitaciones, salas y chat no tienen costo. Cuando Finanzas se habilite (post-aprobación regulatoria), solo matchmaking y torneos lo harán; social sigue gratis.

---

## 10. Vue + Phaser — estructura frontend

### 10.1 Separación de responsabilidades (ya definida en Architecture Pack §3.2, aquí concretada)

| Capa                                 | Responsable                                   | Tecnología   |
| ------------------------------------ | --------------------------------------------- | ------------ |
| App shell, nav, auth screens         | Vue 3 + Vue Router                            | HTML/CSS     |
| Formularios (perfil, create room)    | Vue + formkit o nativo                        | HTML         |
| Chat sidebar (lista mensajes, input) | Vue component                                 | HTML         |
| Friend list / invitations panel      | Vue component                                 | HTML         |
| Mundo isométrico                     | Phaser 3 scene embebida                       | Canvas/WebGL |
| Avatares con nombre                  | Phaser GameObjects + DOM overlay para nombres | mix          |
| Minimapa (futuro)                    | Phaser graphics                               | Canvas       |

El `main.ts` monta Vue; una vista `/lobby` incluye un componente `<IsometricWorld>` que inicializa Phaser con un canvas. Vue y Phaser se comunican vía Pinia (store `useWorldStore`).

### 10.2 Estructura de carpetas (dentro de `apps/web/src/`)

```
modules/social/
  pages/
    FriendsPage.vue
    RoomsPage.vue
    ProfilePage.vue
  components/
    FriendList.vue
    ChatPanel.vue
    InvitationsPopover.vue
  services/
    socialApi.ts            REST client (fetch+zod)
  stores/
    useFriendsStore.ts
    useInvitationsStore.ts

modules/world/              (antes 'lobby')
  pages/
    LobbyPage.vue
    RoomPage.vue
  components/
    IsometricWorld.vue      wrapper Vue del canvas Phaser
    PresencePill.vue
  stores/
    useWorldStore.ts        estado espejo del Schema Colyseus
  services/
    realtime.ts             wrapper tipado sobre colyseus.js

game/                       (ya existia, se expande)
  phaser/
    scenes/
      BootScene.ts
      LobbyScene.ts         carga mapa, orquesta sprites
      RoomScene.ts
    objects/
      Avatar.ts             sprite + path interpolation
      TileRenderer.ts
    pathing/
      interpolate.ts        cliente nunca decide ruta, solo interpola
    protocol/
      bindRealtime.ts       traduce mensajes del game-protocol a eventos de Phaser
```

### 10.3 Flujo de autenticación WS

```
1. Vue sabe el access_token (en memoria + httpOnly refresh cookie).
2. LobbyPage.vue -> realtime.ts: colyseus.joinOrCreate('lobby', { token })
3. Colyseus JS envia token en query.
4. Server verifica, onJoin dispara broadcast.
5. Al desmontarse LobbyPage.vue -> leave() limpio.
```

### 10.4 Rendimiento objetivo

- Lobby con 200 avatares: 60 FPS en una laptop media. Si no se alcanza: culling de sprites fuera de viewport.
- Latencia observada de un movement: < 150ms RTT local, < 300ms en LATAM.
- Bundle principal < 500 KB gzip sin assets (assets lazy-load por scene).

---

## 11. Redis keys & TTLs — tabla completa

| Clave                                       | Tipo             | TTL | Dueño                        |
| ------------------------------------------- | ---------------- | --- | ---------------------------- |
| `arena:room:{slug}:allowed:{user_id}`       | STRING           | 60s | Laravel (set) → Node (lee)   |
| `arena:presence:session:{session_id}`       | HASH             | 35s | Node                         |
| `arena:presence:user:{user_id}:sessions`    | SET              | 45s | Node                         |
| `arena:presence:user:{user_id}:state`       | STRING           | 60s | Node → Laravel (lee)         |
| `arena:presence:room:{slug}:members`        | SET              | 90s | Node                         |
| `arena:ratelimit:conn:{session_id}:{event}` | STRING (counter) | 10s | Node                         |
| `arena:chat:recent:{scope}:{id}`            | LIST (capped)    | 1h  | Node                         |
| `arena:social:events`                       | pub/sub channel  | —   | Laravel pub, Node sub        |
| `arena:presence:events`                     | pub/sub channel  | —   | Node pub (futuro multi-nodo) |

Todas las claves prefijadas con `arena:` — un solo namespace para facilitar flush en recovery.

---

## 12. Plan de fases

Cada fase cierra con **tests verdes, documentación actualizada, commit independiente y criterios de aceptación cumplidos**. Sin salto a la siguiente sin revisión.

### SW-01 — Social Foundation (Laravel + PG)

**Objetivo**: perfiles, amistades, bloqueos, salas (metadata), invitaciones, reportes. Todo REST, sin tiempo real.

**Entregables**:

- Migraciones: player_profiles, friendships, blocks, rooms, room_memberships, invitations, chat_messages, user_reports.
- Modelos + Enums en `App\Domain\Social\`.
- 20+ endpoints REST con FormRequests, Resources, Policies.
- Un hook de post-register que crea `player_profiles` automático.
- Tests: migraciones, uniqueness/constraints, endpoints de amistad (request/accept/decline/unfriend), bloqueos, invitaciones, creación de sala.

**Criterios de aceptación**:

1. Dos usuarios pueden enviar y aceptar una solicitud de amistad, y aparece bidireccionalmente.
2. Un usuario bloqueado no aparece en búsquedas ni puede enviar invitaciones.
3. Una sala creada por A permite a A promover a B a moderator vía API.
4. phpunit al 100%, sin modificar nada de Identity Core.

### SW-02 — Game Server Connection & Presence

**Objetivo**: WebSocket autenticado, presencia Redis, salas Colyseus básicas (hello/joined/left).

**Entregables**:

- `apps/game-server/src/rooms/LobbyRoom.ts` y `RoomRoom.ts`.
- Integración con `JwtVerifier` ya existente.
- Redis client (ioredis) + helpers de presencia.
- Endpoint `POST /api/v1/ws/*/ticket` en Laravel.
- Suite vitest ampliada: handshake OK, token inválido, token expirado, ticket faltante para sala, multi-sesión con mismo user.
- `GET /api/v1/players/:username/stats` lee presencia de Redis.

**Criterios de aceptación**:

1. Un cliente con JWT válido se conecta al lobby y aparece en `arena:presence:room:lobby:members`.
2. Dos sesiones del mismo usuario → una desconecta → la otra sigue `online`.
3. Ticket faltante en Redis → connection a sala privada rechazada con code 4401.
4. Tests vitest 100%, test unitario de Redis mock.

### SW-03 — World & Movement

**Objetivo**: Lobby isométrico renderizado, avatares, movement validado server-side.

**Entregables**:

- Mapa `lobby-v1.json`, loader en Node.
- Pathfinding A\* server-side con tests unitarios.
- Colyseus Schema con `players: MapSchema<AvatarState>`.
- Frontend: `IsometricWorld.vue`, `LobbyScene.ts`, `Avatar.ts`, `bindRealtime.ts`.
- Rate limits de `move`.
- Tests: pathfinding, colisiones, abuso de velocidad, broadcast de posición.

**Criterios de aceptación**:

1. Dos navegadores abiertos: mover avatar A; B lo ve moverse interpolado dentro de 300ms.
2. Clic en tile de colisión → avatar no se mueve, sin error visible.
3. Rate limit abusivo → mensajes descartados sin desconectar.
4. 50 avatares simultáneos sin drops en el servidor.

### SW-04 — Social Interaction (Chat + Invitations + Private Rooms)

**Objetivo**: Chat del lobby y salas, DMs, invitaciones realtime, salas privadas end-to-end.

**Entregables**:

- Mensajes `chat` en game-protocol + manejo en Node.
- Persistencia asíncrona vía `/internal/chat/batch` (HMAC auth).
- Rate limits de chat.
- Bloqueos aplicados server-side al chat.
- Lifecycle de sala: crear → invitar amigo → amigo acepta → ambos entran.
- Vue: ChatPanel conectado a Pinia y realtime.

**Criterios de aceptación**:

1. Chat de lobby visible para todos los conectados; chat de sala sólo para miembros.
2. DM entre A y B persistido y recuperable vía REST con cursor.
3. Bloquear B silencia el chat de B para A sin que B lo sepa.
4. Invitación a sala: B recibe en realtime; aceptar lo lleva a la sala con ticket emitido correctamente.

### SW-05 — Integration & QA

**Objetivo**: estabilidad, reconexión, pruebas de carga livianas, documentación de operación.

**Entregables**:

- Reconexión transparente del cliente (Colyseus re-join con el mismo session_id + token).
- Observabilidad: métricas en Prometheus (conexiones, mensajes/s, latencia de move), logs estructurados.
- Carga: script Node que simula 100 clientes haciendo move+chat por 10 min.
- Runbook de operación en `docs/development/social-world.md`.
- Checklist de seguridad cumplido.

**Criterios de aceptación**:

1. Reconexión transparente ante caída de red < 10s.
2. Carga 100 clientes: p95 move → broadcast < 250ms.
3. CPU del Node < 60% con 100 conectados.
4. Métricas visibles en Grafana.

---

## 13. Open questions

Para resolver antes de arrancar SW-01 (quedan documentadas en el commit que apruebe el pack):

1. **Flush de presencia en redeploy del Node**: ¿limpiar las claves `arena:presence:*` al startup para evitar sesiones zombies, o esperar TTL? Propuesta: al boot, Node elimina `arena:presence:session:*` que no pueda contactar — pero como no hay multi-nodo, flush completo es más simple.
2. **Namespace de Redis**: asumimos arena como único usuario de la instancia. Si el VPS ya hospeda `gliiphs`/`pos-saas` con Redis compartida, hay que aislar — podemos migrar a `SELECT 1` de Redis (DB index 1) o a una instancia aparte. **Decisión pedida**.
3. **HMAC shared secret** entre Node y Laravel para `/internal/*`: generar + rotar — ¿lo tratamos como la clave JWT (otro archivo `.pem` / `.key` en secrets), o lo hacemos corto y lo almacenamos en env?
4. **Localización de chat del lobby**: ¿un solo canal global o canales por idioma? v1 propone un solo canal; agregar locale-aware más adelante.
5. **Longitud máxima de sala-slug** (32 chars) y visibilidad default — confirmar.
6. **Permisos entre `moderator` y `owner`**: ¿moderator puede banear al owner? Propuesta: no. Owner tiene permisos exclusivos; moderator es owner menos (delete sala + transferir ownership).
7. **DMs con bloqueo recíproco**: si A bloquea a B, ¿B puede mandar DM? Propuesta: no — rechazado en servidor con error genérico.
8. **Partición de `chat_messages`**: a futuro, por `sent_at` mensual. v1 no es necesario; marcar como deuda.

---

## 14. Compatibilidad con Chess Engine v1.0

El Social World debe dejar enganches para la próxima fase sin implementar su lógica:

- Las **salas privadas** son el contenedor natural de partidas futuras: una partida de ajedrez será una propiedad opcional de la sala.
- El **sistema de invitaciones** acepta un `kind` extensible — "match" se agregará como valor.
- El **movement protocol** y el **chess protocol** son disjuntos; el Chess Engine tendrá su propio namespace de mensajes (`chess.move`, `chess.clock`, …) en `packages/game-protocol`.
- La **presencia** sabrá distinguir `online` vs `in_match` en la Fase 02 del roadmap global (no en v1).

---

## 15. Reglas obligatorias para la implementación

1. Leer este RFC antes de tocar código del Social World.
2. Reusar todo lo aprobado de Identity Core v1.1 (JwtVerifier en Node, AuthService, UserStatus, UserResource, …).
3. No cambiar nada de Identity Core sin RFC suplementario.
4. Mantener la separación Laravel / Node / Redis / Vue+Phaser.
5. Las credenciales y claves siguen fuera del repo (ya aplicado).
6. Cada migración debe ser reversible cuando sea viable.
7. phpunit + vitest + typecheck + lint + format:check verdes al cerrar cada fase.
8. Documentar cambios de arquitectura en `docs/rfcs/` con un RFC suplementario numerado (`SOCIAL-WORLD-ADR-XXX.md`).

---

## 16. Definición de terminado (SW v1.0)

El Social World se considera **cerrado** cuando:

- Las 5 fases (SW-01..SW-05) están implementadas, con sus criterios cumplidos.
- Una sesión de dog-fooding de ≥ 2 usuarios durante ≥ 1 hora pasa sin crashes ni corrupciones.
- El checklist de seguridad (§9) está íntegro.
- Un redeploy del Node no pierde histórico (chat persistido, perfiles intactos) ni corrompe presencia > 2 min.
- El RFC está firmado como "Implementado" con el hash de los commits que lo entregan.

---

**Fin del Social World Architecture Pack v1.0. Pendiente aprobación.**
