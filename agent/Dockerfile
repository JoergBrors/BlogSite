# BlogSite Agent (ADR-CONNECT-004). Build-Kontext: Repository-Wurzel.
#   docker build -f agent/Dockerfile --build-arg BUILD_COMMIT=$(git rev-parse HEAD) -t blogsite-agent:dev .
# BUILD_COMMIT macht den Build-Commit der Runtime nachweisbar (Capability-Discovery/Adapter-Gesundheit); ohne Angabe meldet die Runtime ihn ausdrücklich als unbekannt.
# Das Image enthält keine Zugangsdaten. Schlüssel entstehen beim Koppeln im Volume /data; Provider-Schlüssel kommen zur Laufzeit per Umgebung/Secret.
# Für Releases wird NODE_IMAGE auf Tag@Digest gesetzt (ADR-RELEASE-002/003).
ARG NODE_IMAGE=node:22-slim

FROM ${NODE_IMAGE} AS deps
WORKDIR /app
COPY runner/package.json runner/package-lock.json runner/
COPY agent/package.json agent/package-lock.json agent/
RUN cd runner && npm ci --omit=dev --ignore-scripts --no-audit --no-fund \
 && cd ../agent && npm ci --omit=dev --ignore-scripts --no-audit --no-fund

FROM ${NODE_IMAGE}
ARG BUILD_COMMIT=
ENV AGENT_BUILD_COMMIT=${BUILD_COMMIT} NODE_ENV=production AGENT_DATA_DIR=/data AGENT_UI_BIND=0.0.0.0 AGENT_UI_PORT=8787 AGENT_PROFILE=connect
WORKDIR /app
COPY --from=deps /app/runner/node_modules runner/node_modules
COPY --from=deps /app/agent/node_modules agent/node_modules
COPY runner/package.json runner/package.json
COPY runner/src runner/src
COPY agent/package.json agent/package.json
COPY agent/src agent/src
COPY agent/pricing agent/pricing
# Design System (ADR-PLATFORM-010): Tokens aus der Website plus Agent-Stylesheet, vom Agenten selbst ausgeliefert
COPY agent/ui/agent.css agent/ui/agent.css
COPY public/assets/css/tokens.css agent/ui/tokens.css
# Laufzeit braucht weder npm noch corepack (weniger Angriffsfläche, keine gebündelten Fremdpakete wie node-tar)
RUN rm -rf /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/corepack /usr/local/bin/npm /usr/local/bin/npx /usr/local/bin/corepack \
 && mkdir /data && chown node:node /data
USER node
VOLUME /data
# Die Oberfläche lauscht im Container auf allen Schnittstellen, wird aber nur an 127.0.0.1 des Hosts veröffentlicht (siehe Compose).
EXPOSE 8787
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 CMD ["node", "agent/src/health.mjs"]
CMD ["node", "agent/src/main.mjs"]
