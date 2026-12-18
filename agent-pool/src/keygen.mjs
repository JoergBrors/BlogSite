// Erzeugt ein age-Schlüsselpaar für den Agenten. Der private Schlüssel gehört in Key Vault / App-Einstellung (AGENT_AGE_IDENTITIES), nie in Git.
// Ausgabe: öffentlicher Schlüssel (für den Blog-Server) auf stdout; privater Schlüssel nur mit --private (und nur auf das Terminal).
import { newKeypair, fingerprintOf } from './keys.mjs';
const k = await newKeypair();
console.log(`Öffentlicher Schlüssel: ${k.recipient}`);
console.log(`Fingerabdruck:          ${await fingerprintOf(k.recipient)}`);
if (process.argv.includes('--private')) console.log(`AGENT_AGE_IDENTITIES=${k.identity}`);
else console.error('Privater Schlüssel wird nicht ausgegeben (Option --private, nur auf vertrauenswürdigem Terminal).');
