// Persistenter Zustand im Datenvolumen (ADR-CONNECT-004). Schlüssel 0600; der Kopplungscode wird nie gespeichert.
import { chmodSync, existsSync, mkdirSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

export class Store {
  constructor(dir) { this.dir = dir; mkdirSync(dir, { recursive: true, mode: 0o700 }); }
  p(n) { return join(this.dir, n); }
  #write(name, data, mode) {
    const tmp = this.p(name + '.tmp');
    writeFileSync(tmp, data, { mode });
    chmodSync(tmp, mode);
    renameSync(tmp, this.p(name));
  }
  hasIdentity() { return existsSync(this.p('key.pem')) && existsSync(this.p('cert.pem')); }
  identity() { return { privatePem: readFileSync(this.p('key.pem'), 'utf8'), certPem: readFileSync(this.p('cert.pem'), 'utf8') }; }
  saveIdentity({ privatePem, certPem }) { this.#write('key.pem', privatePem, 0o600); this.#write('cert.pem', certPem, 0o644); }
  /** Beim Erneuern bleibt der alte Schlüssel bis zur ersten erfolgreichen Anfrage mit dem neuen erhalten. */
  keepOld() { if (this.hasIdentity()) { this.#write('key.old.pem', readFileSync(this.p('key.pem')), 0o600); this.#write('cert.old.pem', readFileSync(this.p('cert.pem')), 0o644); } }
  dropOld() { rmSync(this.p('key.old.pem'), { force: true }); rmSync(this.p('cert.old.pem'), { force: true }); }
  restoreOld() { if (existsSync(this.p('key.old.pem'))) { this.#write('key.pem', readFileSync(this.p('key.old.pem')), 0o600); this.#write('cert.pem', readFileSync(this.p('cert.old.pem')), 0o644); this.dropOld(); } }
  hasOld() { return existsSync(this.p('key.old.pem')); }
  state() { try { return JSON.parse(readFileSync(this.p('state.json'), 'utf8')); } catch { return {}; } }
  saveState(s) { this.#write('state.json', JSON.stringify(s, null, 2), 0o600); }
  patchState(p) { const s = { ...this.state(), ...p }; this.saveState(s); return s; }
  /** Vollständiges Zurücksetzen (Entkoppeln): löscht Schlüssel und Zustand. */
  wipe() { for (const n of ['key.pem', 'cert.pem', 'key.old.pem', 'cert.old.pem', 'state.json']) rmSync(this.p(n), { force: true }); }
}
