// Sucht einen freien Port für die lokale Oberfläche (Installationspakete: AGENT_UI_PORT_SEARCH > 0). Ohne Suche bleibt der konfigurierte Port verbindlich (Docker-Port-Zuordnung).
import { createServer } from 'node:net';

export function isFree(port, bind = '127.0.0.1') {
  return new Promise((resolve) => {
    const s = createServer();
    s.once('error', () => resolve(false));
    s.listen(port, bind, () => s.close(() => resolve(true)));
  });
}

/** @returns {Promise<number|null>} erster freier Port ab `start` (höchstens `search` weitere), sonst null */
export async function pickPort(start, { search = 0, bind = '127.0.0.1', check = isFree } = {}) {
  const tries = Math.max(0, Math.min(200, Math.floor(Number(search) || 0)));
  for (let i = 0; i <= tries; i++) {
    const p = start + i;
    if (p > 65535) break;
    if (await check(p, bind)) return p;
  }
  return null;
}
