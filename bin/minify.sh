#!/usr/bin/env bash
# Write assets/*.min.css beside each stylesheet. Usage: bin/minify.sh [--check]
set -euo pipefail
cd "$(dirname "$0")/.."
ESBUILD=$(npx -y --package=esbuild@0.25.10 sh -c 'command -v esbuild')
stale=0
for src in $(find assets -name '*.css' ! -name '*.min.css' -o -name '*.js' ! -name '*.min.js' | sort); do
  out="${src%.*}.min.${src##*.}"
  fresh=$("$ESBUILD" "$src" --minify --log-level=warning --legal-comments=none)
  if [[ "${1:-}" == "--check" ]]; then [[ -f "$out" && "$(cat "$out")" == "$fresh" ]] || { echo "Stale: $out" >&2; stale=1; }
  else printf '%s\n' "$fresh" > "$out"; fi
done
exit $stale
