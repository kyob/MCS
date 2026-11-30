<?php

namespace McsPluginy\torvpn;

/**
 * Klient list Tor/VPN/hosting — wszystkie darmowe, bez klucza.
 *
 * Źródła (Klient::ZRODLA):
 * - tor_exit:      check.torproject.org/torbulkexitlist (lista IP exitów, jedna linia = IP)
 * - firehol_l1:    raw.githubusercontent.com/firehol/blocklist-ipsets/master/firehol_level1.netset (CIDR/IP + komentarze #)
 * - aws:           ip-ranges.amazonaws.com/ip-ranges.json (JSON: prefixes[].ip_prefix / ipv6_prefix)
 * - gcp:           www.gstatic.com/ipranges/cloud.json (JSON: prefixes[].ipv4Prefix / ipv6Prefix)
 */
class Klient
{
    /** @var array<string, array{url: string, kategoria: string}> */
    public const ZRODLA = [
        'tor_exit'   => ['url' => 'https://check.torproject.org/torbulkexitlist', 'kategoria' => 'tor'],
        'firehol_l1' => ['url' => 'https://raw.githubusercontent.com/firehol/blocklist-ipsets/master/firehol_level1.netset', 'kategoria' => 'proxy_vpn'],
        'aws'        => ['url' => 'https://ip-ranges.amazonaws.com/ip-ranges.json', 'kategoria' => 'hosting_aws'],
        'gcp'        => ['url' => 'https://www.gstatic.com/ipranges/cloud.json', 'kategoria' => 'hosting_gcp'],
    ];

    private int $timeout;

    /** @var null|callable(string, int): array{ok: bool, http_code: int, body: string, blad: string} */
    private $http;

    /** @param null|callable(string, int): array{ok: bool, http_code: int, body: string, blad: string} $http */
    public function __construct(int $timeout = 30, ?callable $http = null)
    {
        $this->timeout = max(1, $timeout);
        $this->http    = $http ?? [self::class, 'httpDomyslny'];
    }

    public static function fromOpcje(?callable $http = null): self
    {
        $t = \App\Libraries\OpcjeMcs::int('mcs.torvpn.httpTimeout');

        return new self($t > 0 ? $t : 30, $http);
    }

    /**
     * Pobiera surowe body źródła.
     *
     * @return array{ok: bool, http_code: int, body: string, blad: string}
     */
    public function pobierz(string $zrodlo): array
    {
        if (! isset(self::ZRODLA[$zrodlo])) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'blad' => 'nieznane źródło: ' . $zrodlo];
        }

        return ($this->http)(self::ZRODLA[$zrodlo]['url'], $this->timeout);
    }

    public static function kategoria(string $zrodlo): string
    {
        return self::ZRODLA[$zrodlo]['kategoria'] ?? 'inne';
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
            CURLOPT_USERAGENT      => 'MCS/1.0 (torvpn lists)',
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
