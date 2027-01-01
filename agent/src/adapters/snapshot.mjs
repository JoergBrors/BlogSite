// Kompakte Adapter-Übersicht für die signierte Runtime-Meldung (Sync): nur Kennzahlen, keine Konfigurationsschemas, keine Pfade, keine Secrets.
import { listAdapters, runtimeInfo } from './registry.mjs';

/** @returns {{v:number, agent:string, build:string|null, engineRev:string, transportRev:string, testKinds:string[], items:object[]}} */
export function adapterSnapshot() {
  const r = runtimeInfo();
  return { v: r.registryVersion, agent: r.agentVersion, build: r.build, engineRev: r.engineRev, transportRev: r.transportRev, testKinds: r.testKinds,
    items: listAdapters().map((a) => ({ id: a.id, type: a.type, version: a.version, supported: a.supported, health: a.health.status, binding: a.runnerBinding, kinds: a.testKinds, caps: a.capabilities.length, ...(a.costBearing ? { cost: true } : {}) })) };
}
