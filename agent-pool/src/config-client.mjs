// Holt die Konfiguration beim Blog-Server (Entra-Maschinentoken), entschlüsselt sie lokal mit age und prüft sie.
import { decryptWith, fingerprintOf } from './keys.mjs';

const NAME = /^[a-z0-9][a-z0-9-]{1,39}$/;

export function createConfigClient({ apiUrl, getToken, identities, fetchImpl = fetch }) {
  const call = async (path, body = {}) => {
    const r = await fetchImpl(new URL(path, apiUrl), { method: 'POST', headers: { authorization: `Bearer ${await getToken()}`, 'content-type': 'application/json' }, body: JSON.stringify(body), redirect: 'manual' });
    return { status: r.status, body: await r.json().catch(() => ({})) };
  };
  return {
    async fetchConfig() {
      const r = await call('/api/agent/pool/config');
      if (r.status !== 200 || typeof r.body.ciphertext_b64 !== 'string') throw new Error(`config ${r.status}`);
      const plain = await decryptWith(identities, new Uint8Array(Buffer.from(r.body.ciphertext_b64, 'base64')));
      const cfg = JSON.parse(plain);
      if (!NAME.test(cfg.name ?? '') || !['research', 'mcp', 'crawler'].includes(cfg.kind) || !Array.isArray(cfg.members)) throw new Error('config ungültig');
      for (const m of cfg.members) if (!NAME.test(m.name) || !/^https:\/\//.test(m.url) || !['mcp', 'agent'].includes(m.kind)) throw new Error('config ungültig');
      return { ...cfg, recipients: r.body.recipients, version: r.body.version };
    },
    /** Schritt 1 des Schlüsselaustauschs: neuen Public Key vorschlagen; der Mensch gleicht den Fingerabdruck im Admin-Bereich ab. */
    async proposeKey(recipient) {
      const r = await call('/api/agent/pool/key/propose', { recipient });
      if (r.status !== 200) throw new Error(`propose ${r.status}`);
      if (r.body.fingerprint !== await fingerprintOf(recipient)) throw new Error('Fingerabdruck weicht ab');
      return r.body.fingerprint;
    },
    /** Schritt 3: nach Bestätigung durch den Menschen und erfolgreichem Lesen mit dem NEUEN Schlüssel wird der Wechsel abgeschlossen. */
    async promoteKey(recipient) {
      const r = await call('/api/agent/pool/key/promote', { fingerprint: await fingerprintOf(recipient) });
      return r.status === 200;
    },
  };
}
