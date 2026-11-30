<?php

namespace McsPluginy\kev_epss;

/**
 * HTTPS GET do publicznych źródeł CISA KEV i FIRST EPSS. Bez klucza API.
 */
final class Klient
{
    public const KEV_URL = 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json';

    public const EPSS_URL = 'https://epss.empiricalsecurity.com/epss_scores-current.csv.gz';

    public const USER_AGENT = 'MCS/1.0 (+https://github.com/kyob/MCS)';

    /** @var (callable(string, int): array{ok: bool, http_code: int, body: string, error: string})|null */
    private $http;

    private int $timeout;

    /**
     * @param (callable(string, int): array{ok: bool, http_code: int, body: string, error: string})|null $http
     */
    public function __construct(?callable $http = null, int $timeout = 60)
    {
        $this->http    = $http;
        $this->timeout = max(1, $timeout);
    }

    public static function fromOpcje(?callable $http = null): self
    {
        return new self($http, \App\Libraries\OpcjeMcs::int('mcs.kevEpss.httpTimeout', 60));
    }

    /**
     * @return array{ok: bool, body: string, blad: string}
     */
    public function pobierzKev(): array
    {
        return $this->get(self::KEV_URL);
    }

    /**
     * @return array{ok: bool, body: string, blad: string}
     */
    public function pobierzEpss(): array
    {
        return $this->get(self::EPSS_URL);
    }

    /**
     * @return array{ok: bool, body: string, blad: string}
     */
    private function get(string $url): array
    {
        if ($this->http !== null) {
            $r = ($this->http)($url, $this->timeout);
            if (! $r['ok']) {
                return ['ok' => false, 'body' => '', 'blad' => $r['error']];
            }
            if ($r['http_code'] !== 200) {
                return ['ok' => false, 'body' => '', 'blad' => 'HTTP ' . $r['http_code']];
            }

            return ['ok' => true, 'body' => $r['body'], 'blad' => ''];
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_TIMEOUT        => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => min(15, $this->timeout),
                CURLOPT_USERAGENT      => self::USER_AGENT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            if ($body === false) {
                return ['ok' => false, 'body' => '', 'blad' => 'cURL: ' . $err];
            }
            if ($code !== 200) {
                return ['ok' => false, 'body' => '', 'blad' => 'HTTP ' . $code];
            }

            return ['ok' => true, 'body' => (string) $body, 'blad' => ''];
        }

        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => $this->timeout,
                'user_agent'    => self::USER_AGENT,
                'ignore_errors' => true,
                'max_redirects' => 5,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);
        $body    = @file_get_contents($url, false, $ctx);
        $httpRaw = $http_response_header[0] ?? '';
        if ($body === false) {
            return ['ok' => false, 'body' => '', 'blad' => 'błąd pobierania: ' . $httpRaw];
        }
        if (! str_contains($httpRaw, ' 200 ')) {
            return ['ok' => false, 'body' => '', 'blad' => 'HTTP: ' . $httpRaw];
        }

        return ['ok' => true, 'body' => $body, 'blad' => ''];
    }
}
