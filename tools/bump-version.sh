#!/usr/bin/env bash
# Publica una versió nova en dos passos:
#
#   1. tools/bump-version.sh X.Y.Z
#      Actualitza VERSION (només el número) i el paràmetre ?v= dels @import dels CSS del tema.
#      Després: afegir l'apartat X.Y.Z a CHANGELOG.md i fer el commit.
#
#   2. tools/bump-version.sh --tag
#      Un cop fet el commit, crea l'etiqueta anotada vX.Y.Z (X.Y.Z = VERSION) sobre aquest commit, de
#      manera que cada número de versió correspon exactament a un codi. Comprova que no hi hagi canvis
#      pendents, que VERSION del commit sigui el número i que CHANGELOG.md tingui l'apartat. No la
#      publica: diu l'ordre per fer-ho (git push origin vX.Y.Z).
set -euo pipefail
cd "$(dirname "$0")/.."

if [ "${1:-}" = "--tag" ]; then
    V="$(git show HEAD:VERSION 2> /dev/null | tr -d ' \t\r\n')"
    [[ "$V" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "VERSION del darrer commit no és un número de versió: '$V'" >&2; exit 1; }
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        echo "Hi ha canvis sense commit: fes primer el commit de la versió $V." >&2
        exit 1
    fi
    grep -q "^## $V " CHANGELOG.md || { echo "CHANGELOG.md no té l'apartat '## $V': afegeix-lo abans d'etiquetar." >&2; exit 1; }
    if git rev-parse -q --verify "refs/tags/v$V" > /dev/null; then
        if [ "$(git rev-parse "v$V^{commit}")" = "$(git rev-parse HEAD)" ]; then
            echo "L'etiqueta v$V ja existeix i apunta a aquest commit."
        else
            echo "L'etiqueta v$V ja existeix i apunta a un altre commit ($(git rev-parse --short "v$V^{commit}")): no es toca." >&2
            exit 1
        fi
    else
        git tag -a "v$V" -m "Versió $V"
        echo "Creada l'etiqueta v$V sobre $(git rev-parse --short HEAD)."
    fi
    echo "Per publicar-la:  git push origin v$V"
    exit 0
fi

V="${1:?Ús: tools/bump-version.sh X.Y.Z   (i, després del commit: tools/bump-version.sh --tag)}"
[[ "$V" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Versió no vàlida: $V" >&2; exit 1; }
if git rev-parse -q --verify "refs/tags/v$V" > /dev/null; then
    echo "L'etiqueta v$V ja existeix: tria un altre número." >&2
    exit 1
fi
echo "$V" > VERSION
for css in skins/si_outlook_fluent/styles/styles.css skins/si_outlook_fluent/styles/embed.css; do
    sed -i -E "s#@import url\(\"([^\"?]+\.css)(\?v=[^\"]*)?\"\)#@import url(\"\1?v=$V\")#g" "$css"
done
echo "VERSION = $V; imports actualitzats."
echo "Ara: afegeix l'apartat '## $V' a CHANGELOG.md, fes el commit i executa  tools/bump-version.sh --tag"
