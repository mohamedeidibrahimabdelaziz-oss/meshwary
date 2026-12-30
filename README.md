# Meshwary MVP Foundation

Isolated TypeScript monorepo foundation. The existing PHP/MySQL production app remains unchanged.

- apps/web: Next.js Arabic-first RTL shell.
- apps/api: NestJS API and health endpoint.
- apps/worker: BullMQ foundation; no Redis connection or jobs start.
- packages/database: PostgreSQL migration and security notes.
- packages/shared: shared TypeScript contracts.

Requires Node.js 22+ and pnpm 10+. Run: pnpm install, pnpm typecheck, pnpm test, pnpm build.

Never connect this foundation to production databases. No Railway resources, production secrets, migrations, or data cutover are changed here. MySQL remains the legacy source until a separately tested migration and rollback plan is approved.
