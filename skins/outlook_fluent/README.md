# outlook_fluent — tema Fluent UI / Outlook Web per a Roundcube 1.7.7

Tema fill (`extends: "elastic"`) en CSS pur i JS auxiliar. No requereix LESS, SASS ni Node.

## Instal·lació
1. Copia `skins/outlook_fluent` a `skins/` de Roundcube.
2. (Recomanat) copia `plugins/outlook_fluent_prefs` a `plugins/` i afegeix-lo a `$config['plugins']`.
3. `$config['skin'] = 'outlook_fluent';`

## Estructura
- `meta.json` — hereta l'Elastic.
- `styles/styles.css` — importa l'Elastic i els mòduls `of-*.css`.
- `templates/includes/footer.html` — única plantilla sobreescrita (afegeix `js/outlook_fluent.js`).
- `js/outlook_fluent.js` — capçalera, preferències (`data-*` al `<body>`), sincronització del mode fosc.

L'eina `tools/gen_accent_map.py` (arrel del repo) regenera `styles/of-accent-map.css` si canvia l'Elastic.
