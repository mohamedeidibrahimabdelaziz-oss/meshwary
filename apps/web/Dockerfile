FROM node:22-alpine
WORKDIR /app
RUN corepack enable && corepack prepare pnpm@10.15.0 --activate
COPY package.json pnpm-workspace.yaml tsconfig.base.json ./
COPY apps/web/package.json apps/web/package.json
RUN pnpm install --no-frozen-lockfile --filter @meshwary/web
COPY apps/web ./apps/web
ENV NODE_ENV=production PORT=3000 HOSTNAME=0.0.0.0
EXPOSE 3000
RUN pnpm --filter @meshwary/web build
HEALTHCHECK --interval=15s --timeout=5s --start-period=90s --retries=10 CMD node -e "fetch('http://127.0.0.1:3000/healthz').then(r=>process.exit(r.status===200?0:1)).catch(()=>process.exit(1))"
CMD ["pnpm","--filter","@meshwary/web","start"]
