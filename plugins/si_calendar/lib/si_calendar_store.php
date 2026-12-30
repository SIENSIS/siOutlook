<?php

/**
 * si_calendar — memòria cau a la base de dades de Roundcube
 *
 * Taules (es creen soles, com a si_send_later):
 *   si_calendar_calendars: un registre per calendari i usuari de Roundcube
 *   si_calendar_events:    un registre per esdeveniment (objecte CalDAV) amb el contingut iCalendar
 *
 * Llicència: GPL-3.0-or-later
 */
class si_calendar_store
{
    /** @var rcube_db */
    private $db;

    private static $schema_ok = false;

    public function __construct($db)
    {
        $this->db = $db;
    }

    private function t($name)
    {
        return $this->db->table_name($name, true);
    }

    public function ensure_schema()
    {
        if (self::$schema_ok) {
            return true;
        }

        $cals = $this->t('si_calendar_calendars');
        $evs = $this->t('si_calendar_events');
        $cal_cols = ' user_id INTEGER NOT NULL,'
            . " href VARCHAR(512) NOT NULL DEFAULT '',"
            . " name VARCHAR(255) NOT NULL DEFAULT '',"
            . " color VARCHAR(16) NOT NULL DEFAULT '',"
            . " user_color VARCHAR(16) NOT NULL DEFAULT '',"
            . " ctag VARCHAR(255) NOT NULL DEFAULT '',"
            . ' can_write INTEGER NOT NULL DEFAULT 0,'
            . ' shared INTEGER NOT NULL DEFAULT 0,'
            . ' manual INTEGER NOT NULL DEFAULT 0,'
            . ' visible INTEGER NOT NULL DEFAULT 1,'
            . ' synced_from INTEGER NOT NULL DEFAULT 0,'
            . ' synced_to INTEGER NOT NULL DEFAULT 0,'
            . ' last_checked INTEGER NOT NULL DEFAULT 0';
        $ev_cols = ' calendar_id INTEGER NOT NULL,'
            . " href VARCHAR(512) NOT NULL DEFAULT '',"
            . " etag VARCHAR(255) NOT NULL DEFAULT '',"
            . " uid VARCHAR(255) NOT NULL DEFAULT '',"
            . " summary VARCHAR(255) NOT NULL DEFAULT '',"
            . ' dtstart INTEGER NOT NULL DEFAULT 0,'
            . ' dtend INTEGER NOT NULL DEFAULT 0,'
            . ' allday INTEGER NOT NULL DEFAULT 0,'
            . ' recurring INTEGER NOT NULL DEFAULT 0,'
            . ' range_end INTEGER NOT NULL DEFAULT 0,'
            . ' ics %TEXT% NULL';

        $ok = true;
        switch ($this->db->db_provider) {
            case 'mysql':
                $ok = $this->db->query("CREATE TABLE IF NOT EXISTS {$cals} (id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY, {$cal_cols},"
                        . ' KEY si_calendar_cal_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')
                    && $this->db->query("CREATE TABLE IF NOT EXISTS {$evs} (id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY, "
                        . str_replace('%TEXT%', 'LONGTEXT', $ev_cols) . ','
                        . ' KEY si_calendar_ev_cal (calendar_id), KEY si_calendar_ev_range (calendar_id, dtstart, range_end),'
                        . ' KEY si_calendar_ev_href (href(191))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                break;

            case 'postgres':
            case 'sqlite':
                $id = $this->db->db_provider == 'postgres' ? 'id SERIAL PRIMARY KEY,' : 'id INTEGER PRIMARY KEY AUTOINCREMENT,';
                $ok = $this->db->query("CREATE TABLE IF NOT EXISTS {$cals} ({$id} {$cal_cols})")
                    && $this->db->query("CREATE INDEX IF NOT EXISTS si_calendar_cal_user ON {$cals} (user_id)")
                    && $this->db->query("CREATE TABLE IF NOT EXISTS {$evs} ({$id} " . str_replace('%TEXT%', 'TEXT', $ev_cols) . ')')
                    && $this->db->query("CREATE INDEX IF NOT EXISTS si_calendar_ev_cal ON {$evs} (calendar_id)")
                    && $this->db->query("CREATE INDEX IF NOT EXISTS si_calendar_ev_range ON {$evs} (calendar_id, dtstart, range_end)")
                    && $this->db->query("CREATE INDEX IF NOT EXISTS si_calendar_ev_href ON {$evs} (href)");
                break;

            default:
                $ok = false;
        }

        // Columna afegida durant el desenvolupament (taules creades abans): s'afegeix si no hi és
        if ($ok && !$this->db->query("SELECT user_color FROM {$cals} WHERE 1 = 0")) {
            $ok = (bool) $this->db->query("ALTER TABLE {$cals} ADD COLUMN user_color VARCHAR(16) NOT NULL DEFAULT ''");
        }

        self::$schema_ok = (bool) $ok;

        return self::$schema_ok;
    }

    private function rows($res)
    {
        $out = [];
        while ($res && ($row = $this->db->fetch_assoc($res))) {
            $out[] = $row;
        }
        return $out;
    }

    /* ---------------------------------------------------------------------
     * Calendaris
     * ------------------------------------------------------------------- */

    public function calendars($user_id)
    {
        $this->ensure_schema();
        return $this->rows($this->db->query(
            "SELECT * FROM {$this->t('si_calendar_calendars')} WHERE user_id = ? ORDER BY shared, name", (int) $user_id));
    }

    public function calendar($user_id, $id)
    {
        $this->ensure_schema();
        $row = $this->db->fetch_assoc($this->db->query(
            "SELECT * FROM {$this->t('si_calendar_calendars')} WHERE user_id = ? AND id = ?", (int) $user_id, (int) $id));
        return $row ?: null;
    }

    /**
     * Desa la llista de calendaris descoberta: afegeix els nous, actualitza nom/color/permisos i treu els
     * que ja no hi són (excepte els afegits a mà per URL, que es mantenen).
     */
    public function save_calendars($user_id, $found, $manual = false)
    {
        $this->ensure_schema();
        $t = $this->t('si_calendar_calendars');
        $existing = [];
        foreach ($this->calendars($user_id) as $row) {
            $existing[$row['href']] = $row;
        }

        $seen = [];
        foreach ($found as $c) {
            $seen[$c['href']] = true;
            if (isset($existing[$c['href']])) {
                $this->db->query("UPDATE {$t} SET name = ?, color = ?, can_write = ? WHERE id = ?",
                    mb_substr($c['name'], 0, 255), $c['color'], $c['can_write'] ? 1 : 0, $existing[$c['href']]['id']);
                if (isset($c['shared']) && !$existing[$c['href']]['manual']) {
                    $this->db->query("UPDATE {$t} SET shared = ? WHERE id = ?", $c['shared'] ? 1 : 0, $existing[$c['href']]['id']);
                }
            } else {
                $this->db->query("INSERT INTO {$t} (user_id, href, name, color, can_write, shared, manual, visible)"
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, 1)',
                    (int) $user_id, mb_substr($c['href'], 0, 512), mb_substr($c['name'], 0, 255), $c['color'],
                    $c['can_write'] ? 1 : 0, !empty($c['shared']) ? 1 : 0, $manual ? 1 : 0);
            }
        }

        if (!$manual) {
            foreach ($existing as $href => $row) {
                if (empty($seen[$href]) && !$row['manual']) {
                    $this->delete_calendar($user_id, $row['id']);
                }
            }
        }
    }

    public function delete_calendar($user_id, $id)
    {
        $this->db->query("DELETE FROM {$this->t('si_calendar_events')} WHERE calendar_id IN"
            . " (SELECT id FROM {$this->t('si_calendar_calendars')} WHERE user_id = ? AND id = ?)", (int) $user_id, (int) $id);
        $this->db->query("DELETE FROM {$this->t('si_calendar_calendars')} WHERE user_id = ? AND id = ?", (int) $user_id, (int) $id);
    }

    /** Tot el que hi ha a la memòria cau d'un usuari (p. ex. en canviar de servidor o d'usuari CalDAV) */
    public function clear($user_id)
    {
        $this->ensure_schema();
        $this->db->query("DELETE FROM {$this->t('si_calendar_events')} WHERE calendar_id IN"
            . " (SELECT id FROM {$this->t('si_calendar_calendars')} WHERE user_id = ?)", (int) $user_id);
        $this->db->query("DELETE FROM {$this->t('si_calendar_calendars')} WHERE user_id = ?", (int) $user_id);
    }

    public function set_visible($user_id, $id, $visible)
    {
        $this->db->query("UPDATE {$this->t('si_calendar_calendars')} SET visible = ? WHERE user_id = ? AND id = ?",
            $visible ? 1 : 0, (int) $user_id, (int) $id);
    }

    /** Color triat per l'usuari (només a Roundcube); '' torna al del servidor */
    public function set_user_color($user_id, $id, $color)
    {
        $this->db->query("UPDATE {$this->t('si_calendar_calendars')} SET user_color = ? WHERE user_id = ? AND id = ?",
            (string) $color, (int) $user_id, (int) $id);
    }

    public function mark_synced($id, $ctag, $from, $to)
    {
        $this->db->query("UPDATE {$this->t('si_calendar_calendars')} SET ctag = ?, synced_from = ?, synced_to = ?, last_checked = ? WHERE id = ?",
            (string) $ctag, (int) $from, (int) $to, time(), (int) $id);
    }

    public function touch($id)
    {
        $this->db->query("UPDATE {$this->t('si_calendar_calendars')} SET last_checked = ? WHERE id = ?", time(), (int) $id);
    }

    /** Obliga a tornar a sincronitzar (p. ex. després d'un conflicte) */
    public function invalidate($id)
    {
        $this->db->query("UPDATE {$this->t('si_calendar_calendars')} SET ctag = '', last_checked = 0 WHERE id = ?", (int) $id);
    }

    /* ---------------------------------------------------------------------
     * Esdeveniments
     * ------------------------------------------------------------------- */

    /** [href => etag] dels esdeveniments d'un calendari */
    public function etags($calendar_id)
    {
        $out = [];
        foreach ($this->rows($this->db->query(
            "SELECT href, etag FROM {$this->t('si_calendar_events')} WHERE calendar_id = ?", (int) $calendar_id)) as $r) {
            $out[$r['href']] = $r['etag'];
        }
        return $out;
    }

    public function event($calendar_id, $href)
    {
        $row = $this->db->fetch_assoc($this->db->query(
            "SELECT * FROM {$this->t('si_calendar_events')} WHERE calendar_id = ? AND href = ?", (int) $calendar_id, (string) $href));
        return $row ?: null;
    }

    public function save_event($calendar_id, $href, $etag, $info, $ics)
    {
        $t = $this->t('si_calendar_events');
        $this->db->query("DELETE FROM {$t} WHERE calendar_id = ? AND href = ?", (int) $calendar_id, (string) $href);
        $this->db->query("INSERT INTO {$t} (calendar_id, href, etag, uid, summary, dtstart, dtend, allday, recurring, range_end, ics)"
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            (int) $calendar_id, mb_substr($href, 0, 512), mb_substr((string) $etag, 0, 255), mb_substr($info['uid'], 0, 255),
            mb_substr($info['summary'], 0, 255), (int) $info['start'], (int) $info['end'], $info['allday'] ? 1 : 0,
            $info['recurring'] ? 1 : 0, (int) $info['range_end'], $ics);
    }

    public function delete_event($calendar_id, $href)
    {
        $this->db->query("DELETE FROM {$this->t('si_calendar_events')} WHERE calendar_id = ? AND href = ?", (int) $calendar_id, (string) $href);
    }

    /** Esdeveniments que poden tocar l'interval [from, to) als calendaris indicats */
    public function events_in($calendar_ids, $from, $to)
    {
        if (empty($calendar_ids)) {
            return [];
        }
        $ids = implode(',', array_map('intval', $calendar_ids));
        return $this->rows($this->db->query(
            "SELECT * FROM {$this->t('si_calendar_events')} WHERE calendar_id IN ({$ids}) AND dtstart < ? AND range_end > ?",
            (int) $to, (int) $from));
    }
}
