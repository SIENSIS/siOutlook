# si_send_later — enviament programat per a Roundcube 1.7

Afegeix un botó **Envia més tard** al costat d'**Envia** a la finestra de redacció:

- **Demà a les 8:00**, **Dilluns a les 8:00** (l'hora es configura) o **Tria data i hora…**
- El correu es desa a la carpeta **Programats** amb la data i hora d'enviament. Obrint-lo hi ha una franja
  amb **Canvia l'hora** i **Cancel·la l'enviament** (que el torna a **Esborranys**).
- A l'hora programada, una tasca de cron l'envia des del servidor (sense la sessió de l'usuari) i, la
  propera vegada que l'usuari entra al compte, el correu passa de Programats a **Enviats** amb la data real.
- Si l'enviament falla (després dels reintents), l'usuari veu un avís en entrar i el correu continua a
  Programats per tornar-lo a programar o cancel·lar-lo.
- Esborrar o moure el correu fora de Programats també cancel·la l'enviament.
- Funciona amb **mailtrack** (la data d'enviament que es registra és la real) i amb les adreces de
  **identity_switch** que són del mateix servidor.

## Com s'envia

Des del cron no hi ha la contrasenya de l'usuari, així que l'enviament no s'autentica:

- `sendmail` (per defecte): l'ordre `sendmail` del servidor, com fan altres aplicacions que envien
  avisos amb la funció `mail()`. Cal que el servidor de correu local accepti enviar des de les adreces
  dels usuaris.
- `smtp`: SMTP sense autenticar a `si_send_later_smtp_host` (p. ex. el Postfix local, `localhost:25`).

## Instal·lació

Amb l'script del repositori (des de l'arrel de Roundcube):

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --send-later
```

Sense l'opció, l'script ho pregunta (i, si el plugin ja hi és, l'actualitza). Fa:

1. Copia `plugins/si_send_later` i crea un `config.inc.php` buit (els valors per defecte són a `config.inc.php.dist`).
2. Crea la taula `si_send_later` (`bin/send_due.php --init`; MySQL/MariaDB, PostgreSQL i SQLite).
3. Crea `/etc/cron.d/si_send_later` perquè cada minut s'executi `bin/send_due.php` amb l'usuari del servidor web.
4. Afegeix el plugin a `$config['plugins']` en un bloc marcat de `config/config.inc.php`.

Manualment:

```bash
cp -r si_send_later /var/www/roundcube/plugins/
sudo -u www-data php /var/www/roundcube/plugins/si_send_later/bin/send_due.php --init
echo '* * * * * www-data php /var/www/roundcube/plugins/si_send_later/bin/send_due.php > /dev/null 2>&1' | sudo tee /etc/cron.d/si_send_later
```

i afegir `'si_send_later'` a `$config['plugins']`.

## Configuració

Vegeu `config.inc.php.dist` (copieu a `config.inc.php` només el que vulgueu canviar):

| Opció | Per defecte | |
|---|---|---|
| `si_send_later_mbox` | `Programats` | Carpeta IMAP dels correus pendents (es crea sola). |
| `si_send_later_hour` | `8` | Hora de les dreceres Demà i Dilluns. |
| `si_send_later_transport` | `sendmail` | `sendmail` o `smtp`. |
| `si_send_later_sendmail` | `/usr/sbin/sendmail -i` | Ordre de sendmail (s'hi afegeix `-f remitent -- destinataris`). |
| `si_send_later_smtp_host` | `localhost:25` | Servidor del mode `smtp`. |
| `si_send_later_retries` / `_retry_wait` | `3` / `300` | Reintents si falla i segons entre reintents. |
| `si_send_later_batch` | `50` | Màxim de correus per execució. |
| `si_send_later_keep_days` | `60` | Dies que es guarda el registre d'un correu enviat que encara no ha passat a Enviats. |
| `si_send_later_max_size` | `0` | Mida màxima d'un correu programat, en bytes (0 = només els límits del servidor, que es comproven sempre). |

## Registre

Cada enviament s'anota a `logs/si_send_later` de Roundcube. Per provar-ho a mà: `php bin/send_due.php -v`.

## Seguretat i límits

- **Remitent:** el cron envia sense autenticar-se, de manera que les restriccions del servidor SMTP
  (p. ex. que el remitent coincideixi amb l'usuari) no s'apliquen. El plugin només deixa programar amb
  una identitat de l'usuari a Roundcube, com fa Roundcube en enviar; si els usuaris poden posar
  qualsevol adreça a les seves identitats (`identities_level` 0 o 2), també podran programar-hi. Per
  evitar-ho, `identities_level` 1 o 3 a `config/config.inc.php`.
- **Mida:** abans de programar es calcula la mida del correu i es compara amb la memòria de PHP, amb
  `max_allowed_packet` (MySQL/MariaDB) i amb `si_send_later_max_size`. Si no hi cap, l'usuari veu un avís
  i el pot enviar ara.
- **Esborrar des d'un altre programa:** el cron no té la contrasenya de l'usuari i no pot mirar la
  bústia. Si un correu programat s'esborra o es mou fora de Programats des del mòbil o un altre
  programa, l'enviament es cancel·la el proper cop que l'usuari tingui el webmail obert (amb un avís).
  Si no l'obre abans de l'hora, **s'enviarà igualment**: per aturar-lo amb seguretat, cal cancel·lar-lo
  des del webmail.
- **Tasca de cron:** s'ha d'executar amb l'usuari del servidor web, mai com a root.
- **Contingut:** fins que s'envia, el correu sencer (amb els adjunts) es desa a la taula `si_send_later`
  de la base de dades, igual de protegit que la resta de dades de Roundcube.

## Limitacions

- A la vista de mòbil, el botó Envia més tard no surt a la barra inferior de la redacció.
- Les adreces d'un altre servidor que es fan servir amb identity_switch no es poden enviar sense autenticar.
