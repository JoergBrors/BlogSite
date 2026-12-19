import { build } from 'esbuild';
import { cpSync, mkdirSync, rmSync, copyFileSync } from 'node:fs';
rmSync('dist', { recursive: true, force: true });
mkdirSync('dist', { recursive: true });
await build({ entryPoints: { app: 'src/main.js' }, bundle: true, format: 'esm', target: 'es2022', minify: true, sourcemap: false, outdir: 'dist', legalComments: 'external', logLevel: 'info' });
copyFileSync('index.html', 'dist/index.html');
copyFileSync('src/app.css', 'dist/app.css');
copyFileSync('../public/assets/css/tokens.css', 'dist/tokens.css'); // gemeinsame BDS-Tokens, lokal kopiert (kein Laden vom Webspace)
import { finalize } from './tools/finalize.mjs';
console.log(`SRI für ${finalize()} Ressourcen, staticwebapp.config.json geschrieben`);
