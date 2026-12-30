# Build context must be the repository root.
FROM node:22-alpine

WORKDIR /app
RUN corepack enable && corepack prepare pnpm@10.15.0 --activate

COPY package.json pnpm-workspace.yaml tsconfig.base.json ./
COPY apps/web/package.json apps/web/package.json

RUN pnpm install --no-frozen-lockfile --filter @meshwary/web

COPY apps/web ./apps/web

ENV NODE_ENV=production
ENV PORT=3000
EXPOSE 3000

RUN pnpm --filter @meshwary/web build

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
  CMD node -e "fetch('http://127.0.0.1:3000/api/health').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))"

CMD ["pnpm", "--filter", "@meshwary/web", "start"]
