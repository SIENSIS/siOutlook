# Registre de canvis

Tots els canvis rellevants del tema **si_outlook_fluent**, del plugin **outlook_fluent_prefs** i de l'script
**install.sh**. El format segueix [Keep a Changelog](https://keepachangelog.com/ca/1.1.0/) i les versions,
[Semantic Versioning](https://semver.org/lang/ca/). La versió publicada és la del fitxer [`VERSION`](VERSION).

**Per publicar una versió nova:** executar `tools/bump-version.sh X.Y.Z` (actualitza `VERSION` i els `?v=`
dels CSS), afegir-ne l'apartat aquí, fer el commit, executar `tools/bump-version.sh --tag` (crea l'etiqueta
`vX.Y.Z` sobre aquest commit) i publicar `main` i l'etiqueta (`git push origin main vX.Y.Z`).
L'script `install.sh` compara `VERSION` amb la versió instal·lada per decidir si cal actualitzar.

## Sense publicar

_(cap canvi)_

## 1.8.0 — 2026-12-30

Segona part del calendari **si_calendar**: esdeveniments periòdics i instal·lació amb `install.sh`. Qui no
fa servir el calendari no nota cap canvi.

### Afegit
- **si_calendar, esdeveniments periòdics:** el formulari té «Repetició» (cada dia / setmana triant els dies /
  mes / any, cada N, i acabar mai, després de N cops o en una data). En modificar, moure o esborrar una
  ocurrència, es pregunta «només aquest», «aquest i els següents» o «tota la sèrie». Les regles d'altres
  dispositius que el formulari no sap representar es mostren com a «personalitzada» i es conserven. Els
  periòdics amb hora es desen amb la zona horària de l'usuari (amb la seva definició VTIMEZONE), perquè l'hora
  es mantingui quan canvia l'horari d'estiu. La fitxa de l'esdeveniment mostra la repetició.
- **install.sh instal·la el calendari:** opcions `--calendar`, `--no-calendar` i `--calendar-url URL`; si no
  s'indica, pregunta si es vol instal·lar i l'adreça del servidor CalDAV per defecte, que escriu a
  `plugins/si_calendar/config.inc.php` (només `https://`). En actualitzar, el conserva. `--uninstall` també el
  treu (les taules de la memòria cau es queden).

## 1.7.0 — 2026-12-30

Plugin nou **si_calendar**: calendari CalDAV dins del webmail (primera versió). No canvia res de qui no
l'activi: no l'instal·la `install.sh` (de moment s'instal·la a mà, vegeu el
[README del plugin](plugins/si_calendar/README.md)).

### Afegit
- **Secció Calendari** a la barra lateral, amb vistes de mes, setmana, dia i agenda (al mòbil s'obre en vista
  de dia), amb els colors del tema en mode clar i fosc.
- **Servidor CalDAV propi de cada usuari** (Configuració > Calendari): adreça, usuari i contrasenya, que no han
  de ser els del correu. La contrasenya es desa xifrada i en desar es comprova la connexió. Només servidors
  https permesos per l'administrador (`si_calendar_default_url`, `si_calendar_allowed_hosts`); n'hi ha prou
  amb el nom del servidor, la resta es descobreix sola (`/.well-known/caldav`).
- **Calendaris propis i compartits**, amb indicació dels de només lectura; es poden mostrar i amagar, i afegir
  per adreça si el servidor no els llista. Cada usuari pot triar el **color** de cada calendari (només es desa
  al webmail); si no, s'agafa el del servidor o un de la paleta.
- **Esdeveniments:** en clicar-ne un s'obre una fitxa amb les dades i els botons d'editar i esborrar. Crear,
  modificar (també arrossegant o estirant) i esborrar esdeveniments simples. Si s'ha canviat en un altre
  dispositiu mentre l'editaves, no es trepitja: s'avisa i es torna a carregar. Els esdeveniments periòdics es
  veuen però no es modifiquen en aquesta versió.
- **Sense cron:** memòria cau a la base de dades amb una finestra de mesos (per defecte 3 enrere i 12 endavant,
  configurable per l'administrador i per cada usuari). Només es torna a baixar un calendari quan ha canviat al
  servidor; fora de la finestra es consulta directament. Taules creades soles (MySQL/MariaDB, PostgreSQL,
  SQLite).
- Provat amb Synology Calendar (calendari propi, compartit d'escriptura i compartit de només lectura) i amb
  Radicale, a Roundcube 1.7.7 amb SQLite i MariaDB.
- Inclou sabre/vobject 4.6.1 (BSD-3-Clause) i FullCalendar 6.1.15 (MIT).

## 1.6.8 — 2026-12-28

Millores de manteniment. No canvien l'aspecte ni la configuració de ningú.

### Corregit
- **Finals de línia:** nou `.gitattributes` que força LF als fitxers de text (`*.sh`, `*.php`, `*.inc`,
  `*.dist`, `*.py`, `*.js`, `*.css`, `*.html`, `VERSION`...) i marca les imatges com a binàries. En un Windows
  amb `core.autocrlf` activat, un clon o `git archive` generaven `install.sh` amb CRLF i fallava amb
  `set: pipefail: invalid option name` (reproduït). El paquet que serveix GitHub no canvia (a part d'incloure
  el `.gitattributes`).
- **install.sh, avís fals de la tasca de cron:** executat sense root, si la tasca tenia `/bin/php` i
  `command -v php` donava `/usr/bin/php` (o al revés), avisava que la tasca era «d'una versió anterior i cal
  root per canviar-la» tot i ser correcta (a Debian i Ubuntu `/bin` és un enllaç a `/usr/bin`). Ara els camins
  de PHP es comparen amb `readlink -f`: un altre PHP de debò diferent continua comptant com a diferent, i
  l'avís continua sortint si falta `ffi.enable=0`, `disable_functions` o `sendmail_path=/bin/false`.
- **authres_status 0.8.0** aplica `top: -1px` a la icona SPF/DKIM/DMARC en tots els temes (abans només amb
  `.widescreen`) i la icona quedava 1 px més amunt. El tema ho neutralitza i queda exactament igual que abans.

### Afegit
- **Etiquetes de versió:** `tools/bump-version.sh --tag` crea l'etiqueta anotada `vX.Y.Z` sobre el commit de
  la versió (comprova que no hi hagi canvis pendents, que `VERSION` sigui el número i que el CHANGELOG tingui
  l'apartat) i diu com publicar-la. Aquesta versió és la primera etiquetada al repositori: `v1.6.8`.

### Comprovat
- El tema amb **identity_switch 3.1.5**, **authres_status 0.8.0**, **show_folder_size 0.7.24** i
  **twofactor_gauthenticator** (master, b6afa8f): selector d'identitat i comptadors, icones SPF/DKIM/DMARC,
  diàleg de mida de carpetes i pantalla del codi del segon factor, en clar i en fosc, idèntics píxel a píxel
  a les versions anteriors (amb la correcció d'authres_status).

## 1.6.7 — 2026-12-26

### Seguretat
- **Tasca de cron de si_send_later reforçada.**
  - Sempre `-d ffi.enable=0`: a la línia d'ordres PHP té `ffi.enable=preload` i FFI crida biblioteques del
    sistema sense passar per `disable_functions` (comprovat: `FFI::cdef()` funcionava).
  - Amb el transport `smtp`, `disable_functions` inclou també `mail`, `mb_send_mail` i `putenv`, i
    `-d sendmail_path=/bin/false` (`mail()` també executa un programa). Roundcube només fa servir `putenv`
    per a l'autenticació GSSAPI, que la tasca no fa servir. Amb `sendmail`, `disable_functions` no canvia.
  - **install.sh, actualització:** una tasca d'una versió anterior es passa a la nova sense treure mai cap
    protecció (es manté el bloqueig i les funcions afegides a mà a `disable_functions`). Encara que els
    fitxers ja siguin de la darrera versió, si la tasca és antiga l'script la posa al dia. Sense root, mostra
    la línia nova i avisa clarament que **substitueix** l'actual (a `/etc/cron.d` o al crontab de l'usuari).

### Canviat
- **send_due (transport `smtp`):** la conversa SMTP es fa amb Net_SMTP per saber la resposta per a cada
  destinatari. Un rebuig definitiu (5xx) no es reintenta: si no queda cap destinatari pendent, el correu es
  dona per fallat a la primera i l'usuari en rep l'avís com fins ara. Els errors temporals (4xx) i de connexió
  es reintenten com fins ara. Amb diversos destinataris, els que ja l'han acceptat no el tornen a rebre (ni
  en els reintents ni si l'usuari el torna a programar).
- Els rebutjos esperats de l'SMTP ja no s'anoten com a errors a `logs/errors.log` (queden a `logs/si_send_later`).

## 1.6.6 — 2026-12-25

### Seguretat
- **install.sh:** la fase sense privilegis hereta el terminal de qui ha fet `sudo` (el descriptor 3 que root
  li passa per a les preguntes i el terminal de control), i el PHP de Roundcube que s'hi executa el pot
  modificar l'usuari web: podia obrir `/dev/tty` i llegir-ne o escriure-hi (reproduït). Ara tot el PHP de
  Roundcube (transport, taula, migració) s'executa amb `setsid -w` (sessió nova sense terminal de control),
  amb el descriptor 3 tancat (`3>&-`) i stdin des de `/dev/null`. Sense `setsid`, aquell pas se salta i s'avisa.

### Documentació
- README de si_send_later: el pas 1 de la instal·lació explica que el `config.inc.php` es crea amb el
  transport `smtp` si `localhost:25` respon (i que en actualitzar es conserva). La instal·lació manual posa
  primer l'opció recomanada (transport `smtp` i tasca amb `-d disable_functions`) i després la de `sendmail`.
- README: instal·lació, actualització i configuració al dia (qui fa cada pas quan s'executa amb `sudo`,
  què es conserva en actualitzar, configuració de l'enviament programat, desinstal·lació). L'exemple del
  logo fa servir adreces d'exemple (`example.com`).

## 1.6.5 — 2026-12-25

### Seguretat
- **install.sh executat com a root ja no executa codi de l'usuari web.** Fins ara, en actualitzar,
  feia `include` de `plugins/si_send_later/config.inc.php` com a root: qui controlés l'usuari del servidor
  web podia executar codi com a root en la següent actualització (reproduït). Ara:
  - El PHP de Roundcube (transport, taula, migració de preferències) s'executa sempre com a l'usuari web
    amb `runuser`. Si som root i no es pot (sense usuari web o sense runuser), aquell pas no es fa: s'avisa
    i la tasca de cron es conserva tal com està. `as_owner` ja no torna a executar com a root.
  - Si la carpeta de Roundcube és d'un altre usuari, root descarrega el codi en una carpeta pròpia i
    torna a executar l'script com a aquest usuari, que fa tots els passos dins de Roundcube (copiar, moure,
    `config.inc.php`, `VERSION`, `sed -i`...). Root només escriu `/etc/cron.d/si_send_later`, amb l'usuari,
    l'ordre i les rutes que decideix ell. Les preguntes arriben a l'usuari pel terminal ja obert.
  - Si tot és de root i ningú més ho pot modificar, root hi treballa directament (sense executar PHP de
    Roundcube). Si les carpetes són de diversos usuaris, o de root però modificables pel grup sense un
    usuari web conegut, s'atura i explica què fer.
  - Ja no es fa `chown` com a root dels fitxers que una tasca anterior va deixar de root a `temp/` i `logs/`
    (podia seguir enllaços simbòlics): l'usuari web els substitueix per una còpia seva.

### Corregit
- Si `si_outlook_fluent-backups` era de root (d'una versió anterior executada com a root), l'usuari web
  no hi podia escriure i l'script s'aturava sense explicació. Ara es reanomena (les còpies antigues s'hi
  conserven) i se'n crea una de nova; si no es pot, s'explica com resoldre-ho.
- Executat com a usuari web, si la tasca de cron de root ja hi és i és correcta, ho diu en lloc d'avisar.

## 1.6.4 — 2026-12-25

### Afegit
- **si_send_later: la tasca de cron pot enviar sense executar cap programa del sistema.** Amb el transport
  `smtp`, la tasca s'executa amb `php -d disable_functions=exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec`.
- **install.sh, instal·lació nova:** si `localhost:25` respon (salutació `220`), escriu
  `si_send_later_transport = 'smtp'` a `config.inc.php` i crea la tasca amb el bloqueig. Si no respon, deixa
  `sendmail`, crea la tasca sense el bloqueig i ho avisa.
- **install.sh, actualització:** conserva el `config.inc.php` de l'usuari; afegeix el bloqueig a la tasca si
  el transport configurat és `smtp` i no el treu mai si ja hi és.
- README: els dos transports, l'opció segura, l'antispam del port 25 i DKIM a `smtpd_milters`.

### Corregit
- Amb `proc_open` desactivat, el transport `sendmail` acabava en un error fatal; ara cada enviament falla amb
  un error clar que recomana el transport `smtp` i la cua continua.

El valor per defecte de `config.inc.php.dist` continua sent `sendmail` (per no trencar instal·lacions existents).

## 1.6.3 — 2026-12-24

### Corregit
- Els botons de la capçalera del missatge (Suprimeix, Arxiva, Correu brossa, Marca com a no llegit,
  Imprimeix) i el Suprimeix de sota sortien en gris: ara totes les icones fan servir el color d'accent
  del tema, com la barra d'eines (en clar, en fosc i amb qualsevol accent). Suprimeix es posa vermell en
  passar-hi el ratolí.

## 1.6.2 — 2026-12-24

### Afegit
- **Més botons a la capçalera del missatge que es llegeix:** **Marca com a correu brossa** (a la carpeta de
  brossa, **No és correu brossa**; només si hi ha el plugin markasjunk) i **Imprimeix**. Juntament amb
  Respon, Respon a tots, Reenvia, Suprimeix, Arxiva i Marca com a no llegit, ja no cal anar a la barra
  d'eines per a les operacions bàsiques.
- **Suprimeix** a la barra de botons de sota del missatge (vermell en passar-hi el ratolí).

## 1.6.1 — 2026-12-24

Revisió de seguretat de `si_send_later` (informe d'un usuari i revisió pròpia).

### Seguretat
- **Una altra web podia aturar enviaments programats (CSRF).** La cancel·lació en moure o esborrar
  des de Programats es feia al hook `startup`, abans que Roundcube comprovés el testimoni de la petició:
  la resposta era 403 però la cua ja s'havia buidat. Ara es fa al hook `ready`, després de la comprovació
  i només amb la sessió autenticada.
- El remitent d'un correu programat ha de ser una identitat de l'usuari (comprovació al servidor, a més
  de la de Roundcube), perquè el cron envia sense autenticar-se.
- La cerca IMAP per Message-ID va entre cometes (abans només se'n treien els salts de línia).
- **install.sh** no instal·la mai la tasca de cron com a root: fa servir l'usuari del servidor web
  (propietari de `temp/` o `logs/`). Si no el pot saber, no la instal·la i diu com fer-ho. Les tasques ja
  instal·lades es tornen a escriure amb l'usuari correcte.
  Si una tasca anterior s'executava com a root, la treu i torna a donar a l'usuari del web el fitxer de
  bloqueig i el registre que havia deixat de root (si no, el cron no podia enviar res).

### Corregit
- **Adjunts grans:** abans de programar es calcula la mida del correu i es compara amb la memòria de PHP,
  `max_allowed_packet` (MySQL/MariaDB) i la nova opció `si_send_later_max_size`. Si no hi cap, l'usuari
  veu un avís clar en lloc d'una pàgina d'error.
- **Esborrar des del mòbil o un altre programa:** si un correu programat ja no és a Programats, l'enviament
  es cancel·la el proper cop que l'usuari té el webmail obert (amb un avís). Sense obrir-lo abans de
  l'hora, s'envia igualment (documentat al README).
- **install.sh** creava `plugins/si_send_later/config.inc.php` sense `$config` i Roundcube ho anotava com
  a error a cada petició. Ara el crea bé i repara els que ja hi ha.
- Dates d'enviament més enllà del 2038 (no caben a la columna de la base de dades): ara es rebutgen amb
  un avís.
- El cron deixa constància al registre si no pot obrir el fitxer de bloqueig (abans s'aturava sense dir res).

## 1.6.0 — 2026-12-10

### Afegit
- **Botons d'acció dins del missatge que es llegeix** (com l'Outlook web), al panell de lectura lateral o
  inferior i a la vista completa: a la capçalera, al costat del remitent i la data, les icones de
  **Respon**, **Respon a tots**, **Reenvia** | **Suprimeix**, **Arxiva** (si hi ha carpeta d'arxiu) i
  **Marca com a no llegit / llegit**, només amb icona i el nom en passar-hi el ratolí. Sota el cos del
  missatge, els botons **Respon**, **Respon a tots** i **Reenvia** amb text.
- No surten als esborranys ni als correus de Programats. Al mòbil van sota l'assumpte.

## 1.5.0 — 2026-12-09

### Canviat
- **El plugin es diu `si_outlook_fluent_prefs`** (abans `outlook_fluent_prefs`), i les opcions i preferències
  passen a `si_outlook_fluent_*`: `si_outlook_fluent_defaults`, `si_outlook_fluent_previews`,
  `si_outlook_fluent_preview_length` i les preferències d'usuari `si_outlook_fluent_theme`, `_accent`,
  `_layout` i `_density`.

### Afegit
- **install.sh migra també el plugin i les opcions:** treu `plugins/outlook_fluent_prefs` (amb còpia) i en
  passa el `config.inc.php` al plugin nou amb les claus noves; a `config/config.inc.php` canvia el plugin de
  `$config['plugins']`, les opcions `outlook_fluent_*` i les entrades de `dont_override`; i passa les
  preferències de cada usuari als noms nous (ningú perd l'aparença triada).
- El plugin continua llegint els noms antics si no s'ha passat l'script (instal·lacions manuals).

## 1.4.0 — 2026-12-09

### Canviat
- **El tema es diu `si_outlook_fluent`** (abans `outlook_fluent`), per coherència amb `si_send_later`.
  La carpeta és `skins/si_outlook_fluent`, el JS `js/si_outlook_fluent.js` i les claus del logo
  `si_outlook_fluent:*`. El nom que es veu al selector continua sent *Outlook Fluent*, i el plugin
  `outlook_fluent_prefs` i les preferències de cada usuari no canvien.
- Les còpies de seguretat de l'script van a `si_outlook_fluent-backups/`.

### Afegit
- **install.sh migra les instal·lacions amb el nom antic:** treu `skins/outlook_fluent` (amb còpia),
  canvia el tema per defecte, el bloc de l'script i les claus de `skin_logo` a `config/config.inc.php`
  (validat amb `php -l`) i actualitza els usuaris que tenien el tema desat. `--check` avisa que cal migrar.
- `outlook_fluent_prefs` continua funcionant si una instal·lació manual encara fa servir el nom antic.

## 1.3.0 — 2026-12-09

### Afegit
- **Plugin `si_send_later` (enviament programat):** botó *Envia més tard* a la redacció amb
  *Demà a les 8:00*, *Dilluns a les 8:00* i *Tria data i hora…*. Els correus esperen a la carpeta
  **Programats**, on es pot canviar l'hora o cancel·lar l'enviament (torna a Esborranys). Un cron
  cada minut els envia amb sendmail (o SMTP local) sense autenticació i després passen a Enviats.
  Avís a l'usuari si l'enviament falla; compatible amb mailtrack.
- **install.sh:** opcions `--send-later` / `--no-send-later` (si no s'indica, ho pregunta). Instal·la
  el plugin, crea la taula i la tasca `/etc/cron.d/si_send_later`; `--uninstall` també els treu.

## 1.2.5 — 2026-12-03

### Corregit
- **Llista de missatges:** el menú que Roundcube 1.7 mostra en passar el ratolí per una fila
  (mida, bandera i paperera) quedava a sobre del punt de "no llegit" i no deixava marcar el missatge
  com a llegit.

### Afegit
- Botó **Marca com a llegit / no llegit** dins d'aquest menú (l'Elastic el té previst però desactivat);
  surt el que correspon a l'estat del missatge.
- El menú de la fila té l'estil Fluent (targeta arrodonida, icones discretes, paperera en vermell en
  passar-hi el ratolí), en clar i en fosc, i és més baix a la densitat compacta.

## 1.2.4 — 2026-12-03

### Corregit
- **Autocompletat de destinataris** (redacció): la fila marcada en passar-hi el ratolí o amb les fletxes
  quedava amb el text invisible. El tema treia el fons de les files dels menús emergents
  (`.popover ul.listing li`), però l'Elastic hi manté el text blanc de la fila seleccionada. Ara la fila
  marcada té fons d'accent suau i text normal, en clar i en fosc. Informat per un usuari.

## 1.2.3 — 2026-12-02

### Corregit
- **identity_switch:** en obrir el Roundcube, els no llegits dels altres comptes no s'actualitzaven fins
  que passava l'interval de refresc (el plugin només fa la comprovació immediata el primer cop i després
  mostra els valors desats). Ara, en carregar el correu, el tema demana al mateix plugin que comprovi
  tots els altres comptes de seguida, un darrere l'altre i com a màxim un cop per minut.

### Documentació
- README: com configurar el logo per a aquest tema a `$config['skin_logo']` (claus `outlook_fluent:*`).

## 1.2.2 — 2026-12-02

### Corregit
- **Memòria cau del navegador:** després d'actualitzar, el navegador podia continuar fent servir mòduls
  CSS d'una versió anterior durant 7 dies. Roundcube només refresca `styles.css`, no els fitxers que
  importa. Per això el número de no llegits del compte actual sortia enganxat al nom ("Webmaster1").
  Ara els `@import` porten la versió (`?v=1.2.2`) i l'script `install.sh` la posa en cada instal·lació
  o actualització.
- El número del compte actual té una separació mínima respecte al nom en qualsevol cas.

### Afegit
- `tools/bump-version.sh X.Y.Z`: actualitza `VERSION` i el `?v=` dels CSS en publicar una versió.

## 1.2.1 — 2026-12-02

### Corregit
- **identity_switch:** amb diversos comptes, el compte actiu no sempre es reconeixia (segons com el
  plugin escriu el nom al botó) i els seus no llegits es comptaven dues vegades a la bombolla del total
  (p. ex. 11 en lloc de 6). Ara el compte actiu es detecta per la posició que el mateix plugin indica
  (`identity_switch_toggle_menu`), amb el nom com a alternativa.
- El número de no llegits del compte actual queda sempre dins del selector (abans podia sortir fora de
  la píndola).

## 1.2.0 — 2026-12-02

### Canviat
- **identity_switch:** el selector de comptes tancat mostra **dos números**:
  - a dins, a la dreta, els no llegits del **compte actual** (els mateixos que la Safata d'entrada);
  - a la bombolla de la cantonada, el **total de tots els comptes** (només si n'hi ha en altres comptes).
  Abans la bombolla mostrava només la suma dels *altres* comptes, i es confonia amb el compte actual.
- Passant el ratolí pel selector es veu el desglossament: "12 no llegits en total · Webmaster 1 · Josep 6 · …".
- Al desplegable, el compte actiu també mostra els seus no llegits.

## 1.1.0 — 2026-12-02

### Afegit
- **identity_switch:** bombolla al selector de comptes tancat amb el total de missatges no llegits dels
  *altres* comptes. S'actualitza sola quan el plugin refresca els comptadors.
- **identity_switch:** el compte actiu queda marcat al desplegable.
- **install.sh** també **actualitza**: si detecta una instal·lació existent, compara versions, desa la
  versió anterior a `outlook_fluent-backups/<data>/` i substitueix el tema i el plugin sense tocar
  `config/config.inc.php` ni la configuració del plugin. Si ja és l'última versió, no fa res.
- Opcions noves de l'script: `--check`, `--update`, `--force` i `--reconfigure`.
- Fitxer `VERSION` a l'arrel del repositori; l'script en desa una còpia a `skins/outlook_fluent/VERSION`
  en instal·lar.

### Canviat
- **identity_switch:** el selector de comptes es mostra **a l'esquerra, damunt de les carpetes** (en
  forma de píndola que ocupa l'amplada del panell), en lloc de la capçalera superior. El desplegable
  s'obre just a sota amb la mateixa amplada.

### Corregit
- **identity_switch:** els comptadors de no llegits del desplegable apareixien desplaçats i retallats
  segons l'alçada de línia configurada al plugin. Ara s'alineen a la dreta de cada fila.

## 1.0.0 — 2026-12-02

Primera versió. (No portava número de versió: l'script la detecta com a "anterior a 1.1.0".)

### Afegit
- **Tema `outlook_fluent`**, fill d'Elastic (`"extends": "elastic"`), en CSS pur amb variables `:root` i
  sense LESS/SASS/Node. Només sobreescriu `templates/includes/footer.html` per carregar el JS auxiliar.
- **Aspecte Fluent UI / Outlook Web:** capçalera superior amb logo, cerca en forma de píndola i accés a
  configuració; panells com a targetes arrodonides amb ombres Fluent; rail d'aplicacions; inici de
  sessió en targeta centrada.
- **Ribbon** flotant amb el botó primari **Correu nou** i accions amb icona i etiqueta.
- **Llista de missatges:** avatars circulars d'inicials, barra vertical d'accent als no llegits,
  tipografia jeràrquica i marcats amb fons suau.
- **Densitats:** *Còmoda* (3 línies amb fragment del cos, via IMAP `PREVIEW`/`SNIPPET`) i *Compacta*.
- **Disposicions:** 3 columnes, lectura inferior i vista enfocada (botó hamburguesa per plegar les carpetes).
- **Tema de color:** clar, fosc i automàtic, sincronitzat amb el mode fosc nadiu de l'Elastic.
- **Colors d'accent:** **Taronja siensis** (per defecte; `#C25400` en botons i `#FE932E` en indicadors),
  Blau Outlook, Verd, Lila i Carbó.
- **Plugin `outlook_fluent_prefs`:** bloc "Aparença (Outlook Fluent)" a *Configuració > Preferències >
  Interfície d'usuari*, preferències desades al servidor, atributs `data-of-*` al `<body>` sense
  parpelleig, fragment del cos per a la densitat còmoda i compatibilitat amb identity_switch (que només
  funciona amb el tema `elastic`) sense modificar-lo. Traduccions ca_ES, es_ES i en_US.
- **Panell ràpid d'aparença** a la capçalera (tema, accent, disposició i densitat).
- **Integració de plugins:** archive, markasjunk, zipdownload, identity_switch, managesieve, contextmenu,
  show_additional_headers, authres_status, show_folder_size (accés al peu del panell de carpetes, al
  costat de la quota), attachment_reminder, newmail_notifier, twofactor_gauthenticator, emoticons i
  **mailtrack** (casella "Seguiment d'obertura" destacada com a targeta a les opcions de redacció).
- Menús emergents, diàlegs i notificacions amb estil Fluent.
- **install.sh:** instal·lació des de l'arrel de Roundcube amb `curl … | sudo bash`, còpies de
  seguretat, validació amb `php -l`, `--dry-run`, `--force-skin`, `--no-default-skin` i `--uninstall`.
- `README.md` amb la instal·lació i `tools/gen_accent_map.py` per regenerar el mapa de colors.
