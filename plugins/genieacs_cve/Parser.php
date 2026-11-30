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

        // TR-069 (stare CPE): dane płasko pod InternetGatewayDevice. TR-181 (nowsze, np. Archer NX200): pod Device.*.
        $igd   = is_array($dev['InternetGatewayDevice'] ?? null) ? $dev['InternetGatewayDevice'] : [];
        $tr181 = is_array($dev['Device'] ?? null) ? $dev['Device'] : [];
        if ($igd === [] && is_array($tr181['InternetGatewayDevice'] ?? null)) {
            $igd = $tr181['InternetGatewayDevice'];
        }
        $info = is_array($igd['DeviceInfo'] ?? null) ? $igd['DeviceInfo']
            : (is_array($tr181['DeviceInfo'] ?? null) ? $tr181['DeviceInfo'] : []);
        // Producent/model: najpierw _deviceId (zawsze płaskie), fallback DeviceInfo.*._value.
        $producent = $this->val($deviceId['_Manufacturer'] ?? null) ?: $this->val($info['Manufacturer'] ?? null);
        // Model: najpierw DeviceInfo.ModelName (prawdziwy model), fallback _ProductClass (często tylko „Router”).
        $model     = $this->val($info['ModelName'] ?? null) ?: $this->val($deviceId['_ProductClass'] ?? null);

        $sw       = is_array($igd['SoftwareVersion'] ?? null) ? $igd['SoftwareVersion'] : [];
        // Firmware: DeviceInfo.SoftwareVersion (płaski string) albo SoftwareVersion.FirmwareVersion._value.
        $firmware = $this->val($info['SoftwareVersion'] ?? null) ?: $this->val($sw['FirmwareVersion'] ?? null);

        $externalIp = $this->pierwszyExternalIp($igd['WANDevice'] ?? null);
        if ($externalIp === null) {
            // Fallback 1: IP z ConnectionRequestURL (ManagementServer) — część CPE nie raportuje ExternalIPAddress.
            $cru = $this->val($igd['ManagementServer']['ConnectionRequestURL'] ?? null)
                ?: $this->val($tr181['ManagementServer']['ConnectionRequestURL'] ?? null);
            // parse_url: host bez portu (CRU typu http://91.231.80.9:7547/tr069) i z nawiasami IPv6.
            $host = parse_url($cru, PHP_URL_HOST);
            if (is_string($host) && filter_var($host, FILTER_VALIDATE_IP)) {
                $externalIp = $host;
            }
        }
        if ($externalIp === null) {
            // Fallback 2 (TR-181, brak IGD): pierwszy publiczny IPv4 interfejsu Up w Device.IP.Interface.*.
            $externalIp = $this->pierwszyWanIpTr181($tr181['IP']['Interface'] ?? null);
        }
        $wanMac     = $this->pierwszyMac($igd['WANDevice'] ?? null)
            ?: $this->pierwszyMac($tr181['Ethernet']['Interface'] ?? null)
            ?: $this->macZCia($this->val($info['X_TP_MACAddress'] ?? null));

        return [
            'device_id'   => $id,
            'oui'         => $oui,
            'producent'   => mb_substr($producent, 0, 128),
            'model'       => mb_substr($model, 0, 128),
            'firmware'    => mb_substr($firmware, 0, 128),
            'external_ip' => $externalIp,
            'wan_mac'     => $wanMac,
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
     * TR-181: pierwszy publiczny adres IPv4 interfejsu ze Status=Up (pomija LAN 192.168/10/172.16-31 i 0.0.0.0).
     */
    private function pierwszyWanIpTr181(mixed $interfaces): ?string
    {
        if (! is_array($interfaces)) {
            return null;
        }
        foreach ($interfaces as $iface) {
            if (! is_array($iface)) {
                continue;
            }
            if ($this->val($iface['Status'] ?? null) !== 'Up') {
                continue;
            }
            $ip = null;
            foreach (($iface['IPv4Address'] ?? []) as $addr) {
                if (is_array($addr)) {
                    $kandydat = $this->val($addr['IPAddress'] ?? null);
                    if (filter_var($kandydat, FILTER_VALIDATE_IP)) {
                        $ip = $kandydat;
                        break;
                    }
                }
            }
            if ($ip === null || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                continue;
            }

            return $ip;
        }

        return null;
    }

    /**
     * Walidacja formatu MAC.
     */
    private function macZCia(string $mac): ?string
    {
        if (preg_match('/^[0-9a-fA-F]{2}(:[0-9a-fA-F]{2}){5}$/', $mac)) {
            return mb_strtolower($mac);
        }

        return null;
    }

    /**
     * Pierwszy MACAddress (WAN MAC routera) znaleziony rekurencyjnie w WANDevice.
     */
    private function pierwszyMac(mixed $node): ?string
    {
        if (! is_array($node)) {
            return null;
        }
        if (array_key_exists('MACAddress', $node)) {
            $mac = $this->val($node['MACAddress']);
            if (preg_match('/^[0-9a-fA-F]{2}(:[0-9a-fA-F]{2}){5}$/', $mac)) {
                return mb_strtolower($mac);
            }
        }
        foreach ($node as $v) {
            if (is_array($v)) {
                $mac = $this->pierwszyMac($v);
                if ($mac !== null) {
                    return $mac;
                }
            }
        }

        return null;
    }

    /**
     * Pierwszy ExternalIPAddress znaleziony rekurencyjnie w WANDevice (dowolna głębokość).
     */
    private function pierwszyExternalIp(mixed $node): ?string
    {
        if (! is_array($node)) {
            return null;
        }
        if (array_key_exists('ExternalIPAddress', $node)) {
            $ip = $this->val($node['ExternalIPAddress']);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
        foreach ($node as $v) {
            if (is_array($v)) {
                $ip = $this->pierwszyExternalIp($v);
                if ($ip !== null) {
                    return $ip;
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
        // Tokeny z modelu (konkretny model > klasa typu „Router”/„Device”).
        $modelGeneryczny = ['router', 'device', 'cpe', 'gateway', 'modem', 'ont', 'adapter', 'switch'];
        $tokenyModelu = preg_split('/[^a-z0-9]+/', mb_strtolower($cpe['model']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokenyModelu = array_values(array_filter($tokenyModelu, fn ($t) => mb_strlen($t) >= 4 && ! in_array($t, $modelGeneryczny, true)));
        $tokenProducenta = mb_strtolower(trim($cpe['producent']));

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
            if ($tokenyModelu === []) {
                // Model generyczny (np. tylko „Router”/„Device”) — brak trafień: samo „D-Link” łapałoby
                // wszystkie CVE producenta (false positive, np. DSL-2750B dla każdego D-Linka).
                continue;
            }
            // Konkretny model: CVE musi zawierać token modelu (np. „EC225-G5” → „ec225”, „g5”).
            $traf = false;
            foreach ($tokenyModelu as $t) {
                if (str_contains($opis, $t)) {
                    $traf = true;
                    break;
                }
            }
            if (! $traf) {
                continue;
            }
            // Opcjonalny producent jako drugi sygnał, gdy model pasuje.
            if ($tokenProducenta !== '' && ! str_contains($opis, $tokenProducenta)
                && ! str_contains($opis, str_replace(' ', '', $tokenProducenta))) {
                continue;
            }
            $wynik[] = ['cve' => $wiersz['cve'], 'kev' => $wiersz['kev'], 'epss_score' => $wiersz['epss_score']];
        }

        return $wynik;
    }
}
