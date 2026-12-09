#!/usr/bin/env bash
# Publica una versió nova: actualitza VERSION i el paràmetre ?v= dels @import dels CSS del tema.
# Ús: tools/bump-version.sh 1.2.3   (i després afegir l'apartat a CHANGELOG.md)
set -euo pipefail
V="${1:?Ús: tools/bump-version.sh X.Y.Z}"
[[ "$V" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Versió no vàlida: $V" >&2; exit 1; }
cd "$(dirname "$0")/.."
echo "$V" > VERSION
for css in skins/si_outlook_fluent/styles/styles.css skins/si_outlook_fluent/styles/embed.css; do
    sed -i -E "s#@import url\(\"([^\"?]+\.css)(\?v=[^\"]*)?\"\)#@import url(\"\1?v=$V\")#g" "$css"
done
echo "VERSION = $V; imports actualitzats. Recorda afegir l'apartat $V a CHANGELOG.md."
