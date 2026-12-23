# Control panel image: API + built web panel in one Node process; the same image runs the worker.
#   docker build -t mailinfra-app .
#   api:    node apps/api/dist/server.js         (default)
#   worker: node apps/api/dist/queue/worker.js
#   CLIs:   node apps/api/dist/cli/create-admin.js --email … --name …
FROM node:22-bookworm-slim AS build
WORKDIR /app
COPY package.json package-lock.json ./
COPY apps/api/package.json apps/api/
RUN npm ci --no-audit --no-fund
COPY apps/api ./apps/api
RUN npm run build -w apps/api \
 && npm prune --omit=dev --no-audit --no-fund \
 && mkdir -p apps/api/node_modules

# The panel (Nuxt, static single-page build). It has its own install; nothing of it but the built files is kept.
FROM node:22-bookworm-slim AS panel
WORKDIR /panel
COPY apps/web-nuxt/package.json apps/web-nuxt/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY apps/web-nuxt ./
RUN npm run build

FROM node:22-bookworm-slim
ENV NODE_ENV=production
WORKDIR /app
COPY --from=build /app/package.json ./
COPY --from=build /app/node_modules ./node_modules
COPY --from=build /app/apps/api/package.json apps/api/
COPY --from=build /app/apps/api/node_modules apps/api/node_modules
COPY --from=build /app/apps/api/dist apps/api/dist
COPY --from=panel /panel/.output/public apps/web-nuxt/.output/public
USER node
EXPOSE 4100
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s CMD node -e "fetch('http://127.0.0.1:4100/health/live').then(r=>process.exit(r.ok?0:1),()=>process.exit(1))"
CMD ["node", "apps/api/dist/server.js"]
