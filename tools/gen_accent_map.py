#!/usr/bin/env python3
"""
Eina de manteniment (NO és necessària en temps d'execució ni per instal·lar el tema).

Llegeix skins/elastic/styles/styles.min.css d'una instal·lació de Roundcube i genera
skins/si_outlook_fluent/styles/of-accent-map.css: totes les regles d'Elastic que fan servir
el blau d'Elastic (#37beff i derivats) reescrites amb les variables CSS del tema
(--of-accent, --of-accent-strong, --of-accent-light, --of-accent-soft).

Ús:  python3 tools/gen_accent_map.py /ruta/roundcube/skins/elastic/styles/styles.min.css \
        skins/si_outlook_fluent/styles/of-accent-map.css
Cal tornar-lo a executar només si s'actualitza Roundcube i canvia l'Elastic.
"""
import colorsys, re, sys

src, dst = sys.argv[1], sys.argv[2]
css = open(src, encoding='utf-8').read()
css = re.sub(r'/\*.*?\*/', '', css, flags=re.S)

def classify(hexc):
    h = hexc.lower()
    if len(h) == 4:
        h = '#' + ''.join(c * 2 for c in h[1:])
    r, g, b = [int(h[i:i + 2], 16) / 255 for i in (1, 3, 5)]
    H, L, S = colorsys.rgb_to_hls(r, g, b)
    if not (0.53 < H < 0.57 and S > 0.6):
        return None
    if L <= 0.43:
        return 'var(--of-accent-strong)'
    if L <= 0.65:
        return 'var(--of-accent)'
    if L <= 0.85:
        return 'var(--of-accent-light)'
    return 'var(--of-accent-soft)'

def repl_value(v):
    changed = False
    def hx(m):
        nonlocal changed
        c = classify(m.group(0))
        if c:
            changed = True
            return c
        return m.group(0)
    v = re.sub(r'#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b', hx, v)
    def rg(m):
        nonlocal changed
        changed = True
        a = float(m.group(1))
        return 'color-mix(in srgb, var(--of-accent) %g%%, transparent)' % round(a * 100, 1)
    v = re.sub(r'rgba\(\s*55\s*,\s*190\s*,\s*255\s*,\s*([0-9.]+)\s*\)', rg, v)
    return v, changed

out = []

def walk(text, depth_prefix):
    i = 0
    n = len(text)
    while i < n:
        j = text.find('{', i)
        if j < 0:
            break
        sel = text[i:j].strip()
        # find matching brace
        k, lvl = j + 1, 1
        while k < n and lvl:
            if text[k] == '{':
                lvl += 1
            elif text[k] == '}':
                lvl -= 1
            k += 1
        body = text[j + 1:k - 1]
        if sel.startswith('@media') or sel.startswith('@supports'):
            walk(body, depth_prefix + [sel])
        elif sel.startswith('@'):
            pass  # @font-face, @keyframes...
        else:
            decls = []
            for d in body.split(';'):
                if ':' not in d:
                    continue
                nv, ch = repl_value(d)
                if ch:
                    decls.append(nv.strip())
            if decls:
                rule = sel + '{' + ';'.join(decls) + '}'
                for p in reversed(depth_prefix):
                    rule = p + '{' + rule + '}'
                out.append(rule)
        i = k

walk(css, [])
header = ('/* si_outlook_fluent — mapa de color d\'accent (GENERAT per tools/gen_accent_map.py a partir de\n'
          ' * skins/elastic/styles/styles.min.css de Roundcube 1.7.7). No editar a mà.\n'
          ' * Substitueix el blau d\'Elastic (#37beff i derivats) per les variables --of-accent-*. */\n')
open(dst, 'w', encoding='utf-8').write(header + '\n'.join(out) + '\n')
print(len(out), 'regles')
