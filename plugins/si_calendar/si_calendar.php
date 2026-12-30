<?php

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/lib/si_calendar_client.php';
require_once __DIR__ . '/lib/si_calendar_store.php';
require_once __DIR__ . '/lib/si_calendar_ical.php';

/**
 * si_calendar — calendari CalDAV per a Roundcube (siOutlook) [D-030]
 *
 * - Secció "Calendari" (vistes dia/setmana/mes) amb els calendaris propis i compartits de l'usuari.
 * - Cada usuari configura a Configuració > Calendari el servidor (només https i dels permesos per
 *   l'administrador), l'usuari i la contrasenya CalDAV (xifrada) i la finestra de memòria cau.
 * - Sense cron: es sincronitza en obrir el calendari, en canviar de vista i amb el refresc de Roundcube,
 *   només si el calendari ha canviat (getctag) i com a molt cada si_calendar_check_interval segons.
 * - Crear, modificar i esborrar esdeveniments simples, amb protecció contra canvis fets en un altre
 *   dispositiu (If-Match). Les repeticions es mostren però no s'editen en aquesta versió.
 *
 * Llicència: GPL-3.0-or-later
 */
class si_calendar extends rcube_plugin
{
    public $task = '?(?!login|logout).*';

    /** @var rcmail */
    private $rc;

    /** @var si_calendar_store|null */
    private $store;

    public function init()
    {
        $this->rc = rcmail::get_instance();
        $this->load_config('config.inc.php.dist');
        $this->load_config();

        $this->register_task('calendar');

        $this->add_hook('startup', [$this, 'startup']);
        $this->add_hook('preferences_sections_list', [$this, 'preferences_sections']);
        $this->add_hook('preferences_list', [$this, 'preferences_list']);
        $this->add_hook('preferences_save', [$this, 'preferences_save']);

        if ($this->rc->task == 'calendar') {
            $this->register_action('index', [$this, 'action_index']);
            $this->register_action('events', [$this, 'action_events']);
            $this->register_action('save', [$this, 'action_save']);
            $this->register_action('delete', [$this, 'action_delete']);
            $this->register_action('calendars', [$this, 'action_calendars']);
        }
    }

    public function startup($args)
    {
        if (!$this->rc->output->framed && $this->rc->output->type == 'html') {
            $this->add_texts('localization/', false);
            $this->add_button([
                'command' => 'calendar',
                'class' => 'button-calendar si-calendar',
                'classsel' => 'button-calendar si-calendar button-selected',
                'innerclass' => 'button-inner',
                'label' => 'si_calendar.calendar',
                'type' => 'link',
            ], 'taskbar');
            $this->include_script('si_calendar_task.js');
        }
        $this->include_stylesheet($this->local_skin_path() . '/si_calendar.css');

        return $args;
    }

    private function store()
    {
        if (!$this->store) {
            $this->store = new si_calendar_store($this->rc->get_dbh());
        }
        return $this->store;
    }

    /* ---------------------------------------------------------------------
     * Configuració de l'usuari
     * ------------------------------------------------------------------- */

    private function settings()
    {
        $p = $this->rc->user->get_prefs();
        $pass = '';
        if (!empty($p['si_calendar_pass'])) {
            $pass = (string) $this->rc->decrypt($p['si_calendar_pass']);
        }
        return [
            'url' => (string) ($p['si_calendar_url'] ?? $this->rc->config->get('si_calendar_default_url', '')),
            'user' => (string) ($p['si_calendar_user'] ?? ''),
            'pass' => $pass,
            'past' => $this->months($p['si_calendar_past'] ?? null, (int) $this->rc->config->get('si_calendar_window_past', 3)),
            'future' => $this->months($p['si_calendar_future'] ?? null, (int) $this->rc->config->get('si_calendar_window_future', 12)),
        ];
    }

    private function months($v, $default)
    {
        $v = $v === null || $v === '' ? $default : (int) $v;
        return max(1, min(60, $v));
    }

    private function configured()
    {
        $s = $this->settings();
        return $s['url'] !== '' && $s['user'] !== '' && $s['pass'] !== '';
    }

    /**
     * URL permesa: https i servidor (nom o nom:port) a si_calendar_allowed_hosts, o el de la URL per
     * defecte de l'administrador. Retorna la URL normalitzada o null.
     */
    public function check_url($url)
    {
        $url = trim((string) $url);
        $p = parse_url($url);
        if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }
        $host = strtolower($p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '');

        $allowed = array_map('strtolower', (array) $this->rc->config->get('si_calendar_allowed_hosts', []));
        $default = (string) $this->rc->config->get('si_calendar_default_url', '');
        if ($default !== '' && ($d = parse_url($default)) && !empty($d['host'])) {
            $allowed[] = strtolower($d['host']) . (isset($d['port']) ? ':' . (int) $d['port'] : '');
        }

        if (!in_array($host, $allowed, true)) {
            return null;
        }
        return 'https://' . $host . (isset($p['path']) && $p['path'] !== '' ? $p['path'] : '/');
    }

    private function client($s = null)
    {
        $s = $s ?: $this->settings();
        $url = $this->check_url($s['url']);
        if ($url === null) {
            throw new si_calendar_exception($this->gettext('errorurl'));
        }
        return new si_calendar_client($url, $s['user'], $s['pass'], [
            'timeout' => (int) $this->rc->config->get('si_calendar_timeout', 15),
            'ca_file' => (string) $this->rc->config->get('si_calendar_ca_file', ''),
        ]);
    }

    public function preferences_sections($args)
    {
        $this->add_texts('localization/');
        $args['list']['si_calendar'] = ['id' => 'si_calendar', 'section' => $this->gettext('calendar')];
        return $args;
    }

    public function preferences_list($args)
    {
        if ($args['section'] != 'si_calendar') {
            return $args;
        }
        $this->add_texts('localization/');
        $s = $this->settings();
        $dont = (array) $this->rc->config->get('dont_override', []);
        $opts = [];

        if (!in_array('si_calendar_url', $dont)) {
            $in = new html_inputfield(['name' => '_si_calendar_url', 'id' => 'si_calendar_url', 'size' => 50,
                'placeholder' => 'https://', 'autocomplete' => 'off']);
            $opts['url'] = ['title' => html::label('si_calendar_url', rcube::Q($this->gettext('serverurl'))),
                'content' => $in->show($s['url']) . html::div('hint', rcube::Q($this->gettext('serverurlhint')))];
        }
        $in = new html_inputfield(['name' => '_si_calendar_user', 'id' => 'si_calendar_user', 'size' => 30, 'autocomplete' => 'off']);
        $opts['user'] = ['title' => html::label('si_calendar_user', rcube::Q($this->gettext('username'))), 'content' => $in->show($s['user'])];
        $in = new html_passwordfield(['name' => '_si_calendar_pass', 'id' => 'si_calendar_pass', 'size' => 30, 'autocomplete' => 'new-password',
            'placeholder' => $s['pass'] !== '' ? $this->gettext('passwordkeep') : '']);
        $opts['pass'] = ['title' => html::label('si_calendar_pass', rcube::Q($this->gettext('password'))), 'content' => $in->show('')];

        $args['blocks']['account'] = ['name' => rcube::Q($this->gettext('account')), 'options' => $opts];

        $past = new html_select(['name' => '_si_calendar_past', 'id' => 'si_calendar_past']);
        $future = new html_select(['name' => '_si_calendar_future', 'id' => 'si_calendar_future']);
        foreach ([1, 2, 3, 6, 12, 24] as $m) {
            $past->add($this->gettext(['name' => 'nmonths', 'vars' => ['n' => $m]]), $m);
            $future->add($this->gettext(['name' => 'nmonths', 'vars' => ['n' => $m]]), $m);
        }
        $args['blocks']['window'] = ['name' => rcube::Q($this->gettext('window')), 'options' => [
            'past' => ['title' => html::label('si_calendar_past', rcube::Q($this->gettext('windowpast'))), 'content' => $past->show((string) $s['past'])],
            'future' => ['title' => html::label('si_calendar_future', rcube::Q($this->gettext('windowfuture'))), 'content' => $future->show((string) $s['future'])
                . html::div('hint', rcube::Q($this->gettext('windowhint')))],
        ]];

        return $args;
    }

    public function preferences_save($args)
    {
        if ($args['section'] != 'si_calendar') {
            return $args;
        }
        $this->add_texts('localization/');
        $old = $this->settings();
        $dont = (array) $this->rc->config->get('dont_override', []);

        $url = in_array('si_calendar_url', $dont) ? $old['url']
            : trim(rcube_utils::get_input_string('_si_calendar_url', rcube_utils::INPUT_POST));
        $user = trim(rcube_utils::get_input_string('_si_calendar_user', rcube_utils::INPUT_POST));
        $pass = rcube_utils::get_input_string('_si_calendar_pass', rcube_utils::INPUT_POST, true);
        $pass = $pass !== '' ? $pass : $old['pass'];
        $new = ['url' => $url, 'user' => $user, 'pass' => $pass,
            'past' => $this->months(rcube_utils::get_input_string('_si_calendar_past', rcube_utils::INPUT_POST), 3),
            'future' => $this->months(rcube_utils::get_input_string('_si_calendar_future', rcube_utils::INPUT_POST), 12)];

        $args['prefs']['si_calendar_past'] = $new['past'];
        $args['prefs']['si_calendar_future'] = $new['future'];

        // Compte esborrat: es buida tot
        if ($url === '' || $user === '') {
            $args['prefs']['si_calendar_url'] = $url;
            $args['prefs']['si_calendar_user'] = $user;
            $args['prefs']['si_calendar_pass'] = '';
            $this->store()->clear($this->rc->user->ID);
            return $args;
        }

        if ($this->check_url($url) === null) {
            $args['abort'] = true;
            $args['result'] = false;
            $args['message'] = $this->gettext('errorurl');
            return $args;
        }

        $changed = $url !== $old['url'] || $user !== $old['user'] || $pass !== $old['pass'];
        if ($changed) {
            // Es comprova la connexió abans de desar res
            try {
                $found = $this->client($new)->discover();
            } catch (si_calendar_exception $e) {
                $args['abort'] = true;
                $args['result'] = false;
                $args['message'] = $this->gettext('errorconnect') . ' ' . $e->getMessage();
                return $args;
            }
            if ($url !== $old['url'] || $user !== $old['user']) {
                $this->store()->clear($this->rc->user->ID);
            }
            $this->store()->save_calendars($this->rc->user->ID, $found['calendars']);
            $this->rc->output->show_message($this->gettext(['name' => 'connected',
                'vars' => ['n' => count($found['calendars'])]]), 'confirmation');
        }

        $args['prefs']['si_calendar_url'] = $url;
        $args['prefs']['si_calendar_user'] = $user;
        $args['prefs']['si_calendar_pass'] = $this->rc->encrypt($pass);

        return $args;
    }

    /* ---------------------------------------------------------------------
     * Sincronització
     * ------------------------------------------------------------------- */

    /** Finestra de la memòria cau: [inici, fi) en segons */
    private function window()
    {
        $s = $this->settings();
        $tz = new DateTimeZone($this->tz());
        $first = new DateTime('first day of this month 00:00', $tz);
        $from = (clone $first)->modify('-' . $s['past'] . ' months')->getTimestamp();
        $to = (clone $first)->modify('+' . ($s['future'] + 1) . ' months')->getTimestamp();
        return [$from, $to];
    }

    /**
     * Zona horària de l'usuari (nom, p. ex. Europe/Madrid). rcube_config::get_timezone() retorna la
     * diferència en hores, no el nom; el nom és a l'opció 'timezone' (Roundcube la posa al dia amb la del
     * navegador quan val 'auto').
     */
    private function tz()
    {
        $tz = (string) $this->rc->config->get('timezone');
        if ($tz === '' || $tz === 'auto') {
            $tz = (string) ($_SESSION['timezone'] ?? '');
        }
        try {
            new DateTimeZone($tz);
            return $tz;
        } catch (\Throwable $e) {
            return date_default_timezone_get() ?: 'UTC';
        }
    }

    private function ical()
    {
        return new si_calendar_ical($this->tz());
    }

    /**
     * Posa al dia un calendari si toca: si ha passat l'interval i el calendari ha canviat al servidor
     * (getctag) o la finestra s'ha mogut. Retorna false si hi ha hagut un error (es manté la memòria cau).
     */
    private function sync_calendar($client, $cal, $force = false)
    {
        [$from, $to] = $this->window();
        $covered = (int) $cal['synced_from'] <= $from && (int) $cal['synced_to'] >= $to;
        $interval = max(15, (int) $this->rc->config->get('si_calendar_check_interval', 60));

        if (!$force && $covered && time() - (int) $cal['last_checked'] < $interval) {
            return true;
        }

        try {
            $props = $client->calendars($client->url($cal['href']), '0');
            $props = $props[0] ?? null;
            if (!$props) {
                return false;
            }
            if ($covered && $props['ctag'] !== '' && $props['ctag'] === $cal['ctag']) {
                $this->store()->touch($cal['id']);
                return true;
            }

            $remote = $client->query($cal['href'], $from, $to);
            $local = $this->store()->etags($cal['id']);
            $changed = [];
            foreach ($remote as $href => $etag) {
                if (!isset($local[$href]) || $local[$href] !== $etag) {
                    $changed[] = $href;
                }
            }

            $ical = $this->ical();
            if ($changed) {
                foreach ($client->multiget($cal['href'], $changed) as $href => [$etag, $ics]) {
                    try {
                        $this->store()->save_event($cal['id'], $href, $etag, $ical->info($ics), $ics);
                    } catch (\Throwable $e) {
                        rcube::write_log('si_calendar', 'Esdeveniment no vàlid ' . $href . ': ' . $e->getMessage());
                    }
                }
            }
            foreach (array_diff_key($local, $remote) as $href => $etag) {
                $this->store()->delete_event($cal['id'], $href);
            }

            $this->store()->save_calendars($this->rc->user->ID, [['href' => $cal['href'], 'name' => $props['name'],
                'color' => $props['color'] ?: $cal['color'], 'can_write' => $props['can_write']]], true);
            $this->store()->mark_synced($cal['id'], $props['ctag'], $from, $to);
            return true;
        } catch (si_calendar_exception $e) {
            rcube::write_log('si_calendar', 'Sincronització de ' . $cal['href'] . ': ' . $e->getMessage());
            return false;
        }
    }

    /* ---------------------------------------------------------------------
     * Accions
     * ------------------------------------------------------------------- */

    public function action_index()
    {
        $this->add_texts('localization/', true);
        $this->include_script('js/fullcalendar/fullcalendar.min.js');
        $lang = substr((string) $_SESSION['language'], 0, 2);
        if (in_array($lang, ['ca', 'es'])) {
            $this->include_script('js/fullcalendar/locale-' . $lang . '.min.js');
        }
        $this->include_script('si_calendar.js');

        $s = $this->settings();
        $this->rc->output->set_env('si_calendar_configured', $this->configured());
        $this->rc->output->set_env('si_calendar_window', $this->window());
        $this->rc->output->set_env('si_calendar_lang', in_array($lang, ['ca', 'es']) ? $lang : 'en');
        $this->rc->output->set_env('si_calendar_calendars', $this->calendars_env());
        $this->rc->output->set_pagetitle($this->gettext('calendar'));
        $this->rc->output->send('si_calendar.calendar');
    }

    /**
     * Color del calendari [D-031]: el que hagi triat l'usuari (només es desa a Roundcube); si no, el del
     * servidor; si el servidor no n'informa (p. ex. Synology), un de la paleta a partir de l'adreça del
     * calendari: cada calendari té un color diferent i sempre el mateix.
     */
    private function color($cal)
    {
        if (!empty($cal['user_color'])) {
            return $cal['user_color'];
        }
        if (!empty($cal['color'])) {
            return $cal['color'];
        }
        $palette = ['#0f6cbd', '#c25400', '#107c10', '#8764b8', '#038387', '#c239b3', '#986f0b', '#d13438'];
        return $palette[crc32((string) $cal['href']) % count($palette)];
    }

    private function calendars_env()
    {
        $out = [];
        foreach ($this->store()->calendars($this->rc->user->ID) as $c) {
            $out[] = ['id' => (int) $c['id'], 'name' => $c['name'], 'color' => $this->color($c),
                'can_write' => (bool) $c['can_write'], 'shared' => (bool) $c['shared'], 'manual' => (bool) $c['manual'],
                'visible' => (bool) $c['visible'], 'custom_color' => !empty($c['user_color'])];
        }
        return $out;
    }

    /** Esdeveniments d'un interval (AJAX): sincronitza el que calgui i respon des de la memòria cau */
    public function action_events()
    {
        $this->add_texts('localization/');
        $from = (int) rcube_utils::get_input_string('_start', rcube_utils::INPUT_GET);
        $to = (int) rcube_utils::get_input_string('_end', rcube_utils::INPUT_GET);
        $force = !empty($_GET['_force']);
        $reqid = preg_replace('/[^0-9a-z]/i', '', (string) rcube_utils::get_input_string('_req', rcube_utils::INPUT_GET));

        if ($to <= $from || $to - $from > 400 * 86400 || !$this->configured()) {
            $this->rc->output->command('plugin.si_calendar_events', ['req' => $reqid, 'events' => [], 'calendars' => $this->calendars_env()]);
            $this->rc->output->send();
        }

        $cals = array_filter($this->store()->calendars($this->rc->user->ID), static function ($c) { return (bool) $c['visible']; });
        $errors = 0;
        $client = null;
        try {
            $client = $this->client();
        } catch (si_calendar_exception $e) {
            $errors++;
        }

        [$wfrom, $wto] = $this->window();
        $inside = $from >= $wfrom && $to <= $wto;
        $started = microtime(true);
        $ical = $this->ical();
        $events = [];

        foreach ($cals as $cal) {
            if ($inside) {
                // Dins la finestra: es posa al dia (si toca) i es llegeix de la memòria cau
                if ($client && microtime(true) - $started < 10 && !$this->sync_calendar($client, $cal, $force)) {
                    $errors++;
                }
                $cal = $this->store()->calendar($this->rc->user->ID, $cal['id']) ?: $cal;
                $rows = $this->store()->events_in([$cal['id']], $from, $to);
            } else {
                // Fora de la finestra: directament del servidor, sense desar-ho
                $rows = [];
                try {
                    if ($client) {
                        foreach ($client->query($cal['href'], $from, $to, true) as $href => [$etag, $ics]) {
                            $rows[] = ['href' => $href, 'etag' => $etag, 'ics' => $ics, 'recurring' => null];
                        }
                    }
                } catch (si_calendar_exception $e) {
                    $errors++;
                }
            }

            foreach ($rows as $row) {
                try {
                    $repeat = $ical->recurrence($row['ics']);
                    $row['repeat'] = $repeat;
                    foreach ($ical->occurrences($row['ics'], $from, $to) as [$s, $e, $allday, $rid, $title, $loc, $desc]) {
                        $recurring = $rid !== null;
                        $events[] = $this->event_json($cal, $row, $s, $e, $allday, $recurring, $rid, $title, $loc, $desc);
                    }
                } catch (\Throwable $ex) {
                    // esdeveniment que no es pot llegir: s'omet
                }
            }
        }

        $this->rc->output->command('plugin.si_calendar_events', [
            'req' => $reqid, 'events' => $events, 'calendars' => $this->calendars_env(), 'errors' => $errors,
        ]);
        $this->rc->output->send();
    }

    private function event_json($cal, $row, $s, $e, $allday, $recurring, $rid, $title, $loc = '', $desc = '')
    {
        $tz = new DateTimeZone($this->tz());
        $fmt = static function ($ts, $allday) use ($tz) {
            $d = new DateTime('@' . $ts);
            $d->setTimezone($tz);
            return $allday ? $d->format('Y-m-d') : $d->format('c');
        };
        $f = ['location' => '', 'description' => '', 'organizer' => ''];
        try {
            $f = $this->ical()->fields($row['ics']) + $f;
        } catch (\Throwable $ex) {
        }
        return [
            'id' => $cal['id'] . ':' . rtrim(strtr(base64_encode($row['href']), '+/', '-_'), '=') . ($rid !== null ? ':' . $rid : ''),
            'title' => $title !== '' ? $title : $this->gettext('notitle'),
            'start' => $fmt($s, $allday),
            'end' => $fmt($e, $allday),
            'allDay' => (bool) $allday,
            'backgroundColor' => $this->color($cal),
            'borderColor' => $this->color($cal),
            'editable' => (bool) $cal['can_write'],
            'extendedProps' => [
                'calendar' => (int) $cal['id'],
                'href' => $row['href'],
                'recurring' => $recurring,
                'rid' => $rid,
                'repeat' => $row['repeat'] ?? null,
                'can_write' => (bool) $cal['can_write'],
                'location' => $recurring ? $loc : $f['location'],
                'description' => $recurring ? $desc : $f['description'],
                'organizer' => $f['organizer'],
            ],
        ];
    }

    /** Crear o modificar (AJAX) */
    public function action_save()
    {
        $this->add_texts('localization/');
        $cal_id = (int) rcube_utils::get_input_string('_calendar', rcube_utils::INPUT_POST);
        $href = (string) rcube_utils::get_input_string('_href', rcube_utils::INPUT_POST);
        $from_cal = (int) rcube_utils::get_input_string('_from_calendar', rcube_utils::INPUT_POST);
        $allday = !empty($_POST['_allday']);
        $f = [
            'summary' => trim(rcube_utils::get_input_string('_summary', rcube_utils::INPUT_POST, true)),
            'location' => trim(rcube_utils::get_input_string('_location', rcube_utils::INPUT_POST, true)),
            'description' => trim(rcube_utils::get_input_string('_description', rcube_utils::INPUT_POST, true)),
            'allday' => $allday,
            'start' => $allday ? rcube_utils::get_input_string('_start', rcube_utils::INPUT_POST)
                : (int) rcube_utils::get_input_string('_start', rcube_utils::INPUT_POST),
            'end' => $allday ? rcube_utils::get_input_string('_end', rcube_utils::INPUT_POST)
                : (int) rcube_utils::get_input_string('_end', rcube_utils::INPUT_POST),
        ];

        $scope = (string) rcube_utils::get_input_string('_scope', rcube_utils::INPUT_POST);
        $scope = in_array($scope, ['this', 'future', 'all'], true) ? $scope : 'all';
        $rid = rcube_utils::get_input_string('_rid', rcube_utils::INPUT_POST);
        $rid = $rid !== '' && $rid !== null ? (int) $rid : null;
        $f['repeat'] = $this->repeat_input();

        $cal = $this->store()->calendar($this->rc->user->ID, $cal_id);
        if (!$cal || !$cal['can_write']) {
            $this->fail('errorreadonly');
        }
        if ($f['summary'] === '') {
            $f['summary'] = $this->gettext('notitle');
        }

        try {
            $client = $this->client();
            $ical = $this->ical();
            $old = null;
            $old_cal = $from_cal ? $this->store()->calendar($this->rc->user->ID, $from_cal) : $cal;

            if ($href !== '') {
                $old = $old_cal ? $this->store()->event($old_cal['id'], $href) : null;
                if (!$old) {
                    $this->fail('errornotfound');
                }
                if ($old_cal['id'] != $cal['id'] && !$old_cal['can_write']) {
                    $this->fail('errorreadonly');
                }
            }

            $recurring = $old && $old['recurring'];
            $scope = $recurring ? $scope : 'all';
            if (!$recurring && $f['repeat'] === 'custom') {
                $f['repeat'] = 'none';
            }

            if (!$old) {
                // Nou
                $r = $ical->build($f);
                $this->put_new($client, $cal, $r['ics']);
            } elseif ($old_cal['id'] == $cal['id']) {
                // Mateix calendari
                $r = $ical->build($f, $old['ics'], $scope, $rid);
                $this->put_existing($client, $cal, $href, $r['ics'], $old['etag']);
                if ($r['split']) {
                    $this->put_new($client, $cal, $r['split']);
                }
            } elseif ($scope === 'this') {
                // Una ocurrència a un altre calendari: hi passa com a esdeveniment sol i es treu de la sèrie
                $f['repeat'] = 'none';
                $r = $ical->build($f);
                $this->put_new($client, $cal, $r['ics']);
                $this->put_existing($client, $old_cal, $href, $ical->delete_occurrence($old['ics'], 'this', $rid), $old['etag']);
            } else {
                $r = $ical->build($f, $old['ics'], $scope, $rid);
                if ($r['split']) {
                    // Aquest i els següents a un altre calendari: la sèrie nova hi va i la vella s'acaba abans
                    $this->put_new($client, $cal, $r['split']);
                    $this->put_existing($client, $old_cal, $href, $r['ics'], $old['etag']);
                } else {
                    // Tot l'esdeveniment a un altre calendari: es crea al nou i després s'esborra de l'antic
                    $this->put_new($client, $cal, $r['ics']);
                    $client->delete($href, $old['etag']);
                    $this->store()->delete_event($old_cal['id'], $href);
                }
            }
        } catch (si_calendar_exception $e) {
            $this->conflict_or_fail($e, $cal);
        }

        $this->rc->output->show_message($this->gettext('saved'), 'confirmation');
        $this->rc->output->command('plugin.si_calendar_changed', ['calendar' => $cal['id']]);
        $this->rc->output->send();
    }

    /**
     * Repetició del formulari: model (array), 'none' (no es repeteix) o 'custom' (es manté la que hi ha,
     * p. ex. una regla d'un altre dispositiu o una edició des de la fitxa sense tocar la repetició)
     */
    private function repeat_input()
    {
        $raw = (string) rcube_utils::get_input_string('_repeat', rcube_utils::INPUT_POST);
        if ($raw === '' || $raw === 'custom') {
            return 'custom';
        }
        if ($raw === 'none') {
            return 'none';
        }
        $m = json_decode($raw, true);
        if (!is_array($m) || !in_array($m['freq'] ?? '', ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            return 'custom';
        }
        return [
            'freq' => $m['freq'],
            'interval' => max(1, min(999, (int) ($m['interval'] ?? 1))),
            'byday' => array_values(array_intersect(['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'], (array) ($m['byday'] ?? []))),
            'end' => in_array($m['end'] ?? '', ['never', 'count', 'until'], true) ? $m['end'] : 'never',
            'count' => max(1, min(9999, (int) ($m['count'] ?? 1))),
            'until' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($m['until'] ?? '')) ? $m['until'] : '',
        ];
    }

    private function put_new($client, $cal, $ics)
    {
        $target = rtrim($cal['href'], '/') . '/' . si_calendar_ical::uuid() . '.ics';
        $this->store_put($client, $cal, $target, $ics, $client->put($target, $ics, null));
    }

    private function put_existing($client, $cal, $href, $ics, $etag)
    {
        $this->store_put($client, $cal, $href, $ics, $client->put($href, $ics, $etag));
    }

    private function store_put($client, $cal, $href, $ics, $etag)
    {
        if ($etag === null || $etag === '') {
            [$etag, $ics] = $client->get($href);
        }
        $this->store()->save_event($cal['id'], $href, $etag, $this->ical()->info($ics), $ics);
    }

    /** Esborrar (AJAX) */
    public function action_delete()
    {
        $this->add_texts('localization/');
        $cal = $this->store()->calendar($this->rc->user->ID, (int) rcube_utils::get_input_string('_calendar', rcube_utils::INPUT_POST));
        $href = (string) rcube_utils::get_input_string('_href', rcube_utils::INPUT_POST);
        if (!$cal || !$cal['can_write']) {
            $this->fail('errorreadonly');
        }
        $ev = $this->store()->event($cal['id'], $href);
        if (!$ev) {
            $this->fail('errornotfound');
        }
        $scope = (string) rcube_utils::get_input_string('_scope', rcube_utils::INPUT_POST);
        $rid = rcube_utils::get_input_string('_rid', rcube_utils::INPUT_POST);
        try {
            $client = $this->client();
            $ics = null;
            if ($ev['recurring'] && in_array($scope, ['this', 'future'], true) && $rid !== '' && $rid !== null) {
                $ics = $this->ical()->delete_occurrence($ev['ics'], $scope, (int) $rid);
            }
            if ($ics === null) {
                $client->delete($href, $ev['etag']);
                $this->store()->delete_event($cal['id'], $href);
            } else {
                $this->put_existing($client, $cal, $href, $ics, $ev['etag']);
            }
        } catch (si_calendar_exception $e) {
            $this->conflict_or_fail($e, $cal);
        }
        $this->rc->output->show_message($this->gettext('deleted'), 'confirmation');
        $this->rc->output->command('plugin.si_calendar_changed', ['calendar' => $cal['id']]);
        $this->rc->output->send();
    }

    /** Calendaris (AJAX): mostrar/amagar, afegir-ne un per URL, treure'n un d'afegit, tornar a descobrir */
    public function action_calendars()
    {
        $this->add_texts('localization/');
        $op = (string) rcube_utils::get_input_string('_op', rcube_utils::INPUT_POST);
        $id = (int) rcube_utils::get_input_string('_id', rcube_utils::INPUT_POST);

        try {
            if ($op == 'visible') {
                $this->store()->set_visible($this->rc->user->ID, $id, !empty($_POST['_visible']));
            } elseif ($op == 'color') {
                $color = strtolower(trim((string) rcube_utils::get_input_string('_color', rcube_utils::INPUT_POST)));
                if ($color === '' || preg_match('/^#[0-9a-f]{6}$/', $color)) {
                    $this->store()->set_user_color($this->rc->user->ID, $id, $color);
                }
            } elseif ($op == 'remove') {
                $cal = $this->store()->calendar($this->rc->user->ID, $id);
                if ($cal && $cal['manual']) {
                    $this->store()->delete_calendar($this->rc->user->ID, $id);
                }
            } elseif ($op == 'add') {
                $url = $this->check_url(rcube_utils::get_input_string('_url', rcube_utils::INPUT_POST));
                $client = $this->client();
                $found = $url ? $client->calendars($url, '0') : [];
                if (!$url || ($found[0]['href'] ?? null) === null || $client->url($found[0]['href']) === null) {
                    $this->fail('erroraddurl');
                }
                $found[0]['shared'] = true;
                $this->store()->save_calendars($this->rc->user->ID, [$found[0]], true);
                $this->rc->output->show_message($this->gettext(['name' => 'added', 'vars' => ['name' => $found[0]['name']]]), 'confirmation');
            } elseif ($op == 'discover') {
                $found = $this->client()->discover();
                $this->store()->save_calendars($this->rc->user->ID, $found['calendars']);
            }
        } catch (si_calendar_exception $e) {
            $this->rc->output->show_message($this->gettext('errorconnect') . ' ' . $e->getMessage(), 'error');
        }

        $this->rc->output->command('plugin.si_calendar_calendars', ['calendars' => $this->calendars_env()]);
        $this->rc->output->send();
    }

    private function conflict_or_fail($e, $cal)
    {
        if ($e->getCode() == 412) {
            // Ha canviat en un altre dispositiu: es torna a llegir i s'avisa
            $this->store()->invalidate($cal['id']);
            $this->rc->output->command('plugin.si_calendar_changed', ['calendar' => $cal['id']]);
            $this->fail('errorconflict');
        }
        $this->rc->output->show_message($this->gettext('errorsave') . ' ' . $e->getMessage(), 'error');
        $this->rc->output->send();
    }

    private function fail($label)
    {
        $this->rc->output->show_message($this->gettext($label), 'error');
        $this->rc->output->send();
        exit;
    }
}
