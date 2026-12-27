// Context Builder (ADR-AI-002): nur so viele Einträge, wie in das Zeichenbudget passen; Token-Zahl ist eine SCHÄTZUNG (≈4 Zeichen je Token), nie ein Messwert.
export const estimateTokens = (chars) => Math.ceil(chars / 4);
const line = (i) => `- [${String(i.published_at ?? '').slice(0, 10)}] ${i.title}${(i.url ?? i.canonical_url) ? ' ' + (i.url ?? i.canonical_url) : ''}${(i.facts ?? []).length ? ' | Fakten: ' + i.facts.map((f) => `${f.entity ? f.entity + ':' : ''}${f.predicate ?? f.type}=${f.value}`).join('; ') : ''}${(i.evidence ?? i.evidence_count) ? ` | Belege: ${i.evidence ?? i.evidence_count}` : ''}`;
export function buildContext(items, { maxChars = 55_000 } = {}) {
  const kept = []; let used = 0;
  for (const i of items) { const n = line(i).length + 1; if (used + n > maxChars) break; kept.push(i); used += n; }
  return { items: kept, text: kept.map(line).join('\n'), dropped: items.length - kept.length, chars: used, tokensEst: estimateTokens(used) };
}
