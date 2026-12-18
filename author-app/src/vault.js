// age-Schlüsselverwaltung und Verschlüsselung. Keine eigene Kryptografie: ausschließlich age-encryption.
// Der private Schlüssel liegt nur passphrase-verschlüsselt (age/scrypt) lokal vor und im Arbeitsspeicher nach dem Entsperren.
import { Encrypter, Decrypter, generateIdentity, identityToRecipient } from 'age-encryption';

const enc = new TextEncoder();

import { checkPassphrase } from './passphrase.js';
export { MIN_PASSPHRASE } from './passphrase.js';

export async function createVault(passphrase) {
  const c = checkPassphrase(passphrase);
  if (!c.ok) throw new Error('Passphrase: ' + c.errors[0]);
  const identity = await generateIdentity();
  const recipient = await identityToRecipient(identity);
  const e = new Encrypter();
  e.setPassphrase(passphrase);
  const wrappedIdentity = await e.encrypt(enc.encode(identity));
  return { wrappedIdentity, recipient };
}

/**
 * Verpackt den Schlüssel mit einer neuen Passphrase. Der Schlüssel (und damit der öffentliche Empfänger) bleibt gleich,
 * so bleiben alle bisherigen Chiffrate lesbar. Alte Passphrase wird geprüft, neue Regeln erzwungen, Ergebnis vor Rückgabe gegengeprüft.
 */
export async function changePassphrase(wrappedIdentity, oldPass, newPass) {
  const old = await unlockVault(wrappedIdentity, oldPass); // wirft bei falscher alter Passphrase
  if (oldPass === newPass) throw new Error('Die neue Passphrase muss sich von der alten unterscheiden.');
  const c = checkPassphrase(newPass);
  if (!c.ok) throw new Error('Passphrase: ' + c.errors[0]);
  const d = new Decrypter(); d.addPassphrase(oldPass);
  const identity = await d.decrypt(wrappedIdentity, 'text');
  const e = new Encrypter(); e.setPassphrase(newPass);
  const wrapped = await e.encrypt(enc.encode(identity));
  const check = await unlockVault(wrapped, newPass);
  if (check.recipient !== old.recipient) throw new Error('Neuverpacken fehlgeschlagen: Schlüssel weicht ab');
  return { wrappedIdentity: wrapped, recipient: old.recipient };
}

/**
 * Schlüsselrotation: neuer age-Schlüssel, neue Passphrase, alle Entwurfs-Chiffrate werden mit dem neuen Schlüssel neu verschlüsselt.
 * Nichts wird gespeichert: Der Aufrufer schreibt das Ergebnis atomar. Jedes neue Chiffrat wird vor der Rückgabe entschlüsselt und
 * mit dem Klartext verglichen. Nicht entschlüsselbare Einträge (anderer Schlüssel) bleiben unverändert und werden gemeldet.
 * @param {{id:string,cipher:Uint8Array}[]} drafts
 */
export async function rotateVault(wrappedIdentity, oldPass, newPass, drafts) {
  const old = await unlockVault(wrappedIdentity, oldPass);
  if (oldPass === newPass) throw new Error('Die neue Passphrase muss sich von der alten unterscheiden.');
  const c = checkPassphrase(newPass);
  if (!c.ok) throw new Error('Passphrase: ' + c.errors[0]);
  const fresh = await createVault(newPass);
  const next = await unlockVault(fresh.wrappedIdentity, newPass);
  const ciphers = [], skipped = [];
  for (const d of drafts) {
    let plain;
    try { plain = await old.decryptBytes(d.cipher); } catch { skipped.push(d.id); continue; }
    const cipher = await next.encrypt(plain);
    const back = await next.decryptBytes(cipher);
    if (back.length !== plain.length || back.some((b, i) => b !== plain[i])) throw new Error('Neuverschlüsselung fehlgeschlagen: Gegenprüfung weicht ab (Entwurf ' + d.id + ')');
    ciphers.push({ id: d.id, cipher });
  }
  return { wrappedIdentity: fresh.wrappedIdentity, recipient: fresh.recipient, oldRecipient: old.recipient, ciphers, skipped };
}

/** Entsperrt den Schlüssel; falsche Passphrase wirft. Rückgabe-Objekt hält den Schlüssel nur im Closure-Speicher. */
export async function unlockVault(wrappedIdentity, passphrase) {
  const d = new Decrypter();
  d.addPassphrase(passphrase);
  let identity;
  try { identity = await d.decrypt(wrappedIdentity, 'text'); } catch { throw new Error('Passphrase falsch oder Schlüsseldatei beschädigt'); }
  if (!identity.startsWith('AGE-SECRET-KEY-1')) throw new Error('Schlüsseldatei enthält keinen age-Schlüssel');
  const recipient = await identityToRecipient(identity);
  return {
    recipient,
    /** extra: öffentliche Schlüssel weiterer Empfänger (z. B. Reviewer); der eigene Schlüssel ist immer enthalten. */
    async encrypt(data, extra = []) { const e = new Encrypter(); e.addRecipient(recipient); for (const r of extra) { if (!/^age1[02-9ac-hj-np-z]{58}$/.test(r)) throw new Error('Ungültiger öffentlicher Schlüssel: ' + r.slice(0, 12)); e.addRecipient(r); } return e.encrypt(typeof data === 'string' ? enc.encode(data) : data); },
    async decryptText(cipher) { const x = new Decrypter(); x.addIdentity(identity); return x.decrypt(cipher, 'text'); },
    async decryptBytes(cipher) { const x = new Decrypter(); x.addIdentity(identity); return x.decrypt(cipher); },
  };
}

/** Nur für den Export an den Server/andere: verschlüsselt an einen öffentlichen Empfänger (age1…). */
export async function encryptTo(recipient, data) {
  if (!/^age1[02-9ac-hj-np-z]{58}$/.test(recipient)) throw new Error('Ungültiger öffentlicher age-Schlüssel');
  const e = new Encrypter();
  e.addRecipient(recipient);
  return e.encrypt(typeof data === 'string' ? enc.encode(data) : data);
}
