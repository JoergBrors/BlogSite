// Gemeinsames Prüfsystem der Runtime (ADR-PLATFORM-011): reine Lese-/Prüfaufrufe ohne fachliche Änderung. Gemeldet werden nur Statuscodes
// und kurze, unkritische Angaben (nie Schlüssel, Tokens oder Inhalte). Befehl `probe` mit {type, ...}.
import { discoverFeed } from './feed-discovery.mjs';
import { validateSchedule, nextFire, iso } from './schedule.mjs';

export const PROBES = ['secret', 'feed', 'azure', 'mcp', 'schedule'];
const SECRET_REF = /^(?:[A-Z][A-Z0-9_]{2,63}|[a-z0-9][a-z0-9_-]{1,23})$/;

/** Metadaten für die Auswahl in BlogSite: nur Namen `server/werkzeug` (kompakt, passt in die Quittung), nie Beschreibungen oder Inhalte. */
export async function mcpInventory(gateway, budget = 1700) {
  const ids = [...gateway.servers.keys()].slice(0, 10); const t = []; const f = []; let used = 0;
  for (const id of ids) {
    try { await gateway.discover(id); } catch { f.push(id); continue; }
    for (const x of gateway.registry.list().filter((r) => r.server === id).slice(0, 60)) {
      const k = `${id}/${x.name}`; if (!/^[a-z0-9_-]{1,40}\/[\w.\-]{1,64}$/.test(k) || used + k.length + 4 > budget) continue; t.push(k); used += k.length + 4;
    }
  }
  return { code: ids.length ? 'ok' : 'no_servers', data: { t, f } };
}

/** @param {{type:string}} p @param {{central?:any, queueFor?:Function, gateway?:any, now?:()=>number, fetchOpts?:object}} ctx @returns {Promise<{code:string,data?:object}>} */
export async function runProbe(p, ctx = {}) {
  switch (p?.type) {
    case 'secret': // nur vorhanden/nicht vorhanden
      if (!SECRET_REF.test(String(p.ref ?? '')) || /^(sk|pk|key|token|ghp|xox)[-_]/i.test(p.ref) || /\d{8,}/.test(p.ref)) return { code: 'bad_ref' };
      return { code: 'ok', data: { present: !!ctx.central?.secretPresent?.(p.ref) } };
    case 'feed': {
      const r = await discoverFeed(String(p.url ?? ''), ctx.fetchOpts ?? {});
      if (r.code !== 'ok') return { code: r.code };
      const d = r.data; return { code: 'ok', data: { feeds: (d.feeds ?? []).slice(0, 3).map((f) => f.url).map((u) => String(u).slice(0, 120)), title: d.title ?? '', count: d.count ?? 0, preview: (d.preview ?? []).slice(0, 3).map((x) => x.title) } };
    }
    case 'azure': {
      const az = ctx.central?.azureConfig?.();
      if (!az?.queue || !az.client_id) return { code: 'not_configured' };
      const q = await ctx.queueFor?.(az);
      if (!q) return { code: 'no_certificate' };
      try { await q.peek(); return { code: 'ok', data: { account: az.account, queue: az.queue } }; } catch (e) { return { code: e.code ?? 'error' }; }
    }
    case 'mcp': {
      if (ctx.gateway && !p.server) return mcpInventory(ctx.gateway); // ohne Kennung: alle lokalen Server abfragen (Auswahl-Metadaten)
      if (!ctx.gateway || !/^[a-z0-9_-]{1,40}$/.test(String(p.server ?? ''))) return { code: 'unsupported' };
      try { const r = await ctx.gateway.discover(p.server); return { code: 'ok', data: { added: r.added, relocked: r.relocked, tools: ctx.gateway.registry.list().filter((t) => t.server === p.server).length } }; } catch (e) { return { code: /Anmeldung/.test(String(e.message)) ? 'auth_required' : 'error' }; }
    }
    case 'schedule': { // Vorschau der nächsten Läufe; ändert nichts
      const v = validateSchedule(p.schedule);
      if (!v.ok) return { code: 'invalid', data: { errors: v.errors.slice(0, 3) } };
      const runs = []; let t = (ctx.now ?? Date.now)();
      for (let i = 0; i < 3; i++) { const n = nextFire(v.schedule, t); if (n == null) break; runs.push(iso(n)); t = n; }
      return { code: 'ok', data: { next: runs } };
    }
    default: return { code: 'unsupported' };
  }
}
