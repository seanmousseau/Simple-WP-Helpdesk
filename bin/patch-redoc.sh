#!/usr/bin/env bash
# Remove the one third-party URL from the vendored Redoc bundle (the Redocly
# logo, https://cdn.redoc.ly/redoc/logo-mini.svg) and copy it to the Pages site.
# Run after every Redoc refresh. Fails if the string is missing, so a Redoc
# update that moves it is noticed instead of silently shipping a CDN request.
set -euo pipefail
cd "$(dirname "$0")/.."
PLUGIN=simple-wp-helpdesk/assets/vendor/redoc/redoc.standalone.js
DOCS=docs/assets/redoc.standalone.js
python3 - "$PLUGIN" <<'PY'
import sys
p = sys.argv[1]
old = 'https://cdn.redoc.ly/redoc/logo-mini.svg'
new = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg'/%3E"
s = open(p, encoding='utf-8').read()
if s.count(old) != 1:
    sys.exit(f"expected exactly one {old} in {p}, found {s.count(old)}")
open(p, 'w', encoding='utf-8').write(s.replace(old, new))
PY
cp "$PLUGIN" "$DOCS"
shasum -a 256 "$PLUGIN" "$DOCS"
