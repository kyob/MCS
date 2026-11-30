<?php

namespace McsPluginy\genieacs_cve;

/**
 * GenieACS NBI API (HTTP Basic Auth). Pobiera listę urządzeń z wybranymi polami TR-069.
 */
final class Klient
{
    public const USER_AGENT = 'MCS/1.0 (+https://github.com/kyob/MCS)';

    private string $baseUrl;

    private string $username;

    private string $password;

    private int $timeout;

    /** @var (callable(string, array<string, string>, int): array{ok: bool, http_code: int, body: string, error: string})|null */
    private $http;

    /**
     * @param (callable(string, array<string, string>, int): array{ok: bool, http_code: int, body: string, error: string})|null $http
     */
    public function __construct(
        string $baseUrl,
        string $username,
        string $password,
        ?callable $http = null,
        int $timeout = 60,
    ) {
        $this->baseUrl  = rtrim($baseUrl, '/');
        $this->username = $username;
        $this->password = $password;
        $this->http     = $http;
        $this->timeout  = max(1, $timeout);
    }

    public static function fromOpcje(?callable $http = null): self
    {
        return new self(
            \App\Libraries\OpcjeMcs::tekst('mcs.genieacs.nbi'),
            \App\Libraries\OpcjeMcs::tekst('mcs.genieacs.login'),
            \App\Libraries\OpcjeMcs::tekst('mcs.genieacs.password'),
            $http,
            \App\Libraries\OpcjeMcs::int('mcs.genieacs.httpTimeout'),
        );
    }

    public function czySkonfigurowany(): bool
    {
        // Wystarczy adres NBI — GenieACS może działać bez Basic Auth (np. za zaporą nftables).
        return $this->baseUrl !== '';
    }

    /**
     * Pobiera wszystkie urządzenia (paginacja). Zwraca surowe tablice urządzeń.
     *
     * @return array{ok: bool, urzadzenia: list<array<string, mixed>>, blad: string}
     */
    public function pobierzUrzadzenia(): array
    {
        if (! $this->czySkonfigurowany()) {
            return ['ok' => false, 'urzadzenia' => [], 'blad' => 'brak konfiguracji mcs.genieacs.*'];
        }

        // Bez projection — GenieACS NBI zwraca wtedy pełne obiekty z _value (projection na głębokich polach daje puste {}).
        $url  = $this->baseUrl . '/devices';
        $headers = ['Accept' => 'application/json'];
        if ($this->username !== '' || $this->password !== '') {
            $headers['Authorization'] = 'Basic ' . base64_encode($this->username . ':' . $this->password);
        }

        $wszystkie = [];
        $skip     = 0;
        $limit    = 500;
        do {
            $pagUrl = $url . '&limit=' . $limit . '&skip=' . $skip;
            $r      = $this->get($pagUrl, $headers);
            if (! $r['ok']) {
                return ['ok' => false, 'urzadzenia' => [], 'blad' => $r['blad']];
            }
            $data = json_decode($r['body'], true);
            if (! is_array($data)) {
                return ['ok' => false, 'urzadzenia' => [], 'blad' => 'nieprawidłowy JSON z GenieACS'];
            }
            foreach ($data as $dev) {
                if (is_array($dev)) {
                    $wszystkie[] = $dev;
                }
            }
            $skip += $limit;
        } while (count($data) === $limit);

        return ['ok' => true, 'urzadzenia' => $wszystkie, 'blad' => ''];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{ok: bool, http_code: int, body: string, blad: string}
     */
    private function get(string $url, array $headers): array
    {
        if ($this->http !== null) {
            $r = ($this->http)($url, $headers, $this->timeout);
            if (! $r['ok']) {
                return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => $r['error']];
            }

            return ['ok' => $r['http_code'] === 200, 'http_code' => $r['http_code'], 'body' => $r['body'], 'blad' => $r['http_code'] !== 200 ? 'HTTP ' . $r['http_code'] : ''];
        }

        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        $headerLines[] = 'Accept-Encoding: gzip';
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => $this->timeout,
                'user_agent'    => self::USER_AGENT,
                'header'        => implode("\r\n", $headerLines),
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer'      => (bool) env('mcs.genieacs.tlsVerifyPeer', true),
                'verify_peer_name' => (bool) env('mcs.genieacs.tlsVerifyPeer', true),
            ],
        ]);
        $body    = @file_get_contents($url, false, $ctx);
        $httpRaw = $http_response_header[0] ?? '';
        if ($body === false) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => 'błąd pobierania: ' . $httpRaw];
        }
        $code = 0;
        if (preg_match('/\s(\d{3})\s/', $httpRaw, $m)) {
            $code = (int) $m[1];
        }
        // gzip z Accept-Encoding — streamy HTTP samo dekodują, ale na wszelki wypadek:
        if (is_string($body) && str_starts_with($body, "\x1f\x8b")) {
            $dec = @gzdecode($body);
            if ($dec !== false) {
                $body = $dec;
            }
        }

        return ['ok' => $code === 200, 'http_code' => $code, 'body' => $body, 'blad' => $code !== 200 ? 'HTTP ' . $code : ''];
    }
}
