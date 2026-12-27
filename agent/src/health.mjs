// Konfigurations-Vorabprüfung (ADR-UX-005): erkennt dauerhafte Einrichtungsfehler, bevor ein Lauf entsteht oder Kosten anfallen.
// Reine Funktion ohne Seiteneffekte; liefert nur Codes (keine Geheimnisse).
/** @returns {{state:'ok'|'setup_required', issues:string[]}} */
export function health(def, { secretOk = () => true } = {}) {
  const issues = [];
  // MCP-Redaktionsworker liefern öffentliche Auftragsergebnisse (ADR-CONNECT-013) und brauchen dann keinen Empfänger; ohne Empfänger scheitert nur ein verschlüsselter Auftrag (scheduler: no_recipients).
  if (def?.component !== 'mcp-worker' && def?.delivery !== 'plain' && (!Array.isArray(def?.recipients) || def.recipients.length === 0)) issues.push('no_recipients');
  if (def?.provider_profile && secretOk(def.provider_profile) === false) issues.push('secret_missing');
  return { state: issues.length ? 'setup_required' : 'ok', issues };
}
/** Fehlercodes, die erst nach einer Korrektur verschwinden – sie dürfen nie zu automatischen Wiederholungsläufen führen. */
export const PERMANENT = new Set(['no_recipients', 'secret_missing']);
