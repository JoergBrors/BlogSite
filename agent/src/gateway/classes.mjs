// Zugriffsklassen und Profile für MCP-Werkzeuge (ADR-CONNECT-010/-005). Annotationen des Servers sind nur Hinweise
// (der Server kann lügen); maßgeblich ist die lokale Freigabe. Unbekanntes bleibt gesperrt.
export const CLASSES = ['read', 'create', 'edit', 'delete', 'execute', 'unknown'];
export const PROFILES = { research: ['read'], monitoring: ['read'], assisted: ['read', 'create', 'edit'], automated: ['read', 'create', 'edit', 'execute'], custom: CLASSES.filter((c) => c !== 'unknown') };

/** @returns {{cls:string, source:'annotation'|'name'|'none'}} */
export function classify(tool) {
  const a = tool?.annotations ?? {};
  if (a.destructiveHint === true) return { cls: 'delete', source: 'annotation' }; // vorsichtig: Hinweis auf Zerstörung zählt immer
  const n = String(tool?.name ?? '').toLowerCase();
  const word = (re) => re.test(n);
  if (word(/(^|[_.\-])(delete|remove|drop|purge|destroy|archive|unpublish|revoke)/)) return { cls: 'delete', source: 'name' };
  if (word(/(^|[_.\-])(publish|run|exec|execute|invoke|start|send|deploy|trigger)/)) return { cls: 'execute', source: 'name' };
  if (word(/(^|[_.\-])(update|edit|set|patch|write|modify|rename|move|replace)/)) return { cls: 'edit', source: 'name' };
  if (word(/(^|[_.\-])(create|add|insert|new|post|upload)/)) return { cls: 'create', source: 'name' };
  if (a.readOnlyHint === true) return { cls: 'read', source: 'annotation' };
  if (word(/(^|[_.\-])(get|list|search|read|find|fetch|query|describe|show|lookup)/)) return { cls: 'read', source: 'name' };
  return { cls: 'unknown', source: 'none' };
}

/** Wirksame Berechtigung = Schnittmenge aus zentraler Freigabe, Komponente, lokaler Richtlinie, Profil und Klasse. */
export function effectivePermission({ tool, profile = 'research', centralApproved = true, componentTools = null, localApproved = true }) {
  const cls = tool.class ?? classify(tool).cls;
  const allowed = PROFILES[profile] ?? [];
  const checks = { central: !!centralApproved, component: componentTools === null || componentTools.includes(tool.key), local: !!localApproved, profile: allowed.includes(cls) };
  return { allowed: Object.values(checks).every(Boolean) && cls !== 'unknown', cls, checks };
}
