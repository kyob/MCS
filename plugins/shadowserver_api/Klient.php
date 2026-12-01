<?php

namespace McsPluginy\shadowserver_api;

/**
 * Klient Shadowserver API v2 (transform.shadowserver.org/api2).
 *
 * Każde wywołanie: POST JSON + nagłówek HMAC2 = HMAC-SHA256(secret, body).
 * Klucz i secret z ~/.shadowserver.api lub opcji mcs.shadowserver.apiKey/apiSecret.
 *
 * @see https://github.com/The-Shadowserver-Foundation/api_utils/wiki/call_api-Documentation
 */
class Klient
{
    private const BAZA = 'https://transform.shadowserver.org/api2';

    private string $apiKey;
    private string $apiSecret;
    private int $timeout;

    /** @var null|callable(string $url, array $headers, string $body, int $timeout): array{ok: bool, http_code: int, body: string, blad: string} */
    private $http;

    /**
     * @param null|callable(string, array, string, int): array{ok: bool, http_code: int, body: string, blad: string} $http
     */
    public function __construct(string $apiKey = '', string $apiSecret = '', int $timeout = 30, ?callable $http = null)
    {
        $this->apiKey    = trim($apiKey);
        $this->apiSecret = trim($apiSecret);
        $this->timeout   = max(1, $timeout);
        $this->http      = $http ?? [self::class, 'httpDomyslny'];
    }

    public static function fromOpcje(?callable $http = null): self
    {
        $key    = trim((string) \App\Libraries\OpcjeMcs::tekst('mcs.shadowserver.apiKey'));
        $secret = trim((string) \App\Libraries\OpcjeMcs::tekst('mcs.shadowserver.apiSecret'));
        if ($secret === '') {
            $secret = trim((string) env('mcs.shadowserver.apiSecret', ''));
        }
        $t = \App\Libraries\OpcjeMcs::int('mcs.shadowserver.httpTimeout');

        return new self($key, $secret, $t > 0 ? $t : 30, $http);
    }

    public function maKlucz(): bool
    {
        return $this->apiKey !== '' && $this->apiSecret !== '';
    }

    /**
     * Wywołanie API: POST {baza}/{ścieżka} z HMAC2.
     *
     * @return array{ok: bool, http_code: int, data: mixed, blad: string}
     */
    public function call(string $sciezka, array $payload = []): array
    {
        if (! $this->maKlucz()) {
            return ['ok' => false, 'http_code' => 0, 'data' => null, 'blad' => 'brak klucza API (przycisk Klucz na karcie Shadowserver API: apiKey + apiSecret)'];
        }
        $body = json_encode($payload + ['apikey' => $this->apiKey], JSON_UNESCAPED_SLASHES) ?: '{}';
        $hmac = hash_hmac('sha256', $body, $this->apiSecret);
        $url  = self::BAZA . '/' . ltrim($sciezka, '/');
        $r    = ($this->http)($url, ['HMAC2: ' . $hmac, 'Content-Type: application/json'], $body, $this->timeout);
        if (! $r['ok']) {
            return ['ok' => false, 'http_code' => 0, 'data' => null, 'blad' => $r['blad']];
        }
        if ($r['http_code'] !== 200) {
            return ['ok' => false, 'http_code' => $r['http_code'], 'data' => null, 'blad' => 'HTTP ' . $r['http_code'] . ': ' . mb_substr($r['body'], 0, 200)];
        }
        $json = json_decode($r['body'], true);
        if (! is_array($json)) {
            return ['ok' => false, 'http_code' => $r['http_code'], 'data' => null, 'blad' => 'nieprawidłowy JSON'];
        }
        if (isset($json['error'])) {
            return ['ok' => false, 'http_code' => $r['http_code'], 'data' => null, 'blad' => (string) $json['error']];
        }

        return ['ok' => true, 'http_code' => 200, 'data' => $json, 'blad' => ''];
    }

    /** Health: /test/ping. */
    public function ping(): array
    {
        return $this->call('test/ping');
    }

    /**
     * Lista dostępnych programów raportów.
     *
     * @return array{ok: bool, programy: list<string>, blad: string}
     */
    public function programy(): array
    {
        $r = $this->call('programs/list');
        if (! $r['ok']) {
            return ['ok' => false, 'programy' => [], 'blad' => $r['blad']];
        }
        $d = is_array($r['data']) ? $r['data'] : [];
        $lista = $d['programs'] ?? $d;

        return ['ok' => true, 'programy' => is_array($lista) ? array_values(array_map('strval', $lista)) : [], 'blad' => ''];
    }

    /**
     * Raporty (reports/query) dla własnego ASN z zakresu dat (YYYY-MM-DD:YYYY-MM-DD).
     * Odpowiedź API to bezpośrednia tablica eventów.
     *
     * @return array{ok: bool, dane: list<array<string, mixed>>, blad: string}
     */
    public function raportyAsn(int $asn, string $zakresDat, int $limit = 1000): array
    {
        $r = $this->call('reports/query', [
            'query' => ['asn' => $asn],
            'date'  => $zakresDat,
            'limit' => max(1, min(10000, $limit)),
        ]);
        if (! $r['ok']) {
            return ['ok' => false, 'dane' => [], 'blad' => $r['blad']];
        }
        $wiersze = is_array($r['data']) ? $r['data'] : [];
        if (! array_is_list($wiersze)) {
            return ['ok' => false, 'dane' => [], 'blad' => 'brak danych w odpowiedzi'];
        }

        return ['ok' => true, 'dane' => array_values(array_filter($wiersze, 'is_array')), 'blad' => ''];
    }

    /**
     * @return array{ok: bool, http_code: int, body: string, blad: string}
     */
    public static function httpDomyslny(string $url, array $headers, string $body, int $timeout): array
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
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'mcs-shadowserver-api/1.0',
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => $err !== '' ? $err : 'błąd cURL'];
        }

        return ['ok' => true, 'http_code' => $code, 'body' => (string) $resp, 'blad' => ''];
    }
}
