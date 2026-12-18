// Tokens für ausgehende Aufrufe. Auf Azure: Managed Identity (App Service / Functions: IDENTITY_ENDPOINT + IDENTITY_HEADER).
// Lokal/Test: kein Token ohne ausdrückliche Umgebungsvariable. Tokens werden nie geloggt.
export function managedIdentityToken(resource, { env = process.env, fetchImpl = fetch } = {}) {
  return async () => {
    if (!env.IDENTITY_ENDPOINT || !env.IDENTITY_HEADER) throw new Error('Keine Managed Identity verfügbar');
    const u = new URL(env.IDENTITY_ENDPOINT);
    u.searchParams.set('resource', resource); u.searchParams.set('api-version', '2019-08-01');
    if (env.AZURE_CLIENT_ID) u.searchParams.set('client_id', env.AZURE_CLIENT_ID); // user-assigned Identity
    const r = await fetchImpl(u, { headers: { 'X-IDENTITY-HEADER': env.IDENTITY_HEADER } });
    if (!r.ok) throw new Error('token');
    const j = await r.json();
    if (typeof j.access_token !== 'string') throw new Error('token');
    return j.access_token;
  };
}
