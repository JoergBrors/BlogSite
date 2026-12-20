// Deterministischer Test-Adapter ohne Netzwerk und ohne Provider. Liefert einen als KI-generiert markierten Markdown-Entwurf.
export const mock = {
  async run({ definition, attempt }) {
    const topic = String(definition.instructions_ref ?? definition.name ?? 'agent').replace(/[^A-Za-z0-9]+/g, ' ').trim();
    const text = `---\ntitle: "Entwurf: ${topic}"\narea: recherche\nai_generated: true\n---\n# ${topic}\n\nSynthetischer Entwurf (Testadapter, Versuch ${attempt}). Er enthält keine echten Recherchen.\n`;
    return { text, costCents: 0, providerRunId: 'mock-' + attempt };
  },
};
