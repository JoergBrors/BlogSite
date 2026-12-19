// Verbindung zu BlogSite: Pairing, signierte Anfragen, Statusabfrage, Zertifikatserneuerung (ADR-CONNECT-003/006).
import { certNotAfter, createIdentity, fingerprintOf, pairingProof, signRequest } from './identity.mjs';

const checkUrl = (u) => {
  const url = new URL(u);
  if (url.protocol !== 'https:' && !['127.0.0.1', 'localhost'].includes(url.hostname)) throw new Error('Die BlogSite-Adresse muss mit https:// beginnen.');
  if (url.username || url.password || url.search || url.hash) throw new Error('Adresse ohne Zugangsdaten, Parameter oder Anker angeben.');
  return url.origin;
};

export class Connection {
  constructor({ store, fetchImpl = fetch, now = () => Date.now(), log = () => {} }) { Object.assign(this, { store, fetchImpl, now, log }); }

  get paired() { return this.store.hasIdentity() && !!this.store.state().baseUrl; }

  /** Kopplung. Der Code wird nur für diesen Aufruf verwendet und nirgends gespeichert. */
  async pair({ baseUrl, name, code }) {
    const origin = checkUrl(baseUrl);
    const id = await createIdentity(name || 'blogsite-agent');
    const created = Math.floor(this.now() / 1000);
    const res = await this.fetchImpl(origin + '/api/connect/pair', {
      method: 'POST', headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ code, certificate: id.certPem, proof: pairingProof(id.privatePem, code, id.fingerprint, created), created }),
    });
    const body = await res.json().catch(() => ({}));
    if (res.status !== 200) throw new Error(res.status === 429 ? 'Zu viele Versuche. Bitte später erneut versuchen.' : 'Kopplung abgelehnt (Code falsch, abgelaufen oder bereits verwendet).');
    this.store.saveIdentity(id);
    this.store.saveState({ baseUrl: origin, name: name || 'blogsite-agent', fingerprint: id.fingerprint, connectionId: body.connection_id, pairedAt: new Date(this.now()).toISOString(), lastError: null });
    return { fingerprint: id.fingerprint, status: body.status };
  }

  /** Signierte Anfrage; die Ziel-URL ist exakt die öffentliche BlogSite-Adresse. */
  async request(method, path, bodyObj) {
    const st = this.store.state();
    const { privatePem, certPem } = this.store.identity();
    const url = st.baseUrl + path;
    const body = bodyObj === undefined ? '' : JSON.stringify(bodyObj);
    const headers = { 'content-type': 'application/json', ...signRequest({ method, url, body, privatePem, fingerprint: fingerprintOf(certPem), now: this.now() }) };
    const res = await this.fetchImpl(url, { method, headers, ...(body ? { body } : {}) });
    const json = await res.json().catch(() => null);
    return { status: res.status, body: json };
  }

  /** Signierfunktion für den gemeinsamen Job-Client (runner/createApi). */
  signer() {
    return async (method, url, body) => {
      const { privatePem, certPem } = this.store.identity();
      return signRequest({ method, url, body, privatePem, fingerprint: fingerprintOf(certPem), now: this.now() });
    };
  }

  /** Verbindungsprüfung; speichert Zeitpunkt oder Fehler (ohne Details) im Zustand. */
  async check() {
    try {
      const r = await this.request('GET', '/api/connect/status');
      if (r.status === 200) {
        this.store.patchState({ lastContact: new Date(this.now()).toISOString(), lastError: null, serverStatus: r.body.status, scopes: r.body.scopes });
        if (this.store.hasOld()) this.store.dropOld(); // neuer Schlüssel hat funktioniert
        return { ok: true, status: r.body.status, scopes: r.body.scopes };
      }
      this.store.patchState({ lastError: `HTTP ${r.status}` });
      return { ok: false, error: r.status === 401 ? 'Abgelehnt (widerrufen, deaktiviert, abgelaufen oder Uhrzeit abweichend)' : `HTTP ${r.status}` };
    } catch (e) {
      this.store.patchState({ lastError: 'Server nicht erreichbar' });
      return { ok: false, error: 'BlogSite nicht erreichbar' };
    }
  }

  /** Zertifikat erneuern: neues Schlüsselpaar, Vormerkung mit dem alten Schlüssel signiert; Umschaltung bei der ersten Nutzung. */
  async renew() {
    const id = await createIdentity(this.store.state().name || 'blogsite-agent');
    const r = await this.request('POST', '/api/connect/renew', { certificate: id.certPem });
    if (r.status !== 200) throw new Error('Erneuerung abgelehnt (HTTP ' + r.status + ')');
    this.store.keepOld();
    this.store.saveIdentity(id);
    this.store.patchState({ fingerprint: id.fingerprint });
    const c = await this.check(); // erste Anfrage mit dem neuen Schlüssel schaltet serverseitig um
    if (!c.ok) { this.store.restoreOld(); this.store.patchState({ fingerprint: fingerprintOf(this.store.identity().certPem) }); throw new Error('Neuer Schlüssel wurde nicht akzeptiert; alter Schlüssel bleibt aktiv.'); }
    return { fingerprint: id.fingerprint, notAfter: id.notAfter };
  }

  info() {
    const st = this.store.state();
    let notAfter = null;
    if (this.store.hasIdentity()) { try { notAfter = certNotAfter(this.store.identity().certPem).toISOString(); } catch { /* unlesbar */ } }
    return { paired: this.paired, baseUrl: st.baseUrl ?? null, name: st.name ?? null, fingerprint: st.fingerprint ?? null, certNotAfter: notAfter, lastContact: st.lastContact ?? null, lastError: st.lastError ?? null, serverStatus: st.serverStatus ?? null, scopes: st.scopes ?? [] };
  }
}
