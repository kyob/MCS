<?php

namespace McsPluginy\torvpn;

/**
 * Parsowanie list torvpn do wpisów {ip|null, cidr|null, nazwa?}.
 */
final class Parser
{
    /**
     * @return list<array{ip: ?string, cidr: ?string, nazwa: ?string}>
     */
    public function parsuj(string $zrodlo, string $body): array
    {
        if ($zrodlo === 'aws' || $zrodlo === 'gcp') {
            return $this->parsujJsonRanges($zrodlo, $body);
        }

        return $this->parsujTekst($body);
    }

    /**
     * Lista tekstowa: jedna linia = IP lub CIDR; linie puste i komentarze (#) pomijane.
     *
     * @return list<array{ip: ?string, cidr: ?string, nazwa: ?string}>
     */
    private function parsujTekst(string $body): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $linia) {
            $linia = trim(explode('#', $linia)[0]);
            if ($linia === '') {
                continue;
            }
            if (str_contains($linia, '/')) {
                if (filter_var(explode('/', $linia)[0], FILTER_VALIDATE_IP)) {
                    $out[] = ['ip' => null, 'cidr' => $linia, 'nazwa' => null];
                }
            } elseif (filter_var($linia, FILTER_VALIDATE_IP)) {
                $out[] = ['ip' => $linia, 'cidr' => null, 'nazwa' => null];
            }
        }

        return $out;
    }

    /**
     * JSON ranges (AWS ip-ranges.json, GCP cloud.json).
     *
     * @return list<array{ip: ?string, cidr: ?string, nazwa: ?string}>
     */
    private function parsujJsonRanges(string $zrodlo, string $body): array
    {
        $json = json_decode($body, true);
        if (! is_array($json)) {
            return [];
        }
        $out = [];
        if ($zrodlo === 'aws') {
            foreach (($json['prefixes'] ?? []) as $p) {
                if (! is_array($p)) {
                    continue;
                }
                $prefix = (string) ($p['ip_prefix'] ?? '');
                if ($prefix !== '' && str_contains($prefix, '/')) {
                    $out[] = ['ip' => null, 'cidr' => $prefix, 'nazwa' => (string) ($p['service'] ?? '') ?: null];
                }
                $prefix6 = (string) ($p['ipv6_prefix'] ?? '');
                if ($prefix6 !== '' && str_contains($prefix6, '/')) {
                    $out[] = ['ip' => null, 'cidr' => $prefix6, 'nazwa' => (string) ($p['service'] ?? '') ?: null];
                }
            }
        } else { // gcp
            foreach (($json['prefixes'] ?? []) as $p) {
                if (! is_array($p)) {
                    continue;
                }
                foreach (['ipv4Prefix', 'ipv6Prefix'] as $k) {
                    $prefix = (string) ($p[$k] ?? '');
                    if ($prefix !== '' && str_contains($prefix, '/')) {
                        $out[] = ['ip' => null, 'cidr' => $prefix, 'nazwa' => (string) ($p['service'] ?? '') ?: null];
                    }
                }
            }
        }

        return $out;
    }
}
