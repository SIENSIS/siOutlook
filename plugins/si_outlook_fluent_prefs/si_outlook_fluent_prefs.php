<?php

/**
 * si_outlook_fluent_prefs — micro-plugin complementari del tema si_outlook_fluent (Roundcube 1.7.7)
 *
 * - Preferències d'aparença a Configuració > Preferències > Interfície d'usuari:
 *   tema de color, color d'accent, disposició i densitat de la llista (desades com a
 *   preferències d'usuari de Roundcube). També es poden desar des del panell ràpid
 *   del tema amb rcmail.save_pref() (les claus estan a la llista blanca).
 * - Injecta les preferències a la pàgina (rcmail.env.si_outlook_fluent_prefs i atributs
 *   data-* del <body>, sense parpelleig).
 * - Densitat "còmoda": envia el fragment del cos de cada missatge de la llista (extensió
 *   IMAP PREVIEW / SNIPPET=FUZZY del servidor; si no n'hi ha, no s'envia res). [D-007]
 * - Compatibilitat amb identity_switch, que només funciona si el tema es diu "elastic":
 *   durant el seu pas de renderitzat de la plantilla "mail" se li fa veure "elastic"
 *   i es restaura immediatament després. No es modifica cap fitxer d'identity_switch. [D-009]
 *
 * Només actua quan el tema actiu és si_outlook_fluent.
 *
 * Llicència: GPL-3.0-or-later
 */
class si_outlook_fluent_prefs extends rcube_plugin
{
    public $task = '.*';

    /** Llista blanca per a rcmail.save_pref() del panell ràpid (es llegeix abans d'init()) */
    public $allowed_prefs = [
        'si_outlook_fluent_theme',
        'si_outlook_fluent_accent',
        'si_outlook_fluent_layout',
        'si_outlook_fluent_density',
    ];

    /** Nom del tema al qual dona servei */
    public const SKIN = 'si_outlook_fluent';

    // Noms anteriors (tema fins a la 1.3.0, opcions i preferències fins a la 1.4.0). install.sh els
    // migra, però es continuen llegint per a instal·lacions manuals i usuaris encara no migrats.
    public const LEGACY_SKIN = 'outlook_fluent';
    public const PREFIX = 'si_outlook_fluent_';
    public const LEGACY_PREFIX = 'outlook_fluent_';

    /** Preferències i valors admesos (el primer és el valor per defecte si no es configura) */
    public const OPTIONS = [
        'theme' => ['auto', 'light', 'dark'],
        'accent' => ['orange', 'blue', 'green', 'purple', 'charcoal'], // orange = taronja siensis (D-010)
        'layout' => ['three', 'bottom', 'focus'],
        'density' => ['comfortable', 'compact'],
    ];

    /** @var rcmail */
    private $rc;

    /** @var string|null Tema real mentre identity_switch creu que és "elastic" */
    private $isw_real_skin;

    #[\Override]
    public function init()
    {
        $this->rc = rcmail::get_instance();

        if (!$this->is_active()) {
            return;
        }

        $this->load_config();
        $this->add_texts('localization/');

        $this->add_hook('render_page', [$this, 'render_page']);
        $this->add_hook('preferences_list', [$this, 'preferences_list']);
        $this->add_hook('preferences_save', [$this, 'preferences_save']);
        $this->add_hook('messages_list', [$this, 'messages_list']);

        if ($this->rc->output && $this->rc->output->type == 'html') {
            $this->rc->output->set_env('si_outlook_fluent_prefs', $this->get_prefs());
            $this->rc->output->add_label(
                'si_outlook_fluent_prefs.menu',
                'si_outlook_fluent_prefs.settings',
                'si_outlook_fluent_prefs.quick',
                'si_outlook_fluent_prefs.newmail',
                'si_outlook_fluent_prefs.folders',
                'si_outlook_fluent_prefs.appearance',
                'si_outlook_fluent_prefs.theme',
                'si_outlook_fluent_prefs.theme_auto',
                'si_outlook_fluent_prefs.theme_light',
                'si_outlook_fluent_prefs.theme_dark',
                'si_outlook_fluent_prefs.accent',
                'si_outlook_fluent_prefs.accent_orange',
                'si_outlook_fluent_prefs.accent_blue',
                'si_outlook_fluent_prefs.accent_green',
                'si_outlook_fluent_prefs.accent_purple',
                'si_outlook_fluent_prefs.accent_charcoal',
                'si_outlook_fluent_prefs.layout',
                'si_outlook_fluent_prefs.layout_three',
                'si_outlook_fluent_prefs.layout_bottom',
                'si_outlook_fluent_prefs.layout_focus',
                'si_outlook_fluent_prefs.density',
                'si_outlook_fluent_prefs.density_comfortable',
                'si_outlook_fluent_prefs.density_compact',
                'si_outlook_fluent_prefs.allsettings',
                'si_outlook_fluent_prefs.act_toolbar',
                'si_outlook_fluent_prefs.act_reply',
                'si_outlook_fluent_prefs.act_replyall',
                'si_outlook_fluent_prefs.act_forward',
                'si_outlook_fluent_prefs.act_delete',
                'si_outlook_fluent_prefs.act_archive',
                'si_outlook_fluent_prefs.act_unread',
                'si_outlook_fluent_prefs.act_read',
                'si_outlook_fluent_prefs.act_junk',
                'si_outlook_fluent_prefs.act_notjunk',
                'si_outlook_fluent_prefs.act_print'
            );
        }

        $this->identity_switch_compat();
    }

    /**
     * El plugin només actua amb el tema si_outlook_fluent
     */
    private function is_active()
    {
        return in_array($this->rc->config->get('skin'), [self::SKIN, self::LEGACY_SKIN], true);
    }

    /**
     * Opció o preferència (si_outlook_fluent_<nom>), amb el nom antic (outlook_fluent_<nom>) com a reserva
     */
    private function cfg($name, $default = null)
    {
        $value = $this->rc->config->get(self::PREFIX . $name);

        if ($value === null) {
            $value = $this->rc->config->get(self::LEGACY_PREFIX . $name);
        }

        return $value === null ? $default : $value;
    }

    /**
     * L'opció no es pot canviar (dont_override), amb el nom nou o l'antic
     */
    private function locked($key)
    {
        $dont_override = (array) $this->rc->config->get('dont_override', []);

        return in_array(self::PREFIX . $key, $dont_override) || in_array(self::LEGACY_PREFIX . $key, $dont_override);
    }

    /**
     * Preferències actuals (usuari > configuració del servidor > per defecte)
     */
    private function get_prefs()
    {
        $defaults = (array) $this->cfg('defaults', []);
        $prefs = [];

        foreach (self::OPTIONS as $key => $valid) {
            $value = $this->cfg($key);

            if (!in_array($value, $valid, true)) {
                $value = isset($defaults[$key]) && in_array($defaults[$key], $valid, true) ? $defaults[$key] : $valid[0];
            }

            $prefs[$key] = $value;
        }

        return $prefs;
    }

    /* ---------------------------------------------------------------------
     * Pàgina: atributs data-* al <body> (sense parpelleig)
     * ------------------------------------------------------------------- */

    public function render_page($args)
    {
        if (!empty($args['content']) && strpos($args['content'], 'data-of-theme=') === false) {
            $attrs = '';
            foreach ($this->get_prefs() as $key => $value) {
                $attrs .= ' data-of-' . $key . '="' . rcube::Q($value) . '"';
            }

            $args['content'] = preg_replace('/<body(?=[\s>])/i', '<body' . $attrs, $args['content'], 1);
        }

        return $args;
    }

    /* ---------------------------------------------------------------------
     * Configuració > Preferències > Interfície d'usuari
     * ------------------------------------------------------------------- */

    public function preferences_list($args)
    {
        if ($args['section'] != 'general') {
            return $args;
        }

        $prefs = $this->get_prefs();
        $options = [];

        foreach (self::OPTIONS as $key => $valid) {
            $name = self::PREFIX . $key;

            if ($this->locked($key)) {
                continue;
            }

            $select = new html_select(['name' => '_' . $name, 'id' => 'rcmfd_' . $name, 'class' => 'custom-select']);

            foreach ($valid as $value) {
                $select->add($this->gettext($key . '_' . $value), $value);
            }

            $options[$name] = [
                'title' => html::label('rcmfd_' . $name, rcube::Q($this->gettext($key))),
                'content' => $select->show($prefs[$key]),
            ];
        }

        if (!empty($options)) {
            $args['blocks']['si_outlook_fluent'] = [
                'name' => rcube::Q($this->gettext('appearance')),
                'options' => $options,
            ];
        }

        return $args;
    }

    public function preferences_save($args)
    {
        if ($args['section'] != 'general') {
            return $args;
        }

        foreach (self::OPTIONS as $key => $valid) {
            $name = self::PREFIX . $key;
            $value = rcube_utils::get_input_string('_' . $name, rcube_utils::INPUT_POST);

            if (!$this->locked($key) && in_array($value, $valid, true)) {
                $args['prefs'][$name] = $value;
            }
        }

        return $args;
    }

    /* ---------------------------------------------------------------------
     * Fragment del cos per a la densitat còmoda (D-007)
     * ------------------------------------------------------------------- */

    public function messages_list($args)
    {
        if (empty($args['messages']) || $this->get_prefs()['density'] != 'comfortable'
            || !$this->cfg('previews', true)
        ) {
            return $args;
        }

        try {
            $previews = $this->fetch_previews($args['messages']);
        } catch (\Throwable $e) {
            $previews = [];
        }

        if (!empty($previews)) {
            $this->rc->output->command('plugin.si_outlook_fluent_previews', $previews);
        }

        return $args;
    }

    /**
     * Demana PREVIEW (RFC 8970) o SNIPPET (FUZZY) (Dovecot antic) al servidor IMAP
     */
    private function fetch_previews($messages)
    {
        $storage = $this->rc->get_storage();

        if (!($storage instanceof rcube_imap) || !$storage->check_connection()) {
            return [];
        }

        if ($storage->get_capability('PREVIEW')) {
            $item = 'PREVIEW';
        } elseif ($storage->get_capability('SNIPPET=FUZZY')) {
            $item = 'SNIPPET (FUZZY)';
        } else {
            return [];
        }

        $uids = [];
        foreach ($messages as $header) {
            if (is_object($header) && !empty($header->uid)) {
                $uids[] = (int) $header->uid;
            }
        }

        if (empty($uids)) {
            return [];
        }

        $conn = $storage->conn;
        $folder = $storage->get_folder();

        if ($conn->selected !== $folder && !$conn->select($folder)) {
            return [];
        }

        [$code, $response] = $conn->execute('UID FETCH', [rcube_imap_generic::compressMessageSet($uids), '(' . $item . ')']);

        if ($code != rcube_imap_generic::ERROR_OK || !is_string($response)) {
            return [];
        }

        $max = (int) $this->cfg('preview_length', 160);
        $result = [];

        while ($response !== '') {
            if (!preg_match('/^\* \d+ FETCH /i', $response, $m)) {
                // línia que no és FETCH (p. ex. EXISTS): es descarta
                $pos = strpos($response, "\n");
                $response = $pos === false ? '' : substr($response, $pos + 1);
                continue;
            }

            $response = substr($response, strlen($m[0]));
            $list = rcube_imap_generic::tokenizeResponse($response, 1);
            $uid = null;
            $text = null;

            for ($i = 0; is_array($list) && $i < count($list) - 1; $i += 2) {
                $name = strtoupper((string) $list[$i]);

                if ($name == 'UID') {
                    $uid = (int) $list[$i + 1];
                } elseif ($name == 'PREVIEW') {
                    $text = $list[$i + 1];
                } elseif ($name == 'SNIPPET') {
                    // SNIPPET (FUZZY "text")
                    $text = is_array($list[$i + 1]) ? ($list[$i + 1][1] ?? null) : $list[$i + 1];
                }
            }

            if ($uid && is_string($text)) {
                $text = trim(preg_replace('/\s+/u', ' ', $text));
                $result[$uid] = mb_substr($text, 0, $max);
            }

            $response = ltrim($response);
        }

        return $result;
    }

    /* ---------------------------------------------------------------------
     * Compatibilitat amb identity_switch (D-009)
     * ------------------------------------------------------------------- */

    private function identity_switch_compat()
    {
        if ($this->rc->task != 'mail' || !in_array('identity_switch', (array) $this->rc->config->get('plugins', []))) {
            return;
        }

        $api = $this->api;

        // El nostre gestor "abans" s'executa primer que el d'identity_switch...
        if (!isset($api->handlers['render_page'])) {
            $api->handlers['render_page'] = [];
        }

        array_unshift($api->handlers['render_page'], [$this, 'isw_before']);

        // ...i el "després" al final (i, per seguretat, també a send_page)
        $this->add_hook('render_page', [$this, 'isw_after']);
        $this->add_hook('send_page', [$this, 'isw_after']);
    }

    public function isw_before($args)
    {
        if (($args['template'] ?? '') == 'mail' && $this->isw_real_skin === null) {
            $this->isw_real_skin = (string) $this->rc->config->get('skin');
            $this->rc->config->set('skin', 'elastic');
        }

        return $args;
    }

    public function isw_after($args)
    {
        if ($this->isw_real_skin !== null) {
            $this->rc->config->set('skin', $this->isw_real_skin);
            $this->isw_real_skin = null;
        }

        return $args;
    }
}
