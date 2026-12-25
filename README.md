# siOutlook — tema Outlook Fluent per a Roundcube

Tema **`si_outlook_fluent`** (aparença Microsoft Outlook Web / Fluent UI) per a **Roundcube 1.7.x**, fill del tema Elastic, i el plugin complementari **`si_outlook_fluent_prefs`**.

- Capçalera amb cerca, selector d'identitat i panell ràpid d'aparença.
- Barra d'accions amb el botó **Correu nou**, llista amb avatars i fragment del cos.
- Tema clar / fosc / automàtic, 5 colors d'accent (**taronja siensis** per defecte), 3 disposicions i 2 densitats.
- Integrat amb archive, markasjunk, zipdownload, identity_switch, managesieve, contextmenu, show_additional_headers, authres_status, show_folder_size, attachment_reminder, newmail_notifier, twofactor_gauthenticator, emoticons i mailtrack.

Opcionalment, el plugin **`si_send_later`** afegeix l'**enviament programat** (botó *Envia més tard*, carpeta *Programats*): vegeu el seu [README](plugins/si_send_later/README.md).

La versió final és sempre a la branca **`main`**. Versió actual: vegeu el fitxer [`VERSION`](VERSION); canvis de cada versió a [`CHANGELOG.md`](CHANGELOG.md).

---

## Instal·lació ràpida

Requisits: Roundcube **1.7.x** amb el tema **Elastic**, PHP a la línia d'ordres, `curl` o `wget`, i permisos d'escriptura (root/sudo).

Des de **l'arrel de Roundcube** (la carpeta que conté `config/`, `skins/` i `plugins/`):

```bash
cd /var/www/roundcube
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash
```

Primer cop? Mira què faria sense canviar res:

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --dry-run
```

### Opcions

| Opció | Què fa |
|---|---|
| `--dry-run` | Mostra què faria sense canviar res. |
| `--force-skin` | Imposa el tema a tots els usuaris (afegeix `skin` a `dont_override`). |
| `--no-default-skin` | Instal·la però no canvia el tema per defecte. |
| `--yes` | No demana confirmació. |
| `--uninstall` | Desfà la instal·lació i torna a `elastic`. |
| `--send-later` / `--no-send-later` | Instal·la (o no) l'enviament programat `si_send_later` amb la seva taula i el cron. Sense cap de les dues, l'script ho pregunta. |
| `--branch NOM` | Instal·la des d'una altra branca. |
| `--source CARPETA` | Instal·la des d'una còpia local del repositori. |
| `--check`, `--update`, `--force`, `--reconfigure` | Vegeu [Actualitzar](#actualitzar). |

Les opcions s'afegeixen després de `bash -s --`, per exemple:

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --yes --force-skin
```

### Què fa l'script

1. Comprova que és Roundcube 1.7.x i que hi ha el tema Elastic.
2. Descarrega `main` i copia `skins/si_outlook_fluent` i `plugins/si_outlook_fluent_prefs` (mai com a enllaços simbòlics: Roundcube 1.7 no serveix fitxers estàtics a través d'enllaços que surten de la instal·lació).
3. Crea `plugins/si_outlook_fluent_prefs/config.inc.php` si no existeix (no sobreescriu mai el vostre).
4. Afegeix al final de `config/config.inc.php` un bloc marcat que activa el plugin i posa el tema per defecte. Tornar-lo a executar no el duplica.
5. Valida la configuració amb `php -l`; si falla, restaura la còpia.
6. Desa còpies de seguretat a `si_outlook_fluent-backups/<data>/`.
7. Amb `--send-later`: copia `plugins/si_send_later`, crea la taula, la tasca `/etc/cron.d/si_send_later` i l'activa en un bloc propi de la configuració. Si `localhost:25` respon, hi configura l'enviament per SMTP i la tasca s'executa sense poder llançar programes del sistema (vegeu el [README del plugin](plugins/si_send_later/README.md#com-senvia)).

**Seguretat (root):** la carpeta de Roundcube sol ser de l'usuari del servidor web, que en pot modificar els fitxers. Per això, executat com a root, l'script no hi escriu ni hi executa PHP com a root: torna a executar-se com a l'usuari propietari de la carpeta (amb `runuser`) per fer tots els canvis, i root només escriu `/etc/cron.d/si_send_later`. El PHP de Roundcube s'executa sempre com a l'usuari web; si no es pot, aquell pas se salta i s'avisa. També es pot executar directament com a l'usuari web (`sudo -u www-data bash install.sh`): llavors tot funciona igual excepte la tasca de cron, que l'script mostra per afegir-la a mà.

## Actualitzar

El **mateix script** serveix per actualitzar: si detecta que ja està instal·lat, compara la versió instal·lada (`skins/si_outlook_fluent/VERSION`, que l'script hi escriu) amb el fitxer `VERSION` de `main` i, si n'hi ha una de nova, substitueix el tema i el plugin **sense tocar la configuració** (ni `config/config.inc.php` ni `plugins/si_outlook_fluent_prefs/config.inc.php`). La versió anterior queda a `si_outlook_fluent-backups/<data>/`.

**Instal·lacions amb els noms antics (tema `outlook_fluent` fins a la 1.3.0, plugin `outlook_fluent_prefs` i opcions `outlook_fluent_*` fins a la 1.4.0):** l'script les detecta i les migra soles: treu `skins/outlook_fluent` i `plugins/outlook_fluent_prefs` (en desa una còpia), instal·la els nous i hi passa el `config.inc.php` del plugin; a `config/config.inc.php` canvia el tema per defecte, el plugin de `$config['plugins']`, el bloc de l'script, les claus `outlook_fluent:` de `skin_logo`, les opcions `outlook_fluent_*` i les entrades de `dont_override`; i passa les preferències de cada usuari (tema desat, accent, disposició, densitat) als noms nous. Ningú perd l'aparença que tenia triada.

```bash
cd /var/www/roundcube
# Hi ha versió nova?
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --check
# Actualitzar (és el mateix comandament que per instal·lar)
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash
```

| Opció | Què fa |
|---|---|
| `--check` | Només mostra la versió instal·lada i la disponible. |
| `--update` | Força el mode actualització (error si no està instal·lat). |
| `--force` | Reinstal·la encara que sigui la mateixa versió (o una d'anterior). |
| `--reconfigure` | Torna a escriure la configuració amb les opcions indicades (p. ex. afegir o treure `--force-skin`). |

Si ja tens la darrera versió, l'script ho diu i no fa res.

---

## Després d'instal·lar

1. Obre el webmail en una finestra privada i inicia sessió.
2. Revisa `logs/errors.log`.
3. **identity_switch:** el selector de comptes queda damunt de les carpetes, amb una bombolla amb els no llegits dels altres comptes. Omple sempre el camp *delimitador IMAP* de cada identitat (si és buit, Roundcube dona error).
4. Els usuaris que ja tenien un tema triat el conserven, tret que facis servir `--force-skin`.
5. Si el logo no surt, revisa `$config['skin_logo']`: cal tenir entrades `si_outlook_fluent:*` (vegeu [Logo](#logo)).

## Configuració

`plugins/si_outlook_fluent_prefs/config.inc.php`:

```php
$config['si_outlook_fluent_defaults'] = [
    'theme'   => 'auto',        // auto | light | dark
    'accent'  => 'orange',      // orange | blue | green | purple | charcoal
    'layout'  => 'three',       // three | bottom | focus
    'density' => 'comfortable', // comfortable | compact
];
$config['si_outlook_fluent_previews'] = true;      // fragment del cos (IMAP PREVIEW / SNIPPET, p. ex. Dovecot >= 2.3)
$config['si_outlook_fluent_preview_length'] = 160;
```

Cada usuari pot canviar l'aparença a *Configuració > Preferències > Interfície d'usuari* o amb el botó de paleta de la capçalera. Per bloquejar una opció a tothom: `$config['dont_override'] = ['si_outlook_fluent_accent'];`

## Logo

El tema fa servir el logo de `$config['skin_logo']`. Les claus amb nom de tema (`elastic:*`, `elastic:login`…)
**només s'apliquen a aquell tema**: per a si_outlook_fluent cal afegir les mateixes entrades amb `si_outlook_fluent:`
(o fer servir claus sense tema, com `login` o `[favicon]`). Exemple:

```php
$config['skin_logo'] = [
    'si_outlook_fluent:*'            => 'https://siensis.com/img/mail_logo.png',
    'si_outlook_fluent:login'        => 'https://siensis.com/img/mail_logo.png',
    'si_outlook_fluent:*[link]'      => 'https://correu.siensis.com',
    'si_outlook_fluent:login[link]'  => 'https://correu.siensis.com',
    // ... les entrades elastic:* existents es poden mantenir
];
```

## Instal·lació manual

```bash
cd /tmp && git clone -b main https://github.com/siensis/siOutlook.git
cp -r /tmp/siOutlook/skins/si_outlook_fluent /var/www/roundcube/skins/
cp -r /tmp/siOutlook/plugins/si_outlook_fluent_prefs /var/www/roundcube/plugins/
cp /var/www/roundcube/plugins/si_outlook_fluent_prefs/config.inc.php.dist /var/www/roundcube/plugins/si_outlook_fluent_prefs/config.inc.php
chown -R www-data:www-data /var/www/roundcube/skins/si_outlook_fluent /var/www/roundcube/plugins/si_outlook_fluent_prefs
```

A `config/config.inc.php`: afegeix `'si_outlook_fluent_prefs'` **al final** de `$config['plugins']` i posa `$config['skin'] = 'si_outlook_fluent';`.

## Desinstal·lar

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --uninstall
```

Manualment: `$config['skin'] = 'elastic';` i treu `'si_outlook_fluent_prefs'` de `$config['plugins']`.

## Estructura del repositori

| Ruta | Contingut |
|---|---|
| `install.sh` | Script d'instal·lació / actualització / desinstal·lació. |
| `CHANGELOG.md` | Canvis de cada versió. |
| `VERSION` | Versió publicada (s'incrementa a cada canvi; l'script la compara amb la instal·lada per decidir si cal actualitzar). |
| `skins/si_outlook_fluent/` | El tema (CSS pur + JS auxiliar; vegeu el seu `README.md`). |
| `plugins/si_outlook_fluent_prefs/` | Plugin de preferències, previsualització del cos i compatibilitat amb identity_switch. |
| `plugins/si_send_later/` | Plugin opcional d'enviament programat (vegeu el seu `README.md`). |
| `tools/bump-version.sh` | Publicar una versió: actualitza `VERSION` i el `?v=` dels CSS (perquè els navegadors no facin servir fitxers antics). |
| `tools/gen_accent_map.py` | Eina de manteniment (regenera el mapa de colors si canvia l'Elastic). No cal al servidor. |
