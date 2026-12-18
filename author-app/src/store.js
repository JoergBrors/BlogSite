// Lokaler Speicher (IndexedDB). Entwürfe liegen ausschließlich als age-Chiffrat vor; Titel und Metadaten stehen im Chiffrat.
const DB = 'blogsite-author', VERSION = 1;
function open() {
  return new Promise((res, rej) => {
    const r = indexedDB.open(DB, VERSION);
    r.onupgradeneeded = () => { r.result.createObjectStore('vault'); r.result.createObjectStore('drafts', { keyPath: 'id' }); };
    r.onsuccess = () => res(r.result);
    r.onerror = () => rej(r.error);
  });
}
async function tx(store, mode, fn) {
  const db = await open();
  return new Promise((res, rej) => {
    const t = db.transaction(store, mode);
    const out = fn(t.objectStore(store));
    t.oncomplete = () => { db.close(); res(out.result); };
    t.onerror = () => { db.close(); rej(t.error); };
  });
}
export const getVault = () => tx('vault', 'readonly', (s) => s.get('main'));
export const putVault = (v) => tx('vault', 'readwrite', (s) => s.put(v, 'main'));
export const listDrafts = () => tx('drafts', 'readonly', (s) => s.getAll());
export const putDraft = (d) => tx('drafts', 'readwrite', (s) => s.put(d));
export const deleteDraft = (id) => tx('drafts', 'readwrite', (s) => s.delete(id));
/** Schlüsselrotation: neue Schlüsseldatei und neu verschlüsselte Entwürfe in EINER Transaktion (alles oder nichts). */
export async function replaceVaultAndDrafts(vaultRec, drafts) {
  const db = await open();
  return new Promise((res, rej) => {
    const t = db.transaction(['vault', 'drafts'], 'readwrite');
    t.objectStore('vault').put(vaultRec, 'main');
    for (const d of drafts) t.objectStore('drafts').put(d);
    t.oncomplete = () => { db.close(); res(); };
    t.onerror = () => { db.close(); rej(t.error); };
    t.onabort = () => { db.close(); rej(t.error || new Error('Transaktion abgebrochen')); };
  });
}
