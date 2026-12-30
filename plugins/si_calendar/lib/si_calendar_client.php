<?php

/**
 * si_calendar — client CalDAV (RFC 4791) mínim en PHP pur (cURL)
 *
 * Seguretat:
 *  - Només https i només els servidors permesos (ho comprova si_calendar::check_url abans de crear-lo).
 *  - No segueix redireccions a altres servidors i rebutja qualsevol href que surti del servidor.
 *  - Verifica sempre el certificat (opcionalment amb un fitxer CA propi, per a NAS amb certificat propi).
 *  - Límit de mida de resposta i temps d'espera.
 *
 * Llicència: GPL-3.0-or-later
 */
class si_calendar_exception extends Exception
{
}

class si_calendar_client
{
    public const NS = 'xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:cs="http://calendarserver.org/ns/" xmlns:a="http://apple.com/ns/ical/"';

    /** @var string esquema://servidor[:port] */
    private $origin;

    /** @var string URL inicial (pot ser només el servidor) */
    private $base;

    private $user;
    private $pass;
    private $opts;

    public function __construct($url, $user, $pass, $opts = [])
    {
        $p = parse_url($url);
        if (empty($p['scheme']) || strtolower($p['scheme']) !== 'https' || empty($p['host'])) {
            throw new si_calendar_exception('URL no vàlida (cal https)');
        }

        $this->origin = 'https://' . strtolower($p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '');
        $this->base = $this->origin . (isset($p['path']) && $p['path'] !== '' ? $p['path'] : '/');
        $this->user = (string) $user;
        $this->pass = (string) $pass;
        $this->opts = $opts + ['timeout' => 15, 'ca_file' => '', 'max_bytes' => 20 * 1024 * 1024];
    }

    /** URL absoluta d'un href del servidor; null si surt del servidor */
    public function url($href)
    {
        $href = trim((string) $href);
        if ($href === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $href)) {
            $p = parse_url($href);
            $origin = 'https://' . strtolower($p['host'] ?? '') . (isset($p['port']) ? ':' . (int) $p['port'] : '');
            return strtolower($p['scheme']) === 'https' && $origin === $this->origin ? $href : null;
        }
        return $this->origin . ($href[0] === '/' ? '' : '/') . $href;
    }

    /** Ruta (href) d'una URL del servidor */
    public function path($url)
    {
        $p = parse_url($url);
        return ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /**
     * Petició HTTP. Retorna [codi, capçaleres (minúscules), cos].
     */
    /** @var CurlHandle|null connexió reutilitzada */
    private $ch;

    private $auth = CURLAUTH_BASIC;

    public function request($method, $url, $body = null, $headers = [])
    {
        if ($this->url($url) === null) {
            throw new si_calendar_exception('Adreça fora del servidor configurat');
        }

        $resp_headers = [];
        $data = '';
        $max = (int) $this->opts['max_bytes'];

        // Una sola connexió per a totes les peticions (keep-alive): estalvia una negociació TLS per petició
        if (!$this->ch) {
            $this->ch = curl_init();
        } else {
            curl_reset($this->ch);
        }
        $ch = $this->ch;
        $opts = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            // Basic d'entrada (només https): sense la petició de més que fa cURL per esbrinar el mètode.
            // Si el servidor demana Digest, es canvia (vegeu més avall).
            CURLOPT_HTTPAUTH => $this->auth,
            CURLOPT_USERPWD => $this->user . ':' . $this->pass,
            CURLOPT_HTTPHEADER => array_merge(['User-Agent: si_calendar'], $headers),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(10, (int) $this->opts['timeout']),
            CURLOPT_TIMEOUT => (int) $this->opts['timeout'],
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$resp_headers) {
                if (strpos($line, ':') !== false) {
                    [$k, $v] = explode(':', $line, 2);
                    $resp_headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$data, $max) {
                $data .= $chunk;
                return strlen($data) > $max ? 0 : strlen($chunk); // massa gran: s'atura
            },
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if (!empty($this->opts['ca_file'])) {
            $opts[CURLOPT_CAINFO] = $this->opts['ca_file'];
        }
        curl_setopt_array($ch, $opts);

        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($code === 401 && $this->auth === CURLAUTH_BASIC
            && stripos($resp_headers['www-authenticate'] ?? '', 'digest') === 0) {
            $this->auth = CURLAUTH_DIGEST;
            return $this->request($method, $url, $body, $headers);
        }

        if ($ok === false && $code === 0) {
            throw new si_calendar_exception('No es pot connectar amb el servidor: ' . $err);
        }
        if (strlen($data) > $max) {
            throw new si_calendar_exception('Resposta massa gran del servidor');
        }
        if ($code === 401) {
            throw new si_calendar_exception('Usuari o contrasenya incorrectes', 401);
        }

        return [$code, $resp_headers, $data];
    }

    private function xml($body)
    {
        $doc = new DOMDocument();
        // Sense entitats externes ni xarxa (LIBXML_NONET); PHP 8 ja no carrega entitats externes
        if ($body === '' || !@$doc->loadXML($body, LIBXML_NONET | LIBXML_NOBLANKS)) {
            throw new si_calendar_exception('Resposta XML no vàlida del servidor');
        }
        $x = new DOMXPath($doc);
        $x->registerNamespace('d', 'DAV:');
        $x->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
        $x->registerNamespace('cs', 'http://calendarserver.org/ns/');
        $x->registerNamespace('a', 'http://apple.com/ns/ical/');
        return $x;
    }

    public function propfind($url, $props, $depth = '0')
    {
        [$code, , $body] = $this->request('PROPFIND', $url,
            '<?xml version="1.0" encoding="utf-8"?><d:propfind ' . self::NS . '><d:prop>' . $props . '</d:prop></d:propfind>',
            ['Depth: ' . $depth, 'Content-Type: application/xml; charset=utf-8']);
        if ($code !== 207) {
            throw new si_calendar_exception('PROPFIND ha retornat ' . $code, $code);
        }
        return $this->xml($body);
    }

    /* ---------------------------------------------------------------------
     * Descobriment
     * ------------------------------------------------------------------- */

    /** Principal de l'usuari: /.well-known/caldav (amb redireccions dins del servidor) o la URL donada */
    public function principal()
    {
        $tries = [$this->base];
        if (rtrim(parse_url($this->base, PHP_URL_PATH) ?: '/', '/') === '') {
            array_unshift($tries, $this->origin . '/.well-known/caldav');
        }

        foreach ($tries as $url) {
            for ($i = 0; $i < 4; $i++) {
                [$code, $h, $body] = $this->request('PROPFIND', $url,
                    '<?xml version="1.0" encoding="utf-8"?><d:propfind ' . self::NS . '><d:prop><d:current-user-principal/></d:prop></d:propfind>',
                    ['Depth: 0', 'Content-Type: application/xml; charset=utf-8']);
                if (in_array($code, [301, 302, 303, 307, 308]) && !empty($h['location'])) {
                    $next = $this->url($h['location']);
                    if ($next === null) {
                        throw new si_calendar_exception('El servidor redirigeix a un altre servidor');
                    }
                    $url = $next;
                    continue;
                }
                if ($code === 207) {
                    $href = trim($this->xml($body)->evaluate('string(//d:current-user-principal/d:href)'));
                    if ($href !== '' && ($p = $this->url($href))) {
                        return $p;
                    }
                }
                break;
            }
        }

        throw new si_calendar_exception('No s\'ha trobat el compte CalDAV en aquesta adreça');
    }

    /** Carpeta de calendaris d'un principal */
    public function home($principal_url)
    {
        $x = $this->propfind($principal_url, '<c:calendar-home-set/>');
        $href = trim($x->evaluate('string(//c:calendar-home-set/d:href)'));
        return $href !== '' ? $this->url($href) : null;
    }

    /** Principals que han delegat els seus calendaris a l'usuari (DAViCal, Apple): [url => can_write] */
    public function delegations($principal_url)
    {
        $out = [];
        try {
            $x = $this->propfind($principal_url, '<cs:calendar-proxy-read-for/><cs:calendar-proxy-write-for/>');
            foreach (['read' => false, 'write' => true] as $kind => $w) {
                foreach ($x->query('//cs:calendar-proxy-' . $kind . '-for/d:href') as $h) {
                    if ($u = $this->url($h->textContent)) {
                        $u = preg_replace('#calendar-proxy-(read|write)/?$#', '', $u);
                        $out[$u] = ($out[$u] ?? false) || $w;
                    }
                }
            }
        } catch (si_calendar_exception $e) {
            // Servidor sense delegació: cap
        }
        return $out;
    }

    private const CAL_PROPS = '<d:resourcetype/><d:displayname/><a:calendar-color/><cs:getctag/><d:sync-token/>'
        . '<c:supported-calendar-component-set/><d:current-user-privilege-set/><d:owner/>';

    /** Calendaris d'esdeveniments d'una carpeta (Depth 1) o d'un calendari concret (Depth 0) */
    public function calendars($url, $depth = '1')
    {
        $x = $this->propfind($url, self::CAL_PROPS, $depth);
        $out = [];
        foreach ($x->query('//d:response') as $r) {
            if (!$x->query('.//d:resourcetype/c:calendar', $r)->length) {
                continue;
            }
            $comps = [];
            foreach ($x->query('.//c:supported-calendar-component-set/c:comp', $r) as $c) {
                $comps[] = strtoupper($c->getAttribute('name'));
            }
            if ($comps && !in_array('VEVENT', $comps)) {
                continue; // només tasques (VTODO), etc.
            }
            $href = $this->url($x->evaluate('string(d:href)', $r));
            if (!$href) {
                continue;
            }
            $privs = [];
            foreach ($x->query('.//d:current-user-privilege-set/d:privilege/*', $r) as $p) {
                $privs[] = $p->localName;
            }
            $color = trim($x->evaluate('string(.//a:calendar-color)', $r));
            $out[] = [
                'href' => $this->path($href),
                'name' => trim($x->evaluate('string(.//d:displayname)', $r)) ?: basename(rtrim($this->path($href), '/')),
                'color' => preg_match('/^#[0-9a-f]{6}/i', $color) ? substr($color, 0, 7) : '',
                'ctag' => trim($x->evaluate('string(.//cs:getctag)', $r)) ?: trim($x->evaluate('string(.//d:sync-token)', $r)),
                // Sense informació de permisos, se suposa que es pot escriure i el servidor dirà que no
                'can_write' => !$privs || (bool) array_intersect($privs, ['all', 'write', 'write-content', 'bind']),
                'owner' => trim($x->evaluate('string(.//d:owner/d:href)', $r)),
            ];
        }
        return $out;
    }

    /** Tots els calendaris visibles per a l'usuari: propis i delegats */
    public function discover()
    {
        $principal = $this->principal();
        $cals = [];
        if ($home = $this->home($principal)) {
            $me = rtrim($this->path($principal), '/');
            foreach ($this->calendars($home) as $c) {
                // Alguns servidors (p. ex. Synology) posen els calendaris que altres usuaris t'han compartit
                // dins la teva carpeta: es reconeixen perquè el propietari (DAV:owner) és un altre
                $owner = $c['owner'] !== '' ? rtrim($this->path($this->url($c['owner']) ?? $c['owner']), '/') : $me;
                $c['shared'] = $owner !== $me;
                $cals[$c['href']] = $c;
            }
        }
        foreach ($this->delegations($principal) as $p => $w) {
            try {
                if ($home = $this->home($p)) {
                    foreach ($this->calendars($home) as $c) {
                        $c['shared'] = true;
                        $c['can_write'] = $c['can_write'] && $w;
                        $cals[$c['href']] = $cals[$c['href']] ?? $c;
                    }
                }
            } catch (si_calendar_exception $e) {
            }
        }
        return ['principal' => $this->path($principal), 'calendars' => array_values($cals)];
    }

    /* ---------------------------------------------------------------------
     * Esdeveniments
     * ------------------------------------------------------------------- */

    /** Etiquetes dels esdeveniments que toquen un interval: [href => etag]; amb $data, també el contingut */
    public function query($cal_href, $from, $to, $data = false)
    {
        $range = '<c:time-range start="' . gmdate('Ymd\THis\Z', $from) . '" end="' . gmdate('Ymd\THis\Z', $to) . '"/>';
        [$code, , $body] = $this->request('REPORT', $this->url($cal_href),
            '<?xml version="1.0" encoding="utf-8"?><c:calendar-query ' . self::NS . '><d:prop><d:getetag/>'
            . ($data ? '<c:calendar-data/>' : '') . '</d:prop><c:filter><c:comp-filter name="VCALENDAR">'
            . '<c:comp-filter name="VEVENT">' . $range . '</c:comp-filter></c:comp-filter></c:filter></c:calendar-query>',
            ['Depth: 1', 'Content-Type: application/xml; charset=utf-8']);
        if ($code !== 207) {
            throw new si_calendar_exception('REPORT ha retornat ' . $code, $code);
        }
        return $this->responses($this->xml($body), $data);
    }

    /** Contingut de diversos esdeveniments: [href => [etag, ics]] */
    public function multiget($cal_href, $hrefs)
    {
        $out = [];
        foreach (array_chunk(array_values($hrefs), 50) as $chunk) {
            $h = '';
            foreach ($chunk as $href) {
                $h .= '<d:href>' . htmlspecialchars($href, ENT_XML1) . '</d:href>';
            }
            [$code, , $body] = $this->request('REPORT', $this->url($cal_href),
                '<?xml version="1.0" encoding="utf-8"?><c:calendar-multiget ' . self::NS . '><d:prop><d:getetag/><c:calendar-data/></d:prop>'
                . $h . '</c:calendar-multiget>',
                ['Depth: 1', 'Content-Type: application/xml; charset=utf-8']);
            if ($code !== 207) {
                throw new si_calendar_exception('REPORT ha retornat ' . $code, $code);
            }
            $out += $this->responses($this->xml($body), true);
        }
        return $out;
    }

    private function responses($x, $data)
    {
        $out = [];
        foreach ($x->query('//d:response') as $r) {
            $url = $this->url($x->evaluate('string(d:href)', $r));
            $etag = trim($x->evaluate('string(.//d:getetag)', $r));
            if (!$url || $etag === '') {
                continue;
            }
            $href = $this->path($url);
            $out[$href] = $data ? [$etag, (string) $x->evaluate('string(.//c:calendar-data)', $r)] : $etag;
        }
        return $out;
    }

    /**
     * Desa un esdeveniment. Sense $etag, només si no existeix (If-None-Match); amb $etag, només si no ha
     * canviat al servidor (If-Match). Retorna l'etag nou o null si el servidor no el dona.
     */
    public function put($href, $ics, $etag = null)
    {
        $headers = ['Content-Type: text/calendar; charset=utf-8'];
        $headers[] = $etag === null ? 'If-None-Match: *' : 'If-Match: ' . $etag;
        [$code, $h] = $this->request('PUT', $this->url($href), $ics, $headers);
        if ($code === 412) {
            throw new si_calendar_exception('L\'esdeveniment ha canviat en un altre dispositiu', 412);
        }
        if ($code === 403) {
            throw new si_calendar_exception('No tens permís per modificar aquest calendari', 403);
        }
        if ($code < 200 || $code >= 300) {
            throw new si_calendar_exception('El servidor ha retornat ' . $code . ' en desar', $code);
        }
        return $h['etag'] ?? null;
    }

    public function delete($href, $etag = null)
    {
        $headers = $etag !== null ? ['If-Match: ' . $etag] : [];
        [$code] = $this->request('DELETE', $this->url($href), null, $headers);
        if ($code === 412) {
            throw new si_calendar_exception('L\'esdeveniment ha canviat en un altre dispositiu', 412);
        }
        if ($code === 403) {
            throw new si_calendar_exception('No tens permís per modificar aquest calendari', 403);
        }
        if ($code !== 404 && ($code < 200 || $code >= 300)) {
            throw new si_calendar_exception('El servidor ha retornat ' . $code . ' en esborrar', $code);
        }
    }

    /** Etag i contingut actuals d'un esdeveniment */
    public function get($href)
    {
        [$code, $h, $body] = $this->request('GET', $this->url($href));
        if ($code !== 200) {
            throw new si_calendar_exception('GET ha retornat ' . $code, $code);
        }
        return [$h['etag'] ?? '', $body];
    }
}
