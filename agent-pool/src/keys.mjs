// Lokale age-Schlüssel des Agenten. Der PRIVATE Schlüssel liegt nur in der Agent-Umgebung (Key Vault / App-Einstellung), nie beim Blog-Server.
// AGENT_AGE_IDENTITIES = Komma-Liste privater Schlüssel (AGE-SECRET-KEY-…); der erste ist aktuell, weitere gelten während eines Wechsels.
import { generateIdentity, identityToRecipient, Decrypter } from 'age-encryption';

export async function newKeypair() {
  const identity = await generateIdentity();
  return { identity, recipient: await identityToRecipient(identity) };
}

export async function fingerprintOf(recipient) {
  // gleiche Bildung wie PHP Age::fingerprint: SHA-256 über den rohen Public Key, erste 16 Hex-Zeichen, 4er-Gruppen
  const { createHash } = await import('node:crypto');
  const CH = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
  const vals = [...recipient.slice(4)].map((c) => CH.indexOf(c)).slice(0, -6);
  let acc = 0, bits = 0; const out = [];
  for (const v of vals) { acc = ((acc << 5) | v) & 0xfffffff; bits += 5; while (bits >= 8) { bits -= 8; out.push((acc >> bits) & 255); } }
  return createHash('sha256').update(Buffer.from(out)).digest('hex').slice(0, 16).match(/.{4}/g).join(' ');
}

export async function decryptWith(identities, ciphertext) {
  let last;
  for (const id of identities) {
    try { const d = new Decrypter(); d.addIdentity(id); return await d.decrypt(ciphertext, 'text'); } catch (e) { last = e; }
  }
  throw last ?? new Error('Keine Identität');
}
