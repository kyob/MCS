<?php

namespace App\Libraries\Enrichment;

/**
 * Klient RIPEstat (stat.ripe.net) — enrichment, nie stream. Darmowe API, bez klucza.
 *
 * Wywołania: GET https://stat.ripe.net/data/{call}/data.json?resource={ip}
 * Używane: abuse-contact-finder, network-info, routing-status, geolocation.
 *
 * @see https://stat.ripe.net/docs/data_api
 */
class RipestatClient
{
    private const BAZA = 'https://stat.ripe.net/data';

    /** Wywołania RIPEstat pobierane per IP (geolocation/location wycofane przez RIPEstat — 404). */
    private const WYVOLANIA = [
        'abuse-contact-finder',
        'network-info',
        'routing-status',
        'whois',
    ];

    private string $baza;
    private int $timeout;

    /** @var null|callable(string, array<string, string>, int): array{ok: bool, http_code: int, body: string, blad: string} */
    private $http;

    /**
     * @param null|callable(string, array<string, string>, int): array{ok: bool, http_code: int, body: string, blad: string} $http
     */
    public function __construct(string $baza = self::BAZA, int $timeout = 10, ?callable $http = null)
    {
        $this->baza    = rtrim(trim($baza), '/');
        $this->timeout = max(1, $timeout);
        $this->http    = $http ?? [self::class, 'httpDomyslny'];
    }

    public static function fromEnv(?callable $http = null): self
    {
        $baza = trim((string) env('mcs.ripestat.baza', self::BAZA));
        $t    = \App\Libraries\OpcjeMcs::int('mcs.ripestat.httpTimeout');
        if ($t <= 0) {
            $t = (int) env('mcs.ripestat.httpTimeout', 30);
        }

        return new self($baza !== '' ? $baza : self::BAZA, $t, $http);
    }

    /**
     * Pobiera dane RIPEstat dla IP: wszystkie wywołania z WYVOLANIA.
     *
     * @return array{ok: bool, dane: array<string, mixed>, blad: string}
     */
    public function pobierz(string $ip): array
    {
        $ip = trim($ip);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'dane' => [], 'blad' => 'Nieprawidłowy adres IP.'];
        }

        $dane = [];
        foreach (self::WYVOLANIA as $call) {
            $r = $this->get($call, $ip);
            if (! $r['ok']) {
                return ['ok' => false, 'dane' => [], 'blad' => $call . ': ' . $r['blad']];
            }
            $json = json_decode($r['body'], true);
            if (! is_array($json) || ! isset($json['data']) || ! is_array($json['data'])) {
                return ['ok' => false, 'dane' => [], 'blad' => $call . ': nieprawidłowy JSON'];
            }
            $dane[$call] = $json['data'];
        }

        return ['ok' => true, 'dane' => $dane, 'blad' => ''];
    }

    /**
     * Spłaszczony wynik do prezentacji: abuse contacts, ASN, prefix, kraj, RPKI.
     *
     * @param array<string, mixed> $dane wynik pobierz()
     *
     * @return array<string, mixed>
     */
    public function spłaszcz(array $dane): array
    {
        // abuse-contact-finder: abuse_contacts to lista stringów (e-maile).
        $abuse = $dane['abuse-contact-finder']['abuse_contacts'] ?? [];
        $abuseEmails = [];
        foreach ($abuse as $c) {
            if (is_string($c) && $c !== '') {
                $abuseEmails[] = $c;
            } elseif (is_array($c) && ! empty($c['email'])) {
                $abuseEmails[] = (string) $c['email'];
            }
        }
        // network-info: asns = lista stringów, prefix; brak holder (holder jest w whois).
        $net = $dane['network-info'] ?? [];
        $asns = $net['asns'] ?? [];
        // whois: records[0] = lista obiektów {key, value}.
        $whois = $dane['whois']['records'][0] ?? [];
        $kraj = $netname = $descr = $org = null;
        foreach ($whois as $pole) {
            if (! is_array($pole)) {
                continue;
            }
            $key = strtolower((string) ($pole['key'] ?? ''));
            $val = (string) ($pole['value'] ?? '');
            if ($key === 'country' && $kraj === null) {
                $kraj = strtoupper($val);
            } elseif ($key === 'netname' && $netname === null) {
                $netname = $val;
            } elseif ($key === 'descr' && $descr === null) {
                $descr = $val;
            } elseif ($key === 'org' && $org === null) {
                $org = $val;
            }
        }
        $routing = $dane['routing-status'] ?? [];
        $vis = $routing['visibility']['v4'] ?? null;

        return [
            'abuse_contacts' => array_values(array_unique($abuseEmails)),
            'asn'            => is_array($asns) && $asns !== [] ? (string) $asns[0] : null,
            'prefix'         => $net['prefix'] ?? null,
            'holder'         => $descr ?: $org,
            'kraj'           => $kraj,
            'netname'        => $netname,
            'ris_peers'      => is_array($vis) ? ($vis['ris_peers_seeing'] ?? null) . '/' . ($vis['total_ris_peers'] ?? null) : null,
        ];
    }

    /**
     * @return array{ok: bool, http_code: int, body: string, blad: string}
     */
    private function get(string $call, string $resource): array
    {
        $url = $this->baza . '/' . rawurlencode($call) . '/data.json?resource=' . rawurlencode($resource);

        return ($this->http)($url, ['Accept' => 'application/json'], $this->timeout);
    }

    /**
     * Domyślny transport: cURL z limitem czasu.
     *
     * @param array<string, string> $headers
     *
     * @return array{ok: bool, http_code: int, body: string, blad: string}
     */
    public static function httpDomyslny(string $url, array $headers, int $timeout): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => 'curl_init nieudane'];
        }
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => max(1, $timeout),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER     => $h,
            CURLOPT_USERAGENT      => 'MCS/1.0 (ripestat enrichment)',
        ]);
        $body = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => $err !== '' ? $err : 'błąd cURL'];
        }
        if ($code >= 400) {
            return ['ok' => false, 'http_code' => $code, 'body' => (string) $body, 'blad' => 'HTTP ' . $code];
        }

        return ['ok' => true, 'http_code' => $code, 'body' => (string) $body, 'blad' => ''];
    }
}
