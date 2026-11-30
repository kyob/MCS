<?php

namespace McsPluginy\ioda;

/**
 * Klient IODA HTTP API v2 (Georgia Tech) — darmowe, bez klucza.
 *
 * GET {baza}/outages/alerts?entityType=asn|country&entityCode=...&from=...&until=...
 * Odpowiedź: {type, data: [{datasource, entity{code,type,name}, time, level, value, ...}]}.
 *
 * @see https://api.ioda.inetintel.cc.gatech.edu/v2/
 */
class Klient
{
    private const BAZA_DOMYSLNA = 'https://api.ioda.inetintel.cc.gatech.edu/v2';

    private string $baza;
    private int $timeout;

    /** @var null|callable(string, int): array{ok: bool, http_code: int, body: string, blad: string} */
    private $http;

    /**
     * @param null|callable(string, int): array{ok: bool, http_code: int, body: string, blad: string} $http
     */
    public function __construct(string $baza = self::BAZA_DOMYSLNA, int $timeout = 15, ?callable $http = null)
    {
        $this->baza    = rtrim(trim($baza), '/');
        $this->timeout = max(1, $timeout);
        $this->http    = $http ?? [self::class, 'httpDomyslny'];
    }

    public static function fromOpcje(?callable $http = null): self
    {
        $baza = trim((string) \App\Libraries\OpcjeMcs::tekst('mcs.ioda.baza'));
        $t    = \App\Libraries\OpcjeMcs::int('mcs.ioda.httpTimeout');

        return new self($baza !== '' ? $baza : self::BAZA_DOMYSLNA, $t > 0 ? $t : 15, $http);
    }

    /**
     * Alerty outage dla encji (asn/country) w oknie czasowym.
     *
     * @return array{ok: bool, http_code: int, data: list<array<string, mixed>>, blad: string}
     */
    public function pobierzAlerty(string $entityType, string $entityCode, int $from, int $until): array
    {
        $url = $this->baza . '/outages/alerts?entityType=' . rawurlencode($entityType)
            . '&entityCode=' . rawurlencode($entityCode)
            . '&from=' . $from . '&until=' . $until . '&limit=500';

        $r = ($this->http)($url, $this->timeout);
        if (! $r['ok']) {
            return ['ok' => false, 'http_code' => $r['http_code'], 'data' => [], 'blad' => $r['blad']];
        }
        $json = json_decode($r['body'], true);
        if (! is_array($json) || ($json['error'] ?? null) !== null) {
            return ['ok' => false, 'http_code' => $r['http_code'], 'data' => [], 'blad' => 'IODA: ' . (string) ($json['error'] ?? 'nieprawidłowy JSON')];
        }
        $data = $json['data'] ?? [];

        return ['ok' => true, 'http_code' => $r['http_code'], 'data' => is_array($data) ? array_values($data) : [], 'blad' => ''];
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
            CURLOPT_TIMEOUT        => max(1, $timeout),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_USERAGENT      => 'MCS/1.0 (ioda outage monitor)',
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
