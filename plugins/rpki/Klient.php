<?php

namespace McsPluginy\rpki;

/**
 * Klient RIPEstat dla walidacji RPKI/ROA i widoczności prefiksów — darmowe, bez klucza.
 *
 * - rpki-validation: GET {baza}/rpki-validation/data.json?resource=AS{n}&prefix={prefix}
 *   → data.status: valid | invalid | not_found (validator: routinator)
 * - routing-status:  GET {baza}/routing-status/data.json?resource={prefix}
 *   → data.visibility.v4.ris_peers_seeing / total_ris_peers
 *
 * @see https://stat.ripe.net/docs/data_api
 */
class Klient
{
    private const BAZA_DOMYSLNA = 'https://stat.ripe.net/data';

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
        $baza = trim((string) \App\Libraries\OpcjeMcs::tekst('mcs.rpki.baza'));
        $t    = \App\Libraries\OpcjeMcs::int('mcs.rpki.httpTimeout');

        return new self($baza !== '' ? $baza : self::BAZA_DOMYSLNA, $t > 0 ? $t : 20, $http);
    }

    /**
     * Walidacja ROA: status dla (asn, prefix).
     *
     * @return array{ok: bool, status: ?string, roa_origin: ?string, roa_maxlen: ?int, blad: string}
     */
    public function walidacjaRoa(string $asn, string $prefix): array
    {
        $asn = ltrim(strtoupper(trim($asn)), 'AS');
        $url = $this->baza . '/rpki-validation/data.json?resource=AS' . rawurlencode($asn) . '&prefix=' . rawurlencode($prefix);
        $r   = $this->get($url);
        if (! $r['ok']) {
            return ['ok' => false, 'status' => null, 'roa_origin' => null, 'roa_maxlen' => null, 'blad' => $r['blad']];
        }
        $json = json_decode($r['body'], true);
        $data = is_array($json) ? ($json['data'] ?? null) : null;
        if (! is_array($data)) {
            $err = is_array($json) && isset($json['messages'][0][1]) ? (string) $json['messages'][0][1] : 'nieprawidłowy JSON';

            return ['ok' => false, 'status' => null, 'roa_origin' => null, 'roa_maxlen' => null, 'blad' => 'rpki-validation: ' . $err];
        }
        $roas  = $data['validating_roas'] ?? [];
        $roa   = is_array($roas) && $roas !== [] ? $roas[0] : [];

        return [
            'ok'         => true,
            'status'     => isset($data['status']) ? (string) $data['status'] : null,
            'roa_origin' => isset($roa['origin']) ? (string) $roa['origin'] : null,
            'roa_maxlen' => isset($roa['max_length']) ? (int) $roa['max_length'] : null,
            'blad'       => '',
        ];
    }

    /**
     * Widoczność prefiksu w RIS (routing-status).
     *
     * @return array{ok: bool, announced: ?bool, ris_peers: ?int, ris_total: ?int, blad: string}
     */
    public function routingStatus(string $prefix): array
    {
        $url = $this->baza . '/routing-status/data.json?resource=' . rawurlencode($prefix);
        $r   = $this->get($url);
        if (! $r['ok']) {
            return ['ok' => false, 'announced' => null, 'ris_peers' => null, 'ris_total' => null, 'blad' => $r['blad']];
        }
        $json = json_decode($r['body'], true);
        $data = is_array($json) ? ($json['data'] ?? null) : null;
        if (! is_array($data)) {
            return ['ok' => false, 'announced' => null, 'ris_peers' => null, 'ris_total' => null, 'blad' => 'routing-status: nieprawidłowy JSON'];
        }
        // Dla prefiksu IPv6 widoczność czytamy z visibility.v6 (v4 będzie 0/0).
        $adres = explode('/', $prefix)[0];
        $wersja = filter_var($adres, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 'v6' : 'v4';
        $vis = $data['visibility'][$wersja] ?? null;

        return [
            'ok'        => true,
            'announced' => ($data['first_seen'] ?? null) !== null,
            'ris_peers' => is_array($vis) ? (int) ($vis['ris_peers_seeing'] ?? 0) : null,
            'ris_total' => is_array($vis) ? (int) ($vis['total_ris_peers'] ?? 0) : null,
            'blad'      => '',
        ];
    }

    /**
     * GET z jednym ponowieniem. Timeout krótki (domyślnie 20 s): przy wiszącym RIPEstat
     * 11 prefiksów × 2 endpointy × 3×60 s potrafiło zająć >10 min.
     *
     * @return array{ok: bool, http_code: int, body: string, blad: string}
     */
    private function get(string $url): array
    {
        $r = ($this->http)($url, $this->timeout);
        if ($r['ok']) {
            return $r;
        }

        return ($this->http)($url, $this->timeout);
    }

    /**
     * Opcje cURL: wymuszenie IPv4 (AAAA dla stat.ripe.net bywa niedostępne z części sieci).
     *
     * @return array<int, mixed>
     */
    public static function curlOpcje(int $timeout): array
    {
        return [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => max(1, $timeout),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_USERAGENT      => 'MCS/1.0 (rpki monitor)',
        ];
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
        curl_setopt_array($ch, self::curlOpcje($timeout));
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
