// Builds the code editor bundle. One patch is applied while bundling: the minimap library hides a helper element with
// style="display: none", which the panel's Content-Security-Policy (style-src 'self') refuses; it gets a class instead
// (the editor's own stylesheet defines it).
import { build } from 'esbuild';
import { readFile } from 'node:fs/promises';

const patchMinimap = {
  name: 'patch-minimap-inline-style',
  setup(b) {
    b.onLoad({ filter: /codemirror-minimap[\\/]dist[\\/]index\.js$/ }, async (args) => {
      const src = await readFile(args.path, 'utf8');
      const out = src.replace('{ class: "cm-line", style: "display: none" }', '{ class: "cm-line nim-hidden" }');
      if (out === src) { throw new Error('The minimap library changed: the inline-style patch no longer applies.'); }
      return { contents: out, loader: 'js' };
    });
  }
};

await build({
  entryPoints: ['entry.js'], bundle: true, splitting: true, minify: true, format: 'esm', target: 'es2020', legalComments: 'none',
  outdir: '../../public/assets/vendor/code-editor', entryNames: 'nim-code-editor', chunkNames: 'chunks/[name]-[hash]', plugins: [patchMinimap]
});
