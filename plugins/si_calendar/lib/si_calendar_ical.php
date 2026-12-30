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
                $rid = isset($o->{'RECURRENCE-ID'}) ? $o->{'RECURRENCE-ID'}->getDateTime()->getTimestamp() : $s;
                $out[] = [$s, $e, $this->allday($o), $rid, (string) ($o->SUMMARY ?? $ev->SUMMARY ?? '')];
            }
            return $out;
        }

        [$s, $e] = $this->span($ev);
        if ($s < $to && max($e, $s + 1) > $from) {
            $out[] = [$s, $e, $this->allday($ev), null, (string) ($ev->SUMMARY ?? '')];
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

    /**
     * Construeix l'iCalendar a desar. $f: summary, location, description, allday, start, end
     * (amb hora: segons Unix; tot el dia: 'YYYY-MM-DD', fi exclusiva). Amb $existing, modifica
     * l'esdeveniment principal i conserva la resta (alarmes, participants...).
     */
    public function build($f, $existing = null)
    {
        if ($existing !== null) {
            $cal = $this->read($existing);
            $ev = $this->master($cal);
            $ev->SEQUENCE = (int) (string) ($ev->SEQUENCE ?? 0) + 1;
        } else {
            $cal = new VObject\Component\VCalendar(['PRODID' => '-//siensis//si_calendar//CA']);
            $ev = $cal->add('VEVENT', ['UID' => self::uuid()]);
        }

        $now = new DateTime('now', new DateTimeZone('UTC'));
        $ev->DTSTAMP = $now;
        $ev->{'LAST-MODIFIED'} = $now;
        $ev->SUMMARY = (string) $f['summary'];

        foreach (['location' => 'LOCATION', 'description' => 'DESCRIPTION'] as $k => $prop) {
            unset($ev->{$prop});
            if (trim((string) ($f[$k] ?? '')) !== '') {
                $ev->{$prop} = (string) $f[$k];
            }
        }

        unset($ev->DTSTART, $ev->DTEND, $ev->DURATION);
        if (!empty($f['allday'])) {
            $s = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $f['start'], new DateTimeZone('UTC'));
            $e = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $f['end'], new DateTimeZone('UTC'));
            if (!$s || !$e) {
                throw new si_calendar_exception('Data no vàlida');
            }
            if ($e <= $s) {
                $e = $s->modify('+1 day');
            }
            $ev->add('DTSTART', $s->format('Ymd'), ['VALUE' => 'DATE']);
            $ev->add('DTEND', $e->format('Ymd'), ['VALUE' => 'DATE']);
        } else {
            $s = (int) $f['start'];
            $e = max($s, (int) $f['end']);
            // En UTC: vàlid a tot arreu sense haver d'incloure la definició de la zona (VTIMEZONE)
            $ev->DTSTART = new DateTime('@' . $s);
            $ev->DTEND = new DateTime('@' . $e);
        }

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
