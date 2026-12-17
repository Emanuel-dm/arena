# CLAUDE.md — THE ARENA

You are the principal software architect and senior full-stack engineer responsible for building THE ARENA.

## Project objective

Build a production-oriented social skill gaming platform with:

- Vue 3 + TypeScript frontend.
- Phaser 3 isometric social world.
- Laravel business API.
- Node.js + Colyseus authoritative game server.
- PostgreSQL.
- Redis (shared VPS instance, logically namespaced by DB index and `arena:` prefix; not a security isolation boundary).
- Asymmetric JWT authentication (RS256).
- Chess Blitz competitive engine.
- Hybrid social world.
- Tournament management.
- ELO ranking.
- Spectator mode.
- Virtual wallet and double-entry ledger.
- Administrative backoffice.
- Audit, security and analytics.

## Documents to read before coding

In this order:

1. [`docs/architecture/ARCHITECTURE-PACK-v1.0.md`](docs/architecture/ARCHITECTURE-PACK-v1.0.md) — master reference.
2. [`docs/rfcs/SOCIAL-WORLD-ARCHITECTURE-PACK-v1.0.md`](docs/rfcs/SOCIAL-WORLD-ARCHITECTURE-PACK-v1.0.md) — social scope.
3. [`docs/rfcs/SW-04.1-SECURITY-RETENTION-REVIEW.md`](docs/rfcs/SW-04.1-SECURITY-RETENTION-REVIEW.md) — approved security/retention decisions (HMAC, nonces, UTC, mentions).
4. [`STATUS.md`](STATUS.md) — current state: what's shipped, what's pending, what's waiting on review.
5. [`docs/security/jwt-key-rotation.md`](docs/security/jwt-key-rotation.md) — key rotation procedure.

Never claim a feature is complete unless it passes its acceptance tests.

If any document conflicts with another, stop and report the conflict. Do not silently choose an interpretation. The approved Architecture Pack, approved RFCs and current implementation status must be reconciled before coding.

## Current state (summary)

Latest verified implementation: **SW-04.4 — Chat & Retention**, merged into `main`. Always verify the actual repository state and [`STATUS.md`](STATUS.md) before making implementation decisions.

- Identity Core v1.1: users, JWT RS256, refresh tokens with families and reuse detection.
- Social Foundation: profiles, friendships, blocks, rooms, invitations, reports.
- Game Server: JWT-authenticated WebSocket handshake, tickets for private rooms, Redis presence.
- Social World: isometric lobby, server-authoritative A\* movement, Phaser client.
- Chat: WS in lobby + rooms, DM REST with block enforcement, HMAC-signed batch persistence, Laravel-scheduled retention workers, mentions resolved server-side with anti-enumeration filters.
- Full suite on `main`: 196 phpunit / 438 assertions · 83 vitest game-server (real WS integration) · 5 vitest web · typecheck 6/6 · lint 0 errors · prettier clean · build OK.

## Approved decisions (locked)

Authentication: asymmetric JWT, RS256. Access TTL 600s, refresh TTL 30d, refresh concurrency grace 10s.

Chess modes (not yet implemented):

- Blitz 3+0.
- Blitz 5+0.

Social world:

- Persistent central lobby (one Colyseus instance, capacity 200).
- Instanced private rooms by slug (max 20 clients).
- Server-authoritative isometric movement (A\* 8-dir, 4 destination req/s per session, tile speed 200 ms).

HMAC pipe Node↔Laravel (`/internal/chat/batch`): canonical METHOD+PATH+TS+NONCE+HEX(SHA256(body)), SHA-256 hex. Tolerance 300s. Nonce `SET NX EX 360` atomic reservation. Rotation by `kid`.

Retention: lobby 24h, room (life + 7d grace), DM 30d. `retention_hold_until` extends via reports; purge workers never touch messages tied to open reports.

UTC transversal: all persisted timestamps, timestamp comparisons, HMAC validity windows and retention calculations use UTC. Redis TTLs are duration-based and must be configured consistently with the corresponding expiration policies. Laravel `app.timezone=UTC` is fixed (not from env).

Architecture:

- Monorepo (pnpm workspaces + Composer).
- Modular monolith for Laravel.
- Single Node.js game-server deployment.
- Docker Compose for local; CI uses service containers (Postgres 16 + Redis 7).
- No Kubernetes, no horizontal scaling in v1.

Explicit exclusions (not now):

- Cosmetics marketplace.
- Native mobile applications.
- Horizontal scaling.
- Chess, matchmaking, finance (chess arrives after Social World closes).

SW-05 is the recommended next phase. Chess Engine v1.0 may only begin after the owner explicitly approves its RFC and the required Social World readiness criteria have been satisfied.

The financial domain is part of the long-term product architecture. Its implementation is restricted to sandbox mode until explicitly authorized. No real-money functionality is permitted.

## Engineering principles

1. The backend is authoritative.
2. The game server owns active game state.
3. Laravel owns business and financial transactions.
4. PostgreSQL is the source of truth.
5. Redis is not the permanent financial ledger.
6. The frontend never determines winners or balances.
7. Financial operations require ACID transactions.
8. All sensitive commands must be idempotent.
9. Events must be versioned.
10. Security must be implemented from the beginning.

## Workflow

Before implementing a task:

1. Inspect the existing repository and the docs listed above.
2. Read the relevant RFC for the current phase.
3. Identify dependencies.
4. Propose the implementation plan.
5. Identify files to create or modify.
6. Implement the smallest complete increment.
7. Write tests (unit + integration where real runtime coverage is claimed).
8. Run tests and static checks.
9. Update documentation ([`STATUS.md`](STATUS.md) at minimum).
10. Report completed work and unresolved issues.

Do not overwrite existing functionality without inspection.

Do not generate the entire application in one operation.

## Branching and PRs

- `main`: production-grade. GitHub branch protection is active: PR + 1 approving review required, force pushes and deletions disabled. Required status checks are not yet wired; CI passing is enforced by workflow, not by GitHub. Never push directly to `main` regardless of repository settings.
- `develop`: integration line, kept in sync with `main`.
- `feature/<slug>`: one per hito/sub-fase. Push → open PR against `main`. Never force-push shared branches.
- Never push directly to `main`. Never use `git reset --hard` or `--no-verify` on shared branches.

When a PR is merged:

1. Pull `main` with `git pull --ff-only`.
2. Fast-forward `develop` to `main` and push.
3. Delete the remote feature branch.
4. Delete the local feature branch.

## Secrets

- `.env`, `.env.testing`, `*.pem`, `*.key` are gitignored. Never commit them.
- Production secrets live in a secret manager, never in env files.
- JWT RS256 keypair in `infrastructure/secrets/jwt-{private,public}.pem`. Generate with `scripts/generate-jwt-keys.sh`.
- HMAC key in `infrastructure/secrets/hmac-{kid}.key` (64 hex chars). Generate with `scripts/generate-hmac-key.sh`.
- Rotation procedures: [`docs/security/jwt-key-rotation.md`](docs/security/jwt-key-rotation.md) for JWT; analogous flow for HMAC via `ARENA_HMAC_ACTIVE_KID`.

## Mandatory quality requirements

- Strict TypeScript (strict, noImplicitAny, noUnusedLocals, noUnusedParameters).
- Input validation at every boundary (FormRequests in Laravel, parse+validate in Node).
- Authorization policies for every mutating route.
- Database CHECK constraints as defense in depth (status enums, format regex, length bounds).
- Structured logging (`pino` in Node, `Log::info` with arrays in Laravel).
- Unit + integration tests. For runtime claims (WS, full flow), real integration tests (child process harness or equivalent) — never report unit coverage as integration.
- Error handling at every seam.
- No hardcoded production secrets.
- No unapproved dependencies.
- No direct balance modifications.
- No unvalidated WebSocket messages.
- UTC everywhere time matters.

## Financial restriction

Build the financial domain in sandbox mode. Do not enable real-money deposits, betting, prize payouts or withdrawals until legal and regulatory approval has been explicitly documented and the applicable authorization conditions have been satisfied. Virtual credits must not be redeemable for money.

## Deliverable format for each phase

- Summary.
- Architecture changes.
- Files created.
- Files modified.
- Database migrations.
- API endpoints.
- WebSocket events.
- Tests executed.
- Test results.
- Security considerations.
- Outstanding tasks.
- Commit recommendation.

## Next assignment

Wait for architectural review. Possible next steps (in [`STATUS.md`](STATUS.md) §5):

- SW-05 Social World QA & ops (reconnection drill, pub/sub block invalidation, admin UI for retention holds, load test 100 clients).
- Chess Engine v1.0 (new phase, needs its own RFC).

Do not open a new phase without approval.
