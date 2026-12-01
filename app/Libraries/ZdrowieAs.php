<?php

namespace App\Libraries;

use App\Libraries\Siec\AsMatcher;
use App\Libraries\Siec\CidrMatcher;
use App\Models\PluginModel;
use CodeIgniter\Database\BaseConnection;

/**
 * Agregat higieny AS — sygnały z dokładnym IP/prefiksem AS.
 * Bez Speedtest (anonimizacja /24·/48). Spoofer: tylko routedspoof=received
 * (rewritten/blocked nie są problemem BCP38).
 */
class ZdrowieAs
{
    public const STALE_GODZIN = 48;

    /** @var list<string> */
    public const STATUSY = ['ok', 'uwaga', 'krytyczne', 'brak_danych', 'wylaczone'];

    /**
     * Progi: [min_uwaga, min_krytyczne] — problemy < min_uwaga → ok.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const PROGI = [
        'rpki'         => [1, 3],
        'ripe_audit'   => [1, 2], // tylko ≥medium; pusty descr (low) pomijany
        'ptr_check'    => [1, 51],
        'siec_skan'    => [1, 11],
        'genieacs_cve' => [1, 21],
        'ioda'         => [1, 2],
        'spamhaus'     => [1, 1], // każde trafienie DROP na prefiks AS → krytyczne
        'threatfox'    => [1, 3],
        'spoofer'      => [1, 2], // tylko received
    ];

    /**
     * @var array<string, array{etykieta: string, link: string, licznik: string}>
     */
    private const META = [
        'rpki' => [
            'etykieta' => 'RPKI/ROA',
            'link'     => 'dashboard/rpki',
            'licznik'  => 'problemy',
        ],
        'ripe_audit' => [
            'etykieta' => 'RIPE audyt (≥medium)',
            'link'     => 'dashboard/ripe-audit',
            'licznik'  => 'problemy_istotne',
        ],
        'ptr_check' => [
            'etykieta' => 'PTR / reverse DNS',
            'link'     => 'dashboard/ptr',
            'licznik'  => 'problemy',
        ],
        'siec_skan' => [
            'etykieta' => 'Skan usług sieci',
            'link'     => 'dashboard/siec-skan',
            'licznik'  => 'wykrycia',
        ],
        'genieacs_cve' => [
            'etykieta' => 'GenieACS CVE',
            'link'     => 'dashboard/genieacs',
            'licznik'  => 'trafienia',
        ],
        'ioda' => [
            'etykieta' => 'IODA outage',
            'link'     => 'dashboard/ioda',
            'licznik'  => 'aktywne_alerty',
        ],
        'spamhaus' => [
            'etykieta' => 'Spamhaus DROP',
            'link'     => 'dashboard/spamhaus',
            'licznik'  => 'aktywne_trafienia',
        ],
        'threatfox' => [
            'etykieta' => 'ThreatFox IOC',
            'link'     => 'dashboard/threatfox',
            'licznik'  => 'aktywne_trafienia',
        ],
        'spoofer' => [
            'etykieta' => 'Spoofer BCP38 (aktualny)',
            'link'     => 'dashboard/incydenty?zrodlo=spoofer&kategoria=abuse',
            'licznik'  => 'received',
        ],
    ];

    /** Tabele stan dla osi z mcs_*_stan. */
    private const TABELE_STAN = [
        'rpki'         => 'mcs_rpki_stan',
        'ripe_audit'   => 'mcs_ripe_audit_stan',
        'ptr_check'    => 'mcs_ptr_stan',
        'siec_skan'    => 'mcs_siec_skan_stan',
        'genieacs_cve' => 'mcs_genieacs_cve_stan',
        'ioda'         => 'mcs_ioda_stan',
        'spamhaus'     => 'mcs_spamhaus_stan',
        'threatfox'    => 'mcs_threatfox_stan',
    ];

    /**
     * @param array<string, callable(): array{problemy: int, wynik_at: ?string, wylaczone?: bool, msg?: string}>|null $czytniki
     * @param (callable(): array<string, bool>)|null                                                                  $widocznosc null = WidocznoscWtyczek::menu()
     * @param (callable(): array<string, bool>)|null                                                                  $wstrzymane null = PluginModel import_wstrzymany
     */
    public function __construct(
        private ?array $czytniki = null,
        private mixed $widocznosc = null,
        private mixed $wstrzymane = null,
        private ?BaseConnection $db = null,
    ) {
    }

    /**
     * @return array{
     *   agregat: array{krytyczne: int, uwaga: int, ok: int, brak_danych: int},
     *   osie: list<array{id: string, etykieta: string, status: string, problemy: int, wynik_at: ?string, link: string, msg: string}>
     * }
     */
    public function ocen(?\DateTimeImmutable $teraz = null): array
    {
        $teraz = $teraz ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $menu  = $this->odczytajWidocznosc();
        $stop  = $this->odczytajWstrzymane();

        // Wstrzyknięte czytniki = tryb testowy: tylko te osie (bez DB).
        $kolejnosc = $this->czytniki !== null
            ? array_keys($this->czytniki)
            : array_keys(self::META);

        $osie = [];
        foreach ($kolejnosc as $id) {
            if (! isset(self::META[$id])) {
                continue;
            }
            if ($this->czytniki === null) {
                if ($id === 'genieacs_cve' && empty($menu['genieacs_cve'])) {
                    continue;
                }
                if ($id === 'threatfox' && empty($menu['threatfox'])) {
                    continue;
                }
                if (! empty($stop[$id])) {
                    continue;
                }
            }

            $os = $this->ocenOs($id, $teraz);
            if ($os['status'] === 'wylaczone') {
                continue;
            }
            $osie[] = $os;
        }

        $agregat = ['krytyczne' => 0, 'uwaga' => 0, 'ok' => 0, 'brak_danych' => 0];
        foreach ($osie as $os) {
            $st = $os['status'];
            if (isset($agregat[$st])) {
                $agregat[$st]++;
            }
        }

        return ['agregat' => $agregat, 'osie' => $osie];
    }

    /**
     * @return 'ok'|'uwaga'|'krytyczne'
     */
    public static function statusZLicznika(int $problemy, int $minUwaga, int $minKrytyczne): string
    {
        if ($problemy >= $minKrytyczne) {
            return 'krytyczne';
        }
        if ($problemy >= $minUwaga) {
            return 'uwaga';
        }

        return 'ok';
    }

    /**
     * @return array{id: string, etykieta: string, status: string, problemy: int, wynik_at: ?string, link: string, msg: string}
     */
    private function ocenOs(string $id, \DateTimeImmutable $teraz): array
    {
        $meta = self::META[$id];
        $baza = [
            'id'       => $id,
            'etykieta' => $meta['etykieta'],
            'status'   => 'brak_danych',
            'problemy' => 0,
            'wynik_at' => null,
            'link'     => site_url($meta['link']),
            'msg'      => '',
        ];

        try {
            $czytnik = $this->czytniki[$id] ?? null;
            $dane    = $czytnik !== null ? $czytnik() : $this->domyslnyOdczyt($id);
        } catch (\Throwable $e) {
            $baza['msg'] = mb_substr($e->getMessage(), 0, 200);

            return $baza;
        }

        if (! empty($dane['wylaczone'])) {
            $baza['status'] = 'wylaczone';
            $baza['msg']    = (string) ($dane['msg'] ?? 'wtyczka wstrzymana');

            return $baza;
        }

        $problemy = max(0, (int) ($dane['problemy'] ?? 0));
        $wynikAt  = isset($dane['wynik_at']) && $dane['wynik_at'] !== ''
            ? (string) $dane['wynik_at']
            : null;
        $msg = trim((string) ($dane['msg'] ?? ''));

        $baza['problemy'] = $problemy;
        $baza['wynik_at'] = $wynikAt;

        [$minUwaga, $minKryt] = self::PROGI[$id];
        $status               = self::statusZLicznika($problemy, $minUwaga, $minKryt);

        if ($problemy === 0 && $this->czyStale($wynikAt, $teraz)) {
            $baza['status'] = 'brak_danych';
            $baza['msg']    = $msg !== '' ? $msg : ('brak świeżego wyniku (> ' . self::STALE_GODZIN . ' h)');

            return $baza;
        }

        $baza['status'] = $status;
        $baza['msg']    = $msg;

        return $baza;
    }

    private function czyStale(?string $wynikAt, \DateTimeImmutable $teraz): bool
    {
        if ($wynikAt === null || $wynikAt === '') {
            return true;
        }
        $ts = strtotime($wynikAt);
        if ($ts === false) {
            return true;
        }
        $graniczny = $teraz->modify('-' . self::STALE_GODZIN . ' hours')->getTimestamp();

        return $ts < $graniczny;
    }

    /**
     * @return array{problemy: int, wynik_at: ?string, wylaczone?: bool, msg?: string}
     */
    private function domyslnyOdczyt(string $id): array
    {
        return match ($id) {
            'spoofer'    => $this->odczytSpoofer(),
            'ripe_audit' => $this->odczytRipeAudit(),
            default      => $this->odczytStan($id),
        };
    }

    /**
     * Zdrowie AS: tylko problemy o wadze ≥ medium (abuse-c, RPKI invalid, brak ROA).
     * „pusty descr” (low) zostaje na /dashboard/ripe-audit, ale nie psuje agregatu.
     * route/inetnum spoza prefiksów AS ($cidryAs) pomijane; puste $cidryAs = bez filtra.
     *
     * @param list<array{typ?: string, klucz?: string, problem?: bool|int|string, problem_opis?: string}> $obiekty
     * @param list<string> $cidryAs
     *
     * @return array{problemy: int, msg: string}
     */
    public static function ocenaRipeZObiektow(array $obiekty, array $cidryAs = []): array
    {
        $istotne = 0;
        $low     = 0;
        $obce    = 0;
        $cidr    = new CidrMatcher();
        foreach ($obiekty as $o) {
            if (! PluginModel::jakoBool($o['problem'] ?? false)) {
                continue;
            }
            $typ = (string) ($o['typ'] ?? '');
            if ($cidryAs !== [] && ($typ === 'route' || $typ === 'inetnum')) {
                $start = trim(preg_split('#\s*[-/]\s*#', (string) ($o['klucz'] ?? ''), 2)[0] ?? '');
                if (! $cidr->ipWLiscie($start, $cidryAs)) {
                    $obce++;
                    continue;
                }
            }
            $opis = trim((string) ($o['problem_opis'] ?? ''));
            $waga = self::wagaRipeZOpisu($opis);
            if ($waga === 'low' || $waga === '') {
                $low++;
                continue;
            }
            $istotne++;
        }

        $msg = 'istotne (≥medium)=' . $istotne;
        if ($low > 0) {
            $msg .= '; pominięto low/pusty descr=' . $low;
        }
        if ($obce > 0) {
            $msg .= '; pominięto poza prefiksami AS=' . $obce;
        }

        return ['problemy' => $istotne, 'msg' => $msg];
    }

    /**
     * Mapowanie jak plugins/ripe_audit/Serwis::ocenObiekt (priorytety w opisach).
     */
    public static function wagaRipeZOpisu(string $opis): string
    {
        $opis = trim($opis);
        if ($opis === '') {
            return '';
        }
        if (str_starts_with($opis, 'brak abuse-c')) {
            return 'high';
        }
        if (str_starts_with($opis, 'RPKI invalid')) {
            return 'critical';
        }
        if (str_starts_with($opis, 'brak ROA')) {
            return 'medium';
        }
        if ($opis === 'pusty descr' || str_starts_with($opis, 'pusty descr')) {
            return 'low';
        }

        return 'medium'; // nieznany opis problemu — ostrożnie licz
    }

    /**
     * @return array{problemy: int, wynik_at: ?string, msg: string}
     */
    private function odczytRipeAudit(): array
    {
        $db  = $this->db ?? db_connect();
        $stan = $db->table('mcs_ripe_audit_stan')->where('id', 1)->get()->getRowArray();
        $asn  = (int) ($stan['asn'] ?? 0);
        $wynikAt = isset($stan['wynik_at']) && $stan['wynik_at'] !== ''
            ? (string) $stan['wynik_at']
            : null;

        $builder = $db->table('mcs_ripe_audit_obiekty')->select('typ, klucz, problem, problem_opis');
        if ($asn > 0) {
            $builder->where('asn', $asn);
        }
        $obiekty = $builder->get()->getResultArray();
        $cidryAs = ($asn === 0 || $asn === AsMatcher::asn()) ? (new AsMatcher())->cidry() : [];
        $ocena   = self::ocenaRipeZObiektow($obiekty, $cidryAs);

        return [
            'problemy' => $ocena['problemy'],
            'wynik_at' => $wynikAt,
            'msg'      => $ocena['msg'],
        ];
    }

    /**
     * @return array{problemy: int, wynik_at: ?string}
     */
    private function odczytStan(string $id): array
    {
        $tabela  = self::TABELE_STAN[$id] ?? null;
        $kolumna = self::META[$id]['licznik'];
        if ($tabela === null) {
            throw new \RuntimeException('nieznana oś stan: ' . $id);
        }

        $db     = $this->db ?? db_connect();
        $wiersz = $db->table($tabela)->where('id', 1)->get()->getRowArray();
        if ($wiersz === null) {
            return ['problemy' => 0, 'wynik_at' => null];
        }

        return [
            'problemy' => (int) ($wiersz[$kolumna] ?? 0),
            'wynik_at' => isset($wiersz['wynik_at']) && $wiersz['wynik_at'] !== ''
                ? (string) $wiersz['wynik_at']
                : null,
        ];
    }

    /**
     * BCP38: per (prefix, ip_wersja) bierze najnowszy pomiar.
     * Problem = najnowszy wynik to received. Historyczne received przy nowszym
     * blocked/rewritten nie liczą się. rewritten/blocked same nigdy nie są problemem.
     *
     * @param list<array{prefix?: string, ip_wersja?: string, routedspoof?: string, zaobserwowano_at?: string}> $wiersze
     *
     * @return array{problemy: int, wynik_at: ?string, msg: string}
     */
    public static function ocenaSpooferZWierszy(array $wiersze): array
    {
        $najnowsze = [];
        foreach ($wiersze as $w) {
            $prefix = (string) ($w['prefix'] ?? '');
            $ver    = (string) ($w['ip_wersja'] ?? '');
            if ($prefix === '') {
                continue;
            }
            $klucz = $prefix . '|' . $ver;
            $at    = (string) ($w['zaobserwowano_at'] ?? '');
            $ts    = $at !== '' ? strtotime($at) : false;
            if ($ts === false) {
                continue;
            }
            if (! isset($najnowsze[$klucz]) || $ts > $najnowsze[$klucz]['ts']) {
                $najnowsze[$klucz] = [
                    'ts'          => $ts,
                    'at'          => $at,
                    'routedspoof' => (string) ($w['routedspoof'] ?? ''),
                ];
            }
        }

        $problemy     = 0;
        $prefiksow    = count($najnowsze);
        $wynikAt      = null;
        $wynikAtTs    = 0;
        $statusyAkt   = ['received' => 0, 'rewritten' => 0, 'blocked' => 0, 'inne' => 0];
        foreach ($najnowsze as $n) {
            $st = $n['routedspoof'];
            if ($st === 'received') {
                $problemy++;
                $statusyAkt['received']++;
            } elseif ($st === 'rewritten') {
                $statusyAkt['rewritten']++;
            } elseif ($st === 'blocked') {
                $statusyAkt['blocked']++;
            } else {
                $statusyAkt['inne']++;
            }
            if ($n['ts'] > $wynikAtTs) {
                $wynikAtTs = $n['ts'];
                $wynikAt   = $n['at'];
            }
        }

        $msg = 'aktualnie per prefiks: received=' . $statusyAkt['received']
            . ', rewritten=' . $statusyAkt['rewritten']
            . ', blocked=' . $statusyAkt['blocked']
            . ' (prefiksów=' . $prefiksow . '; historyczne received nie liczą się)';

        return ['problemy' => $problemy, 'wynik_at' => $wynikAt, 'msg' => $msg];
    }

    /**
     * @return array{problemy: int, wynik_at: ?string, msg: string}
     */
    private function odczytSpoofer(): array
    {
        $db = $this->db ?? db_connect();
        $wiersze = $db->table('mcs_spoofer_wiersze')
            ->select('prefix, ip_wersja, routedspoof, zaobserwowano_at')
            ->get()
            ->getResultArray();

        return self::ocenaSpooferZWierszy($wiersze);
    }

    /**
     * @return array<string, bool>
     */
    private function odczytajWidocznosc(): array
    {
        if (is_callable($this->widocznosc)) {
            /** @var array<string, bool> $m */
            $m = ($this->widocznosc)();

            return $m;
        }

        return WidocznoscWtyczek::menu();
    }

    /**
     * @return array<string, bool> zrodlo => import_wstrzymany
     */
    private function odczytajWstrzymane(): array
    {
        if (is_callable($this->wstrzymane)) {
            /** @var array<string, bool> $m */
            $m = ($this->wstrzymane)();

            return $m;
        }

        try {
            $out = [];
            foreach (model(PluginModel::class)->wszystkie() as $w) {
                $z = (string) ($w['zrodlo'] ?? '');
                if ($z !== '') {
                    $out[$z] = PluginModel::jakoBool($w['import_wstrzymany'] ?? false);
                }
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }
}
