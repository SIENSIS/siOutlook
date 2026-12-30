<?php

use Sabre\VObject;

/**
 * si_calendar — lectura i escriptura d'iCalendar (sabre/vobject)
 *
 * Llicència: GPL-3.0-or-later
 */
class si_calendar_ical
{
    /** Fi d'una repetició sense final */
    public const FOREVER = 2147483647;

    /** @var DateTimeZone zona de l'usuari (per a hores "flotants", sense zona) */
    private $tz;

    public function __construct($tz = 'UTC')
    {
        try {
            $this->tz = new DateTimeZone($tz ?: 'UTC');
        } catch (\Throwable $e) {
            $this->tz = new DateTimeZone('UTC');
        }
    }

    public function read($ics)
    {
        $cal = VObject\Reader::read((string) $ics, VObject\Reader::OPTION_FORGIVING);
        if (!$cal instanceof VObject\Component\VCalendar || !isset($cal->VEVENT)) {
            throw new si_calendar_exception('Esdeveniment iCalendar no vàlid');
        }
        return $cal;
    }

    /** VEVENT principal (sense RECURRENCE-ID) */
    public function master($cal)
    {
        $first = null;
        foreach ($cal->VEVENT as $ev) {
            $first = $first ?: $ev;
            if (!isset($ev->{'RECURRENCE-ID'})) {
                return $ev;
            }
        }
        return $first;
    }

    private function allday($ev)
    {
        return isset($ev->DTSTART) && !$ev->DTSTART->hasTime();
    }

    /** [inici, fi] en segons; sense DTEND: DURATION, o un dia (tot el dia) / zero (amb hora) */
    private function span($ev)
    {
        $start = $ev->DTSTART->getDateTime($this->tz);
        if (isset($ev->DTEND)) {
            $end = $ev->DTEND->getDateTime($this->tz);
        } elseif (isset($ev->DURATION)) {
            $end = $start->add(VObject\DateTimeParser::parseDuration((string) $ev->DURATION));
        } else {
            $end = $this->allday($ev) ? $start->modify('+1 day') : $start;
        }
        return [$start->getTimestamp(), max($start->getTimestamp(), $end->getTimestamp())];
    }

    /**
     * Dades per a la memòria cau: uid, títol, inici, fi, tot el dia, repetició i fins quan arriba.
     */
    public function info($ics)
    {
        $cal = $this->read($ics);
        $ev = $this->master($cal);
        [$start, $end] = $this->span($ev);
        $recurring = isset($ev->RRULE) || isset($ev->RDATE) || count($cal->select('VEVENT')) > 1;
        $range_end = $end;

        if (isset($ev->RRULE) || isset($ev->RDATE)) {
            $range_end = self::FOREVER;
            $rule = isset($ev->RRULE) ? strtoupper((string) $ev->RRULE) : '';
            if ($rule === '' || strpos($rule, 'UNTIL=') !== false || strpos($rule, 'COUNT=') !== false) {
                // Repetició amb final: es busca la darrera ocurrència (amb límit)
                try {
                    $it = new VObject\Recur\EventIterator($cal, (string) $ev->UID, $this->tz);
                    $n = 0;
                    while ($it->valid() && $n++ < 5000) {
                        $range_end = max($start, $it->getDtEnd()->getTimestamp());
                        $it->next();
                    }
                    if ($n >= 5000) {
                        $range_end = self::FOREVER;
                    }
                } catch (\Throwable $e) {
                    $range_end = self::FOREVER;
                }
            }
        }

        // Ocurrències modificades fora de la sèrie: que també entrin a la consulta
        foreach ($cal->VEVENT as $other) {
            if ($other !== $ev && isset($other->DTSTART)) {
                [, $oe] = $this->span($other);
                $range_end = max($range_end, $oe);
            }
        }

        return [
            'uid' => (string) ($ev->UID ?? ''),
            'summary' => (string) ($ev->SUMMARY ?? ''),
            'start' => $start,
            'end' => $end,
            'allday' => $this->allday($ev),
            'recurring' => $recurring,
            'range_end' => $range_end,
        ];
    }

    /**
     * Ocurrències que toquen [from, to): llista de [inici, fi, tot el dia, recurrence-id o null]
     */
    public function occurrences($ics, $from, $to)
    {
        $cal = $this->read($ics);
        $ev = $this->master($cal);
        $out = [];

        if (isset($ev->RRULE) || isset($ev->RDATE) || count($cal->select('VEVENT')) > 1) {
            $exp = $cal->expand(new DateTime('@' . $from), new DateTime('@' . $to), $this->tz);
            foreach ($exp->select('VEVENT') as $o) {
                [$s, $e] = $this->span($o);
                $rid = isset($o->{'RECURRENCE-ID'}) ? $o->{'RECURRENCE-ID'}->getDateTime($this->tz)->getTimestamp() : $s;
                $out[] = [$s, $e, $this->allday($o), $rid, (string) ($o->SUMMARY ?? $ev->SUMMARY ?? ''),
                    (string) ($o->LOCATION ?? ''), (string) ($o->DESCRIPTION ?? '')];
            }
            return $out;
        }

        [$s, $e] = $this->span($ev);
        if ($s < $to && max($e, $s + 1) > $from) {
            $out[] = [$s, $e, $this->allday($ev), null, (string) ($ev->SUMMARY ?? ''),
                (string) ($ev->LOCATION ?? ''), (string) ($ev->DESCRIPTION ?? '')];
        }
        return $out;
    }

    /** Camps editables del formulari */
    public function fields($ics)
    {
        $ev = $this->master($this->read($ics));
        return [
            'summary' => (string) ($ev->SUMMARY ?? ''),
            'location' => (string) ($ev->LOCATION ?? ''),
            'description' => (string) ($ev->DESCRIPTION ?? ''),
            'organizer' => $this->organizer($ev),
        ];
    }

    /** Organitzador: el nom (CN) o, si no n'hi ha, l'adreça */
    private function organizer($ev)
    {
        if (!isset($ev->ORGANIZER)) {
            return '';
        }
        $cn = isset($ev->ORGANIZER['CN']) ? trim((string) $ev->ORGANIZER['CN']) : '';
        return $cn !== '' ? $cn : preg_replace('/^mailto:/i', '', trim((string) $ev->ORGANIZER));
    }

    /* ---------------------------------------------------------------------
     * Repeticions [D-033]
     *
     * Model del formulari: ['freq' => DAILY|WEEKLY|MONTHLY|YEARLY, 'interval' => n, 'byday' => ['MO', ...]
     * (només setmanal), 'end' => never|count|until, 'count' => n, 'until' => 'Y-m-d'].
     * Qualsevol altra regla (creada en un altre dispositiu) és ['custom' => true]: es respecta tal com és.
     * ------------------------------------------------------------------- */

    private const DAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    /** Model de la repetició de l'esdeveniment, o null si no es repeteix */
    public function recurrence($ics)
    {
        $ev = $this->master($this->read($ics));
        if (!isset($ev->RRULE)) {
            return isset($ev->RDATE) ? ['custom' => true] : null;
        }
        if (isset($ev->RDATE)) {
            return ['custom' => true];
        }
        return $this->rule_model($ev);
    }

    private function rule_model($ev)
    {
        $parts = array_change_key_case($ev->RRULE->getParts(), CASE_UPPER);
        $freq = strtoupper((string) ($parts['FREQ'] ?? ''));
        $known = ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'WKST'];
        if ($freq === 'WEEKLY') {
            $known[] = 'BYDAY';
        }
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true) || array_diff(array_keys($parts), $known)) {
            return ['custom' => true];
        }

        $byday = [];
        if (isset($parts['BYDAY'])) {
            foreach ((array) $parts['BYDAY'] as $d) {
                $d = strtoupper((string) $d);
                if (!in_array($d, self::DAYS, true)) {
                    return ['custom' => true]; // p. ex. "2TU"
                }
                $byday[] = $d;
            }
        }

        $m = ['freq' => $freq, 'interval' => max(1, (int) ($parts['INTERVAL'] ?? 1)), 'byday' => $byday, 'end' => 'never'];
        if (isset($parts['COUNT'])) {
            $m['end'] = 'count';
            $m['count'] = max(1, (int) $parts['COUNT']);
        } elseif (isset($parts['UNTIL'])) {
            $m['end'] = 'until';
            $m['until'] = VObject\DateTimeParser::parse((string) $parts['UNTIL'], $this->tz)->setTimezone($this->tz)->format('Y-m-d');
        }
        return $m;
    }

    /** Parts de la regla RRULE a partir del model (null si no es repeteix) */
    private function rule_parts($m, $allday)
    {
        if (empty($m) || !in_array($m['freq'] ?? '', ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            return null;
        }
        $parts = ['FREQ' => $m['freq']];
        $n = max(1, min(999, (int) ($m['interval'] ?? 1)));
        if ($n > 1) {
            $parts['INTERVAL'] = $n;
        }
        if ($m['freq'] === 'WEEKLY' && !empty($m['byday'])) {
            $days = array_values(array_intersect(self::DAYS, array_map('strtoupper', (array) $m['byday'])));
            if ($days) {
                $parts['BYDAY'] = implode(',', $days);
            }
        }
        if (($m['end'] ?? '') === 'count') {
            $parts['COUNT'] = max(1, min(9999, (int) ($m['count'] ?? 1)));
        } elseif (($m['end'] ?? '') === 'until' && !empty($m['until'])) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $m['until'], $this->tz);
            if (!$d) {
                throw new si_calendar_exception('Data no vàlida');
            }
            // Fins al final d'aquell dia; amb hora, UNTIL ha de ser en UTC
            $parts['UNTIL'] = $allday ? $d->format('Ymd')
                : $d->modify('+1 day -1 second')->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
        }
        return $parts;
    }

    private function set_rule($ev, $parts)
    {
        unset($ev->RRULE);
        if ($parts) {
            $ev->add('RRULE', $parts);
        }
    }

    /* ---------------------------------------------------------------------
     * Dates "com" la de l'esdeveniment principal (mateix tipus: data, UTC, zona o flotant), perquè
     * RECURRENCE-ID i EXDATE coincideixin amb les ocurrències
     * ------------------------------------------------------------------- */

    private function form($prop)
    {
        if (!$prop->hasTime()) {
            return 'date';
        }
        if ($prop->isFloating()) {
            return 'floating';
        }
        $tz = $prop->getDateTime()->getTimezone()->getName();
        return in_array($tz, ['UTC', 'Z', '+00:00'], true) ? 'utc' : $tz;
    }

    private function add_like($comp, $name, $ts, $form)
    {
        $d = (new DateTimeImmutable('@' . $ts))->setTimezone($this->tz);
        if ($form === 'date') {
            return $comp->add($name, $d->format('Ymd'), ['VALUE' => 'DATE']);
        }
        if ($form === 'floating') {
            return $comp->add($name, $d->format('Ymd\THis'));
        }
        if ($form === 'utc') {
            return $comp->add($name, $d->setTimezone(new DateTimeZone('UTC')));
        }
        return $comp->add($name, $d->setTimezone(new DateTimeZone($form)));
    }

    private function ts($prop)
    {
        return $prop->getDateTime($this->tz)->getTimestamp();
    }

    /** Totes les dates d'una propietat (EXDATE pot tenir-ne diverses) */
    private function all_ts($prop)
    {
        $out = [];
        foreach ($prop->getDateTimes($this->tz) as $d) {
            $out[] = $d->getTimestamp();
        }
        return $out;
    }

    /** Definició de la zona horària (VTIMEZONE) a partir de les transicions de PHP */
    private function vtimezone($cal, $tzid)
    {
        foreach ($cal->select('VTIMEZONE') as $vt) {
            if ((string) $vt->TZID === $tzid) {
                return;
            }
        }
        $tz = new DateTimeZone($tzid);
        $year = (int) date('Y');
        $tr = $tz->getTransitions(gmmktime(0, 0, 0, 1, 1, $year), gmmktime(0, 0, 0, 12, 31, $year));
        $vt = $cal->createComponent('VTIMEZONE', ['TZID' => $tzid], false);
        $fmt = static function ($sec) {
            $sign = $sec < 0 ? '-' : '+';
            $sec = abs($sec);
            return $sign . sprintf('%02d%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60));
        };

        if (count($tr) < 2) {
            $off = $fmt($tr[0]['offset'] ?? 0);
            $vt->add($cal->createComponent('STANDARD', ['DTSTART' => '19700101T000000', 'TZOFFSETFROM' => $off, 'TZOFFSETTO' => $off], false));
        } else {
            $ord = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth'];
            $names = ['MO' => 'monday', 'TU' => 'tuesday', 'WE' => 'wednesday', 'TH' => 'thursday', 'FR' => 'friday', 'SA' => 'saturday', 'SU' => 'sunday'];
            for ($k = 1; $k < count($tr); $k++) {
                $local = (new DateTimeImmutable('@' . $tr[$k]['ts']))->modify(($tr[$k - 1]['offset'] >= 0 ? '+' : '') . $tr[$k - 1]['offset'] . ' seconds');
                $day = (int) $local->format('j');
                $n = $day + 7 > (int) $local->format('t') ? -1 : (int) ceil($day / 7);
                $dow = strtoupper(substr($local->format('D'), 0, 2));
                $first = new DateTimeImmutable(($n === -1 ? 'last' : $ord[$n]) . ' ' . $names[$dow] . ' of ' . $local->format('F') . ' 2000');
                $vt->add($cal->createComponent($tr[$k]['isdst'] ? 'DAYLIGHT' : 'STANDARD', [
                    'DTSTART' => $first->format('Ymd') . 'T' . $local->format('His'),
                    'RRULE' => 'FREQ=YEARLY;BYMONTH=' . (int) $local->format('n') . ';BYDAY=' . $n . $dow,
                    'TZOFFSETFROM' => $fmt($tr[$k - 1]['offset']),
                    'TZOFFSETTO' => $fmt($tr[$k]['offset']),
                    'TZNAME' => $tr[$k]['abbr'],
                ], false));
            }
        }
        $cal->add($vt);
    }

    /* ---------------------------------------------------------------------
     * Construcció
     * ------------------------------------------------------------------- */

    private function touch_fields($ev, $f)
    {
        $now = new DateTime('now', new DateTimeZone('UTC'));
        $ev->DTSTAMP = $now;
        $ev->{'LAST-MODIFIED'} = $now;
        $ev->SEQUENCE = (int) (string) ($ev->SEQUENCE ?? 0) + 1;
        $ev->SUMMARY = (string) $f['summary'];
        foreach (['location' => 'LOCATION', 'description' => 'DESCRIPTION'] as $k => $prop) {
            unset($ev->{$prop});
            if (trim((string) ($f[$k] ?? '')) !== '') {
                $ev->{$prop} = (string) $f[$k];
            }
        }
    }

    /** [inici, fi] del formulari en segons (tot el dia: mitjanit a la zona de l'usuari) */
    private function form_span($f)
    {
        if (!empty($f['allday'])) {
            $s = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $f['start'], $this->tz);
            $e = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $f['end'], $this->tz);
            if (!$s || !$e) {
                throw new si_calendar_exception('Data no vàlida');
            }
            if ($e <= $s) {
                $e = $s->modify('+1 day');
            }
            return [$s->getTimestamp(), $e->getTimestamp()];
        }
        $s = (int) $f['start'];
        return [$s, max($s, (int) $f['end'])];
    }

    /**
     * Posa DTSTART/DTEND. Tot el dia: VALUE=DATE. Amb hora: en UTC si no es repeteix (vàlid a tot arreu
     * sense VTIMEZONE); si es repeteix, a la zona de l'usuari (o la que ja tenia), perquè l'hora es
     * mantingui quan canvia l'horari d'estiu.
     */
    private function set_times($cal, $ev, $f, $zoned, $keep_form = null)
    {
        [$s, $e] = $this->form_span($f);
        unset($ev->DTSTART, $ev->DTEND, $ev->DURATION);
        if (!empty($f['allday'])) {
            $this->add_like($ev, 'DTSTART', $s, 'date');
            $this->add_like($ev, 'DTEND', $e, 'date');
            return;
        }
        $form = 'utc';
        if ($keep_form !== null && $keep_form !== 'date') {
            $form = $keep_form;
        } elseif ($zoned) {
            $form = $this->tz->getName();
            if (in_array($form, ['UTC', 'Z', '+00:00'], true) || strpos($form, '/') === false) {
                $form = 'utc';
            }
        }
        if ($form !== 'utc' && $form !== 'floating') {
            $this->vtimezone($cal, $form);
        }
        $this->add_like($ev, 'DTSTART', $s, $form);
        $this->add_like($ev, 'DTEND', $e, $form);
    }

    /**
     * Esdeveniment nou o modificació d'un esdeveniment que no es repeteix (o de tota la sèrie amb
     * $scope='all'). $f: summary, location, description, allday, start, end (amb hora: segons Unix; tot el
     * dia: 'YYYY-MM-DD', fi exclusiva) i repeat (model, 'custom' = es manté la regla, null/'none' = no es
     * repeteix). Amb $existing es conserva la resta (alarmes, participants...).
     *
     * Retorna ['ics' => ..., 'split' => null|ics d'una sèrie nova (scope 'future')].
     */
    public function build($f, $existing = null, $scope = 'all', $rid = null)
    {
        if ($existing === null) {
            $cal = new VObject\Component\VCalendar(['PRODID' => '-//siensis//si_calendar//CA']);
            $ev = $cal->add('VEVENT', ['UID' => self::uuid()]);
            $this->touch_fields($ev, $f);
            $ev->SEQUENCE = 0;
            $parts = is_array($f['repeat'] ?? null) ? $this->rule_parts($f['repeat'], !empty($f['allday'])) : null;
            $this->set_times($cal, $ev, $f, (bool) $parts);
            $this->set_rule($ev, $parts);
            return ['ics' => $cal->serialize(), 'split' => null];
        }

        $cal = $this->read($existing);
        $ev = $this->master($cal);
        $recurring = isset($ev->RRULE) || isset($ev->RDATE);

        if (!$recurring || $rid === null) {
            return ['ics' => $this->edit_series($cal, $ev, $f, null), 'split' => null];
        }
        if ($scope === 'this') {
            return ['ics' => $this->edit_one($cal, $ev, $f, (int) $rid), 'split' => null];
        }
        if ($scope === 'future' && (int) $rid > $this->ts($ev->DTSTART)) {
            $new = $this->new_series_from($cal, $ev, $f, (int) $rid);
            $this->cut($cal, $ev, (int) $rid);
            return ['ics' => $cal->serialize(), 'split' => $new];
        }
        return ['ics' => $this->edit_series($cal, $ev, $f, $rid === null ? null : (int) $rid), 'split' => null];
    }

    /** Tota la sèrie (o un esdeveniment simple). $rid: ocurrència des d'on s'ha editat (per desplaçar). */
    private function edit_series($cal, $ev, $f, $rid)
    {
        $old_form = $this->form($ev->DTSTART);
        $old_allday = $old_form === 'date';
        $was_recurring = isset($ev->RRULE) || isset($ev->RDATE);
        $repeat = $f['repeat'] ?? 'custom';
        $this->touch_fields($ev, $f);

        // Desplaçament: el que s'ha mogut l'ocurrència editada s'aplica a l'inici de la sèrie
        [$fs, $fe] = $this->form_span($f);
        $delta = 0;
        if ($was_recurring && $rid !== null) {
            $delta = $fs - $rid;
            $start = $this->ts($ev->DTSTART) + $delta;
            $f = $this->shifted($f, $start, $start + ($fe - $fs));
        }

        $parts = null;
        if (is_array($repeat)) {
            $parts = $this->rule_parts($repeat, !empty($f['allday']));
        } elseif ($repeat === 'custom' && $was_recurring) {
            $parts = 'keep';
        }

        $allday_changed = $old_allday !== !empty($f['allday']);
        $keep = $was_recurring && !$allday_changed ? $old_form : null;
        $this->set_times($cal, $ev, $f, $parts !== null, $keep);

        if ($parts === null) {
            // Ja no es repeteix: fora la regla, les excepcions i les ocurrències modificades
            unset($ev->RRULE, $ev->RDATE, $ev->EXDATE);
            $this->remove_overrides($cal, $ev, null);
        } else {
            if ($parts !== 'keep') {
                $this->set_rule($ev, $parts);
            }
            if ($allday_changed) {
                unset($ev->EXDATE);
                $this->remove_overrides($cal, $ev, null);
            } elseif ($delta !== 0) {
                $this->shift_exceptions($cal, $ev, $delta, $old_form);
            }
        }
        return $cal->serialize();
    }

    private function shifted($f, $s, $e)
    {
        if (!empty($f['allday'])) {
            $f['start'] = (new DateTimeImmutable('@' . $s))->setTimezone($this->tz)->format('Y-m-d');
            $f['end'] = (new DateTimeImmutable('@' . $e))->setTimezone($this->tz)->format('Y-m-d');
        } else {
            $f['start'] = $s;
            $f['end'] = $e;
        }
        return $f;
    }

    private function shift_exceptions($cal, $ev, $delta, $form)
    {
        if (isset($ev->EXDATE)) {
            $dates = [];
            foreach ($ev->select('EXDATE') as $p) {
                $dates = array_merge($dates, $this->all_ts($p));
            }
            unset($ev->EXDATE);
            foreach ($dates as $t) {
                $this->add_like($ev, 'EXDATE', $t + $delta, $form);
            }
        }
        foreach ($cal->select('VEVENT') as $o) {
            if ($o !== $ev && isset($o->{'RECURRENCE-ID'})) {
                $t = $this->ts($o->{'RECURRENCE-ID'});
                unset($o->{'RECURRENCE-ID'});
                $this->add_like($o, 'RECURRENCE-ID', $t + $delta, $form);
            }
        }
    }

    /** Treu les ocurrències modificades (totes, o les de $from endavant) */
    private function remove_overrides($cal, $ev, $from)
    {
        foreach ($cal->select('VEVENT') as $o) {
            if ($o !== $ev && isset($o->{'RECURRENCE-ID'}) && ($from === null || $this->ts($o->{'RECURRENCE-ID'}) >= $from)) {
                $cal->remove($o);
            }
        }
    }

    private function override($cal, $ev, $rid)
    {
        foreach ($cal->select('VEVENT') as $o) {
            if ($o !== $ev && isset($o->{'RECURRENCE-ID'}) && $this->ts($o->{'RECURRENCE-ID'}) === $rid) {
                return $o;
            }
        }
        return null;
    }

    /** Només aquesta ocurrència: una còpia amb RECURRENCE-ID */
    private function edit_one($cal, $ev, $f, $rid)
    {
        $o = $this->override($cal, $ev, $rid);
        if (!$o) {
            $o = clone $ev;
            foreach (['RRULE', 'RDATE', 'EXDATE', 'RECURRENCE-ID'] as $p) {
                unset($o->{$p});
            }
            $this->add_like($o, 'RECURRENCE-ID', $rid, $this->form($ev->DTSTART));
            $cal->add($o);
        }
        $this->touch_fields($o, $f);
        $form = $this->form($ev->DTSTART);
        $this->set_times($cal, $o, $f, false, $form === 'date' ? null : $form);
        return $cal->serialize();
    }

    /** La sèrie s'acaba abans de $rid (COUNT o UNTIL) */
    private function cut($cal, $ev, $rid)
    {
        $parts = array_change_key_case($ev->RRULE ? $ev->RRULE->getParts() : [], CASE_UPPER);
        if (isset($parts['COUNT'])) {
            $parts['COUNT'] = max(1, $this->count_before($cal, $ev, $rid));
        } else {
            unset($parts['COUNT']);
            $parts['UNTIL'] = $this->form($ev->DTSTART) === 'date'
                ? (new DateTimeImmutable('@' . $rid))->setTimezone($this->tz)->modify('-1 day')->format('Ymd')
                : gmdate('Ymd\THis\Z', $rid - 1);
        }
        if ($parts) {
            $this->set_rule($ev, $parts);
        }
        if (isset($ev->EXDATE)) {
            $form = $this->form($ev->DTSTART);
            $dates = [];
            foreach ($ev->select('EXDATE') as $p) {
                $dates = array_merge($dates, $this->all_ts($p));
            }
            unset($ev->EXDATE);
            foreach ($dates as $t) {
                if ($t < $rid) {
                    $this->add_like($ev, 'EXDATE', $t, $form);
                }
            }
        }
        $this->remove_overrides($cal, $ev, $rid);
        $this->touch_seq($ev);
    }

    private function touch_seq($ev)
    {
        $now = new DateTime('now', new DateTimeZone('UTC'));
        $ev->DTSTAMP = $now;
        $ev->{'LAST-MODIFIED'} = $now;
        $ev->SEQUENCE = (int) (string) ($ev->SEQUENCE ?? 0) + 1;
    }

    /** Ocurrències de la sèrie (sense comptar EXDATE) que comencen abans de $rid */
    private function count_before($cal, $ev, $rid)
    {
        $n = 0;
        $copy = clone $cal;
        foreach ($copy->select('VEVENT') as $o) {
            if (isset($o->{'RECURRENCE-ID'})) {
                $copy->remove($o);
            }
        }
        $m = $this->master($copy);
        unset($m->EXDATE);
        $it = new VObject\Recur\EventIterator($copy, (string) $m->UID, $this->tz);
        while ($it->valid() && $it->getDtStart()->getTimestamp() < $rid && $n < 100000) {
            $n++;
            $it->next();
        }
        return $n;
    }

    /** Sèrie nova a partir de $rid amb les dades del formulari (scope 'future') */
    private function new_series_from($cal, $ev, $f, $rid)
    {
        $repeat = $f['repeat'] ?? 'custom';
        $new = new VObject\Component\VCalendar(['PRODID' => '-//siensis//si_calendar//CA']);
        foreach ($cal->select('VTIMEZONE') as $vt) {
            $new->add(clone $vt);
        }
        $n = clone $ev;
        foreach (['RRULE', 'RDATE', 'EXDATE', 'RECURRENCE-ID', 'UID'] as $p) {
            unset($n->{$p});
        }
        $n->UID = self::uuid();
        $new->add($n);
        $this->touch_fields($n, $f);
        $n->SEQUENCE = 0;

        $parts = null;
        if (is_array($repeat)) {
            $parts = $this->rule_parts($repeat, !empty($f['allday']));
        } elseif ($repeat === 'custom') {
            $parts = array_change_key_case($ev->RRULE ? $ev->RRULE->getParts() : [], CASE_UPPER);
            if (isset($parts['COUNT'])) {
                $parts['COUNT'] = max(1, (int) $parts['COUNT'] - $this->count_before($cal, $ev, $rid));
            }
            $parts = $parts ?: null;
        }
        $form = $this->form($ev->DTSTART);
        $keep = $form !== 'date' && empty($f['allday']) ? $form : null;
        $this->set_times($new, $n, $f, (bool) $parts, $keep);
        $this->set_rule($n, $parts);
        return $new->serialize();
    }

    /**
     * Esborrar una ocurrència: 'this' (EXDATE), 'future' (la sèrie s'acaba abans) o 'all'.
     * Retorna l'ics que cal desar, o null si s'ha d'esborrar tot l'objecte.
     */
    public function delete_occurrence($existing, $scope, $rid)
    {
        $cal = $this->read($existing);
        $ev = $this->master($cal);
        $rid = (int) $rid;
        if ($scope === 'all' || !(isset($ev->RRULE) || isset($ev->RDATE))) {
            return null;
        }
        if ($scope === 'future') {
            if ($rid <= $this->ts($ev->DTSTART)) {
                return null;
            }
            $this->cut($cal, $ev, $rid);
            return $cal->serialize();
        }
        if ($o = $this->override($cal, $ev, $rid)) {
            $cal->remove($o);
        }
        $this->add_like($ev, 'EXDATE', $rid, $this->form($ev->DTSTART));
        $this->touch_seq($ev);
        return $cal->serialize();
    }

    public static function uuid()
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
