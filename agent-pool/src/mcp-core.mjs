// Minimaler MCP-Server-Kern (Streamable HTTP, JSON-RPC 2.0, zustandslos): initialize, tools/list, tools/call, ping.
const PROTOCOL = '2025-03-26';
const ok = (id, result) => ({ jsonrpc: '2.0', id, result });
const fail = (id, code, message) => ({ jsonrpc: '2.0', id, error: { code, message } });

/** @param {{name:string, description:string, inputSchema:object, run:(args:object)=>Promise<string>}[]} tools */
export function createMcpHandler({ name, version = '0.1.0', tools }) {
  const byName = new Map(tools.map((t) => [t.name, t]));
  return async function handle(msg) {
    if (!msg || msg.jsonrpc !== '2.0' || typeof msg.method !== 'string') return fail(msg?.id ?? null, -32600, 'Ungültige Anfrage');
    if (msg.id === undefined) return null; // Benachrichtigung: keine Antwort
    switch (msg.method) {
      case 'initialize': return ok(msg.id, { protocolVersion: PROTOCOL, capabilities: { tools: {} }, serverInfo: { name, version } });
      case 'ping': return ok(msg.id, {});
      case 'tools/list': return ok(msg.id, { tools: tools.map(({ name: n, description, inputSchema }) => ({ name: n, description, inputSchema })) });
      case 'tools/call': {
        const t = byName.get(msg.params?.name);
        if (!t) return fail(msg.id, -32602, 'Unbekanntes Werkzeug');
        try {
          const text = await t.run(msg.params?.arguments ?? {});
          return ok(msg.id, { content: [{ type: 'text', text: String(text).slice(0, 200_000) }] });
        } catch { return ok(msg.id, { isError: true, content: [{ type: 'text', text: 'Fehler bei der Ausführung.' }] }); } // keine Interna nach außen
      }
      default: return fail(msg.id, -32601, 'Methode nicht unterstützt');
    }
  };
}
