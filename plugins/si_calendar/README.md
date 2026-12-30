# si_calendar

Calendari CalDAV per a Roundcube 1.7, pensat per al tema **si_outlook_fluent** (funciona també amb l'Elastic).
Llegeix i escriu directament al servidor CalDAV (p. ex. el Calendar d'un Synology) amb PHP, **sense cron**.

> Provat amb Synology Calendar i amb Radicale. L'instal·la l'`install.sh` de siOutlook (opció `--calendar`).

## Què fa

- Secció **Calendari** a la barra lateral, amb vistes de mes, setmana, dia i agenda.
- Calendaris propis i compartits de l'usuari; es poden mostrar i amagar. Si el servidor no llista un
  calendari compartit, l'usuari el pot afegir amb la seva adreça.
- Cada usuari tria el color de cada calendari (botó de color de la llista). Aquest color només es desa al
  webmail; si no se n'ha triat cap, es fa servir el del servidor i, si no n'hi ha (Synology no publica per
  CalDAV els colors de la seva web), un de la paleta.
- En clicar un esdeveniment s'obre una fitxa amb les dades i els botons d'editar i esborrar.
- Crear, modificar (també arrossegant) i esborrar esdeveniments.
- **Esdeveniments periòdics:** cada dia, setmana (triant els dies), mes o any, cada N, i acabant mai, després
  de N cops o en una data. En modificar, moure o esborrar una ocurrència es pot triar «només aquest», «aquest
  i els següents» (parteix la sèrie) o «tota la sèrie». Les regles més complexes creades en altres dispositius
  es mostren com a «personalitzada» i es respecten. Els periòdics amb hora es desen amb la zona horària de
  l'usuari, perquè l'hora no canviï amb l'horari d'estiu.
- Si un esdeveniment ha canviat en un altre dispositiu mentre l'editaves, no es trepitja: s'avisa i es
  torna a carregar.

## Com sincronitza (sense cron)

Es fa servir una memòria cau a la base de dades de Roundcube amb els esdeveniments de *X mesos enrere* a
*Y mesos endavant*. En obrir el calendari, en canviar de vista i amb el refresc periòdic de Roundcube es
comprova (com a molt cada `si_calendar_check_interval` segons) si cada calendari ha canviat al servidor
(`getctag`); només si ha canviat es baixen els esdeveniments nous o modificats. Fora de la finestra es
consulta directament al servidor. Les taules es creen soles (MySQL/MariaDB, PostgreSQL i SQLite).

## Instal·lació

Amb l'`install.sh` de siOutlook (des de l'arrel de Roundcube):

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --calendar --calendar-url https://calendari.example.com/
```

O a mà:

1. Copia la carpeta a `plugins/si_calendar` (inclou `vendor/` amb sabre/vobject i `js/fullcalendar/`).
2. Afegeix `si_calendar` a `$config['plugins']`.
3. Copia `config.inc.php.dist` a `config.inc.php` i indica el servidor:

```php
$config['si_calendar_default_url'] = 'https://calendari.example.com/';
```

Requisits: PHP 8.1 o posterior amb les extensions curl, dom i mbstring.

## Configuració de l'usuari

A **Configuració > Calendari** cada usuari posa el seu usuari i contrasenya CalDAV (que no han de ser els
del correu). La contrasenya es desa xifrada amb la clau de Roundcube (`des_key`). En desar es comprova la
connexió. També hi tria la finestra de la memòria cau.

L'adreça del servidor la pot canviar l'usuari, però només a servidors **https** que l'administrador hagi
permès (`si_calendar_default_url` i `si_calendar_allowed_hosts`). N'hi ha prou amb el nom del servidor:
la resta de l'adreça es descobreix sola (`/.well-known/caldav`). Per impedir que la canviïn, afegeix
`si_calendar_url` a `dont_override`.

## Opcions (`config.inc.php`)

| Opció | Per defecte | |
|---|---|---|
| `si_calendar_default_url` | `''` | Servidor per defecte |
| `si_calendar_allowed_hosts` | `[]` | Altres servidors permesos (`nom` o `nom:port`) |
| `si_calendar_window_past` / `_future` | `3` / `12` | Mesos de memòria cau per defecte |
| `si_calendar_check_interval` | `60` | Segons entre comprovacions d'un calendari |
| `si_calendar_timeout` | `15` | Segons màxims per petició |
| `si_calendar_ca_file` | `''` | Certificat de l'autoritat, si el servidor en té un de propi |

## Seguretat

- Només https, amb verificació del certificat, i només als servidors permesos; no se segueixen
  redireccions cap a altres servidors i les respostes tenen una mida màxima.
- Les adreces que retorna el servidor es comproven perquè siguin del mateix servidor.
- L'XML es llegeix sense accés a xarxa (sense entitats externes).

## Llicències

- si_calendar: GPL-3.0-or-later.
- [sabre/vobject](https://github.com/sabre-io/vobject) (BSD-3-Clause), a `vendor/`.
- [FullCalendar](https://fullcalendar.io/) 6.1.15 (MIT), a `js/fullcalendar/`.
