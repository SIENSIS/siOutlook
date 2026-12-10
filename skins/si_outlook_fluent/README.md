# si_outlook_fluent — tema Fluent UI / Outlook Web per a Roundcube 1.7.7

Tema fill (`"extends": "elastic"`) en **CSS pur** + JS auxiliar. No requereix LESS, SASS ni Node.

## Instal·lació

### Automàtica (recomanada)
Des de l'arrel de Roundcube (la carpeta que conté `config/`, `skins/` i `plugins/`):

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/sioutlook/main/install.sh | sudo bash
```

Opcions: `--force-skin` (imposar el tema a tothom), `--no-default-skin`, `--dry-run`, `--uninstall`, `--yes`.
Detalls: `bash install.sh --help`.

### Manual
1. Copia `skins/si_outlook_fluent` a `<roundcube>/skins/`.
2. Copia `plugins/si_outlook_fluent_prefs` a `<roundcube>/plugins/` i afegeix `'si_outlook_fluent_prefs'` a `$config['plugins']`
   (opcional però recomanat: preferències al servidor, previsualització del cos i compatibilitat amb identity_switch).
3. `$config['skin'] = 'si_outlook_fluent';` (o tria'l a Configuració > Preferències > Interfície d'usuari).
4. (Opcional) copia `plugins/si_outlook_fluent_prefs/config.inc.php.dist` a `config.inc.php` per canviar els valors per defecte.

## Estructura
| Fitxer | Funció |
|---|---|
| `meta.json` | Hereta l'Elastic. |
| `templates/includes/footer.html` | **Única plantilla sobreescrita**: la de l'Elastic + `js/si_outlook_fluent.js`. |
| `styles/styles.css` | Punt d'entrada: importa l'Elastic i els mòduls següents. |
| `styles/of-tokens.css` | Variables `:root` (colors, mode fosc, accents, radis, ombres, tipografia). |
| `styles/of-accent-map.css` | Blau de l'Elastic → `var(--of-accent)` (generat amb `tools/gen_accent_map.py`). |
| `styles/of-base.css` | Tipografia, botons, camps, icones. |
| `styles/of-topbar.css` | Capçalera: logo, cerca en píndola, identitat, aparença, configuració. |
| `styles/of-surfaces.css` | Fons, targetes, rail, carpetes, login. |
| `styles/of-ribbon.css` | Ribbon flotant amb "Correu nou". |
| `styles/of-messagelist.css` | Avatars, barra de no llegit, densitats còmoda/compacta. |
| `styles/of-layouts.css` | 3 columnes, lectura inferior, vista enfocada. |
| `styles/of-quickpanel.css` | Panell ràpid d'aparença. |
| `styles/of-popups.css` | Menús (inclòs contextmenu), diàlegs, notificacions, TinyMCE. |
| `styles/of-plugins.css` | mailtrack, authres_status, zipdownload, show_folder_size, managesieve, 2FA... |
| `styles/embed.css` | Contingut incrustat (editor). |
| `js/si_outlook_fluent.js` | Preferències (`data-of-*`), mode fosc, capçalera, ribbon, avatars, previsualització, panell ràpid, hamburguesa, botons d'acció del missatge. |
| `styles/of-message.css` | Botons d'acció dins del missatge que es llegeix (capçalera i sota el cos). |

## Preferències
`data-of-theme` (light/dark/auto), `data-of-accent` (blue/green/purple/charcoal),
`data-of-layout` (three/bottom/focus), `data-of-density` (comfortable/compact) al `<body>`.
Font: preferències d'usuari de Roundcube (plugin) → `localStorage` → valors per defecte.

## Requisits opcionals
- Fragment del cos a la densitat còmoda: servidor IMAP amb `PREVIEW` o `SNIPPET=FUZZY` (Dovecot ≥ 2.3).
- `:has()` (navegadors actuals) per a la targeta destacada de mailtrack; sense `:has()` es veu com una opció normal.
