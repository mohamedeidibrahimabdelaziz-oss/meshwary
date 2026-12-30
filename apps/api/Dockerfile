FROM node:22-alpine
WORKDIR /app
RUN corepack enable && corepack prepare pnpm@10.15.0 --activate
COPY package.json pnpm-workspace.yaml tsconfig.base.json ./
COPY apps/api/package.json apps/api/package.json
RUN pnpm install --no-frozen-lockfile --filter @meshwary/api
COPY apps/api ./apps/api
ENV NODE_ENV=production API_PORT=4000
EXPOSE 4000
RUN pnpm --filter @meshwary/api build
CMD ["pnpm","--filter","@meshwary/api","start"]
