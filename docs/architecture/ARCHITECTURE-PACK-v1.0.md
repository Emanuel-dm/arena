# THE ARENA — Architecture Pack v1.0

**Social Skill Gaming PvP Platform**

| Propiedad       | Definición                          |
| --------------- | ----------------------------------- |
| Producto        | THE ARENA                           |
| Versión         | 1.0                                 |
| Estado          | Arquitectura base aprobada          |
| Fecha           | 10 de diciembre de 2026             |
| Tipo            | Plataforma web social y competitiva |
| Mercado inicial | Colombia                            |
| Juego inicial   | Chess PvP Blitz                     |
| Arquitectura    | Monorepo modular                    |
| Documento       | RFC / Technical Architecture        |

> Documento canónico. Cualquier desviación requiere RFC adicional en `docs/rfcs/`.

---

## 1. Visión del producto

THE ARENA es una plataforma web de competición social en tiempo real, donde los jugadores ingresan a un club virtual isométrico, interactúan con otros usuarios y compiten en partidas de ajedrez.

Integra: mundo social persistente, salas privadas instanciadas, ajedrez competitivo en tiempo real, matchmaking y desafíos, ranking ELO, torneos, espectadores, notificaciones, administración, economía virtual con core financiero preparado para operaciones monetarias condicionadas a aprobación regulatoria, auditoría y antifraude, y analítica.

### 1.1 Exclusiones (v1)

- Tienda de cosméticos.
- Marketplace de objetos.
- Aplicaciones móviles nativas.
- Escalamiento horizontal de servidores.

La aplicación web será responsive.

### 1.2 Principios arquitectónicos

Backend autoritativo · separación negocio/tiempo real · seguridad por defecto · integridad financiera · eventos auditables · idempotencia · persistencia confiable · contratos versionados · modularidad sin microservicios prematuros · desarrollo incremental y testeable.

---

## 2. Stack tecnológico aprobado

| Componente           | Tecnología                    |
| -------------------- | ----------------------------- |
| Frontend             | Vue 3 + TypeScript            |
| Build                | Vite                          |
| Estado               | Pinia                         |
| Routing              | Vue Router                    |
| Mundo isométrico     | Phaser 3                      |
| Backend              | Laravel                       |
| Panel administrativo | Filament                      |
| Game Server          | Node.js + TypeScript          |
| Multiplayer          | Colyseus                      |
| Reglas de ajedrez    | chess.js                      |
| Comunicación web     | REST + WebSocket              |
| Base de datos        | PostgreSQL                    |
| Caché y coordinación | Redis                         |
| Autenticación        | JWT asimétrico (RS256)        |
| Archivos             | Cloudflare R2                 |
| Proxy                | Nginx                         |
| Contenedores         | Docker Compose                |
| Observabilidad       | Sentry + Prometheus + Grafana |
| Pruebas frontend     | Vitest                        |
| Pruebas backend      | PHPUnit                       |
| Pruebas Node         | Vitest                        |
| Pruebas E2E          | Playwright                    |

Versiones se fijan en los archivos de dependencias al iniciar cada app. Sin versiones flotantes en producción.

---

## 3. Arquitectura general

```mermaid
flowchart TB
    USER[Browser Client]
    subgraph FRONTEND
        VUE[Vue Application]
        PHASER[Phaser Isometric World]
        CHESS[Chess Interface]
    end
    subgraph BACKEND
        API[Laravel API]
        AUTH[Identity and JWT]
        BUSINESS[Business Modules]
        ADMIN[Filament Admin]
        FINANCE[Financial Core]
    end
    subgraph REALTIME
        GAME[Node Game Server]
        COLYSEUS[Colyseus Rooms]
        ENGINE[Chess Engine]
        SOCIAL[Social World]
    end
    subgraph DATA
        PG[(PostgreSQL)]
        REDIS[(Redis)]
        R2[Cloudflare R2]
    end
    USER --> VUE
    VUE --> PHASER
    VUE --> CHESS
    VUE --> API
    VUE <--> GAME
    API --> AUTH
    API --> BUSINESS
    API --> ADMIN
    API --> FINANCE
    GAME --> COLYSEUS
    COLYSEUS --> ENGINE
    COLYSEUS --> SOCIAL
    API --> PG
    GAME --> PG
    API <--> REDIS
    GAME <--> REDIS
    API --> R2
```

### 3.2 Responsabilidades

**Laravel** — core de negocio: identidad, autenticación, autorización, perfiles, estadísticas, ranking, temporadas, torneos, wallet, ledger, depósitos/retiros, conciliación, notificaciones, administración, auditoría, analítica. **Autoridad financiera única.**

**Node.js** — servidor autoritativo de tiempo real: lobby, presencia, movimiento de avatares, salas sociales, matchmaking, partidas, validación de movimientos, relojes, desconexiones/reconexiones, espectadores, eventos de juego. **Autoridad sobre partidas activas.**

**Vue + Phaser** — Vue administra app y Phaser el mundo gráfico. No construir toda la UI dentro de Phaser.

- Navegación/layout/formularios/paneles → Vue.
- Lobby/movimiento → Phaser.
- Tablero de ajedrez → componente Vue.
- Estado competitivo → Pinia.
- Comunicación realtime → servicio dedicado.

---

## 4. Estructura del monorepo

Ver `README.md` y el árbol vigente en el repositorio.

PNPM Workspaces (TS) + Composer (Laravel). No duplicar contratos entre aplicaciones — viven en `packages/contracts` y `packages/game-protocol`.

---

## 5. RFC-001: Autenticación JWT

### Decisión

Autenticación centralizada en Laravel con JWT firmado asimétricamente (RS256). Laravel emite tokens. Node.js verifica usando exclusivamente la clave pública.

### Flujo

1. Usuario inicia sesión en Laravel.
2. Laravel verifica credenciales.
3. Laravel emite access token.
4. Laravel administra refresh token.
5. Vue recibe credenciales según mecanismo aprobado.
6. Vue se conecta a Node.
7. Node verifica firma, expiración, issuer y audience.
8. Node comprueba autorización para la sala.

### Claims

```json
{
  "iss": "https://api.thearena.example",
  "aud": "the-arena-platform",
  "sub": "user-uuid",
  "jti": "token-uuid",
  "iat": 0,
  "exp": 0,
  "scope": ["player:read", "lobby:join", "match:play"]
}
```

### Reglas

Access token corto · refresh rotativo · revocación de sesiones · rotación de claves · validar aud/iss/exp · sin secretos en frontend · no confiar en roles del cliente · separar autenticación de autorización · refresh tokens en HttpOnly + CSRF cuando corresponda.

---

## 6. RFC-002: Mundo social híbrido

**A. Lobby central persistente**: lobby principal, presencia, movimiento isométrico, chat, acceso a salas, invitaciones/desafíos, puntos de interacción.

**B. Salas instanciadas**: privadas, torneos, partidas, espectadores, independientes, capacidad configurable.

### Reglas

- Un jugador: una sesión activa de juego principal.
- Permisos de sala validados en servidor.
- Movimiento validado por velocidad y colisiones.
- Chat con rate limiting.
- Capacidad máxima por sala.
- Bloqueados no pueden interactuar.
- Espectadores no emiten movimientos.

### Eventos

`lobby.join · lobby.leave · lobby.player_joined · lobby.player_left · player.move · player.presence · chat.send · chat.message · room.create · room.join · room.leave · room.state`

---

## 7. RFC-003: Motor competitivo Chess Blitz

### Modalidades v1

| Modalidad | Tiempo inicial | Incremento |
| --------- | -------------: | ---------: |
| Blitz 3+0 |          180 s |          0 |
| Blitz 5+0 |          300 s |          0 |

### Motor

`chess.js` como motor de reglas. Servidor controla: turno, movimientos legales, jaque, jaque mate, enroque, promoción, capturas, en passant, tablas, repetición, regla 50 mov., material insuficiente, tiempo agotado, abandono. Reclamación de tablas disponible.

### Reloj

Autoritativo, monotónico del servidor. No se confía en el reloj del navegador.

### Movimiento

```json
{ "matchId": "uuid", "from": "e2", "to": "e4", "promotion": null, "sequence": 1 }
```

Servidor: autentica → verifica participación/turno/secuencia/tiempo → valida → actualiza → persiste evento → notifica a participantes y espectadores.

### Persistencia

FEN inicial/final, PGN, movimientos, participantes, resultado, duración, modalidad, versión de reglas, eventos, historial de reconexiones.

### ELO

Rating inicial y K configurables · cálculo W/L/D · historial · estadísticas por modalidad. Rankings independientes por modalidad.

---

## 8. RFC-004: Matchmaking y torneos

**Matchmaking**: desafíos directos, búsqueda automática, rango ELO, timeout, cancelación, expiración, prevención de duplicados.

**Torneos v1**: eliminación directa, llaves automáticas, inscripción, cupos, fechas, participantes, resultados, administración, ranking.

Premios monetarios **no habilitados** sin autorización. v1 solo gratuitos y recompensas virtuales no redimibles.

---

## 9. RFC-005: Core financiero

Laravel es el **único** servicio autorizado para contabilizar movimientos financieros.

**Módulos**: Wallet · Ledger · Deposits · Withdrawals · Escrow · Rewards · Reconciliation · Payment adapters · Compliance.

**Ledger**: partida doble. Débitos = Créditos.

**Prohibido**: editar/eliminar movimientos contabilizados · crear movimientos sin referencia · contabilizar dos veces · modificar saldos desde frontend · liquidar premios desde Node.

**Estado regulatorio**: economía monetaria DESHABILITADA hasta validación jurídica favorable. MVP usa economía virtual no redimible. No convertir saldos virtuales en COP ni permitir apuestas monetarias ocultas. Adaptadores de pago en modo simulado/sandbox.

---

## 10. RFC-006: Seguridad y antifraude

**Partidas**: validación autoritativa · secuencias · anti-replay · rate limiting · autorización por sala · registro desconexiones · reconexión segura · auditoría.

**Anti-cheat**: análisis estadístico · detección anómala · similitud con motores · colusión · revisión manual · evidencias · apelación. No se sanciona automáticamente solo por similitud con Stockfish.

**Integridad**: cada evento crítico con id, partida, tipo, secuencia, timestamp, actor, payload, hash, hash anterior. Serialización canónica y pruebas de integridad en el encadenamiento.

---

## 11. RFC-007: Administración

Filament. Módulos: Dashboard · Usuarios · Perfiles · Partidas · Torneos · Ranking · Reportes · Moderación · Sanciones · Auditoría · Billeteras · Ledger · Operaciones financieras · Configuración · Analítica.

Roles: Super Admin · Operations Admin · Tournament Manager · Moderator · Finance Operator · Compliance Reviewer · Support Agent.

RBAC con mínimo privilegio. Operaciones críticas: permiso específico + registro de actor/motivo/resultado.

---

## 12. RFC-008: Notificaciones y analítica

**Notificaciones** (v1 in-app + email): invitaciones, desafíos, aceptación, inicio, resultado, torneos, cambios de ranking, alertas de cuenta, eventos administrativos.

**Analítica**: registrados · DAU · MAU · partidas creadas/finalizadas · duración media · tasa de abandono · tiempo de matchmaking · retención · actividad lobby · torneos · errores Game Server. Indicadores financieros solo en prueba mientras la economía monetaria esté deshabilitada.

---

## 13. RFC-009: Base de datos

PostgreSQL es la fuente de verdad.

| Dominio        | Tablas                                                                   |
| -------------- | ------------------------------------------------------------------------ |
| Identity       | users, player_profiles, user_verifications, sessions                     |
| Social         | lobby_rooms, room_members, chat_messages, friendships, blocks            |
| Games          | games, game_modes, matches, match_participants, game_moves, match_events |
| Ranking        | player_stats, rating_history, seasons, leaderboard_snapshots             |
| Tournaments    | tournaments, tournament_entries, tournament_rounds, tournament_matches   |
| Finance        | wallets, ledger_transactions, ledger_entries, deposits, withdrawals      |
| Escrow         | escrow_accounts, escrow_movements                                        |
| Compliance     | compliance_reviews, eligibility_checks                                   |
| Security       | reports, sanctions, fraud_flags, anti_cheat_reviews                      |
| Administration | admin_actions, audit_logs                                                |
| Notifications  | notifications, notification_preferences, outbox_events                   |
| Analytics      | player_activity, daily_metrics                                           |

Reglas: UUID en entidades principales · FKs · índices compuestos · constraints · ACID · row locks en finanzas · migraciones versionadas · seeders reproducibles · auditoría. No usar JSONB como sustituto indiscriminado de columnas relacionales.

---

## 14. RFC-010: Infraestructura

**Docker Compose**: web · api · game-server · postgres · redis · nginx · queue-worker · scheduler · prometheus · grafana.

**Entornos**: Local · Testing · Staging · Production.

**Producción**: un despliegue inicial · una instancia lógica del Game Server · PostgreSQL con backups · Redis · Cloudflare · HTTPS · WSS · logs centralizados · monitoreo · alertas.

Sin Kubernetes ni escalamiento horizontal. Reinicios controlados y recuperación de partidas vía snapshots + eventos persistidos.

---

## 15. Criterios de aceptación del MVP

**Identidad**: registro · login · JWT validado por ambos servicios · revocación · endpoints protegidos.
**Social**: lobby accesible · avatares · movimiento sincronizado · chat · salas privadas · presencia.
**Competición**: desafíos · matchmaking · Blitz 3+0 y 5+0 · validación autoritativa · reloj sincronizado · reconexión · espectadores · PGN · ranking · historial.
**Torneos**: creación · inscripción · brackets · resultados · finalización.
**Finanzas**: ledger balanceado · billeteras virtuales · idempotencia · reversos · auditoría · monetarias deshabilitadas.
**Seguridad**: pruebas de autorización · anti-replay · rate limiting · auditoría · integridad.
**Operación**: Docker Compose · backups · restauración probada · CI/CD · monitoreo · documentación.

---

## 16. Roadmap

| Fase | Objetivo                   |
| ---- | -------------------------- |
| 0    | Fundación y estructura     |
| 1    | Identidad y autenticación  |
| 2    | Game Server y ajedrez      |
| 3    | Mundo social híbrido       |
| 4    | Ranking y torneos          |
| 5    | Economía y ledger          |
| 6    | Administración y seguridad |
| 7    | Analítica e integración    |
| 8    | QA y beta                  |

Cada fase: implementación · pruebas · documentación · criterios de aceptación · revisión de seguridad · commit independiente.

---

## 17. Reglas obligatorias para Claude Code

1. Leer este documento antes de modificar código.
2. No cambiar tecnologías aprobadas sin RFC.
3. No implementar lógica de negocio en componentes visuales.
4. No implementar contabilidad en Node.js.
5. No permitir decisiones de partidas en frontend.
6. No duplicar contratos entre servicios.
7. No omitir pruebas.
8. No utilizar datos ficticios en producción.
9. No introducir dependencias sin justificar.
10. No introducir funcionalidades fuera del alcance.
11. Mantener migraciones reversibles cuando sea viable.
12. Documentar cambios de arquitectura.
13. Mantener separación por dominios.
14. Usar transacciones para operaciones críticas.
15. No habilitar operaciones monetarias reales sin aprobación jurídica.
16. No usar servicios externos sin documentar credenciales y configuración.
17. Mantener el proyecto ejecutable después de cada fase.

---

## 18. Definición de terminado

Una funcionalidad solo se considera terminada cuando: está implementada · tiene pruebas · está documentada · tiene validaciones · maneja errores · tiene controles de autorización · no rompe módulos existentes · pasa CI · cumple sus criterios de aceptación.

**Fin del Architecture Pack v1.0.**
