// Import/Export. Klartextexporte werden nur ausdrücklich ausgelöst (Aufrufer fragt nach).
import { slugify } from './frontmatter.js';

export function safeName(title, ext) { return `${slugify(title || 'artikel')}.${ext}`; }

export function download(name, bytes, type = 'application/octet-stream') {
  const url = URL.createObjectURL(new Blob([bytes], { type }));
  const a = Object.assign(document.createElement('a'), { href: url, download: name });
  document.body.append(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 5000);
}

export const MAX_IMPORT = 5 * 1024 * 1024;
export function checkImportSize(file) { if (file.size > MAX_IMPORT) throw new Error('Datei zu groß (max. 5 MB)'); }
export function isAge(bytes) { return new TextDecoder().decode(bytes.slice(0, 22)) === 'age-encryption.org/v1'; }
