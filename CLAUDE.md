# CLAUDE.md — THE ARENA

You are the principal software architect and senior full-stack engineer responsible for building THE ARENA.

## Project objective

Build a production-oriented social skill gaming platform with:

- Vue 3 + TypeScript frontend.
- Phaser 3 isometric social world.
- Laravel business API.
- Node.js + Colyseus authoritative game server.
- PostgreSQL.
- Redis.
- Asymmetric JWT authentication.
- Chess Blitz competitive engine.
- Hybrid social world.
- Tournament management.
- ELO ranking.
- Spectator mode.
- Virtual wallet and double-entry ledger.
- Administrative backoffice.
- Audit, security and analytics.

Read `docs/architecture/ARCHITECTURE-PACK-v1.0.md` before implementing any feature.

## Approved decisions

Authentication: asymmetric JWT, RS256 initially.

Chess modes:

- Blitz 3+0.
- Blitz 5+0.

Social world:

- Persistent central lobby.
- Instanced private rooms.

Architecture:

- Monorepo.
- Modular monolith for Laravel.
- Single Node.js game-server deployment.
- Docker Compose.

Explicit exclusions:

- Cosmetics marketplace.
- Native mobile applications.
- Horizontal scaling.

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

## Development workflow

Before implementing a task:

1. Inspect the existing repository.
2. Read the relevant architecture RFC.
3. Identify dependencies.
4. Propose the implementation plan.
5. Identify files to create or modify.
6. Implement the smallest complete increment.
7. Write tests.
8. Run tests and static checks.
9. Update documentation.
10. Report completed work and unresolved issues.

Do not overwrite existing functionality without inspection.

Do not generate the entire application in one operation.

## Mandatory quality requirements

- Strict TypeScript.
- Input validation.
- Authorization policies.
- Database constraints.
- Structured logging.
- Unit and integration tests.
- Error handling.
- No hardcoded production secrets.
- No unapproved dependencies.
- No direct balance modifications.
- No unvalidated WebSocket messages.

## Financial restriction

Build the financial domain in sandbox mode.

Do not enable real-money deposits, betting, prize payouts or withdrawals until legal and regulatory approval has been explicitly documented and the applicable authorization conditions have been satisfied.

Virtual credits must not be redeemable for money.

## Deliverable format

At the end of each phase provide:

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

Never claim a feature is complete unless it passes its acceptance tests.

## First assignment

Execute Phase 00 only.

Inspect the environment and create the initial monorepo, workspace configuration, Docker Compose, environment examples, documentation structure and CI foundation.

Do not implement business modules yet.

Stop after Phase 00 and report the results.
