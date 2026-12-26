<?php

/**
 * si_send_later — cua de correus programats (compartit entre el plugin i el cron)
 *
 * Taula: si_send_later (es crea sola la primera vegada, com mailtrack)
 *   id, user_id, imap_user, message_id, subject, env_from, recipients (JSON: llista, o
 *   {"to": pendents, "rejected": rebutjats amb 5xx}),
 *   raw (missatge a enviar, sense Bcc), sent_folder, scheduled_at, status,
 *   attempts, error, created_at, sent_at
 *
 * Estats: queued -> sending -> sent (pendent de passar a Enviats) | error
 *
 * Llicència: GPL-3.0-or-later
 */
class si_send_later_queue
{
    public const TABLE = 'si_send_later';

    /** @var rcube_db */
    private $db;

    /** @var rcube_config */
    private $config;

    /** @var bool */
    private static $schema_ok = false;

    public function __construct($db, $config)
    {
        $this->db = $db;
        $this->config = $config;
    }

    public function table()
    {
        return $this->db->table_name(self::TABLE, true);
    }

    /**
     * Crea la taula si no existeix (MySQL/MariaDB, PostgreSQL i SQLite)
     */
    public function ensure_schema()
    {
        if (self::$schema_ok) {
            return true;
        }

        $t = $this->table();
        $cols = ' user_id INTEGER NOT NULL,'
            . " imap_user VARCHAR(255) NOT NULL DEFAULT '',"
            . " message_id VARCHAR(255) NOT NULL DEFAULT '',"
            . " subject VARCHAR(255) NOT NULL DEFAULT '',"
            . " env_from VARCHAR(255) NOT NULL DEFAULT '',"
            . ' recipients TEXT NOT NULL,'
            . ' raw %RAW% NULL,'
            . " sent_folder VARCHAR(255) NOT NULL DEFAULT '',"
            . ' scheduled_at INTEGER NOT NULL,'
            . " status VARCHAR(16) NOT NULL DEFAULT 'queued',"
            . ' attempts INTEGER NOT NULL DEFAULT 0,'
            . ' error VARCHAR(1000) NULL,'
            . ' notified INTEGER NOT NULL DEFAULT 0,'
            . ' created_at INTEGER NOT NULL,'
            . ' sent_at INTEGER NULL';

        $ok = true;

        switch ($this->db->db_provider) {
            case 'mysql':
                $ok = $this->db->query("CREATE TABLE IF NOT EXISTS {$t} ("
                    . ' id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,'
                    . str_replace('%RAW%', 'LONGTEXT', $cols) . ','
                    . ' KEY si_send_later_due (status, scheduled_at),'
                    . ' KEY si_send_later_user (user_id, imap_user(191)),'
                    . ' KEY si_send_later_msgid (message_id(191))'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                break;

            case 'postgres':
            case 'sqlite':
                $id = $this->db->db_provider == 'postgres'
                    ? 'id SERIAL PRIMARY KEY,'
                    : 'id INTEGER PRIMARY KEY AUTOINCREMENT,';
                $ok = $this->db->query("CREATE TABLE IF NOT EXISTS {$t} ({$id}" . str_replace('%RAW%', 'TEXT', $cols) . ')')
                    && $this->db->query("CREATE INDEX IF NOT EXISTS si_send_later_due ON {$t} (status, scheduled_at)")
                    && $this->db->query("CREATE INDEX IF NOT EXISTS si_send_later_user ON {$t} (user_id, imap_user)")
                    && $this->db->query("CREATE INDEX IF NOT EXISTS si_send_later_msgid ON {$t} (message_id)");
                break;

            default:
                // Altres motors: cal crear la taula a mà (vegeu el README)
                break;
        }

        self::$schema_ok = $ok && !$this->db->is_error();

        return self::$schema_ok;
    }

    public function add($data)
    {
        $this->ensure_schema();

        $this->db->query(
            "INSERT INTO {$this->table()} (user_id, imap_user, message_id, subject, env_from, recipients,"
            . ' raw, sent_folder, scheduled_at, status, attempts, notified, created_at)'
            . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'queued', 0, 0, ?)",
            (int) $data['user_id'],
            (string) $data['imap_user'],
            mb_substr((string) $data['message_id'], 0, 255),
            mb_substr((string) $data['subject'], 0, 255),
            mb_substr((string) $data['env_from'], 0, 255),
            json_encode(array_values($data['recipients'])),
            (string) $data['raw'],
            mb_substr((string) $data['sent_folder'], 0, 255),
            (int) $data['scheduled_at'],
            time()
        );

        return $this->db->affected_rows() > 0 ? $this->db->insert_id(self::TABLE) : false;
    }

    /**
     * Registre d'un missatge de l'usuari (per Message-ID)
     */
    public function find($user_id, $imap_user, $message_id)
    {
        if (!$this->ensure_schema() || $message_id === '') {
            return null;
        }

        $res = $this->db->query(
            "SELECT id, message_id, subject, scheduled_at, status, error, sent_at FROM {$this->table()}"
            . ' WHERE user_id = ? AND imap_user = ? AND message_id = ? ORDER BY id DESC',
            (int) $user_id, (string) $imap_user, (string) $message_id
        );

        $row = $this->db->fetch_assoc($res);

        return $row ?: null;
    }

    /**
     * Treu un missatge de la cua si encara no s'ha enviat. Retorna true si s'ha pogut aturar.
     */
    public function cancel($user_id, $imap_user, $message_id)
    {
        if (!$this->ensure_schema()) {
            return false;
        }

        $this->db->query(
            "DELETE FROM {$this->table()} WHERE user_id = ? AND imap_user = ? AND message_id = ?"
            . " AND status IN ('queued', 'error')",
            (int) $user_id, (string) $imap_user, (string) $message_id
        );

        return $this->db->affected_rows() > 0;
    }

    /**
     * Canvia l'hora d'enviament (també torna a posar a la cua un missatge amb error)
     */
    public function reschedule($user_id, $imap_user, $message_id, $ts)
    {
        if (!$this->ensure_schema()) {
            return false;
        }

        $this->db->query(
            "UPDATE {$this->table()} SET scheduled_at = ?, status = 'queued', attempts = 0, error = NULL, notified = 0"
            . " WHERE user_id = ? AND imap_user = ? AND message_id = ? AND status IN ('queued', 'error')",
            (int) $ts, (int) $user_id, (string) $imap_user, (string) $message_id
        );

        return $this->db->affected_rows() > 0;
    }

    /**
     * Missatges ja enviats o amb error d'un compte (per fer-ne el seguiment en sessió)
     */
    public function done_for($user_id, $imap_user)
    {
        if (!$this->ensure_schema()) {
            return [];
        }

        $res = $this->db->query(
            "SELECT id, message_id, subject, sent_folder, status, error, notified, sent_at FROM {$this->table()}"
            . " WHERE user_id = ? AND imap_user = ? AND (status = 'sent' OR (status = 'error' AND notified = 0))",
            (int) $user_id, (string) $imap_user
        );

        $rows = [];
        while ($row = $this->db->fetch_assoc($res)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Pendents d'enviar d'un compte creats abans de $before (per comprovar que encara són a Programats)
     */
    public function queued_for($user_id, $imap_user, $before)
    {
        if (!$this->ensure_schema()) {
            return [];
        }

        $res = $this->db->query(
            "SELECT id, message_id, subject FROM {$this->table()}"
            . " WHERE user_id = ? AND imap_user = ? AND status = 'queued' AND created_at < ?",
            (int) $user_id, (string) $imap_user, (int) $before
        );

        $rows = [];
        while ($row = $this->db->fetch_assoc($res)) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function delete($id)
    {
        $this->db->query("DELETE FROM {$this->table()} WHERE id = ?", (int) $id);
    }

    public function mark_notified($id)
    {
        $this->db->query("UPDATE {$this->table()} SET notified = 1 WHERE id = ?", (int) $id);
    }

    /* ---------------------------------------------------------------------
     * Cron: enviament dels missatges vençuts
     * ------------------------------------------------------------------- */

    /**
     * Envia els missatges que ja toquen. Retorna [enviats, errors].
     *
     * @param callable|null $log function(string $line)
     */
    public function send_due($log = null)
    {
        $log = $log ?: static function ($line) {};

        if (!$this->ensure_schema()) {
            $log('No es pot crear o llegir la taula ' . self::TABLE);
            return [0, 0];
        }

        $now = time();
        $batch = max(1, (int) $this->config->get('si_send_later_batch', 50));
        $retries = max(0, (int) $this->config->get('si_send_later_retries', 3));
        $retry_wait = max(60, (int) $this->config->get('si_send_later_retry_wait', 300));
        $t = $this->table();

        // Missatges que van quedar a mig enviar (cron interromput): es tornen a la cua passats 10 minuts
        $this->db->query("UPDATE {$t} SET status = 'queued' WHERE status = 'sending' AND scheduled_at < ?", $now - 600);

        $res = $this->db->limitquery(
            "SELECT id FROM {$t} WHERE status = 'queued' AND scheduled_at <= ? ORDER BY scheduled_at",
            0, $batch, $now
        );

        $ids = [];
        while ($row = $this->db->fetch_assoc($res)) {
            $ids[] = (int) $row['id'];
        }

        $sent = $failed = 0;

        foreach ($ids as $id) {
            // Reserva atòmica: si un altre cron ja l'ha agafat, no fa res
            $this->db->query("UPDATE {$t} SET status = 'sending' WHERE id = ? AND status = 'queued'", $id);
            if ($this->db->affected_rows() < 1) {
                continue;
            }

            $row = $this->db->fetch_assoc($this->db->query("SELECT * FROM {$t} WHERE id = ?", $id));
            if (!$row) {
                continue;
            }

            [$rcpts, $rejected] = self::decode_recipients($row['recipients']);
            $raw = self::set_date_header((string) $row['raw'], time());

            if (empty($rcpts)) {
                $res = self::result([], [], [], 'Sense destinataris');
            } elseif ($raw === '') {
                $res = self::result([], [], [], 'Missatge buit');
            } else {
                $res = $this->transmit($row['env_from'], $rcpts, $raw);
            }

            // Rebutjos definitius (5xx) d'aquest intent: no es tornen a provar
            $rejected = array_values(array_unique(array_merge($rejected, array_keys($res['perm']))));
            $pending = array_keys($res['temp']);
            $error = $res['error'];

            if ($error === null && empty($pending) && empty($rejected)) {
                $ts = time();
                $this->db->query(
                    "UPDATE {$t} SET status = 'sent', sent_at = ?, raw = NULL, error = NULL WHERE id = ?",
                    $ts, $id
                );
                $this->touch_mailtrack($row, $ts);
                $sent++;
                $log(sprintf('#%d enviat (%s) a %s', $id, $row['message_id'], implode(', ', $rcpts)));
            } else {
                if (!empty($res['delivered'])) {
                    // Els que ja l'han acceptat no el tornaran a rebre
                    $log(sprintf('#%d lliurat a %s', $id, implode(', ', $res['delivered'])));
                }
                $error = $error ?? (!empty($rejected)
                    ? 'Rebutjat definitivament (5xx) per ' . implode(', ', $rejected)
                    : 'Error desconegut');
                $attempts = (int) $row['attempts'] + 1;

                if (!empty($pending) && $attempts <= $retries) {
                    // Errors temporals (4xx, connexió): es reintenta només als que falten
                    $this->db->query(
                        "UPDATE {$t} SET status = 'queued', attempts = ?, error = ?, scheduled_at = ?, recipients = ? WHERE id = ?",
                        $attempts, mb_substr($error, 0, 1000), time() + $retry_wait,
                        self::encode_recipients($pending, $rejected), $id
                    );
                    $log(sprintf('#%d error (intent %d, es reintentarà a %s): %s', $id, $attempts, implode(', ', $pending), $error));
                } else {
                    // Rebuig definitiu (5xx) o reintents esgotats: error a la primera, avís a l'usuari.
                    // Si el torna a programar, només s'envia als que no l'han rebut.
                    $this->db->query(
                        "UPDATE {$t} SET status = 'error', attempts = ?, error = ?, notified = 0, recipients = ? WHERE id = ?",
                        $attempts, mb_substr($error, 0, 1000),
                        self::encode_recipients(array_values(array_unique(array_merge($pending, $rejected))), []), $id
                    );
                    $log(sprintf('#%d error definitiu%s: %s', $id, empty($pending) && !empty($rejected) ? ' (rebuig 5xx, sense reintents)' : '', $error));
                }
                $failed++;
            }
        }

        // Neteja: registres ja enviats que fa més de N dies que no s'han passat a Enviats
        $keep = (int) $this->config->get('si_send_later_keep_days', 60);
        if ($keep > 0) {
            $this->db->query("DELETE FROM {$t} WHERE status = 'sent' AND sent_at < ?", $now - $keep * 86400);
        }

        return [$sent, $failed];
    }

    /**
     * Lliura el missatge. Retorna self::result(): destinataris lliurats, rebutjats per sempre (5xx),
     * temporals (4xx o connexió) i el text de l'error (null si cap).
     */
    private function transmit($from, $rcpts, $raw)
    {
        $transport = $this->config->get('si_send_later_transport', 'sendmail');

        if ($transport === 'smtp') {
            return $this->transmit_smtp($from, $rcpts, $raw);
        }

        // sendmail no diu res per destinatari: tot bé o tot temporal (com fins ara)
        $error = $this->transmit_sendmail($from, $rcpts, $raw);

        return $error === null
            ? self::result($rcpts, [], [], null)
            : self::result([], [], array_fill_keys($rcpts, $error), $error);
    }

    public static function result($delivered, $perm, $temp, $error)
    {
        return ['delivered' => array_values($delivered), 'perm' => $perm, 'temp' => $temp, 'error' => $error];
    }

    /**
     * Destinataris pendents i rebutjats per sempre. Format antic: una llista JSON; nou:
     * {"to": [...], "rejected": [...]}
     */
    public static function decode_recipients($json)
    {
        $data = json_decode((string) $json, true);

        if (is_array($data) && isset($data['to'])) {
            return [array_values((array) $data['to']), array_values((array) ($data['rejected'] ?? []))];
        }

        return [is_array($data) ? array_values($data) : [], []];
    }

    public static function encode_recipients($to, $rejected)
    {
        return empty($rejected)
            ? json_encode(array_values($to))
            : json_encode(['to' => array_values($to), 'rejected' => array_values($rejected)]);
    }

    /**
     * Enviament local, com les altres aplicacions del servidor (sense usuari ni contrasenya) [D-018]
     */
    private function transmit_sendmail($from, $rcpts, $raw)
    {
        // Amb disable_functions (p. ex. la tasca de cron amb -d disable_functions=...proc_open...)
        // proc_open no existeix: cridar-lo seria un error fatal que aturaria tota la cua
        foreach (['proc_open', 'escapeshellarg'] as $fn) {
            if (!function_exists($fn)) {
                return $fn . "() està desactivat (disable_functions) i no es pot executar sendmail."
                    . " Feu servir el transport SMTP: \$config['si_send_later_transport'] = 'smtp';"
                    . ' a plugins/si_send_later/config.inc.php (vegeu el README).';
            }
        }

        $cmd = trim((string) $this->config->get('si_send_later_sendmail', '/usr/sbin/sendmail -i'));
        if ($cmd === '') {
            return 'si_send_later_sendmail buit';
        }

        if ($from !== '') {
            $cmd .= ' -f ' . escapeshellarg($from);
        }
        $cmd .= ' --';
        foreach ($rcpts as $r) {
            $cmd .= ' ' . escapeshellarg($r);
        }

        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return 'No es pot executar sendmail';
        }

        // sendmail espera finals de línia locals (LF)
        fwrite($pipes[0], str_replace("\r\n", "\n", $raw));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return $code === 0 ? null : trim('sendmail ha retornat ' . $code . ': ' . $out);
    }

    /**
     * Enviament per SMTP sense autenticar (p. ex. localhost:25). La conversa es fa aquí (Net_SMTP,
     * la mateixa biblioteca que Roundcube) per saber què respon el servidor a cada destinatari:
     * 2xx lliurat, 5xx rebuig definitiu (no es reintenta), 4xx o error de connexió, temporal.
     */
    private function transmit_smtp($from, $rcpts, $raw)
    {
        // Els rebutjos són respostes esperades (ja queden al registre si_send_later): sense això, el
        // gestor d'errors PEAR de Roundcube n'anotaria cadascun a errors.log
        PEAR::pushErrorHandling(PEAR_ERROR_RETURN);
        try {
            return $this->smtp_conversation($from, $rcpts, $raw);
        } finally {
            PEAR::popErrorHandling();
        }
    }

    private function smtp_conversation($from, $rcpts, $raw)
    {
        $host = (string) $this->config->get('si_send_later_smtp_host', 'localhost:25');
        $all_temp = static function ($msg) use ($rcpts) {
            return self::result([], [], array_fill_keys($rcpts, $msg), $msg);
        };

        [$smtp_host, $scheme, $smtp_port] = rcube_utils::parse_host_uri($host, 25, 465);
        if ($scheme === 'ssl') {
            $smtp_host = "ssl://{$smtp_host}";
        }
        $options = $this->config->get('smtp_conn_options');
        rcube_utils::parse_socket_options($options, $smtp_host);

        $helo = (string) ($this->config->get('smtp_helo_host') ?: (gethostname() ?: 'localhost'));
        if (!preg_match('/^[a-zA-Z0-9.:-]+$/', $helo)) {
            $helo = 'localhost';
        }

        $smtp = new Net_SMTP(rcube_utils::idn_to_ascii($smtp_host), $smtp_port, $helo, false, 0, $options);
        $res = $smtp->connect((int) $this->config->get('smtp_timeout', 0) ?: null);
        if ($res instanceof PEAR_Error) {
            return $all_temp('SMTP: no es pot connectar a ' . $host . ': ' . $res->getMessage());
        }

        if ($scheme === 'tls') {
            $res = $smtp->starttls();
            if ($res !== true) {
                $smtp->disconnect();
                return $all_temp('SMTP: STARTTLS ha fallat a ' . $host);
            }
        }

        $code = static function () use ($smtp) {
            $r = $smtp->getResponse();
            return [(int) ($r[0] ?? 0), trim((string) ($r[1] ?? ''))];
        };

        // Remitent
        if ($smtp->mailFrom($from) instanceof PEAR_Error) {
            [$c, $msg] = $code();
            $smtp->disconnect();
            $text = sprintf('SMTP MAIL FROM <%s>: %d %s', $from, $c, $msg);
            return $c >= 500 && $c < 600
                ? self::result([], array_fill_keys($rcpts, $text), [], $text)
                : $all_temp($text);
        }

        // Destinataris, un per un
        $accepted = $perm = $temp = [];
        foreach ($rcpts as $rcpt) {
            if ($smtp->rcptTo($rcpt) instanceof PEAR_Error) {
                [$c, $msg] = $code();
                $text = sprintf('SMTP RCPT TO <%s>: %d %s', $rcpt, $c, $msg);
                if ($c >= 500 && $c < 600) {
                    $perm[$rcpt] = $text;
                } else {
                    $temp[$rcpt] = $text;
                }
            } else {
                $accepted[] = $rcpt;
            }
        }

        $errors = array_merge(array_values($perm), array_values($temp));

        if (!empty($accepted)) {
            [$headers, $body] = self::split_message($raw);
            if ($smtp->data($body, $headers) instanceof PEAR_Error) {
                [$c, $msg] = $code();
                $text = sprintf('SMTP DATA: %d %s', $c, $msg);
                $errors[] = $text;
                foreach ($accepted as $rcpt) {
                    if ($c >= 500 && $c < 600) {
                        $perm[$rcpt] = $text;
                    } else {
                        $temp[$rcpt] = $text;
                    }
                }
                $accepted = [];
            }
        }

        $smtp->disconnect();

        return self::result($accepted, $perm, $temp, $errors ? implode('; ', $errors) : null);
    }

    /**
     * Si el plugin mailtrack és present, l'hora d'enviament passa a ser la real
     */
    private function touch_mailtrack($row, $ts)
    {
        try {
            $tables = $this->db->list_tables();
            $mt = $this->db->table_name('mailtrack_sent');
            if (in_array($mt, $tables)) {
                $this->db->query(
                    'UPDATE ' . $this->db->table_name('mailtrack_sent', true)
                    . ' SET sent_at = ? WHERE user_id = ? AND message_id = ?',
                    $ts, (int) $row['user_id'], (string) $row['message_id']
                );
            }
        } catch (\Throwable $e) {
            // Opcional: no ha d'impedir l'enviament
        }
    }

    /* ---------------------------------------------------------------------
     * Utilitats de missatge
     * ------------------------------------------------------------------- */

    public static function split_message($raw)
    {
        $parts = preg_split("/\r?\n\r?\n/", $raw, 2);

        return [$parts[0] . "\r\n", $parts[1] ?? ''];
    }

    /**
     * Substitueix la capçalera Date (o l'afegeix) amb l'hora indicada
     */
    public static function set_date_header($raw, $ts, $date = null)
    {
        if ($raw === '') {
            return $raw;
        }

        [$headers, $body] = preg_split("/(\r?\n){2}/", $raw, 2) + [1 => ''];
        $nl = strpos($raw, "\r\n") !== false ? "\r\n" : "\n";
        $date = $date ?: date('r', $ts);

        // Capçalera Date (amb possibles línies de continuació)
        $headers = preg_replace('/^Date:[^\r\n]*(\r?\n[ \t][^\r\n]*)*/mi', 'Date: ' . $date, $headers, 1, $count);
        if (!$count) {
            $headers = 'Date: ' . $date . $nl . $headers;
        }

        return $headers . $nl . $nl . $body;
    }
}
