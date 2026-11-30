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
        $deviceId = is_array($dev['_deviceId'] ?? null) ? $dev['_deviceId'] : [];
        // GenieACS NBI: top-level _id to ID urządzenia; _deviceId._id może nie istnieć.
        $id = $this->val($dev['_id'] ?? null) ?: $this->val($deviceId['_id'] ?? null);
        if ($id === '') {
            return null;
        }

        $oui    = $this->val($deviceId['_OUI'] ?? null);
        $serial = $this->val($deviceId['_SerialNumber'] ?? null);

        $igd = is_array($dev['InternetGatewayDevice'] ?? null) ? $dev['InternetGatewayDevice'] : [];
        $info = is_array($igd['DeviceInfo'] ?? null) ? $igd['DeviceInfo'] : [];
        // Producent/model: najpierw _deviceId (zawsze płaskie), fallback DeviceInfo.*._value.
        $producent = $this->val($deviceId['_Manufacturer'] ?? null) ?: $this->val($info['Manufacturer'] ?? null);
        $model     = $this->val($deviceId['_ProductClass'] ?? null) ?: $this->val($info['ModelName'] ?? null);

        $sw       = is_array($igd['SoftwareVersion'] ?? null) ? $igd['SoftwareVersion'] : [];
        $firmware = $this->val($sw['FirmwareVersion'] ?? null);

        $externalIp = $this->pierwszyExternalIp($igd['WANDevice'] ?? null);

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
     * Pierwszy ExternalIPAddress z WANDevice.*.WANConnectionDevice.*.WAN{IP,PPP}Connection.*.
     */
    private function pierwszyExternalIp(mixed $wanDevice): ?string
    {
        if (! is_array($wanDevice)) {
            return null;
        }
        foreach ($wanDevice as $wan) {
            if (! is_array($wan)) {
                continue;
            }
            foreach ($wan['WANConnectionDevice'] ?? [] as $wcd) {
                if (! is_array($wcd)) {
                    continue;
                }
                foreach ($wcd as $conn) {
                    if (! is_array($conn)) {
                        continue;
                    }
                    $ip = $this->val($conn['ExternalIPAddress'] ?? null);
                    if (filter_var($ip, FILTER_VALIDATE_IP)) {
                        return $ip;
                    }
                }
            }
        }

        return null;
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
