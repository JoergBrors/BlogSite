// Docker-HEALTHCHECK: die lokale Oberfläche muss antworten.
const port = process.env.AGENT_UI_PORT ?? 8787;
try { const r = await fetch(`http://127.0.0.1:${port}/healthz`, { signal: AbortSignal.timeout(4000) }); process.exit(r.ok ? 0 : 1); } catch { process.exit(1); }
