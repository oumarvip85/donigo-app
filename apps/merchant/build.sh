#!/usr/bin/env bash
# Construit l'application web commerçant servie par Laravel sous /entreprise (public/entreprise, non versionné).
set -euo pipefail
cd "$(dirname "$0")"
flutter build web --release --base-href /entreprise/ --no-web-resources-cdn --pwa-strategy=none --no-wasm-dry-run
find build/web -name '*.symbols' -delete
rm -f build/web/canvaskit/skwasm* build/web/flutter.js.map
cp web/.htaccess build/web/.htaccess
rm -rf ../../public/entreprise && cp -r build/web ../../public/entreprise
