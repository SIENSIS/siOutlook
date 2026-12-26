# si_send_later — enviament programat per a Roundcube 1.7

Afegeix un botó **Envia més tard** al costat d'**Envia** a la finestra de redacció:

- **Demà a les 8:00**, **Dilluns a les 8:00** (l'hora es configura) o **Tria data i hora…**
- El correu es desa a la carpeta **Programats** amb la data i hora d'enviament. Obrint-lo hi ha una franja
  amb **Canvia l'hora** i **Cancel·la l'enviament** (que el torna a **Esborranys**).
- A l'hora programada, una tasca de cron l'envia des del servidor (sense la sessió de l'usuari) i, la
  propera vegada que l'usuari entra al compte, el correu passa de Programats a **Enviats** amb la data real.
- Si l'enviament falla (rebuig definitiu del servidor, o després dels reintents si l'error és temporal),
  l'usuari veu un avís en entrar i el correu continua a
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

**Opcions de PHP de la tasca de cron:**

| Opció | `smtp` | `sendmail` | Per què |
|---|---|---|---|
| `-d ffi.enable=0` | sí | sí | A la línia d'ordres, PHP té `ffi.enable=preload` i permet FFI, que crida biblioteques del sistema sense passar per `disable_functions`. |
| `-d disable_functions=exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec` | sí | no | Executar programes del sistema (sendmail els necessita). |
| `…,mail,mb_send_mail` i `-d sendmail_path=/bin/false` | sí | no | `mail()` també executa un programa (sendmail). |
| `…,putenv` | sí | no | Roundcube només el fa servir per a l'autenticació GSSAPI (Kerberos), que la tasca no fa servir. |

### Opció segura (recomanada): `smtp` i la tasca sense poder executar programes

Amb el transport `smtp`, la tasca de cron pot anar amb PHP sense FFI ni les funcions que executen programes,
de manera que, encara que algú aconseguís injectar codi a Roundcube, la tasca no podria llançar ordres:

```
* * * * * www-data php -d ffi.enable=0 -d disable_functions=exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,mail,mb_send_mail,putenv -d sendmail_path=/bin/false /var/www/roundcube/plugins/si_send_later/bin/send_due.php > /dev/null 2>&1
```

i a `plugins/si_send_later/config.inc.php`:

```php
$config['si_send_later_transport'] = 'smtp';
// $config['si_send_later_smtp_host'] = 'localhost:25';   // per defecte
```

`install.sh` ho fa sol:

- **Instal·lació nova:** si `localhost:25` respon (salutació SMTP `220`), escriu el transport `smtp` a
  `config.inc.php` i crea la tasca amb totes les opcions de la taula. Si no respon, deixa `sendmail`, crea la
  tasca només amb `-d ffi.enable=0` (sendmail s'ha de poder executar) i ho avisa.
- **Actualització:** no toca el `config.inc.php`. Si el transport configurat és `smtp`, la tasca porta el
  bloqueig. Una tasca de versions anteriors (p. ex. amb el bloqueig antic, sense `mail` ni `ffi.enable=0`) es
  passa a la nova sense treure mai cap protecció: si ja portava el bloqueig es manté, i les funcions que hi
  hagués afegides a mà a `disable_functions` s'hi conserven. Si l'script no s'executa com a root, mostra la
  línia nova i avisa que **substitueix** l'actual (no se n'ha d'afegir una altra).

Si el bloqueig hi és i el transport és `sendmail`, el cron no s'atura amb un error fatal: cada enviament
falla amb el missatge "proc_open() està desactivat… Feu servir el transport SMTP" (al registre
`logs/si_send_later` i, després dels reintents, l'avís a l'usuari).

### Errors d'enviament i reintents

Amb el transport `smtp`, el plugin mira la resposta del servidor per a cada destinatari:

- **Rebuig definitiu (5xx)**, p. ex. `550` bústia inexistent: no es reintenta. Si no queda cap destinatari
  pendent, el correu es dona per fallat a la primera i l'usuari en rep l'avís.
- **Error temporal (4xx) o de connexió:** es reintenta `si_send_later_retries` vegades, cada
  `si_send_later_retry_wait` segons; després, avís a l'usuari.
- **Diversos destinataris:** els que ja l'han acceptat no el tornen a rebre; els reintents (i, si l'usuari
  el torna a programar, el nou enviament) només van als que falten.

Amb `sendmail` no hi ha resposta per destinatari: qualsevol error es tracta com a temporal (reintents).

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
   web, sempre amb `-d ffi.enable=0`. Amb el transport `smtp` hi afegeix també `disable_functions` i
   `sendmail_path=/bin/false` (la tasca no pot executar programes del sistema ni enviar amb `mail()`; vegeu
   [Com s'envia](#com-senvia)).
4. Afegeix el plugin a `$config['plugins']` en un bloc marcat de `config/config.inc.php`.

### Manualment

**Opció recomanada: transport `smtp` i la tasca sense poder executar programes del sistema** (cal un servidor
SMTP que accepti correu de localhost sense autenticar, p. ex. el Postfix local):

```bash
cp -r si_send_later /var/www/roundcube/plugins/
printf '%s\n' '<?php' '$config = [];' "\$config['si_send_later_transport'] = 'smtp';" \
    | sudo -u www-data tee /var/www/roundcube/plugins/si_send_later/config.inc.php > /dev/null
sudo -u www-data php /var/www/roundcube/plugins/si_send_later/bin/send_due.php --init
echo '* * * * * www-data php -d ffi.enable=0 -d disable_functions=exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,mail,mb_send_mail,putenv -d sendmail_path=/bin/false /var/www/roundcube/plugins/si_send_later/bin/send_due.php > /dev/null 2>&1' | sudo tee /etc/cron.d/si_send_later
```

**Alternativa: `sendmail`** (si no hi ha SMTP a localhost). La tasca ha de poder executar `sendmail`, així que
només porta `-d ffi.enable=0`:

```bash
cp -r si_send_later /var/www/roundcube/plugins/
printf '%s\n' '<?php' '$config = [];' | sudo -u www-data tee /var/www/roundcube/plugins/si_send_later/config.inc.php > /dev/null
sudo -u www-data php /var/www/roundcube/plugins/si_send_later/bin/send_due.php --init
echo '* * * * * www-data php -d ffi.enable=0 /var/www/roundcube/plugins/si_send_later/bin/send_due.php > /dev/null 2>&1' | sudo tee /etc/cron.d/si_send_later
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
| `si_send_later_retries` / `_retry_wait` | `3` / `300` | Reintents si l'error és temporal (4xx o connexió) i segons entre reintents. Els rebutjos definitius (5xx) no es reintenten. |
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
