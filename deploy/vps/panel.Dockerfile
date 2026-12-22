# Panel Next.js (everprop-public). Antes lo construía Vercel; NEXT_PUBLIC_* y los rewrites quedan fijos en el build.
FROM node:24-bookworm-slim AS build
WORKDIR /app
ENV NEXT_TELEMETRY_DISABLED=1
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
ARG NEXT_PUBLIC_EVERPROP_API_URL
ARG NEXT_PUBLIC_EVERPROP_TENANT=bellomo
ARG NEXT_PUBLIC_DATA_MODE=api
ARG EVERSYS_WIDGET_FRAME_ANCESTORS="'self'"
RUN test -n "$NEXT_PUBLIC_EVERPROP_API_URL" && npm run build

ARG PANEL_QA_BUILD=false
# Turbopack only uses its disk cache to compile. Keep it outside the copied runtime tree in QA.
RUN if [ "$PANEL_QA_BUILD" = true ] && [ -d .next/cache/turbopack ]; then \
      mv -- .next/cache/turbopack /tmp/everprop-turbopack-cache; \
    fi

FROM node:24-bookworm-slim
WORKDIR /app
ENV NODE_ENV=production NEXT_TELEMETRY_DISABLED=1 PORT=3000 HOSTNAME=0.0.0.0
COPY --from=build --chown=node:node /app ./
USER node
EXPOSE 3000
CMD ["node_modules/.bin/next", "start"]
