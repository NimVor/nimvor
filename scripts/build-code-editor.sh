#!/usr/bin/env bash
#
# Rebuild the code editor bundle (CodeMirror 6, languages split into chunks) from panel/assets-src/code-editor into
# panel/public/assets/vendor/code-editor/. The built files are committed, so servers never need Node.js; run this only to
# change the editor or update its (pinned) dependencies, then commit the result.
set -Eeuo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT/panel/assets-src/code-editor"
command -v npm >/dev/null || { echo "npm is needed to rebuild the editor" >&2; exit 1; }
npm ci --no-audit --no-fund
rm -rf "$ROOT/panel/public/assets/vendor/code-editor"
npm run build
echo "Built $(du -sk "$ROOT/panel/public/assets/vendor/code-editor" | cut -f1) KB. Commit the files and, if dependencies changed, package-lock.json."
