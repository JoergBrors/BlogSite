// „Direkt übernehmen“: Der KI-Client (z. B. ChatGPT über MCP) liefert den fertigen Artikeltext selbst im Auftrag („markdown“).
// Dieser Adapter ruft keine KI auf, kostet nichts und ändert den Text nicht; er prüft nur Größe und Form. Die Eingabe ist öffentlich
// und unvertrauenswürdig: Sie wird nie als Anweisung ausgeführt, nur als Text zur menschlichen Prüfung durchgereicht.
const fail = (code) => Object.assign(new Error(code), { code, retryable: false });

export const direct = {
  async run({ input, attempt }) {
    const md = typeof input?.markdown === 'string' ? input.markdown.replace(/\r\n/g, '\n').trim() : '';
    if (md.length < 20) throw fail('no_text'); // der Auftrag enthält keinen fertigen Text: der KI-Client muss „markdown“ mitsenden
    if (md.length > 50000) throw fail('text_too_long');
    return { text: md + '\n', costCents: 0, providerRunId: 'direct-' + attempt };
  },
};
