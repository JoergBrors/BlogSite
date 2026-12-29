// Token-Budget (ADR-AI-008): Ausgabebudget mit Wiederholungsleiter statt fester Verdopplung, Vorabprüfung gegen das Kontextfenster.
// Alle Token-Zahlen vor dem Aufruf sind SCHÄTZUNGEN (≈4 Zeichen je Token, kalibrierbar); gemessene Werte kommen aus der Antwort (usage).
// Modellfähigkeiten stehen nicht im Code: Kontextfenster nur, wenn die Definition es angibt (context_window); sonst keine Prüfung (unbekannt ≠ unbegrenzt).

export const DEFAULT_CHARS_PER_TOKEN = 4;
export const estimateTokens = (chars, ratio = DEFAULT_CHARS_PER_TOKEN) => Math.ceil(Math.max(0, Number(chars) || 0) / (ratio > 0 ? ratio : DEFAULT_CHARS_PER_TOKEN));

/** Hinweis (Heuristik, nicht verifiziert): Modelle, bei denen interne Denk-Token auf das Ausgabelimit zählen können. */
export const reasoningLikely = (model) => /(^|[-/:])(o[1-9][-\w]*|gpt-5[-\w.]*)$|thinking|reasoner|gemini-(2\.5|3)/i.test(String(model ?? ''));

const STEPS = [1, 1.5, 2.5];

/**
 * @param {{baseOutput:number, cap:number, inputTokensEst:number, contextWindow?:number|null, reasoning?:boolean, safety?:number}} q
 * @returns {{fits:boolean, ladder:number[], reasons:string[], reserved:number}}
 *   ladder = Ausgabelimits je Versuch (aufsteigend, ohne Duplikate, höchstens 3). Bei Reasoning-Modellen beginnt die Leiter mit 1,5-fachem Limit (Reserve für Denk-Token).
 */
export function planBudget({ baseOutput, cap, inputTokensEst, contextWindow = null, reasoning = false, safety = 0.95 }) {
  const reasons = [];
  const base = Math.max(512, Math.min(cap, Math.floor(baseOutput)));
  const room = Number.isInteger(contextWindow) && contextWindow > 0 ? Math.floor(contextWindow * safety) - Math.ceil(inputTokensEst) : Infinity;
  if (room < 512) return { fits: false, ladder: [], reasons: ['kontext_zu_gross'], reserved: 0 };
  const steps = reasoning ? STEPS.slice(1).concat(STEPS[STEPS.length - 1] * 1.6) : STEPS;
  if (reasoning) reasons.push('reasoning_reserve');
  const ladder = [];
  for (const s of steps) {
    const v = Math.min(cap, room, Math.floor(base * s));
    if (v >= 512 && (ladder.length === 0 || v > ladder[ladder.length - 1])) ladder.push(v);
  }
  if (ladder.length < steps.length) reasons.push('leiter_begrenzt');
  return { fits: ladder.length > 0, ladder, reasons, reserved: reasoning ? Math.floor(base * 0.5) : 0 };
}
