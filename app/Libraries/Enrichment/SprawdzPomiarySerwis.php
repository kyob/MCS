<?php

namespace App\Libraries\Enrichment;

use App\Libraries\IncydentZapis;
use App\Libraries\OpcjeMcs;
use App\Libraries\Siec\BezpiecznyUrl;
use App\Libraries\Siec\KlientHttp;
use App\Models\SprawdzPomiaryModel;

/**
 * Enrichment „Sprawdź łącze”: cykliczny import pomiarów prędkości klientów z zewnętrznej apki.
 * Historia w mcs_sprawdz_pomiary; dodatkowo alerty() tworzy incydenty klient/sieć
 * (podmiot_typ 'klient'/'siec' — poza badge, który filtruje podmiot_typ='ip').
 * Dane klienta (abonent/komputer) tylko przez LEFT JOIN z mcs_enrichment_lms — nic nie zapisuje do LMS.
 *
 * Priorytet źródeł: fixturePath (plik JSON) > API (url + token).
 *
 * API: GET <url>?od=<ostatnie_id>&limit=1000, nagłówek Authorization: Bearer <token>.
 * Odpowiedź 200: {"ok":true,"pomiary":[...],"ostatnie_id":123}. 401/403/503 = błąd.
 * Token nigdy nie trafia do logów ani komunikatów błędów.
 */
class SprawdzPomiarySerwis
{
    /** @var list<int> */
    public const OKNA = [7, 30, 90];

    private const LIMIT_STRONY = 1000;

    private const MAX_STRON = 20;

    /** Maksymalna liczba wierszy branych do agregacji statystyk w oknie (najnowsze). */
    private const MAX_WIERSZY_OKNA = 20000;

    private SprawdzPomiaryModel $model;
    private string $url;
    private string $token;
    private string $fixturePath;
    private string $raportUrl;

    /** @var callable|null fn(string $method, string $url, array $headers): array{ok:bool,http_code:int,data:?array,error:string,raw_body:string} */
    private $httpFn;

    public function __construct(
        ?SprawdzPomiaryModel $model = null,
        ?string $url = null,
        ?string $token = null,
        ?string $fixturePath = null,
        ?string $raportUrl = null,
        ?callable $httpFn = null,
    ) {
        $this->model       = $model ?? model(SprawdzPomiaryModel::class);
        $this->url         = $url ?? BezpiecznyUrl::baseUrlZEnv(trim(OpcjeMcs::tekst('mcs.sprawdzPomiary.url')), 'mcs.sprawdzPomiary.url');
        $this->token       = $token ?? trim(OpcjeMcs::tekst('mcs.sprawdzPomiary.token'));
        $this->fixturePath = $fixturePath ?? trim((string) env('mcs.sprawdzPomiary.fixturePath', ''));
        $this->raportUrl   = $raportUrl ?? trim(OpcjeMcs::tekst('mcs.sprawdzPomiary.raportUrl'));
        $this->httpFn      = $httpFn;
    }

    public function hasFixture(): bool
    {
        return $this->fixturePath !== '' && is_readable($this->fixturePath);
    }

    public function hasApi(): bool
    {
        return $this->url !== '' && $this->token !== '';
    }

    public function tryb(): string
    {
        if ($this->hasFixture()) {
            return 'fixture';
        }
        if ($this->hasApi()) {
            return 'api';
        }

        return 'brak_konfiguracji';
    }

    public function getRaportUrl(): string
    {
        return $this->raportUrl;
    }

    public function checksumZrodel(): ?string
    {
        return gmdate('YmdHi') . ':' . $this->model->maxZrodloId();
    }

    /**
     * @return array{
     *   skrot: string,
     *   tryb_aktywny: string,
     *   tryb_etykieta: string,
     *   pozycje: list<array{nazwa: string, wartosc: string, aktywna: bool, ustawiona: bool}>
     * }
     */
    public function opisPolaczenia(): array
    {
        $tryb = $this->tryb();

        $trybKod = match ($tryb) {
            'fixture' => 'plik_testowy',
            'api'     => 'api',
            default   => 'brak',
        };
        $etykieta = match ($tryb) {
            'fixture' => 'plik testowy (lokalny)',
            'api'     => 'API Sprawdź łącze',
            default   => 'brak konfiguracji',
        };
        $skrot = match ($tryb) {
            'fixture' => 'plik testowy · ' . basename($this->fixturePath),
            'api'     => BezpiecznyUrl::host($this->url) !== '' ? BezpiecznyUrl::host($this->url) : $this->url,
            default   => 'brak konfiguracji',
        };

        return [
            'skrot'         => $skrot,
            'tryb_aktywny'  => $trybKod,
            'tryb_etykieta' => $etykieta,
            'pozycje'       => [
                [
                    'nazwa'     => 'mcs.sprawdzPomiary.url',
                    'wartosc'   => $this->url !== '' ? BezpiecznyUrl::host($this->url) : 'brak',
                    'aktywna'   => $tryb === 'api',
                    'ustawiona' => $this->url !== '',
                ],
                [
                    'nazwa'     => 'mcs.sprawdzPomiary.token',
                    'wartosc'   => $this->token !== '' ? 'ustawiony' : 'brak',
                    'aktywna'   => $tryb === 'api',
                    'ustawiona' => $this->token !== '',
                ],
                [
                    'nazwa'     => 'mcs.sprawdzPomiary.fixturePath',
                    'wartosc'   => $this->fixturePath !== '' ? basename($this->fixturePath) : 'brak',
                    'aktywna'   => $tryb === 'fixture',
                    'ustawiona' => $this->fixturePath !== '',
                ],
            ],
        ];
    }

    /**
     * Sync z API (lub fixture). Upsert idempotentny po zrodlo_id; śmieciowe wiersze pomijane.
     * Na końcu retencja: wiersze starsze niż mcs.sprawdzPomiary.retencjaDni.
     *
     * @return array{ok: bool, tryb: string, zapisano: int, pominieto: int, blad?: string}
     */
    public function sync(): array
    {
        $tryb = $this->tryb();
        if ($tryb === 'brak_konfiguracji') {
            return [
                'ok'        => false,
                'tryb'      => $tryb,
                'zapisano'  => 0,
                'pominieto' => 0,
                'blad'      => 'Brak konfiguracji: ustaw adres API i token (Wtyczki źródeł → Pomiary klientów → Połączenie).',
            ];
        }

        $retencja = $this->odczytRetencji();
        if ($retencja['dni'] === null) {
            return [
                'ok'        => false,
                'tryb'      => $tryb,
                'zapisano'  => 0,
                'pominieto' => 0,
                'blad'      => $retencja['blad'],
            ];
        }

        if ($tryb === 'fixture') {
            $tresc = (string) file_get_contents($this->fixturePath);
            $dane  = json_decode($tresc, true);
            if (! is_array($dane)) {
                return [
                    'ok'        => false,
                    'tryb'      => $tryb,
                    'zapisano'  => 0,
                    'pominieto' => 0,
                    'blad'      => 'Plik fixture nie jest poprawnym JSON: ' . basename($this->fixturePath),
                ];
            }
            $wynik = $this->importujDane($dane);
            $wynik['tryb'] = $tryb;
            $this->zastosujRetencje($retencja['dni']);

            return $wynik;
        }

        // tryb api — stronicowanie po od = MAX(zrodlo_id)
        $od       = $this->model->maxZrodloId();
        $zapisano = 0;
        $pominieto = 0;
        for ($strona = 0; $strona < self::MAX_STRON; $strona++) {
            $url  = $this->url . (str_contains($this->url, '?') ? '&' : '?')
                . http_build_query(['od' => $od, 'limit' => self::LIMIT_STRONY]);
            $resp = $this->request($url);
            if (! $resp['ok'] || ! is_array($resp['data'])) {
                return [
                    'ok'        => false,
                    'tryb'      => $tryb,
                    'zapisano'  => $zapisano,
                    'pominieto' => $pominieto,
                    'blad'      => $resp['error'],
                ];
            }

            $pomiary = $resp['data']['pomiary'] ?? null;
            if (! is_array($pomiary)) {
                return [
                    'ok'        => false,
                    'tryb'      => $tryb,
                    'zapisano'  => $zapisano,
                    'pominieto' => $pominieto,
                    'blad'      => 'Odpowiedź API bez tablicy pomiary[].',
                ];
            }

            $batch   = [];
            $maxId   = $od;
            foreach ($pomiary as $p) {
                $w = $this->walidujWiersz($p);
                if ($w === null) {
                    $pominieto++;
                    continue;
                }
                $batch[]  = $w;
                $zapisano++;
                $maxId    = max($maxId, $w['zrodlo_id']);
            }
            $this->model->upsertWiele($batch);

            if (count($pomiary) < self::LIMIT_STRONY) {
                break;
            }
            $ostatnie = $resp['data']['ostatnie_id'] ?? null;
            $od       = is_numeric($ostatnie) ? max($maxId, (int) $ostatnie) : $maxId;
            if ($od <= $this->model->maxZrodloId() && $batch === []) {
                break;
            }
        }

        $this->zastosujRetencje($retencja['dni']);

        return [
            'ok'        => true,
            'tryb'      => $tryb,
            'zapisano'  => $zapisano,
            'pominieto' => $pominieto,
        ];
    }

    /**
     * @return array{ok: bool, zapisano: int, pominieto: int, blad?: string}
     */
    private function importujDane(array $dane): array
    {
        $pomiary = $dane['pomiary'] ?? null;
        if (! is_array($pomiary)) {
            return ['ok' => false, 'zapisano' => 0, 'pominieto' => 0, 'blad' => 'Odpowiedź bez tablicy pomiary[].'];
        }

        $zapisano   = 0;
        $pominieto  = 0;
        $batch      = [];
        foreach ($pomiary as $p) {
            $w = $this->walidujWiersz($p);
            if ($w === null) {
                $pominieto++;
                continue;
            }
            $batch[] = $w;
            $zapisano++;
        }
        $this->model->upsertWiele($batch);

        return ['ok' => true, 'zapisano' => $zapisano, 'pominieto' => $pominieto];
    }

    /**
     * Walidacja wiersza z API. Zwraca null (pominięty) gdy: brak id>0, zły IP,
     * down/up nie liczbowe albo zły czas.
     *
     * @return ?array<string, mixed>
     */
    private function walidujWiersz(mixed $p): ?array
    {
        if (! is_array($p)) {
            return null;
        }
        $id = $p['id'] ?? null;
        if (! is_numeric($id) || (int) $id <= 0) {
            return null;
        }
        $ip = trim((string) ($p['client_ip'] ?? ''));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $down = $p['down_mbps'] ?? null;
        $up   = $p['up_mbps'] ?? null;
        if (! is_numeric($down) || ! is_numeric($up)) {
            return null;
        }
        $created = trim((string) ($p['created'] ?? ''));
        $ts      = strtotime($created);
        if ($ts === false) {
            return null;
        }

        $ok = array_key_exists('ok', $p) && $p['ok'] !== null ? (bool) $p['ok'] : null;
        $mobile = array_key_exists('mobile', $p) && $p['mobile'] !== null ? (bool) $p['mobile'] : null;

        $rawJson = json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'zrodlo_id'    => (int) $id,
            'zmierzono_at' => gmdate('Y-m-d H:i:s', $ts) . '+00',
            'ip'           => $ip,
            'down_mbps'    => (float) $down,
            'up_mbps'      => (float) $up,
            'plan'         => isset($p['plan']) && is_scalar($p['plan']) ? mb_substr(trim((string) $p['plan']), 0, 32) : null,
            'pct_down'     => isset($p['pct_down']) && is_numeric($p['pct_down']) ? (int) $p['pct_down'] : null,
            'pct_up'       => isset($p['pct_up']) && is_numeric($p['pct_up']) ? (int) $p['pct_up'] : null,
            'ok'           => $ok,
            'env_conn'     => isset($p['env_conn']) && is_scalar($p['env_conn']) ? mb_substr(trim((string) $p['env_conn']), 0, 16) : null,
            'env_link'     => isset($p['env_link']) && is_scalar($p['env_link']) ? mb_substr(trim((string) $p['env_link']), 0, 16) : null,
            'env_quiet'    => isset($p['env_quiet']) && is_scalar($p['env_quiet']) ? mb_substr(trim((string) $p['env_quiet']), 0, 16) : null,
            'mobile'       => $mobile,
            'report_id'    => isset($p['report_id']) && is_string($p['report_id']) && preg_match('/^[a-f0-9]{32}$/', $p['report_id']) === 1 ? $p['report_id'] : null,
            'lat_idle_ms'  => self::liczbaWZakresie($p['lat_idle_ms'] ?? null, 0, 60000),
            'lat_down_ms'  => self::liczbaWZakresie($p['lat_down_ms'] ?? null, 0, 60000),
            'lat_up_ms'    => self::liczbaWZakresie($p['lat_up_ms'] ?? null, 0, 60000),
            'jitter_ms'    => self::liczbaWZakresie($p['jitter_ms'] ?? null, 0, 60000),
            'przerwy'      => ($v = self::liczbaWZakresie($p['przerwy'] ?? null, 0, 1000)) === null ? null : (int) $v,
            'proby'        => ($v = self::liczbaWZakresie($p['proby'] ?? null, 0, 1000)) === null ? null : (int) $v,
            'raw_json'     => $rawJson === false ? null : $rawJson,
            'created_at'   => gmdate('Y-m-d H:i:s') . '+00',
        ];
    }

    /**
     * @return array{dni: int|null, blad: string}
     */
    private function odczytRetencji(): array
    {
        $klucz     = 'mcs.sprawdzPomiary.retencjaDni';
        $walidacja = OpcjeMcs::waliduj($klucz, OpcjeMcs::tekst($klucz));
        if (! $walidacja['ok']) {
            $blad = sprintf('Nieprawidłowa opcja %s: %s. Import i retencja wstrzymane.', $klucz, $walidacja['blad']);
            log_message('error', $blad);

            return ['dni' => null, 'blad' => $blad];
        }

        return ['dni' => (int) $walidacja['wartosc'], 'blad' => ''];
    }

    private function zastosujRetencje(int $dni): void
    {
        $this->model->usunStarszeNiz($dni);
    }

    /**
     * @return array{ok:bool,http_code:int,data:?array,error:string,raw_body:string}
     */
    private function request(string $url): array
    {
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->token,
        ];

        if ($this->httpFn !== null) {
            // Z wstrzykniętym $httpFn (testy) walidacja egress leży po stronie testu.
            return ($this->httpFn)('GET', $url, $headers);
        }

        // SSRF: przed realnym wyjściem curl — https + publiczne IP po resolpcie DNS.
        $blad = BezpiecznyUrl::waliduj($url);
        if ($blad !== null) {
            log_message('warning', 'MCS egress odrzucony dla sprawdz_pomiary (' . $blad . ') host=' . BezpiecznyUrl::host($url));

            return [
                'ok'        => false,
                'http_code' => 0,
                'data'      => null,
                'error'     => 'Odrzucono adres egress (https + publiczny IP): ' . $blad,
                'raw_body'  => '',
            ];
        }

        // Bez śledzenia redirectów (przekierowania=0): każdy kolejny cel musiałby przejść walidację egress.
        $res  = KlientHttp::wykonaj($url, [
            'metoda'     => 'GET',
            'timeout'    => max(3, OpcjeMcs::int('mcs.sprawdzPomiary.httpTimeout')),
            'polaczenie' => max(1, OpcjeMcs::int('mcs.sprawdzPomiary.httpConnectTimeout')),
            'naglowki'   => $headers,
        ]);
        $body = $res['ok'] ? $res['body'] : false;
        $code = (int) $res['http_code'];
        $err  = $res['ok'] ? '' : (string) $res['error'];

        if ($body === false) {
            return [
                'ok'        => false,
                'http_code' => $code,
                'data'      => null,
                'error'     => $err !== '' ? $err : 'HTTP request failed',
                'raw_body'  => '',
            ];
        }

        $decoded = json_decode((string) $body, true);
        if (! is_array($decoded)) {
            return [
                'ok'        => false,
                'http_code' => $code,
                'data'      => null,
                'error'     => 'Nieprawidłowa odpowiedź JSON (HTTP ' . $code . ')',
                'raw_body'  => (string) $body,
            ];
        }

        if ($code < 200 || $code >= 300) {
            // Komunikat tylko z ciała odpowiedzi — nigdy token ani pełny URL z query.
            $msg = (string) ($decoded['blad'] ?? $decoded['error'] ?? ('HTTP ' . $code));

            return [
                'ok'        => false,
                'http_code' => $code,
                'data'      => $decoded,
                'error'     => $msg,
                'raw_body'  => (string) $body,
            ];
        }

        return [
            'ok'        => true,
            'http_code' => $code,
            'data'      => $decoded,
            'error'     => '',
            'raw_body'  => (string) $body,
        ];
    }

    /**
     * @return array{okno: int, ip: string, tylko_slabe: bool}
     */
    public static function parsujFiltry(array $get): array
    {
        $oknoRaw = $get['okno'] ?? 30;
        $okno    = is_numeric($oknoRaw) ? (int) $oknoRaw : 30;
        if (! in_array($okno, self::OKNA, true)) {
            $okno = 30;
        }

        $ip = trim((string) ($get['ip'] ?? ''));
        if (mb_strlen($ip) > 45) {
            $ip = mb_substr($ip, 0, 45);
        }

        $tylkoSlabe = in_array(strtolower(trim((string) ($get['tylko_slabe'] ?? ''))), ['1', 'true', 'yes', 'on', 'tak'], true);

        return [
            'okno'        => $okno,
            'ip'          => $ip,
            'tylko_slabe' => $tylkoSlabe,
        ];
    }

    /**
     * @param array{okno: int, ip: string, tylko_slabe: bool} $filtry
     *
     * @return array{
     *   okno_dni: int,
     *   liczba_pomiarow: int,
     *   liczba_ip: int,
     *   liczba_ok: int,
     *   liczba_slabe: int,
     *   liczba_bez_planu: int,
     *   mediana_down: ?float,
     *   mediana_up: ?float
     * }
     */
    public function kpi(array $filtry): array
    {
        $okno = (int) ($filtry['okno'] ?? 30);

        $liczba = (int) $this->bazowyBuilder($filtry)->countAllResults();
        $ips    = (int) $this->bazowyBuilder($filtry)
            ->select('COUNT(DISTINCT ip) AS c')
            ->get()
            ->getRowArray()['c'] ?? 0;
        $ok     = (int) $this->bazowyBuilder($filtry)->where('ok IS TRUE')->countAllResults();
        $slabe  = (int) $this->bazowyBuilder($filtry)->where('ok IS FALSE')->countAllResults();
        $bezPlanu = (int) $this->bazowyBuilder($filtry)->where('ok IS NULL')->countAllResults();

        $wiersze = $this->bazowyBuilder($filtry)
            ->select('down_mbps, up_mbps')
            ->orderBy('zmierzono_at', 'DESC')
            ->limit(self::MAX_WIERSZY_OKNA)
            ->get()
            ->getResultArray();
        $downs = [];
        $ups   = [];
        foreach ($wiersze as $w) {
            if (is_numeric($w['down_mbps'])) {
                $downs[] = (float) $w['down_mbps'];
            }
            if (is_numeric($w['up_mbps'])) {
                $ups[] = (float) $w['up_mbps'];
            }
        }

        return [
            'okno_dni'         => $okno,
            'liczba_pomiarow' => $liczba,
            'liczba_ip'       => $ips,
            'liczba_ok'       => $ok,
            'liczba_slabe'    => $slabe,
            'liczba_bez_planu' => $bezPlanu,
            'mediana_down'    => self::mediana($downs),
            'mediana_up'      => self::mediana($ups),
        ];
    }

    /**
     * Najnowsze pomiary + LEFT JOIN mcs_enrichment_lms po ip (abonent, komputer, customer_id).
     *
     * @param array{okno: int, ip: string, tylko_slabe: bool} $filtry
     *
     * @return list<array<string, mixed>>
     */
    public function lista(array $filtry, int $limit = 200): array
    {
        $db  = $this->model->db;
        $lms = $db->prefixTable('mcs_enrichment_lms');
        $b   = $db->table('mcs_sprawdz_pomiary p');
        $b->select('p.*, l.abonent, l.komputer, l.customer_id, l.node_id');
        $b->join($lms . ' l', 'l.ip = p.ip', 'left');
        $this->zastosujFiltry($b, $filtry, 'p.');
        $b->orderBy('p.zmierzono_at', 'DESC');
        $b->limit(max(1, min(1000, $limit)));

        return $b->get()->getResultArray();
    }

    /**
     * Statystyki wg rodzaju połączenia (env_conn). Agregacja w PHP z wierszy w oknie,
     * żeby wynik był identyczny w SQLite i PostgreSQL.
     *
     * @param array{okno: int, ip: string, tylko_slabe: bool} $filtry
     *
     * @return list<array{env_conn: string, etykieta: string, liczba: int, z_planem: int, slabe: int, pct_slabych: ?float, med_down: ?float, med_up: ?float}>
     */
    public function wgPolaczenia(array $filtry): array
    {
        $grupy = [
            'cable'    => ['etykieta' => 'kabel', 'liczba' => 0, 'z_planem' => 0, 'slabe' => 0, 'down' => [], 'up' => []],
            'wifi'     => ['etykieta' => 'Wi-Fi', 'liczba' => 0, 'z_planem' => 0, 'slabe' => 0, 'down' => [], 'up' => []],
            'nieznane' => ['etykieta' => 'nieznane', 'liczba' => 0, 'z_planem' => 0, 'slabe' => 0, 'down' => [], 'up' => []],
        ];

        foreach ($this->wierszeWOknie($filtry) as $w) {
            $env   = $w['env_conn'] ?? null;
            $klucz = $env === 'cable' ? 'cable' : ($env === 'wifi' ? 'wifi' : 'nieznane');
            $g     = &$grupy[$klucz];
            $g['liczba']++;
            $ok = self::okBool($w['ok'] ?? null);
            if ($ok !== null) {
                $g['z_planem']++;
                if ($ok === false) {
                    $g['slabe']++;
                }
            }
            if (is_numeric($w['down_mbps'] ?? null)) {
                $g['down'][] = (float) $w['down_mbps'];
            }
            if (is_numeric($w['up_mbps'] ?? null)) {
                $g['up'][] = (float) $w['up_mbps'];
            }
            unset($g);
        }

        $wynik = [];
        foreach ($grupy as $klucz => $g) {
            if ($g['liczba'] === 0) {
                continue;
            }
            $wynik[] = [
                'env_conn'    => $klucz,
                'etykieta'    => $g['etykieta'],
                'liczba'      => $g['liczba'],
                'z_planem'    => $g['z_planem'],
                'slabe'       => $g['slabe'],
                'pct_slabych' => $g['z_planem'] > 0 ? round($g['slabe'] / $g['z_planem'] * 100, 1) : null,
                'med_down'    => self::mediana($g['down']),
                'med_up'      => self::mediana($g['up']),
            ];
        }

        return $wynik;
    }

    /**
     * Słabe pomiary kablem wg sieci LMS (netid) i wg prefiksu (/24 IPv4, /48 IPv6).
     * Tylko wiersze env_conn='cable' z planem (ok nie null). Respektuje pozostałe filtry.
     *
     * @param array{okno: int, ip: string, tylko_slabe: bool} $filtry
     *
     * @return array{sieci: list<array{netid: ?int, liczba: int, slabe: int, pct_slabych: ?float, klienci_slabi: int}>, prefiksy: list<array{prefiks: string, liczba: int, slabe: int, pct_slabych: ?float}>}
     */
    public function slabeKablem(array $filtry, int $limit = 20): array
    {
        $db  = $this->model->db;
        $lms = $db->prefixTable('mcs_enrichment_lms');
        $b   = $db->table('mcs_sprawdz_pomiary p');
        $b->select('p.ip, p.ok, l.netid, l.customer_id');
        $b->join($lms . ' l', 'l.ip = p.ip', 'left');
        $this->zastosujFiltry($b, $filtry, 'p.');
        $b->where("p.env_conn = 'cable'");
        $b->where('p.ok IS NOT NULL');
        $b->orderBy('p.zmierzono_at', 'DESC');
        $b->limit(self::MAX_WIERSZY_OKNA);
        $wiersze = $b->get()->getResultArray();

        $sieciRaw    = [];
        $prefiksyRaw = [];
        foreach ($wiersze as $w) {
            $ok    = self::okBool($w['ok'] ?? null);
            $slabe = $ok === false;

            $netid = $w['netid'] ?? null;
            $kS    = $netid !== null ? 'n' . (int) $netid : 'brak';
            if (! isset($sieciRaw[$kS])) {
                $sieciRaw[$kS] = ['netid' => $netid !== null ? (int) $netid : null, 'liczba' => 0, 'slabe' => 0, 'klienci' => []];
            }
            $sieciRaw[$kS]['liczba']++;
            if ($slabe) {
                $sieciRaw[$kS]['slabe']++;
                $klient = $w['customer_id'] ?? null;
                $sieciRaw[$kS]['klienci'][$klient !== null ? 'c' . (int) $klient : 'i' . (string) $w['ip']] = true;
            }

            $prefiks = self::prefiksSieci((string) ($w['ip'] ?? ''));
            if (! isset($prefiksyRaw[$prefiks])) {
                $prefiksyRaw[$prefiks] = ['prefiks' => $prefiks, 'liczba' => 0, 'slabe' => 0];
            }
            $prefiksyRaw[$prefiks]['liczba']++;
            if ($slabe) {
                $prefiksyRaw[$prefiks]['slabe']++;
            }
        }

        $sieci = [];
        foreach ($sieciRaw as $g) {
            if ($g['slabe'] === 0) {
                continue;
            }
            $sieci[] = [
                'netid'        => $g['netid'],
                'liczba'       => $g['liczba'],
                'slabe'        => $g['slabe'],
                'pct_slabych'  => round($g['slabe'] / $g['liczba'] * 100, 1),
                'klienci_slabi' => count($g['klienci']),
            ];
        }
        usort($sieci, static function (array $a, array $b): int {
            return [$b['slabe'], $b['pct_slabych']] <=> [$a['slabe'], $a['pct_slabych']];
        });

        $prefiksy = [];
        foreach ($prefiksyRaw as $g) {
            if ($g['slabe'] === 0) {
                continue;
            }
            $prefiksy[] = [
                'prefiks'     => $g['prefiks'],
                'liczba'      => $g['liczba'],
                'slabe'       => $g['slabe'],
                'pct_slabych' => round($g['slabe'] / $g['liczba'] * 100, 1),
            ];
        }
        usort($prefiksy, static function (array $a, array $b): int {
            return [$b['slabe'], $b['pct_slabych']] <=> [$a['slabe'], $a['pct_slabych']];
        });

        $limit = max(1, $limit);

        return [
            'sieci'    => array_slice($sieci, 0, $limit),
            'prefiksy' => array_slice($prefiksy, 0, $limit),
        ];
    }

    /**
     * Aktywne alerty tej wtyczki (incydenty klient/sieć) — rdzeń MCS pokazuje w listach tylko podmiot_typ 'ip',
     * więc alerty są widoczne na /dashboard/pomiary. Sort: waga (medium przed low), potem ostatnio_widziane malejąco.
     *
     * @return list<array{id:int, podmiot_typ:string, podmiot:string, waga:string, tytul:string, ostatnio_widziane:string, pierwsze_widziane:string}>
     */
    public function aktywneAlerty(int $dni = 7, int $limit = 50, ?int $teraz = null): array
    {
        $teraz ??= time();
        $wiersze = $this->model->db->table('mcs_incydenty')
            ->select('id, podmiot_typ, podmiot, waga, tytul, ostatnio_widziane, pierwsze_widziane')
            ->where('zrodlo', 'sprawdz_pomiary')
            ->whereIn('podmiot_typ', ['klient', 'siec'])
            ->where('ukryty_w_ui', false)
            ->where('ostatnio_widziane >=', gmdate('Y-m-d H:i:s', $teraz - max(1, $dni) * 86400) . '+00')
            ->orderBy('ostatnio_widziane', 'DESC')
            ->limit(max(1, min(500, $limit)))
            ->get()->getResultArray();

        $rzad = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
        $wynik = [];
        foreach ($wiersze as $i => $w) {
            $wynik[] = [
                'id'                => (int) $w['id'],
                'podmiot_typ'       => (string) $w['podmiot_typ'],
                'podmiot'           => (string) $w['podmiot'],
                'waga'              => (string) $w['waga'],
                'tytul'             => (string) $w['tytul'],
                'ostatnio_widziane' => (string) $w['ostatnio_widziane'],
                'pierwsze_widziane' => (string) $w['pierwsze_widziane'],
                '_i'                => $i,
            ];
        }
        usort($wynik, static function (array $a, array $b) use ($rzad): int {
            return [$rzad[$a['waga']] ?? 9, $a['_i']] <=> [$rzad[$b['waga']] ?? 9, $b['_i']];
        });

        return array_map(static function (array $w): array {
            unset($w['_i']);

            return $w;
        }, $wynik);
    }

    /**
     * Alerty (incydenty MCS) ze słabych pomiarów kablem. Tylko env_conn='cable' z ok=false
     * (wg okBool); Wi-Fi i pomiary bez planu nigdy nie tworzą alertów.
     *
     * Reguła A (klient): >= mcs.sprawdzPomiary.alertProgKlient słabych pomiarów kablem
     *   w ostatnich 7 dniach → incydent podmiot_typ 'klient', waga 'low'.
     * Reguła B (sieć): >= mcs.sprawdzPomiary.alertProgSiec RÓŻNYCH klientów ze słabym
     *   pomiarem kablem w ostatnich 24 h w tym samym netid → incydent 'siec', waga 'medium'.
     *
     * @param int|null          $teraz timestamp „teraz” (testy); domyślnie time()
     * @param IncydentZapis|null $zapis  wstrzyknięcie zapisu (testy); domyślnie nowy IncydentZapis
     *
     * @return array{klienci: int, sieci: int} liczba zapisanych incydentów wg podmiot_typ
     */
    public function alerty(?int $teraz = null, ?IncydentZapis $zapis = null): array
    {
        $teraz ??= time();
        if (! OpcjeMcs::jestTak('mcs.sprawdzPomiary.alertyWlaczone')) {
            return ['klienci' => 0, 'sieci' => 0];
        }

        $db  = $this->model->db;
        $lms = $db->prefixTable('mcs_enrichment_lms');
        $b   = $db->table('mcs_sprawdz_pomiary p');
        $b->select('p.zrodlo_id, p.zmierzono_at, p.ip, p.down_mbps, p.up_mbps, p.plan, p.ok, p.env_conn, l.customer_id, l.abonent, l.netid');
        $b->join($lms . ' l', 'l.ip = p.ip', 'left');
        $b->where("p.env_conn = 'cable'");
        $b->where('p.ok IS NOT NULL');
        $b->where('p.zmierzono_at >=', gmdate('Y-m-d H:i:s', $teraz - 7 * 86400) . '+00');
        $b->orderBy('p.zmierzono_at', 'DESC');
        $b->limit(self::MAX_WIERSZY_OKNA);
        $wiersze = $b->get()->getResultArray();

        $dane     = self::regulyAlertow($wiersze, $teraz);
        $klienci  = 0;
        $sieci    = 0;
        foreach ($dane as $d) {
            if (($d['podmiot_typ'] ?? '') === 'klient') {
                $klienci++;
            } else {
                $sieci++;
            }
        }

        if ($dane !== []) {
            $zapis ??= new IncydentZapis($db);
            $zapis->zapiszWiele($dane);
        }

        return ['klienci' => $klienci, 'sieci' => $sieci];
    }

    /**
     * Czyste reguły alertów (bez DB) — słabe pomiary kablem (ok=false wg okBool) grupowane
     * per klient (reguła A, okno 7 dni) i per netid (reguła B, okno 24 h, różni klienci).
     *
     * @param list<array<string, mixed>> $wiersze wiersze z JOIN LMS (zrodlo_id, zmierzono_at, ip,
     *                                             down_mbps, up_mbps, plan, ok, env_conn, customer_id, abonent, netid)
     * @param int                        $teraz  timestamp „teraz”
     *
     * @return list<array<string, mixed>> dane incydentów (jak w IncydentZapis::zapiszWiele)
     */
    public static function regulyAlertow(array $wiersze, int $teraz): array
    {
        $progKlient = max(2, OpcjeMcs::int('mcs.sprawdzPomiary.alertProgKlient'));
        $progSiec   = max(2, OpcjeMcs::int('mcs.sprawdzPomiary.alertProgSiec'));

        $tz        = new \DateTimeZone('Europe/Warsaw');
        $terazDt   = (new \DateTimeImmutable('@' . $teraz))->setTimezone($tz);
        $tydzien   = $terazDt->format('o-\\WW');
        $dzien     = $terazDt->format('Y-m-d');
        $granica7  = $teraz - 7 * 86400;
        $granica24 = $teraz - 86400;

        // Tylko słabe pomiary kablem z planem w ostatnich 7 dniach.
        $slabe = [];
        foreach ($wiersze as $w) {
            if (($w['env_conn'] ?? null) !== 'cable') {
                continue;
            }
            if (self::okBool($w['ok'] ?? null) !== false) {
                continue;
            }
            try {
                $ts = (new \DateTimeImmutable(substr((string) ($w['zmierzono_at'] ?? ''), 0, 19), new \DateTimeZone('UTC')))->getTimestamp();
            } catch (\Throwable) {
                continue;
            }
            if ($ts < $granica7) {
                continue;
            }
            $w['_ts'] = $ts;
            $slabe[]  = $w;
        }
        // Najnowsze pierwsze (do „plan ostatni”, zaobserwowano_at, listy pomiarów).
        usort($slabe, static function (array $a, array $b): int {
            return $b['_ts'] <=> $a['_ts'];
        });

        $kluczKlienta = static function (array $w): array {
            $cid = $w['customer_id'] ?? null;
            if ($cid === null || $cid === '') {
                return ['ip:' . (string) $w['ip'], null];
            }

            return ['lms:' . (int) $cid, (int) $cid];
        };

        // --- Reguła A: klient (7 dni) ---
        $poKlientach = [];
        foreach ($slabe as $w) {
            [$podmiot, $cid] = $kluczKlienta($w);
            $g = &$poKlientach[$podmiot];
            if (! isset($g)) {
                $g = [
                    'podmiot' => $podmiot, 'customer_id' => $cid, 'wiersze' => [],
                ];
            }
            $g['wiersze'][] = $w;
            unset($g);
        }

        $wynik = [];
        foreach ($poKlientach as $g) {
            $liczba = count($g['wiersze']);
            if ($liczba < $progKlient) {
                continue;
            }
            $najnowszy = $g['wiersze'][0];
            $ipy      = [];
            $downs    = [];
            $ups      = [];
            $pomiary  = [];
            foreach ($g['wiersze'] as $w) {
                $ipy[(string) $w['ip']] = true;
                if (is_numeric($w['down_mbps'] ?? null)) {
                    $downs[] = (float) $w['down_mbps'];
                }
                if (is_numeric($w['up_mbps'] ?? null)) {
                    $ups[] = (float) $w['up_mbps'];
                }
                $pomiary[] = (int) $w['zrodlo_id'];
            }
            $abonent = trim((string) ($najnowszy['abonent'] ?? ''));
            $etykieta = $abonent !== '' ? $abonent : (string) $najnowszy['ip'];

            $wynik[] = [
                'zrodlo'           => 'sprawdz_pomiary',
                'klucz_dedupu'     => 'slaby_klient|' . $g['podmiot'] . '|' . $tydzien,
                'podmiot_typ'      => 'klient',
                'podmiot'          => $g['podmiot'],
                'zaobserwowano_at' => gmdate('Y-m-d H:i:sP', (int) $najnowszy['_ts']),
                'waga'             => 'low',
                'wersja_wagi'      => 'v1',
                'kategoria'        => 'other',
                'tytul'            => mb_substr(
                    'Słaba prędkość kablem: ' . $etykieta . ' — ' . $liczba . ' pomiary < 80% w 7 dni',
                    0,
                    255
                ),
                'payload'          => [
                    'ip'          => array_keys($ipy),
                    'liczba'      => $liczba,
                    'mediana_down' => self::mediana($downs),
                    'mediana_up'  => self::mediana($ups),
                    'plan'        => $najnowszy['plan'] ?? null,
                    'netid'       => isset($najnowszy['netid']) ? (int) $najnowszy['netid'] : null,
                    'customer_id' => $g['customer_id'],
                    'pomiary'     => array_slice($pomiary, 0, 20),
                ],
            ];
        }

        // --- Reguła B: sieć (24 h, różni klienci w tym samym netid) ---
        $poNetid = [];
        foreach ($slabe as $w) {
            if ($w['_ts'] < $granica24) {
                continue;
            }
            $netid = $w['netid'] ?? null;
            if ($netid === null || $netid === '') {
                continue;
            }
            $kNet = 'netid:' . (int) $netid;
            $g = &$poNetid[$kNet];
            if (! isset($g)) {
                $g = ['netid' => (int) $netid, 'wiersze' => [], 'klienci' => []];
            }
            $g['wiersze'][] = $w;
            [$klientPodmiot] = $kluczKlienta($w);
            $g['klienci'][$klientPodmiot] = true;
            unset($g);
        }

        foreach ($poNetid as $g) {
            $klienci = count($g['klienci']);
            if ($klienci < $progSiec) {
                continue;
            }
            $najnowszy = $g['wiersze'][0];
            $ipy       = [];
            foreach ($g['wiersze'] as $w) {
                $ipy[(string) $w['ip']] = true;
            }

            $wynik[] = [
                'zrodlo'           => 'sprawdz_pomiary',
                'klucz_dedupu'     => 'slaba_siec|' . 'netid:' . $g['netid'] . '|' . $dzien,
                'podmiot_typ'      => 'siec',
                'podmiot'          => 'netid:' . $g['netid'],
                'zaobserwowano_at' => gmdate('Y-m-d H:i:sP', (int) $najnowszy['_ts']),
                'waga'             => 'medium',
                'wersja_wagi'      => 'v1',
                'kategoria'        => 'other',
                'tytul'            => mb_substr(
                    'Wielu klientów słabo w sieci #' . $g['netid'] . ': ' . $klienci . ' klientów w 24 h',
                    0,
                    255
                ),
                'payload'          => [
                    'netid'   => $g['netid'],
                    'klienci' => $klienci,
                    'liczba'  => count($g['wiersze']),
                    'ip'      => array_slice(array_keys($ipy), 0, 50),
                ],
            ];
        }

        return $wynik;
    }

    /**
     * Trend tygodniowy (ISO, czas Europe/Warsaw). Dla okna 7/30 — 12 ostatnich tygodni,
     * dla 90 — 13. Okno dni jest ignorowane (zawsze pełna historia do $teraz), ale ip/tylko_slabe obowiązują.
     * Puste tygodnie uzupełnione zerami.
     *
     * @param array{okno: int, ip: string, tylko_slabe: bool} $filtry
     * @param int|null $teraz  timestamp „teraz” (testy); domyślnie time()
     *
     * @return list<array{tydzien: string, od: string, liczba: int, z_planem: int, slabe: int, pct_slabych: ?float, med_down: ?float, med_up: ?float}>
     */
    public function trendTygodniowy(array $filtry, ?int $teraz = null): array
    {
        $teraz       ??= time();
        $okno         = (int) ($filtry['okno'] ?? 30);
        $liczbaTygodni = $okno >= 90 ? 13 : 12;

        // Bez okna czasowego — tylko ip / tylko_slabe; max MAX_WIERSZY_OKNA najnowszych.
        $b = $this->model->db->table('mcs_sprawdz_pomiary');
        $ip = trim((string) ($filtry['ip'] ?? ''));
        if ($ip !== '') {
            $b->like('ip', $ip);
        }
        if (! empty($filtry['tylko_slabe'])) {
            $b->where('ok IS FALSE');
        }
        $tzOd  = new \DateTimeZone('Europe/Warsaw');
        $start = (new \DateTimeImmutable('@' . $teraz))->setTimezone($tzOd)
            ->modify('monday this week')->modify('-' . ($liczbaTygodni - 1) . ' week')->setTime(0, 0);
        $b->where('zmierzono_at >=', $start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') . '+00');
        $b->select('zmierzono_at, down_mbps, up_mbps, ok');
        $b->orderBy('zmierzono_at', 'DESC');
        $b->limit(self::MAX_WIERSZY_OKNA);
        $wiersze = $b->get()->getResultArray();

        $tz          = new \DateTimeZone('Europe/Warsaw');
        $poTygodniach = [];
        foreach ($wiersze as $w) {
            $s = substr((string) ($w['zmierzono_at'] ?? ''), 0, 19);
            try {
                $dt = new \DateTimeImmutable($s, new \DateTimeZone('UTC'));
            } catch (\Throwable) {
                continue;
            }
            $dt      = $dt->setTimezone($tz);
            $tydzien = $dt->format('o-\WW');
            $od      = $dt->modify('monday this week')->format('Y-m-d');
            if (! isset($poTygodniach[$tydzien])) {
                $poTygodniach[$tydzien] = ['od' => $od, 'liczba' => 0, 'z_planem' => 0, 'slabe' => 0, 'down' => [], 'up' => []];
            }
            $g = &$poTygodniach[$tydzien];
            $g['liczba']++;
            $ok = self::okBool($w['ok'] ?? null);
            if ($ok !== null) {
                $g['z_planem']++;
                if ($ok === false) {
                    $g['slabe']++;
                }
            }
            if (is_numeric($w['down_mbps'] ?? null)) {
                $g['down'][] = (float) $w['down_mbps'];
            }
            if (is_numeric($w['up_mbps'] ?? null)) {
                $g['up'][] = (float) $w['up_mbps'];
            }
            unset($g);
        }

        $terazDt   = (new \DateTimeImmutable('@' . $teraz))->setTimezone($tz);
        $poniedzialek = $terazDt->modify('monday this week');

        $wynik = [];
        for ($i = $liczbaTygodni - 1; $i >= 0; $i--) {
            $d       = $poniedzialek->modify('-' . $i . ' week');
            $tydzien = $d->format('o-\WW');
            $od      = $d->format('Y-m-d');
            $g       = $poTygodniach[$tydzien] ?? null;
            $liczba  = $g['liczba'] ?? 0;
            $zPlanem = $g['z_planem'] ?? 0;
            $slabe   = $g['slabe'] ?? 0;
            $wynik[] = [
                'tydzien'     => $tydzien,
                'od'          => $od,
                'liczba'      => $liczba,
                'z_planem'    => $zPlanem,
                'slabe'       => $slabe,
                'pct_slabych' => $zPlanem > 0 ? round($slabe / $zPlanem * 100, 1) : null,
                'med_down'    => $g !== null ? self::mediana($g['down']) : null,
                'med_up'      => $g !== null ? self::mediana($g['up']) : null,
            ];
        }

        return $wynik;
    }

    /**
     * Wiersze w oknie filtrów (najnowsze, max MAX_WIERSZY_OKNA) — do agregacji w PHP.
     *
     * @param array{okno: int, ip: string, tylko_slabe: bool} $filtry
     *
     * @return list<array<string, mixed>>
     */
    private function wierszeWOknie(array $filtry): array
    {
        $b = $this->bazowyBuilder($filtry);
        $b->select('zmierzono_at, ip, down_mbps, up_mbps, ok, env_conn');
        $b->orderBy('zmierzono_at', 'DESC');
        $b->limit(self::MAX_WIERSZY_OKNA);

        return $b->get()->getResultArray();
    }

    /**
     * Normalizacja kolumny BOOLEAN: PostgreSQL zwraca 't'/'f', SQLite 0/1, PHP bool.
     */
    public static function okBool(mixed $v): ?bool
    {
        if ($v === null || $v === '') {
            return null;
        }
        if ($v === true || $v === 1 || $v === '1' || $v === 't' || $v === 'true') {
            return true;
        }
        if ($v === false || $v === 0 || $v === '0' || $v === 'f' || $v === 'false') {
            return false;
        }

        return null;
    }

    /**
     * Prefiks sieci dla IP: /24 dla IPv4 (np. „203.0.113.0/24”), /48 dla IPv6.
     */
    private static function prefiksSieci(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $czesci = explode('.', $ip);

            return $czesci[0] . '.' . $czesci[1] . '.' . $czesci[2] . '.0/24';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = @inet_pton($ip);
            if ($packed !== false && strlen($packed) === 16) {
                // /48 = pierwsze 6 bajtów
                return inet_ntop(substr($packed, 0, 6) . str_repeat("\0", 10)) . '/48';
            }
        }

        return 'inne';
    }

    /**
     * @return \CodeIgniter\Database\BaseBuilder
     */
    private function bazowyBuilder(array $filtry): \CodeIgniter\Database\BaseBuilder
    {
        $b = $this->model->db->table('mcs_sprawdz_pomiary');
        $this->zastosujFiltry($b, $filtry, '');

        return $b;
    }

    /**
     * @param \CodeIgniter\Database\BaseBuilder $b
     * @param array{okno: int, ip: string, tylko_slabe: bool} $filtry
     */
    private function zastosujFiltry($b, array $filtry, string $prefiks): void
    {
        $okno = (int) ($filtry['okno'] ?? 30);
        if ($okno > 0) {
            $b->where($prefiks . 'zmierzono_at >=', gmdate('Y-m-d H:i:s', time() - $okno * 86400) . '+00');
        }
        $ip = trim((string) ($filtry['ip'] ?? ''));
        if ($ip !== '') {
            $b->like($prefiks . 'ip', $ip);
        }
        if (! empty($filtry['tylko_slabe'])) {
            $b->where($prefiks . 'ok IS FALSE');
        }
    }

    /**
     * Mediana liczona w PHP (działa identycznie w SQLite i PostgreSQL).
     *
     * @param list<float> $liczby
     */
    private static function liczbaWZakresie(mixed $v, float $min, float $max): ?float
    {
        if (! is_numeric($v)) {
            return null;
        }
        $f = (float) $v;

        return $f < $min || $f > $max ? null : round($f, 1);
    }

    /**
     * Statystyki wg godziny pomiaru (czas Europe/Warsaw, 0–23) w oknie filtrów: liczba pomiarów,
     * % słabych (z planem), mediany ↓/↑ i mediana wzrostu czasu reakcji pod obciążeniem
     * (max(lat_down, lat_up) − lat_idle). Agregacja w PHP — wynik identyczny w SQLite i PostgreSQL.
     *
     * @param array{okno: int, ip: string, tylko_slabe: bool} $filtry
     *
     * @return list<array{godzina: int, liczba: int, z_planem: int, slabe: int, pct_slabych: ?float, med_down: ?float, med_up: ?float, med_wzrost_ms: ?float}>
     */
    public function wgGodziny(array $filtry): array
    {
        $b = $this->bazowyBuilder($filtry);
        $b->select('zmierzono_at, down_mbps, up_mbps, ok, lat_idle_ms, lat_down_ms, lat_up_ms');
        $b->orderBy('zmierzono_at', 'DESC');
        $b->limit(self::MAX_WIERSZY_OKNA);
        $wiersze = $b->get()->getResultArray();

        $tz = new \DateTimeZone('Europe/Warsaw');
        $g  = [];
        for ($h = 0; $h < 24; $h++) {
            $g[$h] = ['liczba' => 0, 'z_planem' => 0, 'slabe' => 0, 'down' => [], 'up' => [], 'wzrost' => []];
        }
        foreach ($wiersze as $w) {
            try {
                $dt = new \DateTimeImmutable(substr((string) ($w['zmierzono_at'] ?? ''), 0, 19), new \DateTimeZone('UTC'));
            } catch (\Throwable) {
                continue;
            }
            $h = (int) $dt->setTimezone($tz)->format('G');
            $g[$h]['liczba']++;
            $ok = self::okBool($w['ok'] ?? null);
            if ($ok !== null) {
                $g[$h]['z_planem']++;
                if ($ok === false) {
                    $g[$h]['slabe']++;
                }
            }
            if (is_numeric($w['down_mbps'] ?? null)) {
                $g[$h]['down'][] = (float) $w['down_mbps'];
            }
            if (is_numeric($w['up_mbps'] ?? null)) {
                $g[$h]['up'][] = (float) $w['up_mbps'];
            }
            if (is_numeric($w['lat_idle_ms'] ?? null) && (is_numeric($w['lat_down_ms'] ?? null) || is_numeric($w['lat_up_ms'] ?? null))) {
                $idle = (float) $w['lat_idle_ms'];
                $pod  = max(is_numeric($w['lat_down_ms'] ?? null) ? (float) $w['lat_down_ms'] : $idle,
                    is_numeric($w['lat_up_ms'] ?? null) ? (float) $w['lat_up_ms'] : $idle);
                $g[$h]['wzrost'][] = max(0.0, $pod - $idle);
            }
        }

        $wynik = [];
        foreach ($g as $h => $x) {
            $wynik[] = [
                'godzina'       => $h,
                'liczba'        => $x['liczba'],
                'z_planem'      => $x['z_planem'],
                'slabe'         => $x['slabe'],
                'pct_slabych'   => $x['z_planem'] > 0 ? round($x['slabe'] / $x['z_planem'] * 100, 1) : null,
                'med_down'      => self::mediana($x['down']),
                'med_up'        => self::mediana($x['up']),
                'med_wzrost_ms' => self::mediana($x['wzrost']),
            ];
        }

        return $wynik;
    }

    private static function mediana(array $liczby): ?float
    {
        $n = count($liczby);
        if ($n === 0) {
            return null;
        }
        sort($liczby);
        $srodek = intdiv($n, 2);
        if ($n % 2 === 1) {
            return (float) $liczby[$srodek];
        }

        return ((float) $liczby[$srodek - 1] + (float) $liczby[$srodek]) / 2.0;
    }
}
