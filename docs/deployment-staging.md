# Staged deployment plan

## First preview: web shell only

The first deployable unit is the Next.js web shell. Build using the repository root as the Docker context and `apps/web/Dockerfile` as the Dockerfile path. The container exposes port 3000 and provides `GET /api/health`.

This preview is intentionally not connected to PostgreSQL, Redis, the legacy MySQL database, or production user data. It is a visual and runtime smoke-test environment only.

## Required environment

- `PORT=3000` (the image defaults to 3000; platform-provided PORT may override it).
- No secrets or database credentials are required for this preview.

## Release gates

1. GitHub Actions typecheck, tests, and production build must pass.
2. Build the web container in a staging service, not the existing production service.
3. Verify `/api/health`, RTL rendering, responsive layout, and browser console.
4. Verify logs contain no secrets or personal data.
5. Confirm service resource usage and pricing before creating or scaling any hosted service.
6. Only after explicit approval, configure API/database staging services and later plan production cutover.

## Rollback

The existing PHP/MySQL service and its deployment configuration remain untouched. If the preview fails, stop or remove only the new preview service; do not alter the legacy service or its database.
