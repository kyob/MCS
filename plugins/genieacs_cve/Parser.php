<?php

namespace McsPluginy\genieacs_cve;

/**
 * Parsowanie urządzeń GenieACS (TR-069) do płaskiej struktury.
 */
final class Parser
{
    /**
     * @param array<string, mixed> $dev surowe urządzenie z GenieACS NBI
     *
     * @return array{device_id: string, oui: string, producent: string, model: string, firmware: string, external_ip: ?string, serial: string}|null
     */
    public function urzadzenie(array $dev): ?array
    {
        $deviceId = $dev['_deviceId'] ?? null;
        if (! is_array($deviceId)) {
            return null;
        }
        $id = (string) ($deviceId['_id'] ?? '');
        if ($id === '') {
            return null;
        }

        $oui    = (string) ($deviceId['_OUI'] ?? '');
        $serial = (string) ($deviceId['_SerialNumber'] ?? '');

        // GenieACS NBI: pola TR-069 to obiekty {_value: ...}; płaskie stringi też akceptujemy (testy).
        $info = $dev['InternetGatewayDevice']['DeviceInfo'] ?? null;
        $producent = is_array($info) ? $this->val($info['Manufacturer'] ?? null) : '';
        $model     = is_array($info) ? $this->val($info['ModelName'] ?? null) : '';

        $sw       = $dev['InternetGatewayDevice']['SoftwareVersion'] ?? null;
        $firmware = is_array($sw) ? $this->val($sw['FirmwareVersion'] ?? null) : '';

        $ip = $dev['InternetGatewayDevice']['WANDevice'][1]['WANConnectionDevice'][1]['WANIPConnection'][1]['ExternalIPAddress'] ?? null;
        $externalIp = filter_var($this->val($ip), FILTER_VALIDATE_IP) ?: null;

        return [
            'device_id'   => $id,
            'oui'         => $oui,
            'producent'   => mb_substr($producent, 0, 128),
            'model'       => mb_substr($model, 0, 128),
            'firmware'    => mb_substr($firmware, 0, 128),
            'external_ip' => $externalIp,
            'serial'      => mb_substr($serial, 0, 64),
        ];
    }

    /**
     * GenieACS NBI zwraca pola TR-069 jako ['_value' => x]; płaskie wartości też przechodzą.
     */
    private function val(mixed $v): string
    {
        if (is_array($v)) {
            $v = $v['_value'] ?? '';
        }

        return is_scalar($v) ? trim((string) $v) : '';
    }

    /**
     * Mapowanie producent+model → lista CVE z mcs_kev_epss.
     * Proste dopasowanie po nazwie producenta/modelu w opisie CVE (KEV vulnerability).
     *
     * @param array{producent: string, model: string, firmware: string} $cpe
     * @param list<array{cve: string, kev: bool, epss_score: ?float, kev_vulnerability: ?string}> $kevEpss
     * @param float $minEpss
     * @param bool $kevOnly
     *
     * @return list<array{cve: string, kev: bool, epss_score: ?float}>
     */
    public function dopasujCve(array $cpe, array $kevEpss, float $minEpss, bool $kevOnly): array
    {
        $haystack = mb_strtolower(trim($cpe['producent'] . ' ' . $cpe['model'] . ' ' . $cpe['firmware']));
        if ($haystack === '') {
            return [];
        }
        // Tokeny z nazwy producenta/modelu (min. 4 znaki, bez cyfr samych).
        $tokeny = preg_split('/[^a-z]+/', mb_strtolower($cpe['producent'] . ' ' . $cpe['model']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokeny = array_values(array_filter($tokeny, fn ($t) => mb_strlen($t) >= 4));
        if ($tokeny === []) {
            return [];
        }

        $wynik = [];
        foreach ($kevEpss as $wiersz) {
            if ($kevOnly && ! $wiersz['kev']) {
                continue;
            }
            if (! $kevOnly && ($wiersz['epss_score'] === null || $wiersz['epss_score'] < $minEpss) && ! $wiersz['kev']) {
                continue;
            }
            $opis = mb_strtolower((string) ($wiersz['kev_vulnerability'] ?? ''));
            if ($opis === '') {
                continue;
            }
            foreach ($tokeny as $t) {
                if (str_contains($opis, $t)) {
                    $wynik[] = ['cve' => $wiersz['cve'], 'kev' => $wiersz['kev'], 'epss_score' => $wiersz['epss_score']];
                    break;
                }
            }
        }

        return $wynik;
    }
}
