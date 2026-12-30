# siOutlook — tema Outlook Fluent per a Roundcube

Tema **`si_outlook_fluent`** (aparença Microsoft Outlook Web / Fluent UI) per a **Roundcube 1.7.x**, fill del tema Elastic, i el plugin complementari **`si_outlook_fluent_prefs`**.

- Capçalera amb cerca, selector d'identitat i panell ràpid d'aparença.
- Barra d'accions amb el botó **Correu nou**, llista amb avatars i fragment del cos.
- Tema clar / fosc / automàtic, 5 colors d'accent (**taronja siensis** per defecte), 3 disposicions i 2 densitats.
- Integrat amb archive, markasjunk, zipdownload, identity_switch, managesieve, contextmenu, show_additional_headers, authres_status, show_folder_size, attachment_reminder, newmail_notifier, twofactor_gauthenticator, emoticons i mailtrack (provat amb identity_switch 3.1.5, authres_status 0.8.0, show_folder_size 0.7.24 i twofactor_gauthenticator 2.0.0).

Opcionalment, el plugin **`si_send_later`** afegeix l'**enviament programat** (botó *Envia més tard*, carpeta *Programats*): vegeu el seu [README](plugins/si_send_later/README.md).

També opcional, el plugin **`si_calendar`** afegeix un **calendari CalDAV** (p. ex. el de Synology) amb vistes de mes, setmana i dia i esdeveniments periòdics: vegeu el seu [README](plugins/si_calendar/README.md).

La versió final és sempre a la branca **`main`**. Versió actual: vegeu el fitxer [`VERSION`](VERSION); canvis de cada versió a [`CHANGELOG.md`](CHANGELOG.md).

---

## Instal·lació ràpida

**Requisits:** Roundcube **1.7.x** amb el tema **Elastic**, PHP a la línia d'ordres, `curl` o `wget`, i
`runuser` (paquet util-linux) si s'executa amb `sudo`.

Des de **l'arrel de Roundcube** (la carpeta que conté `config/`, `skins/` i `plugins/`):

```bash
cd /var/www/roundcube
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash
```

Primer cop? Mira què faria sense canviar res:

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --dry-run
```

L'script pregunta si vols instal·lar també l'**enviament programat** (`si_send_later`) i el **calendari**
(`si_calendar`). Per respondre-ho d'entrada: `--send-later` / `--no-send-later` i `--calendar` / `--no-calendar`.
En instal·lar el calendari demana l'adreça del servidor CalDAV per defecte (o `--calendar-url`).

### Opcions

| Opció | Què fa |
|---|---|
| `--dry-run` | Mostra què faria sense canviar res. |
| `--yes` | No demana confirmació. Si l'enviament programat encara no hi és i no hi poses `--send-later`, no s'instal·la (si ja hi és, s'actualitza). |
| `--send-later` / `--no-send-later` | Instal·la (o no) l'enviament programat amb la seva taula i la tasca de cron. |
| `--calendar` / `--no-calendar` | Instal·la (o no) el calendari CalDAV. Amb `--yes`, si encara no hi és i no hi poses `--calendar`, no s'instal·la. |
| `--calendar-url URL` | Servidor CalDAV per defecte del calendari (`https://...`; n'hi ha prou amb el nom). Implica `--calendar`. Sense aquesta opció, l'script el pregunta (amb `--yes`, queda buit i ho avisa). |
| `--force-skin` | Imposa el tema a tots els usuaris (afegeix `skin` a `dont_override`). |
| `--no-default-skin` | Instal·la però no canvia el tema per defecte. |
| `--uninstall` | Desfà la instal·lació i torna a `elastic`. |
| `--branch NOM` | Instal·la des d'una altra branca. |
| `--source CARPETA` | Instal·la des d'una còpia local del repositori. |
| `--check`, `--update`, `--force`, `--reconfigure` | Vegeu [Actualitzar](#actualitzar). |

Les opcions van després de `bash -s --`, per exemple:

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --yes --send-later --force-skin
```

### Què fa l'script

1. Comprova que és Roundcube 1.7.x i que hi ha el tema Elastic.
2. Descarrega `main` (o fa servir `--source`).
3. Copia `skins/si_outlook_fluent` i `plugins/si_outlook_fluent_prefs` (mai com a enllaços simbòlics:
   Roundcube 1.7 no serveix fitxers estàtics a través d'enllaços que surten de la instal·lació) i hi escriu la
   versió (`skins/si_outlook_fluent/VERSION`).
4. Crea `plugins/si_outlook_fluent_prefs/config.inc.php` si no existeix (no sobreescriu mai el vostre).
5. Afegeix al final de `config/config.inc.php` un bloc marcat que activa el plugin i posa el tema per
   defecte. Tornar-lo a executar no el duplica. Valida la configuració amb `php -l`; si falla, restaura la còpia.
6. Desa còpies de seguretat a `si_outlook_fluent-backups/<data>/`.
7. Amb l'enviament programat: copia `plugins/si_send_later`, crea `config.inc.php` i la taula
   `si_send_later`, l'activa en un bloc propi de `config/config.inc.php` i crea la tasca
   `/etc/cron.d/si_send_later` (cada minut, amb l'usuari del servidor web, mai com a root). Si `localhost:25`
   respon, configura l'enviament per SMTP i la tasca s'executa sense FFI ni poder llançar programes del sistema
   ni enviar amb `mail()`; si no, fa servir `sendmail` (la tasca només porta `-d ffi.enable=0`) i ho avisa
   (vegeu el [README del plugin](plugins/si_send_later/README.md#com-senvia)).
8. Amb el calendari: copia `plugins/si_calendar` (inclou les biblioteques que necessita), crea
   `config.inc.php` amb el servidor CalDAV per defecte que li indiquis i l'activa en un bloc propi de
   `config/config.inc.php`. Les taules de la memòria cau les crea el plugin sol el primer cop. Avisa si al PHP
   hi falten les extensions `curl`, `dom` o `mbstring`.

### Qui fa cada cosa (seguretat)

La carpeta de Roundcube sol ser de l'usuari del servidor web, que en pot modificar els fitxers i posar-hi
enllaços simbòlics. Per això, executat amb `sudo`, **l'script no escriu ni executa PHP dins de Roundcube com a root**:

| | Qui ho fa |
|---|---|
| Descarregar el codi en una carpeta temporal | root |
| Copiar, moure i modificar fitxers dins de Roundcube (tema, plugins, `config.inc.php`, còpies de seguretat) | l'usuari propietari de la carpeta (l'script es torna a executar com a aquest usuari amb `runuser`) |
| Executar PHP de Roundcube (crear la taula, migrar preferències, llegir la configuració del plugin) | l'usuari del servidor web; si no es pot, aquell pas se salta i s'avisa |
| Escriure `/etc/cron.d/si_send_later` | root (amb l'usuari, l'ordre i les rutes que decideix ell) |

- Si tota la carpeta és de root i ningú més la pot modificar, root hi treballa directament (sense executar-hi PHP).
- Si les carpetes són de diversos usuaris, o de root però modificables pel grup, l'script s'atura i explica què fer.
- També es pot executar directament com a l'usuari web (`sudo -u www-data bash install.sh`): tot funciona
  igual excepte la tasca de cron, que l'script mostra per afegir-la a mà (o es pot tornar a executar amb `sudo`).

## Actualitzar

És **el mateix comandament** que per instal·lar:

```bash
cd /var/www/roundcube
# Hi ha versió nova?
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --check
# Actualitzar
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash
```

L'script compara la versió instal·lada (`skins/si_outlook_fluent/VERSION`) amb el fitxer `VERSION` de `main`.
Si n'hi ha una de nova, substitueix el tema i els plugins i **conserva la configuració**:

- `config/config.inc.php` no es toca (es manté l'opció triada en instal·lar, p. ex. `--force-skin`).
- Es conserven `plugins/si_outlook_fluent_prefs/config.inc.php`, `plugins/si_send_later/config.inc.php` i
  `plugins/si_calendar/config.inc.php`.
- Si el calendari ja hi és, s'actualitza. Per afegir-lo a una instal·lació que ja tens al dia:
  `--calendar` (o `--calendar-url URL`).
- Si l'enviament programat ja hi és, s'actualitza. La tasca de cron es torna a escriure segons el transport
  configurat: sempre amb `-d ffi.enable=0` i, amb `smtp`, amb el bloqueig de programes del sistema i de
  `mail()`. Una tasca d'una versió anterior es passa a la nova sense treure mai cap protecció; si l'script no
  s'executa com a root, mostra la línia nova, que **substitueix** l'actual.
- La versió anterior queda a `si_outlook_fluent-backups/<data>/`. Si aquesta carpeta era de root (d'una
  versió anterior de l'script), es reanomena a `si_outlook_fluent-backups-root-<data>` i se'n crea una de nova.

Si ja tens la darrera versió, l'script ho diu i no fa res.

| Opció | Què fa |
|---|---|
| `--check` | Només mostra la versió instal·lada i la disponible. |
| `--update` | Força el mode actualització (error si no està instal·lat). |
| `--force` | Reinstal·la encara que sigui la mateixa versió (o una d'anterior). |
| `--reconfigure` | Torna a escriure el bloc de `config/config.inc.php` amb les opcions indicades (p. ex. afegir o treure `--force-skin`). |

**Instal·lacions amb els noms antics** (tema `outlook_fluent` fins a la 1.3.0; plugin `outlook_fluent_prefs` i
opcions `outlook_fluent_*` fins a la 1.4.0): l'script les detecta i les migra soles. Treu les carpetes antigues
(en desa una còpia), instal·la les noves i hi passa el `config.inc.php` del plugin; a `config/config.inc.php`
canvia el tema per defecte, el plugin de `$config['plugins']`, el bloc de l'script, les claus de `skin_logo`,
les opcions i les entrades de `dont_override`; i passa les preferències de cada usuari (tema, accent,
disposició, densitat) als noms nous. Ningú perd l'aparença que tenia triada.

---

## Després d'instal·lar

1. Obre el webmail en una finestra privada i inicia sessió (o recarrega amb Ctrl+F5 si actualitzes).
2. Revisa `logs/errors.log`.
3. **Enviament programat:** comprova que `/etc/cron.d/si_send_later` existeix i s'executa amb l'usuari del
   servidor web; si l'script no l'ha pogut crear, et mostra la línia per afegir-la a mà. Els enviaments queden
   anotats a `logs/si_send_later`.
4. **identity_switch:** el selector de comptes queda damunt de les carpetes, amb una bombolla amb els no
   llegits dels altres comptes. Omple sempre el camp *delimitador IMAP* de cada identitat (si és buit,
   Roundcube dona error).
5. Els usuaris que ja tenien un tema triat el conserven, tret que facis servir `--force-skin`.
6. Si el logo no surt, revisa `$config['skin_logo']` (vegeu [Logo](#logo)).

## Configuració

### Aparença (`plugins/si_outlook_fluent_prefs/config.inc.php`)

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

Cada usuari pot canviar l'aparença a *Configuració > Preferències > Interfície d'usuari* o amb el botó de
paleta de la capçalera. Per bloquejar una opció a tothom:
`$config['dont_override'] = ['si_outlook_fluent_accent'];` (a `config/config.inc.php`).

### Enviament programat (`plugins/si_send_later/config.inc.php`)

Els valors per defecte són a `config.inc.php.dist`; al `config.inc.php` només cal posar el que canviï. Les
opcions més habituals:

```php
$config['si_send_later_transport'] = 'smtp';        // 'smtp' (recomanat) o 'sendmail' (per defecte)
$config['si_send_later_smtp_host'] = 'localhost:25';
$config['si_send_later_hour'] = 8;                   // hora de les dreceres "Demà" i "Dilluns"
$config['si_send_later_max_size'] = 0;               // mida màxima en bytes (0 = només els límits del servidor)
```

Si canvies el transport a `smtp`, torna a executar l'script perquè afegeixi el bloqueig a la tasca de cron.
Detalls, l'antispam del port 25 i DKIM: [README del plugin](plugins/si_send_later/README.md).

## Logo

El tema fa servir el logo de `$config['skin_logo']`. Les claus amb nom de tema (`elastic:*`, `elastic:login`…)
**només s'apliquen a aquell tema**: per a `si_outlook_fluent` cal afegir les mateixes entrades amb
`si_outlook_fluent:` (o fer servir claus sense tema, com `login` o `[favicon]`). Exemple:

```php
$config['skin_logo'] = [
    'si_outlook_fluent:*'            => 'https://www.example.com/img/logo.png',
    'si_outlook_fluent:login'        => 'https://www.example.com/img/logo.png',
    'si_outlook_fluent:*[link]'      => 'https://mail.example.com',
    'si_outlook_fluent:login[link]'  => 'https://mail.example.com',
    // ... les entrades elastic:* existents es poden mantenir
];
```

## Instal·lació manual

Com a l'usuari propietari de la carpeta de Roundcube (p. ex. `sudo -u www-data -s`):

```bash
cd /tmp && git clone -b main https://github.com/siensis/siOutlook.git
cp -r /tmp/siOutlook/skins/si_outlook_fluent /var/www/roundcube/skins/
cp -r /tmp/siOutlook/plugins/si_outlook_fluent_prefs /var/www/roundcube/plugins/
cp /var/www/roundcube/plugins/si_outlook_fluent_prefs/config.inc.php.dist /var/www/roundcube/plugins/si_outlook_fluent_prefs/config.inc.php
```

A `config/config.inc.php`: afegeix `'si_outlook_fluent_prefs'` **al final** de `$config['plugins']` i posa
`$config['skin'] = 'si_outlook_fluent';`. L'enviament programat i el calendari tenen les seves passes al
seu README ([si_send_later](plugins/si_send_later/README.md#installació),
[si_calendar](plugins/si_calendar/README.md#installació)).

## Desinstal·lar

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --uninstall
```

Treu els blocs de `config/config.inc.php`, mou el tema i els plugins a `si_outlook_fluent-backups/<data>/` i
esborra `/etc/cron.d/si_send_later`. La taula `si_send_later`, la carpeta *Programats* dels usuaris i les
taules `si_calendar_*` (memòria cau del calendari; els esdeveniments són al servidor CalDAV) no s'esborren.

Manualment: `$config['skin'] = 'elastic';` i treu `'si_outlook_fluent_prefs'` (i `'si_send_later'`, `'si_calendar'`) de
`$config['plugins']`.

## Estructura del repositori

| Ruta | Contingut |
|---|---|
| `install.sh` | Script d'instal·lació / actualització / desinstal·lació. |
| `CHANGELOG.md` | Canvis de cada versió. |
| `VERSION` | Versió publicada (s'incrementa a cada canvi; l'script la compara amb la instal·lada per decidir si cal actualitzar). |
| `skins/si_outlook_fluent/` | El tema (CSS pur + JS auxiliar; vegeu el seu `README.md`). |
| `plugins/si_outlook_fluent_prefs/` | Plugin de preferències, previsualització del cos i compatibilitat amb identity_switch. |
| `plugins/si_send_later/` | Plugin opcional d'enviament programat (vegeu el seu `README.md`). |
| `tools/bump-version.sh` | Publicar una versió: `X.Y.Z` actualitza `VERSION` i el `?v=` dels CSS (perquè els navegadors no facin servir fitxers antics); després del commit, `--tag` crea l'etiqueta `vX.Y.Z`. |
| `.gitattributes` | Força finals de línia LF (perquè `install.sh` funcioni encara que es cloni des de Windows). |
| `tools/gen_accent_map.py` | Eina de manteniment (regenera el mapa de colors si canvia l'Elastic). No cal al servidor. |
