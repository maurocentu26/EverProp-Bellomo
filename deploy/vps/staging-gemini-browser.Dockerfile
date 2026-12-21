FROM node:22-bookworm-slim@sha256:c88745c2d38bc82ba20d2bdfdb18423b1d2b8968dbcfc6dbae140044ed14b31e

ENV PLAYWRIGHT_BROWSERS_PATH=/ms-playwright
WORKDIR /qa
RUN npm install --no-audit --no-fund --ignore-scripts playwright@1.63.0 \
    && npx --no-install playwright install --with-deps --only-shell chromium \
    && apt-get update \
    && apt-get install -y --no-install-recommends libnss3-tools \
    && rm -rf /var/lib/apt/lists/* /root/.npm

USER node
