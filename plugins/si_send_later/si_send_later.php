<?php

require_once __DIR__ . '/lib/si_send_later_queue.php';

/**
 * si_send_later — enviament programat de correus (Roundcube 1.7) [D-018]
 *
 * - A la redacció, botó "Envia més tard" al costat d'Envia, amb les dreceres
 *   "Demà a les 8:00", "Dilluns a les 8:00" i "Tria data i hora…".
 * - El missatge es prepara exactament igual que en enviar-lo (adjunts, HTML, signatura,
 *   píxel de mailtrack...), però en lloc de lliurar-lo es desa a la cua i a la carpeta
 *   "Programats" (amb la data prevista d'enviament).
 * - Un cron (bin/send_due.php) l'envia a l'hora indicada amb l'enviament local del
 *   servidor (sendmail), sense usuari ni contrasenya. La data del correu és la de l'enviament.
 * - A la carpeta "Programats", sobre el missatge: canviar la data/hora o cancel·lar
 *   l'enviament (torna a Esborranys). Esborrar-lo o moure'l també l'atura.
 * - Un cop enviat, passa de "Programats" a Enviats (o la carpeta triada en redactar) el
 *   proper cop que l'usuari tingui la sessió oberta en aquell compte.
 * - identity_switch: cada compte (usuari IMAP) té la seva carpeta Programats.
 *
 * Llicència: GPL-3.0-or-later
 */
class si_send_later extends rcube_plugin
{
    public $task = 'mail';

    /** Data màxima: la columna és INTEGER (32 bits a MySQL/MariaDB) */
    public const MAX_TS = 2147483647;

    /** Un correu programat que ja no és a Programats no es cancel·la fins passat aquest marge (s) */
    private const MISSING_GRACE = 120;

    /** @var rcmail */
    private $rc;

    /** @var string Carpeta IMAP dels programats */
    private $mbox;

    /** @var si_send_later_queue|null */
    private $queue;

    public function init()
    {
        $this->rc = rcmail::get_instance();
        $this->load_config();

        $this->mbox = (string) $this->rc->config->get('si_send_later_mbox', 'Programats');
        if ($this->mbox === '') {
            return;
        }

        // Carpeta especial (no es pot reanomenar ni esborrar, icona pròpia)
        rcube_storage::$folder_types[] = 'scheduled';
        $this->rc->config->set('scheduled_mbox', $this->mbox);

        $this->add_hook('message_before_send', [$this, 'message_before_send']);
        $this->add_hook('render_mailboxlist', [$this, 'render_mailboxlist']);
        $this->add_hook('message_body_prefix', [$this, 'message_body_prefix']);
        $this->add_hook('messages_list', [$this, 'messages_list']);
        $this->add_hook('refresh', [$this, 'refresh']);
        // 'ready' i no 'startup': Roundcube l'executa després d'autenticar la sessió i de comprovar
        // el testimoni de la petició (CSRF). Amb 'startup', una altra web podia buidar la cua.
        $this->add_hook('ready', [$this, 'ready']);

        $this->register_action('plugin.si_send_later.cancel', [$this, 'action_cancel']);
        $this->register_action('plugin.si_send_later.reschedule', [$this, 'action_reschedule']);

        $action = $this->rc->action;

        if ($action == 'compose' || $action == '' || $action == 'show' || $action == 'preview') {
            $this->add_texts('localization/', true);
            $this->include_script('si_send_later.js');
            $this->include_stylesheet($this->local_skin_path() . '/si_send_later.css');
            $this->rc->output->set_env('si_send_later_mbox', $this->mbox);
            $this->rc->output->set_env('si_send_later_hour', (int) $this->rc->config->get('si_send_later_hour', 8));
        } elseif ($action == 'send') {
            $this->add_texts('localization/');
        }

        if ($action == 'compose') {
            $this->add_hook('render_page', [$this, 'render_compose']);
        }
    }

    private function queue()
    {
        if (!$this->queue) {
            $this->queue = new si_send_later_queue($this->rc->get_dbh(), $this->rc->config);
        }

        return $this->queue;
    }

    /** Compte IMAP actiu (identity_switch canvia l'usuari IMAP de la sessió) */
    private function imap_user()
    {
        return (string) ($_SESSION['username'] ?? $this->rc->get_user_name());
    }

    /* ---------------------------------------------------------------------
     * Redacció: botó "Envia més tard"
     * ------------------------------------------------------------------- */

    public function render_compose($p)
    {
        if ($p['template'] != 'compose' || strpos($p['content'], 'si-send-later') !== false) {
            return $p;
        }

        $label = rcube::Q($this->gettext('sendlater'));
        // Enllaç amb aspecte de botó: l'Elastic clona (i desactiva) els <button> del peu del formulari
        $button = '<a href="#" role="button" class="btn btn-secondary si-send-later" data-popup="si-send-later-menu"'
            . ' aria-haspopup="true" aria-expanded="false" title="' . $label . '">'
            . '<span class="inner">' . $label . '</span></a>';

        $menu = '<div id="si-send-later-menu" class="popupmenu" aria-hidden="true">'
            . '<h3 id="aria-label-si-send-later" class="voice">' . $label . '</h3>'
            . '<ul class="menu listing" role="menu" aria-labelledby="aria-label-si-send-later">'
            . '<li role="menuitem"><a class="si-preset si-tomorrow active" href="#" data-preset="tomorrow"><span class="si-l"></span><span class="si-d"></span></a></li>'
            . '<li role="menuitem"><a class="si-preset si-monday active" href="#" data-preset="monday"><span class="si-l"></span><span class="si-d"></span></a></li>'
            . '<li role="menuitem" class="separator"><a class="si-custom active" href="#" data-preset="custom"><span class="si-l">'
            . rcube::Q($this->gettext('pickdatetime')) . '</span></a></li>'
            . '</ul></div>';

        // Just després del botó Envia del peu del formulari. El menú ha d'existir abans que
        // s'inicialitzi la interfície (els scripts del final de la pàgina), per això va al costat.
        $p['content'] = preg_replace(
            '/(<button[^>]*class="[^"]*\bbtn-primary send\b[^"]*"[^>]*>.*?<\/button>)/s',
            '$1' . $button . $menu,
            $p['content'],
            1
        );

        return $p;
    }

    /**
     * En "enviar" amb una hora programada: no es lliura, es desa a la cua.
     */
    public function message_before_send($args)
    {
        if ($this->rc->action != 'send' || !empty($_POST['_draft'])) {
            return $args;
        }

        $ts = (int) rcube_utils::get_input_string('_si_send_later', rcube_utils::INPUT_POST);
        if ($ts <= 0) {
            return $args;
        }

        $args['abort'] = true;
        $args['result'] = false;

        if ($ts < time() + 60) {
            $args['error'] = $this->gettext('errorpast');
            return $args;
        }

        if ($ts > self::MAX_TS) {
            $args['error'] = $this->gettext('errordate');
            return $args;
        }

        // El cron envia sense autenticar: el remitent ha de ser una identitat de l'usuari
        if (!$this->is_own_identity((string) $args['from'])) {
            $args['error'] = $this->gettext('errorfrom');
            return $args;
        }

        // Missatges grans: es comprova abans de construir-lo (si no, PHP o la base de dades
        // fallen a mig camí i l'usuari veu una pàgina d'error sense explicació)
        if ($error = $this->size_error()) {
            $args['error'] = $error;
            return $args;
        }

        if (!$this->queue()->ensure_schema()) {
            $args['error'] = $this->gettext('errorqueue');
            return $args;
        }

        $storage = $this->rc->get_storage();
        if (!$storage->folder_exists($this->mbox)) {
            if (!$storage->create_folder($this->mbox, true)) {
                $args['error'] = $this->gettext('errorfolder');
                return $args;
            }
        } elseif (!$storage->folder_exists($this->mbox, true)) {
            $storage->subscribe($this->mbox);
        }

        /** @var Mail_mime $message */
        $message = $args['message'];

        // La data del missatge és la d'enviament: a Programats es veu quan sortirà
        $message->headers(['Date' => $this->date_header($ts)], true);
        $headers = $message->headers();

        // Destinataris del sobre: com rcube::deliver_message() (Per a + Cc + Bcc)
        $list = (array) $args['mailto'];
        foreach (['Cc', 'Bcc'] as $h) {
            if (!empty($headers[$h])) {
                $list[] = $headers[$h];
            }
        }
        $rcpts = [];
        foreach ($list as $item) {
            foreach (rcube_mime::decode_address_list($item, null, false, null, true) as $addr) {
                $addr = trim($addr);
                if ($addr !== '' && !in_array($addr, $rcpts)) {
                    $rcpts[] = $addr;
                }
            }
        }

        if (empty($rcpts)) {
            $args['error'] = 'norecipientsfound';
            return $args;
        }

        // Missatge a enviar, sense la capçalera Bcc (la còpia de Programats sí que la manté)
        $body = $message->get();
        if ($body instanceof PEAR_Error) {
            $args['error'] = 'sendingfailed';
            return $args;
        }
        $raw = rtrim($message->txtHeaders(['Bcc' => null], true), "\r\n") . "\r\n\r\n" . $body;

        // txtHeaders(..., true) també treu el Bcc del missatge: es torna a posar per a la còpia
        if (!empty($headers['Bcc'])) {
            $message->headers(['Bcc' => $headers['Bcc']], true);
        }

        // Carpeta on ha d'anar quan s'enviï (la triada a "Desa el missatge enviat a")
        $sent_folder = isset($_POST['_store_target'])
            ? rcube_utils::get_input_string('_store_target', rcube_utils::INPUT_POST, true)
            : (string) $this->rc->config->get('sent_mbox');

        $id = $this->queue()->add([
            'user_id' => $this->rc->user->ID,
            'imap_user' => $this->imap_user(),
            'message_id' => trim((string) $headers['Message-ID']),
            'subject' => rcube_mime::decode_header((string) ($headers['Subject'] ?? '')),
            'env_from' => (string) $args['from'],
            'recipients' => $rcpts,
            'raw' => $raw,
            'sent_folder' => $sent_folder,
            'scheduled_at' => $ts,
        ]);

        if (!$id) {
            $args['error'] = $this->gettext('errorqueue');
            return $args;
        }

        // Roundcube desarà la còpia a Programats en lloc d'Enviats
        $_POST['_store_target'] = $this->mbox;

        // Els plugins que registren l'enviament (p. ex. mailtrack) el registren ara;
        // el cron hi posa l'hora real quan s'envia.
        $this->rc->plugins->exec_hook('message_sent', [
            'headers' => $headers,
            'body' => $body,
            'message' => $message,
        ]);

        $args['result'] = true;

        return $args;
    }

    /** El remitent és una de les identitats de l'usuari (com comprova Roundcube en enviar) */
    private function is_own_identity($from)
    {
        $from = strtolower(trim($from));
        if ($from === '') {
            return false;
        }

        foreach ((array) $this->rc->user->list_emails() as $identity) {
            if (strtolower(trim((string) ($identity['email'] ?? ''))) === $from) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mida estimada del missatge abans de construir-lo (adjunts en base64 + text) i límits del
     * servidor: memòria de PHP, max_allowed_packet de MySQL/MariaDB i si_send_later_max_size.
     * Retorna el text de l'error o null si cap.
     */
    private function size_error()
    {
        $size = strlen((string) rcube_utils::get_input_string('_message', rcube_utils::INPUT_POST, true));
        $compose_id = rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);
        $attachments = [];

        if ($compose_id !== '') {
            // Roundcube 1.7 desa els adjunts a la taula uploads (grup = id de la redacció);
            // les versions anteriors, a la sessió
            if (method_exists($this->rc, 'list_uploaded_files')) {
                $attachments = (array) $this->rc->list_uploaded_files($compose_id);
            } else {
                $attachments = (array) ($_SESSION['compose_data_' . $compose_id]['attachments'] ?? []);
            }
        }

        foreach ($attachments as $att) {
            $bytes = isset($att['size']) ? (int) $att['size'] : 0;
            if (!$bytes && !empty($att['path']) && is_file($att['path'])) {
                $bytes = (int) filesize($att['path']);
            } elseif (!$bytes && isset($att['data'])) {
                $bytes = strlen((string) $att['data']);
            }
            $size += (int) ceil($bytes * 1.37); // base64 + salts de línia
        }
        $size += 16 * 1024; // capçaleres i estructura MIME

        $limit = 0;
        $limits = [];

        // Opció de l'administrador (0 = sense límit propi)
        $max = (int) $this->rc->config->get('si_send_later_max_size', 0);
        if ($max > 0) {
            $limits[] = $max;
        }

        // Base de dades: MySQL/MariaDB no accepta consultes més grans que max_allowed_packet
        if ($this->rc->get_dbh()->db_provider == 'mysql') {
            $packet = (int) $this->rc->get_dbh()->fetch_array(
                $this->rc->get_dbh()->query('SELECT @@max_allowed_packet')
            )[0];
            if ($packet > 0) {
                $limits[] = (int) floor($packet * 0.9);
            }
        }

        // Memòria: el missatge es construeix i se'n fan còpies (cos, missatge sencer, consulta)
        $mem = parse_bytes(ini_get('memory_limit'));
        if ($mem > 0) {
            $limits[] = (int) floor(max(0, $mem - memory_get_usage()) / 5);
        }

        if (!empty($limits)) {
            $limit = min($limits);
        }

        if ($limit > 0 && $size > $limit) {
            return $this->gettext(['name' => 'errortoobig', 'vars' => [
                'size' => $this->rc->show_bytes($size),
                'max' => $this->rc->show_bytes($limit),
            ]]);
        }

        return null;
    }

    /* ---------------------------------------------------------------------
     * Carpeta Programats
     * ------------------------------------------------------------------- */

    public function render_mailboxlist($p)
    {
        $this->add_texts('localization/');
        $name = $this->rc->config->get('show_real_foldernames') ? null : $this->gettext('foldername');
        $this->rename_folder($p['list'], $this->mbox, $name);

        return $p;
    }

    /**
     * A Programats, la llista mostra el destinatari (com a Enviats i Esborranys)
     */
    public function messages_list($p)
    {
        if ((string) $this->rc->storage->get_folder() === $this->mbox && !empty($p['messages'])) {
            foreach ($p['messages'] as $header) {
                if (is_object($header) && !empty($header->to)) {
                    $header->from = $header->to;
                }
            }
        }

        return $p;
    }

    private function rename_folder(&$list, $folder, $name)
    {
        foreach ($list as $key => &$item) {
            if (isset($item['id']) && $item['id'] === $folder) {
                if ($name !== null) {
                    $item['name'] = $name;
                }
                $item['class'] = 'scheduled'; // icona del rellotge
                return true;
            }
            if (!empty($item['folders']) && $this->rename_folder($item['folders'], $folder, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Franja sobre el missatge obert a Programats: quan s'enviarà i accions
     */
    public function message_body_prefix($args)
    {
        static $done = false;

        $msg = $args['message'] ?? null;
        if ($done || !$msg || ($msg->folder ?? '') !== $this->mbox) {
            return $args;
        }
        $done = true;

        $msgid = trim((string) ($msg->headers->messageID ?? ''));
        $row = $this->queue()->find($this->rc->user->ID, $this->imap_user(), $msgid);

        if (!$row) {
            $text = $this->gettext('notqueued');
            $class = 'notqueued';
        } elseif ($row['status'] == 'sent') {
            $text = $this->gettext(['name' => 'sentat', 'vars' => ['date' => $this->fmt($row['sent_at'])]]);
            $class = 'sent';
        } elseif ($row['status'] == 'error') {
            $text = $this->gettext(['name' => 'failed', 'vars' => ['date' => $this->fmt($row['scheduled_at'])]]);
            $class = 'error';
        } else {
            $text = $this->gettext(['name' => 'willsend', 'vars' => ['date' => $this->fmt($row['scheduled_at'])]]);
            $class = $row['status'] == 'sending' ? 'sending' : 'queued';
        }

        $html = '<div id="si-send-later-banner" class="si-send-later-banner ' . $class . '"'
            . ' data-ts="' . (int) ($row['scheduled_at'] ?? 0) . '">'
            . '<span class="si-icon" aria-hidden="true"></span>'
            . '<span class="si-text">' . rcube::Q($text) . '</span>';

        if ($row && in_array($row['status'], ['queued', 'error'])) {
            $html .= '<span class="si-actions">'
                . '<button type="button" class="btn btn-secondary si-reschedule">'
                . rcube::Q($this->gettext($row['status'] == 'error' ? 'retry' : 'reschedule')) . '</button>'
                . '<button type="button" class="btn btn-secondary si-cancel">'
                . rcube::Q($this->gettext('cancelsend')) . '</button>'
                . '</span>';
        }

        $html .= '</div>';

        $args['prefix'] = ($args['prefix'] ?? '') . $html;

        return $args;
    }

    private function fmt($ts)
    {
        // "dijous, 10.12.2026 08:00": el dia de la setmana va en minúscula dins la frase
        return $ts ? mb_strtolower($this->rc->format_date((int) $ts, 'l')) . ', '
            . $this->rc->format_date((int) $ts, $this->rc->config->get('date_long', 'd.m.Y H:i')) : '';
    }

    /**
     * Cancel·lar: no s'envia i torna a Esborranys [D-018]
     */
    public function action_cancel()
    {
        $this->add_texts('localization/');
        $uid = rcube_utils::get_input_string('_uid', rcube_utils::INPUT_POST);
        $msgid = $this->message_id_of($uid);

        if ($msgid === '' || !$this->queue()->cancel($this->rc->user->ID, $this->imap_user(), $msgid)) {
            $this->rc->output->show_message($this->gettext('toolate'), 'error');
            $this->rc->output->send();
        }

        $drafts = (string) $this->rc->config->get('drafts_mbox');
        $storage = $this->rc->get_storage();

        if ($drafts !== '' && $storage->move_message($uid, $drafts, $this->mbox)) {
            $this->forget_mailtrack($msgid);
            $this->rc->output->show_message($this->gettext('canceled'), 'confirmation');
        } else {
            $this->rc->output->show_message($this->gettext('canceled'), 'confirmation');
        }

        $this->rc->output->command('plugin.si_send_later_done', ['action' => 'cancel']);
        $this->rc->output->send();
    }

    /**
     * Canviar la data/hora d'enviament
     */
    public function action_reschedule()
    {
        $this->add_texts('localization/');
        $uid = rcube_utils::get_input_string('_uid', rcube_utils::INPUT_POST);
        $ts = (int) rcube_utils::get_input_string('_ts', rcube_utils::INPUT_POST);
        $msgid = $this->message_id_of($uid);

        if ($ts < time() + 60) {
            $this->rc->output->show_message($this->gettext('errorpast'), 'error');
            $this->rc->output->send();
        }

        if ($ts > self::MAX_TS) {
            $this->rc->output->show_message($this->gettext('errordate'), 'error');
            $this->rc->output->send();
        }

        if ($msgid === '' || !$this->queue()->reschedule($this->rc->user->ID, $this->imap_user(), $msgid, $ts)) {
            $this->rc->output->show_message($this->gettext('toolate'), 'error');
            $this->rc->output->send();
        }

        // La còpia de Programats passa a mostrar la nova data
        $storage = $this->rc->get_storage();
        $raw = $this->raw_of($uid);
        if ($raw !== '') {
            $raw = $this->with_date($raw, $ts);
            if ($storage->save_message($this->mbox, $raw, '', false, ['SEEN'])) {
                $storage->delete_message($uid, $this->mbox);
            }
        }

        $this->rc->output->show_message($this->gettext(['name' => 'rescheduled',
            'vars' => ['date' => $this->fmt($ts)]]), 'confirmation');
        $this->rc->output->command('plugin.si_send_later_done', ['action' => 'reschedule']);
        $this->rc->output->send();
    }

    /** Capçalera Date en el fus horari de l'usuari (com la resta de missatges de Roundcube) */
    private function date_header($ts)
    {
        try {
            $tz = new DateTimeZone($this->rc->config->get_timezone());
        } catch (\Throwable $e) {
            $tz = new DateTimeZone('UTC');
        }

        $date = new DateTime('@' . (int) $ts);
        $date->setTimezone($tz);

        return $date->format('r');
    }

    private function with_date($raw, $ts)
    {
        return si_send_later_queue::set_date_header($raw, $ts, $this->date_header($ts));
    }

    /** Missatge sencer de Programats ('' si no es pot llegir) */
    private function raw_of($uid)
    {
        $storage = $this->rc->get_storage();
        $storage->set_folder($this->mbox);
        $raw = $storage->get_raw_body($uid);

        return is_string($raw) ? $raw : '';
    }

    private function message_id_of($uid)
    {
        if (!$uid || !preg_match('/^\d+$/', (string) $uid)) {
            return '';
        }

        // Directament de les capçaleres: la capçalera en memòria cau pot no portar el Message-ID
        $storage = $this->rc->get_storage();
        $storage->set_folder($this->mbox);
        $raw = (string) $storage->get_raw_headers($uid);

        if (preg_match('/^Message-ID:\s*(<[^>\r\n]+>)/mi', $raw, $m)) {
            return $m[1];
        }

        return '';
    }

    /** El registre de mailtrack d'un enviament cancel·lat ja no té sentit */
    private function forget_mailtrack($msgid)
    {
        try {
            $db = $this->rc->get_dbh();
            if (in_array($db->table_name('mailtrack_sent'), $db->list_tables())) {
                $db->query('DELETE FROM ' . $db->table_name('mailtrack_sent', true)
                    . ' WHERE user_id = ? AND message_id = ?', $this->rc->user->ID, $msgid);
            }
        } catch (\Throwable $e) {
        }
    }

    /* ---------------------------------------------------------------------
     * Esborrar o moure des de Programats també atura l'enviament
     * ------------------------------------------------------------------- */

    public function ready($args)
    {
        $action = $this->rc->action;

        if (empty($this->rc->user->ID)) {
            return $args;
        }

        if (in_array($action, ['move', 'delete'])
            && rcube_utils::get_input_string('_mbox', rcube_utils::INPUT_POST, true) === $this->mbox
        ) {
            $target = rcube_utils::get_input_string('_target_mbox', rcube_utils::INPUT_POST, true);
            if ($action == 'move' && $target === $this->mbox) {
                return $args;
            }

            $uids = rcube_utils::get_input_string('_uid', rcube_utils::INPUT_POST);
            $storage = $this->rc->get_storage();
            $list = $uids === '*' ? $storage->search_once($this->mbox, 'ALL')->get() : explode(',', (string) $uids);

            foreach ($list as $uid) {
                if ($msgid = $this->message_id_of(trim($uid))) {
                    if ($this->queue()->cancel($this->rc->user->ID, $this->imap_user(), $msgid)) {
                        $this->forget_mailtrack($msgid);
                    }
                }
            }
        } elseif ($action == '' && $this->rc->task == 'mail' && !empty($this->rc->user->ID)) {
            $this->sync();
        }

        return $args;
    }

    /** Cerca un Message-ID a Programats (null si la carpeta no existeix o la cerca falla) */
    private function find_in_mbox($message_id)
    {
        $message_id = trim((string) $message_id);
        $storage = $this->rc->get_storage();

        if ($message_id === '' || !$storage->folder_exists($this->mbox)) {
            return null;
        }

        $index = $storage->search_once($this->mbox, 'HEADER Message-ID ' . rcube_imap_generic::escape($message_id, true));

        return ($index && !$index->is_error()) ? $index : null;
    }

    /**
     * Correus programats que ja no són a Programats (esborrats o moguts des del mòbil o un
     * altre programa): no s'han d'enviar. Només es pot comprovar amb la sessió oberta,
     * perquè el cron no té la contrasenya de l'usuari [D-022].
     */
    private function cancel_missing()
    {
        $rows = $this->queue()->queued_for($this->rc->user->ID, $this->imap_user(), time() - self::MISSING_GRACE);
        if (empty($rows) || !$this->rc->get_storage()->folder_exists($this->mbox)) {
            return false;
        }

        $this->add_texts('localization/');
        $done = false;

        foreach ($rows as $row) {
            $index = $this->find_in_mbox($row['message_id']);

            // Cerca fallida: no es pot saber, no es toca res
            if ($index === null || $index->count() > 0) {
                continue;
            }

            if ($this->queue()->cancel($this->rc->user->ID, $this->imap_user(), $row['message_id'])) {
                $this->forget_mailtrack($row['message_id']);
                $this->rc->output->show_message($this->gettext(['name' => 'removednotice',
                    'vars' => ['subject' => $row['subject']]]), 'notice', null, true, 15);
                $done = true;
            }
        }

        return $done;
    }

    /** Cada refresc (aprox. cada minut amb la sessió oberta) */
    public function refresh($args)
    {
        $this->sync();

        return $args;
    }

    /**
     * Els ja enviats passen de Programats a Enviats; avís dels que han fallat
     */
    private function sync()
    {
        $moved = $this->cancel_missing();
        $rows = $this->queue()->done_for($this->rc->user->ID, $this->imap_user());
        if (empty($rows)) {
            if ($moved) {
                $this->rc->output->command('plugin.si_send_later_done', ['action' => 'sync']);
            }
            return;
        }

        $this->add_texts('localization/');
        $storage = $this->rc->get_storage();

        foreach ($rows as $row) {
            if ($row['status'] == 'error') {
                $this->rc->output->show_message($this->gettext(['name' => 'failednotice',
                    'vars' => ['subject' => $row['subject']]]), 'warning', null, true, 15);
                $this->queue()->mark_notified($row['id']);
                continue;
            }

            $uid = 0;
            if ($storage->folder_exists($this->mbox)) {
                $index = $this->find_in_mbox($row['message_id']);
                $uid = $index ? $index->max() : 0;
            }

            if ($uid) {
                $folder = (string) $row['sent_folder'];
                $saved = true;

                if ($folder !== '') {
                    // Sense una còpia vàlida no s'esborra res de Programats
                    $raw = $this->raw_of($uid);
                    if ($raw === '') {
                        continue;
                    }
                    if (!$storage->folder_exists($folder)) {
                        $storage->create_folder($folder, true);
                    }
                    $raw = $this->with_date($raw, (int) $row['sent_at']);
                    $saved = $storage->save_message($folder, $raw, '', false, ['SEEN']);
                }

                if (!$saved) {
                    continue; // es tornarà a provar al proper refresc
                }

                $storage->delete_message($uid, $this->mbox);
                $moved = true;
            }

            $this->queue()->delete($row['id']);
        }

        if ($moved) {
            $this->rc->output->command('plugin.si_send_later_done', ['action' => 'sync']);
        }
    }
}
