# Meshwary MVP Foundation

Arabic-first TypeScript monorepo for the Meshwary program platform.

## Workspaces
- apps/web: Next.js dashboard shell, RTL, IBM Plex Sans Arabic, responsive light/dark styling.
- apps/api: NestJS API with PostgreSQL connection readiness checks at /health and /health/ready.
- apps/worker: BullMQ package foundation; it remains idle unless REDIS_URL is explicitly configured.
- packages/shared: shared TypeScript contracts.
- packages/database: versioned PostgreSQL schema migrations.

## Current implementation
- Dashboard navigation and module overview.
- Initial relational schema for people, accounts, multi-role scoped assignments, programs, sessions, enrollment, attendance, signatures, documents, reset tokens, audit log, and transactional outbox.
- Permission catalogue and conservative default grants.
- Atomic enrollment admission function that serializes capacity checks on the program cycle row.
- API database readiness check that does not expose connection details.

## Not yet production-enabled
- PostgreSQL and Redis are not provisioned or connected.
- No live authentication, user provisioning, email delivery, document renderer, private object storage adapter, or legacy data migration is active.
- The dashboard is a shell, not a claim that those modules are already operational.
- The legacy PHP/MySQL application and its private uploads remain untouched.

## Local development
Requires Node.js 22+ and pnpm 10+.
Run pnpm install, pnpm typecheck, pnpm test, and pnpm build from the repository root.

## Safety
Never point this foundation at the legacy production MySQL service. Apply SQL migrations only to a separately provisioned staging PostgreSQL database after backup, review, and a rollback rehearsal. Do not add production secrets to Git.
