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
        $t    = (int) env('mcs.ripestat.httpTimeout', 10);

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
        $abuse = $dane['abuse-contact-finder']['abuse_contacts'] ?? [];
        $abuseEmails = [];
        foreach ($abuse as $c) {
            if (is_array($c) && ! empty($c['email'])) {
                $abuseEmails[] = (string) $c['email'];
            }
        }
        $net = $dane['network-info'] ?? [];
        $whois = $dane['whois'] ?? [];
        $routing = $dane['routing-status'] ?? [];
        $rpki = $routing['validity'] ?? null;

        // whois: records = lista linii tekstowych; kraj/netname/descr z pierwszych pasujących.
        $kraj = null;
        $netname = null;
        $descr = null;
        foreach (($whois['records'][0][0] ?? []) as $linia) {
            if (is_string($linia)) {
                if ($kraj === null && preg_match('/^country:\s*(\S+)/i', $linia, $m)) {
                    $kraj = strtoupper($m[1]);
                }
                if ($netname === null && preg_match('/^netname:\s*(\S+)/i', $linia, $m)) {
                    $netname = $m[1];
                }
                if ($descr === null && preg_match('/^descr:\s*(.+)$/i', $linia, $m)) {
                    $descr = trim($m[1]);
                }
            }
        }

        return [
            'abuse_contacts' => array_values(array_unique($abuseEmails)),
            'asn'            => isset($net['asn']) ? (string) $net['asn'] : null,
            'prefix'         => $net['prefix'] ?? null,
            'holder'         => $net['holder'] ?? null,
            'kraj'           => $kraj,
            'netname'        => $netname,
            'descr'          => $descr,
            'rpki'           => is_array($rpki) ? ($rpki['state'] ?? null) : (is_string($rpki) ? $rpki : null),
            'routing_announced' => $routing['announced'] ?? null,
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
