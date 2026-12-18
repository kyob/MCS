<?php

namespace App\Libraries;

use App\Models\PluginModel;
use CodeIgniter\Database\BaseConnection;

class PluginSeeder
{
    /**
     * Placeholdery źródeł Fazy 1a — bez kodu importera.
     * Pole `opis` jest opcjonalne; gdy podane, upsert aktualizuje je też na istniejących wierszach.
     *
     * @var list<array{zrodlo: string, nazwa: string, opis?: string}>
     */
    public const PLACEHOLDERY = [
        ['zrodlo' => 'shadowserver', 'nazwa' => 'Shadowserver'],
        [
            'zrodlo' => 'play',
            'nazwa'  => 'Play Scrubbing',
            'opis'   => 'Play Ochrona Anty-DDoS — MCS importuje alerty e-mail (IMAP) jako incydenty.',
        ],
        ['zrodlo' => 'snds', 'nazwa' => 'SNDS'],
        ['zrodlo' => 'mojecert', 'nazwa' => 'MojeCert'],
        ['zrodlo' => 'cert_n6', 'nazwa' => 'CERT N6'],
        ['zrodlo' => 'wanguard', 'nazwa' => 'Wanguard'],
        ['zrodlo' => 'cloudflare_botnet', 'nazwa' => 'Cloudflare Botnet'],
        [
            'zrodlo' => 'lms_mapowanie',
            'nazwa'  => 'LMS mapowanie',
            'opis'   => 'Mapowanie IP → komputer (node) i abonent (customer) z LMS; cache w MCS, poza indeksem badge. Host: mcs.lms.baseUrl (np. lms.example.net).',
        ],
        [
            'zrodlo' => 'ismalicious',
            'nazwa'  => 'isMalicious',
            'opis'   => 'Enrichment reputacji IP (api.ismalicious.com/check). Wymaga apiKey+apiSecret. Panel na /ip/{ip}.',
        ],
        [
            'zrodlo' => 'spamrats',
            'nazwa'  => 'SpamRats',
            'opis'   => 'Enrichment DNSBL RATS-All (dyna/noptr/spam/auth). Wymaga mcs.spamrats.apiKey. Panel na /ip/{ip}; poza indeksem badge.',
        ],
        [
            'zrodlo' => 'ripestat',
            'nazwa'  => 'RIPEstat',
            'opis'   => 'Enrichment stat.ripe.net (abuse contact, ASN, prefiks, geolokacja, RPKI) per IP. Darmowe API, bez klucza. Panel na /ip/{ip}; poza indeksem badge.',
        ],
        [
            'zrodlo' => 'torvpn',
            'nazwa'  => 'Tor/VPN/hosting listy',
            'opis'   => 'Listy Tor exit (Tor Project), FireHOL L1 (proxy/VPN), AWS + GCP ip-ranges (hosting) — bez klucza, raz na 12 h. Zasilają enrichment „Tor/VPN” na /ip/{ip}; poza indeksem badge.',
        ],
        [
            'zrodlo' => 'rpki',
            'nazwa'  => 'RPKI/ROA',
            'opis'   => 'Walidacja ROA (RIPEstat/routinator) + widoczność RIS dla prefiksów własnego AS, raz na 1 h. RPKI invalid / brak ogłoszenia / niska widoczność → incydenty + /dashboard/rpki. Bez klucza.',
        ],
        [
            'zrodlo' => 'ptr_check',
            'nazwa'  => 'PTR/reverse DNS',
            'opis'   => 'Walidacja PTR dla własnych IP klientów: reverse + forward PTR→IP, raz na 6 h. brak PTR / mismatch → incydenty + /dashboard/ptr. Bez klucza (czyste DNS).',
        ],
        [
            'zrodlo' => 'shadowserver_api',
            'nazwa'  => 'Shadowserver API',
            'opis'   => 'Raporty Shadowserver API v2 (transform.shadowserver.org/api2, POST+HMAC2) dla własnego ASN — uzupełnienie importu IMAP. Wymaga darmowego klucza API i sekretu (po rejestracji i weryfikacji ASN). Raz na 12 h.',
        ],
        [
            'zrodlo' => 'siec_skan',
            'nazwa'  => 'Skan narażonych usług',
            'opis'   => 'Skan własnych CIDR (mcs.siecSkan.cidry, tylko nasz AS): open resolver 53, open relay 25, monlist 123/udp, SNMP public 161/udp, Redis 6379, Memcached 11211. Co N godzin, bez klucza. Wykrycia → incydenty + /dashboard/siec-skan.',
        ],
        [
            'zrodlo' => 'ripe_audit',
            'nazwa'  => 'RIPE audyt',
            'opis'   => 'Audyt obiektów RIPE DB dla ASN z opcji mcs.ripeAudit.asn (puste = własny AS): abuse-c, descr, ROA per route. Raz na 12 h, bez klucza. Problemy → incydenty + /dashboard/ripe-audit.',
        ],
        [
            'zrodlo' => 'ioda',
            'nazwa'  => 'IODA outage',
            'opis'   => 'IODA (Georgia Tech): outage\'y internetu dla własnego ASN i kraju (BGP, active probing, IBR). Darmowe API v2, bez klucza, raz na 1 h. Aktywne outage\'y → incydenty + /dashboard/ioda.',
        ],
        [
            'zrodlo' => 'dnsbl',
            'nazwa'  => 'DNSBL (AS)',
            'opis'   => 'Skan DNSBL własnych IP: codziennie LMS∩AS, raz/tydzień pełne AS. Listy i skan regulujesz w /admin/ustawienia/opcje (grupa DNSBL). UCEPROTECT+SpamCop+DroneBL (darmowe strefy). Incydenty + /dashboard/dnsbl + /ip/{ip}.',
        ],
        [
            'zrodlo' => 'spoofer',
            'nazwa'  => 'CAIDA Spoofer',
            'opis'   => 'Pomiary BCP38 (czy sieć przepuszcza spoofing). Publiczne API CAIDA, filtr ASN (domyślnie ASN z ustawień), prefiksy — poza badge hosta.',
        ],
        [
            'zrodlo' => 'speedtest',
            'nazwa'  => 'Speedtest',
            'opis'   => 'Historia testów Speedtest Servers reporting (portal Ookla lub CSV). Filtr prefiksów naszego AS, agregaty /24 na /dashboard/speedtest (Ookla anonimizuje do *.0), poza indeksem badge.',
        ],
        [
            'zrodlo' => 'sprawdz_pomiary',
            'nazwa'  => 'Sprawdź łącze — pomiary',
            'opis'   => 'Pomiary prędkości klientów z apki „Sprawdź łącze” (API JSON, Bearer). Historia w mcs_sprawdz_pomiary, widok /dashboard/pomiary z LEFT JOIN do mapowania LMS, poza indeksem badge. Słabe pomiary kablem tworzą incydenty klient/sieć (poza badge); Wi-Fi bez alertów.',
        ],
        [
            'zrodlo' => 'wazuh',
            'nazwa'  => 'Wazuh',
            'opis'   => 'Własna telemetria serwerów (Wazuh SIEM): IP klientów naszego AS, które spamują lub atakują nasze serwery (SMTP/SSH/WWW). Eksport przez SSH forced command.',
        ],
        [
            'zrodlo' => 'spamhaus',
            'nazwa'  => 'Spamhaus DROP',
            'opis'   => 'Darmowe listy Spamhaus DROP, DROPv6 i ASN-DROP (JSON, raz na dobę), dopasowane lokalnie do as_cidry i ASN. Trafienie = incydent. Stan na /dashboard/spamhaus.',
        ],
        [
            'zrodlo' => 'threatfox',
            'nazwa'  => 'ThreatFox IOC',
            'opis'   => 'IOC abuse.ch ThreatFox (get_iocs, ostatnie 1–7 dni, Auth-Key), dopasowane lokalnie do as_cidry. Tylko ioc_type ip/ip:port dają trafienie = incydent. Stan na /dashboard/threatfox.',
        ],
        [
            'zrodlo' => 'botnet_cl',
            'nazwa'  => 'botnet.cl',
            'opis'   => 'Obserwacje ataków z publicznej strony botnet.cl/asn/{ASN}. ASN z ustawień MCS. Prefiks ataku nachodzący na as_cidry = incydent. Raz na godzinę.',
        ],
        [
            'zrodlo' => 'blocklist_de',
            'nazwa'  => 'blocklist.de',
            'opis'   => 'Listy ataków z 48 h (ssh, mail, bruteforcelogin, bots, strongips). Trafienie w prefiksach AS = incydent. Poza all.txt.',
        ],
        [
            'zrodlo' => 'urlhaus',
            'nazwa'  => 'URLhaus',
            'opis'   => 'Zrzut recent abuse.ch. Incydent tylko gdy host URL-a (status online) jest adresem IP z prefiksów AS. Klucz: Wtyczki → URLhaus → Klucz.',
        ],
        [
            'zrodlo' => 'greynoise',
            'nazwa'  => 'GreyNoise',
            'opis'   => 'Enrichment Community API (szum vs incydent). Lookup ręczny na karcie IP, cache 7 dni, poza indeksem badge. Klucz: Wtyczki → GreyNoise → Klucz.',
        ],
        [
            'zrodlo' => 'kev_epss',
            'nazwa'  => 'CISA KEV + EPSS',
            'opis'   => 'Katalog CVE: CISA KEV (aktywnie eksploatowane) + FIRST EPSS (prawdopodobieństwo eksploatacji w 30 dni). Oba źródła publiczne, bez klucza, raz na dobę. Dane referencyjne — nie tworzy incydentów; używane przez genieacs_cve.',
        ],
        [
            'zrodlo' => 'genieacs_cve',
            'nazwa'  => 'GenieACS CVE',
            'opis'   => 'Inwentarz CPE z GenieACS (TR-069) dopasowany do CISA KEV/EPSS: wykrywa klientów z podatnymi urządzeniami. Wymaga mcs.genieacs.nbi + dane logowania. Incydenty per IP klienta.',
        ],
    ];

    public function __construct(private readonly ?BaseConnection $db = null)
    {
    }

    /**
     * Dopisuje brakujące źródła. Dla istniejących aktualizuje `opis` (gdy zdefiniowany).
     * Nie rusza flag import_wstrzymany / ukryty_w_ui ani health_*.
     *
     * @return array{nowe: list<string>, juz_byly: list<string>, opis_zaktualizowany: list<string>}
     */
    public function zapisz(): array
    {
        $model              = new PluginModel($this->db);
        $nowe               = [];
        $juzByly            = [];
        $opisZaktualizowany = [];

        foreach (self::PLACEHOLDERY as $wiersz) {
            $opis           = isset($wiersz['opis']) ? (string) $wiersz['opis'] : null;
            $istniejacy     = $model->find($wiersz['zrodlo']);

            if ($istniejacy !== null) {
                $juzByly[] = $wiersz['zrodlo'];
                $aktualizuj = [];
                if ($opis !== null && $opis !== '') {
                    $aktualizuj['opis'] = $opis;
                    $opisZaktualizowany[] = $wiersz['zrodlo'];
                }
                if ($aktualizuj !== []) {
                    $model->update($wiersz['zrodlo'], $aktualizuj);
                }
                continue;
            }

            $insert = [
                'zrodlo'            => $wiersz['zrodlo'],
                'nazwa'             => $wiersz['nazwa'],
                'import_wstrzymany' => true,
                'ukryty_w_ui'       => false,
            ];
            if ($opis !== null && $opis !== '') {
                $insert['opis'] = $opis;
            }

            $model->insert($insert);
            $nowe[] = $wiersz['zrodlo'];
        }

        return [
            'nowe'               => $nowe,
            'juz_byly'           => $juzByly,
            'opis_zaktualizowany' => $opisZaktualizowany,
        ];
    }
}
