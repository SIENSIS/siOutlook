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

Des del cron no hi ha la contrasenya de l'usuari, així que l'enviament no s'autentica. Hi ha dos
transports (`si_send_later_transport`):

| Transport | Com envia | La tasca de cron necessita |
|---|---|---|
| `sendmail` (per defecte a `config.inc.php.dist`) | Executa l'ordre `si_send_later_sendmail` (`/usr/sbin/sendmail -i`) amb `proc_open`, com les aplicacions que envien amb `mail()`. | Poder executar programes del sistema. |
| `smtp` | Es connecta per SMTP, sense autenticar, a `si_send_later_smtp_host` (`localhost:25`). | Només una connexió de xarxa local: cap programa del sistema. |

### Opció segura (recomanada): `smtp` i la tasca sense poder executar programes

Amb el transport `smtp`, la tasca de cron pot anar amb PHP sense les funcions que executen programes, de
manera que, encara que algú aconseguís injectar codi a Roundcube, la tasca no podria llançar ordres:

```
* * * * * www-data php -d disable_functions=exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec /var/www/roundcube/plugins/si_send_later/bin/send_due.php > /dev/null 2>&1
```

i a `plugins/si_send_later/config.inc.php`:

```php
$config['si_send_later_transport'] = 'smtp';
// $config['si_send_later_smtp_host'] = 'localhost:25';   // per defecte
```

`install.sh` ho fa sol:

- **Instal·lació nova:** si `localhost:25` respon (salutació SMTP `220`), escriu el transport `smtp` a
  `config.inc.php` i crea la tasca amb `-d disable_functions`. Si no respon, deixa `sendmail`, crea la tasca
  sense el bloqueig (sendmail l'ha de poder executar) i ho avisa.
- **Actualització:** no toca el `config.inc.php`. Afegeix el bloqueig a la tasca si el transport configurat
  és `smtp`, i no el treu mai d'una tasca que ja el porti.

Si el bloqueig hi és i el transport és `sendmail`, el cron no s'atura amb un error fatal: cada enviament
falla amb el missatge "proc_open() està desactivat… Feu servir el transport SMTP" (al registre
`logs/si_send_later` i, després dels reintents, l'avís a l'usuari).

### Coses a tenir en compte amb `smtp` (Postfix)

- **Antispam:** el port 25 és el que fa servir el correu que arriba d'internet, així que el missatge pot
  passar pels mateixos filtres d'entrada (rspamd, amavis, SpamAssassin, postscreen...). Comproveu que les
  connexions de `127.0.0.1` / `localhost` no es marquen ni es rebutgen (per exemple, `mynetworks` i les
  regles locals de l'antispam).
- **DKIM:** el correu que entra per `smtpd` (port 25) passa per `smtpd_milters`, no per
  `non_smtpd_milters` (que és el que fa servir `sendmail`). Si el signador DKIM (OpenDKIM, rspamd...) només
  és a `non_smtpd_milters`, els correus programats sortiran **sense signar**. Afegiu-lo també a
  `smtpd_milters` i comproveu que signa el que arriba de localhost (p. ex. a OpenDKIM, `InternalHosts`
  amb `127.0.0.1`).
- **Remitent:** igual que amb sendmail, el servidor ha d'acceptar enviar des de les adreces dels usuaris
  sense autenticació des de localhost.

## Instal·lació

Amb l'script del repositori (des de l'arrel de Roundcube):

```bash
curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash -s -- --send-later
```

Sense l'opció, l'script ho pregunta (i, si el plugin ja hi és, l'actualitza). En una instal·lació nova fa:

1. Copia `plugins/si_send_later` i hi crea el `config.inc.php` (els valors per defecte són a `config.inc.php.dist`):
   - si `localhost:25` respon (salutació SMTP `220`), amb `$config['si_send_later_transport'] = 'smtp';`;
   - si no, sense cap opció (transport `sendmail`, el valor per defecte), i ho avisa.

   En una actualització, el `config.inc.php` existent es conserva tal com està.
2. Crea la taula `si_send_later` (`bin/send_due.php --init`; MySQL/MariaDB, PostgreSQL i SQLite).
3. Crea `/etc/cron.d/si_send_later` perquè cada minut s'executi `bin/send_due.php` amb l'usuari del servidor
   web. Amb el transport `smtp` hi afegeix `-d disable_functions=...` (la tasca no pot executar programes del
   sistema; vegeu [Com s'envia](#com-senvia)); amb `sendmail`, no.
4. Afegeix el plugin a `$config['plugins']` en un bloc marcat de `config/config.inc.php`.

### Manualment

**Opció recomanada: transport `smtp` i la tasca sense poder executar programes del sistema** (cal un servidor
SMTP que accepti correu de localhost sense autenticar, p. ex. el Postfix local):

```bash
cp -r si_send_later /var/www/roundcube/plugins/
printf '%s\n' '<?php' '$config = [];' "\$config['si_send_later_transport'] = 'smtp';" \
    | sudo -u www-data tee /var/www/roundcube/plugins/si_send_later/config.inc.php > /dev/null
sudo -u www-data php /var/www/roundcube/plugins/si_send_later/bin/send_due.php --init
echo '* * * * * www-data php -d disable_functions=exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec /var/www/roundcube/plugins/si_send_later/bin/send_due.php > /dev/null 2>&1' | sudo tee /etc/cron.d/si_send_later
```

**Alternativa: `sendmail`** (si no hi ha SMTP a localhost). La tasca ha de poder executar `sendmail`, així que
no porta el bloqueig:

```bash
cp -r si_send_later /var/www/roundcube/plugins/
printf '%s\n' '<?php' '$config = [];' | sudo -u www-data tee /var/www/roundcube/plugins/si_send_later/config.inc.php > /dev/null
sudo -u www-data php /var/www/roundcube/plugins/si_send_later/bin/send_due.php --init
echo '* * * * * www-data php /var/www/roundcube/plugins/si_send_later/bin/send_due.php > /dev/null 2>&1' | sudo tee /etc/cron.d/si_send_later
```

En tots dos casos, cal afegir `'si_send_later'` a `$config['plugins']`.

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
