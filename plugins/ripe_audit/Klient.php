<?php

namespace McsPluginy\ripe_audit;

/**
 * Klient RIPE REST DB + RIPEstat dla audytu obiektów AS — darmowe, bez klucza.
 *
 * - aut-num:        GET {ripe}/ripe/aut-num/AS{n}.json
 * - inetnumy org-a: GET {ripe}/search.json?query-string={org}&inverse-attribute=org&inverse-attribute=mbrs-by-ref&type-filter=inetnum
 * - route AS-a:     GET {ripe}/search.json?query-string=AS{n}&inverse-attribute=origin&type-filter=route&type-filter=route6
 * - ROA:            GET {stat}/rpki-validation/data.json?resource=AS{n}&prefix={prefix}
 */
class Klient
{
    private const RIPE_DOMYSLNY = 'https://rest.db.ripe.net';
    private const STAT_DOMYSLNY = 'https://stat.ripe.net/data';

    private string $ripe;
    private string $stat;
    private int $timeout;

    /** @var null|callable(string, int): array{ok: bool, http_code: int, body: string, blad: string} */
    private $http;

    /**
     * @param null|callable(string, int): array{ok: bool, http_code: int, body: string, blad: string} $http
     */
    public function __construct(?string $ripe = null, ?string $stat = null, int $timeout = 20, ?callable $http = null)
    {
        $this->ripe    = rtrim(trim($ripe ?? self::RIPE_DOMYSLNY), '/');
        $this->stat    = rtrim(trim($stat ?? self::STAT_DOMYSLNY), '/');
        $this->timeout = max(1, $timeout);
        $this->http    = $http ?? [self::class, 'httpDomyslny'];
    }

    /**
     * Obiekt aut-num: org, abuse-c (bezpośredni).
     *
     * @return array{ok: bool, org: ?string, abuse_c: ?string, blad: string}
     */
    public function autNum(int $asn): array
    {
        $r = $this->get($this->ripe . '/ripe/aut-num/AS' . $asn . '.json');
        if (! $r['ok']) {
            return ['ok' => false, 'org' => null, 'abuse_c' => null, 'blad' => $r['blad']];
        }
        $o = $this->pierwszyObiekt($r['body']);
        if ($o === null) {
            return ['ok' => false, 'org' => null, 'abuse_c' => null, 'blad' => 'aut-num AS' . $asn . ': brak obiektu'];
        }
        $a = $this->atrybuty($o);

        return ['ok' => true, 'org' => $a['org'][0] ?? null, 'abuse_c' => $a['abuse-c'][0] ?? null, 'blad' => ''];
    }

    /**
     * abuse-c na poziomie organisation.
     *
     * @return array{ok: bool, abuse_c: ?string, blad: string}
     */
    public function abuseCOrga(string $org): array
    {
        $r = $this->get($this->ripe . '/ripe/organisation/' . rawurlencode($org) . '.json');
        if (! $r['ok']) {
            return ['ok' => false, 'abuse_c' => null, 'blad' => $r['blad']];
        }
        $o = $this->pierwszyObiekt($r['body']);
        $a = $o === null ? [] : $this->atrybuty($o);

        return ['ok' => true, 'abuse_c' => $a['abuse-c'][0] ?? null, 'blad' => ''];
    }

    /**
     * Inetnumy należące do org (inverse org + mbrs-by-ref).
     *
     * @return array{ok: bool, obiekty: list<array{zakres: string, descr: ?string, abuse_c: ?string}>, blad: string}
     */
    public function inetnumyOrga(string $org): array
    {
        $url = $this->ripe . '/search.json?query-string=' . rawurlencode($org)
            . '&inverse-attribute=org&inverse-attribute=mbrs-by-ref&type-filter=inetnum';
        $r = $this->get($url);
        if (! $r['ok']) {
            return ['ok' => false, 'obiekty' => [], 'blad' => $r['blad']];
        }
        $out = [];
        foreach ($this->obiekty($r['body']) as $o) {
            if (($o['type'] ?? '') !== 'inetnum') {
                continue; // inverse mbrs-by-ref łapie też person/role/org
            }
            $a = $this->atrybuty($o);
            $pk = $o['primary-key']['attribute'][0]['value'] ?? '';
            $out[] = [
                'zakres'   => (string) $pk,
                'descr'    => $a['descr'][0] ?? null,
                'abuse_c'  => $a['abuse-c'][0] ?? null,
            ];
        }

        return ['ok' => true, 'obiekty' => $out, 'blad' => ''];
    }

    /**
     * Route/route6 ogłaszane przez AS (inverse origin).
     *
     * @return array{ok: bool, obiekty: list<array{prefix: string, typ: string, descr: ?string}>, blad: string}
     */
    public function routeAsa(int $asn): array
    {
        $url = $this->ripe . '/search.json?query-string=AS' . $asn
            . '&inverse-attribute=origin&type-filter=route&type-filter=route6';
        $r = $this->get($url);
        if (! $r['ok']) {
            return ['ok' => false, 'obiekty' => [], 'blad' => $r['blad']];
        }
        $out = [];
        foreach ($this->obiekty($r['body']) as $o) {
            $a  = $this->atrybuty($o);
            $pk = (string) ($o['primary-key']['attribute'][0]['value'] ?? '');
            $out[] = [
                'prefix' => $pk,
                'typ'    => (string) $o['type'],
                'descr'  => $a['descr'][0] ?? null,
            ];
        }

        return ['ok' => true, 'obiekty' => $out, 'blad' => ''];
    }

    /**
     * Walidacja ROA dla (asn, prefix) przez RIPEstat.
     *
     * @return array{ok: bool, status: ?string, blad: string}
     */
    public function roa(int $asn, string $prefix): array
    {
        $url = $this->stat . '/rpki-validation/data.json?resource=AS' . $asn . '&prefix=' . rawurlencode($prefix);
        $r   = $this->get($url);
        if (! $r['ok']) {
            return ['ok' => false, 'status' => null, 'blad' => $r['blad']];
        }
        $json = json_decode($r['body'], true);
        $data = is_array($json) ? ($json['data'] ?? null) : null;
        if (! is_array($data)) {
            return ['ok' => false, 'status' => null, 'blad' => 'rpki-validation: nieprawidłowy JSON'];
        }
        $surowyStatus = isset($data['status']) && is_string($data['status']) ? strtolower(trim($data['status'])) : '';
        // tak jak w pluginie rpki: invalid_* → invalid, unknown → not_found
        $mapaStatusow = [
            'valid'          => 'valid',
            'invalid'        => 'invalid',
            'invalid_asn'    => 'invalid',
            'invalid_length' => 'invalid',
            'not_found'      => 'not_found',
            'unknown'        => 'not_found',
        ];
        if (! isset($mapaStatusow[$surowyStatus])) {
            return ['ok' => false, 'status' => null, 'blad' => 'rpki-validation: brak lub nieznany status'];
        }

        return ['ok' => true, 'status' => $mapaStatusow[$surowyStatus], 'blad' => ''];
    }

    /**
     * @return array{ok: bool, http_code: int, body: string, blad: string}
     */
    private function get(string $url): array
    {
        $r = ($this->http)($url, $this->timeout);
        if ($r['ok'] && $r['http_code'] >= 400) {
            return ['ok' => false, 'http_code' => $r['http_code'], 'body' => '', 'blad' => 'HTTP ' . $r['http_code']];
        }

        return $r['ok'] ? $r : ($this->http)($url, $this->timeout);
    }

    /** @return list<array<string, mixed>> */
    private function obiekty(string $body): array
    {
        $json = json_decode($body, true);
        $objs = is_array($json) ? ($json['objects']['object'] ?? []) : [];

        return is_array($objs) ? $objs : [];
    }

    /** @return array<string, mixed>|null */
    private function pierwszyObiekt(string $body): ?array
    {
        $objs = $this->obiekty($body);

        return $objs === [] ? null : $objs[0];
    }

    /** @return array<string, list<string>> */
    private function atrybuty(array $obiekt): array
    {
        $out = [];
        foreach (($obiekt['attributes']['attribute'] ?? []) as $a) {
            if (! is_array($a) || ! isset($a['name'], $a['value'])) {
                continue;
            }
            $out[(string) $a['name']][] = (string) $a['value'];
        }

        return $out;
    }

    /**
     * @return array{ok: bool, http_code: int, body: string, blad: string}
     */
    public static function httpDomyslny(string $url, int $timeout): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => 'curl_init nieudane'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_USERAGENT      => 'mcs-ripe-audit/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => $err !== '' ? $err : 'błąd cURL'];
        }

        return ['ok' => true, 'http_code' => $code, 'body' => (string) $body, 'blad' => ''];
    }
}
