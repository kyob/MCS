<?php

namespace App\Controllers;

use App\Libraries\Dashboard\EksportCsv;
use App\Libraries\DashboardFiltry;
use App\Libraries\Enrichment\SpeedtestSerwis;
use App\Libraries\Enrichment\SprawdzPomiarySerwis;
use App\Libraries\KolejkaDnia;
use App\Libraries\KontekstIp;
use App\Libraries\OpcjeMcs;
use App\Libraries\Siec\AsMatcher;
use App\Libraries\Siec\RevDns;
use App\Models\IncydentModel;
use App\Models\ObserwacjaModel;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Pager\Pager;

/**
 * Przegląd / korelacja indeksu mcs_incydenty — KPI, trendy, listy IP i skrótów.
 *
 * Gdy matchowanie AS jest włączone w ustawieniach, przegląd pokazuje wyłącznie IP z prefiksów AS.
 */
class Dashboard extends BaseController
{
    private const LISTA_NA_STRONE = 25;

    private const LISTA_MAX = 1000;

    public function index()
    {
        $wyczysc = $this->przekierujWyczysc('/');
        if ($wyczysc !== null) {
            return $wyczysc;
        }

        $ctx = $this->przygotujKontekst();
        $bladFiltrow = $this->bladFiltrow($ctx['filtry']);
        if ($bladFiltrow !== null) {
            return view('dashboard/index', $this->daneWidoku('dashboard', array_merge(
                $this->daneFiltrow($ctx, '/'),
                [
                    'blad'   => $bladFiltrow,
                    'kpi'    => $this->pusteKpi($ctx['filtry']['okno']),
                    'trendy' => $this->pusteTrendy($ctx['filtry']['okno']),
                ],
            )));
        }

        $filtry = $ctx['filtry'];
        $model  = model(IncydentModel::class);
        $trendy = model(ObserwacjaModel::class)->trendyDzienne(
            $filtry['okno'],
            $filtry['zrodlo'],
            $filtry['ip'],
            $filtry['kategoria'],
            $filtry['port'],
            $ctx['grupyCidr'],
        );

        return view('dashboard/index', $this->daneWidoku('dashboard', array_merge(
            $this->daneFiltrow($ctx, '/'),
            [
                'blad'   => null,
                'kpi'    => $model->kpiPrzegladu(
                    $filtry['okno'],
                    $filtry['zrodlo'],
                    $filtry['ip'],
                    $ctx['grupyCidr'],
                    $filtry['kategoria'],
                    $filtry['port'],
                ),
                'trendy' => $trendy,
            ],
        )));
    }

    public function problematyczneIp()
    {
        $wyczysc = $this->przekierujWyczysc('/dashboard/problematyczne-ip');
        if ($wyczysc !== null) {
            return $wyczysc;
        }

        $ctx = $this->przygotujKontekst();
        $bladFiltrow = $this->bladFiltrow($ctx['filtry']);
        if ($bladFiltrow !== null) {
            return view('dashboard/problematyczne_ip', $this->daneWidoku('problematyczne-ip', array_merge(
                $this->daneFiltrow($ctx, 'dashboard/problematyczne-ip'),
                $this->pustaStronaListy(),
                [
                    'blad'           => $bladFiltrow,
                    'revDnsWlaczone' => false,
                    'topIp'          => [],
                ],
            )));
        }

        $filtry = $ctx['filtry'];

        return view('dashboard/problematyczne_ip', $this->daneWidoku(
            'problematyczne-ip',
            $this->daneListyProblematycznych($ctx, $filtry, 'dashboard/problematyczne-ip'),
        ));
    }

    /**
     * Kolejka dnia — preset okno/min. waga z opcji (domyślnie 48h / high+); GET okno/waga są ignorowane.
     */
    public function kolejka()
    {
        $preset = (new KolejkaDnia())->filtryBazowe();
        $ctx    = $this->przygotujKontekst();
        $filtry = array_merge($ctx['filtry'], $preset, [
            'ipSurowy'   => '',
            'bladIp'     => false,
            'cidr'       => null,
            'cidrSurowy' => '',
            'bladCidr'   => false,
        ]);
        $ctx['filtry']       = $filtry;
        $ctx['queryEksport'] = $this->queryEksport($filtry);
        // CIDR z sesji jest celowo wyzerowany — przebuduj filtr AS, żeby wąski CIDR
        // z innych widoków nie zawężał kolejki dnia.
        $matcher            = new AsMatcher();
        $ctx['akceptujIp']  = $matcher->filtrAkceptujIp(null);
        $ctx['grupyCidr']   = $this->grupyCidr($matcher, null);

        return view('dashboard/kolejka', $this->daneWidoku(
            'kolejka',
            $this->daneListyProblematycznych($ctx, $filtry, 'dashboard/kolejka', ['trybKolejka' => true]),
        ));
    }

    public function incydenty()
    {
        $wyczysc = $this->przekierujWyczysc('/dashboard/incydenty');
        if ($wyczysc !== null) {
            return $wyczysc;
        }

        $ctx = $this->przygotujKontekst();
        $bladFiltrow = $this->bladFiltrow($ctx['filtry']);
        if ($bladFiltrow !== null) {
            return view('dashboard/incydenty', $this->daneWidoku('incydenty', array_merge(
                $this->daneFiltrow($ctx, 'dashboard/incydenty'),
                $this->pustaStronaListy(),
                [
                    'blad'     => $bladFiltrow,
                    'ostatnie' => [],
                ],
            )));
        }

        $filtry   = $ctx['filtry'];
        $ostatnie = model(IncydentModel::class)->ostatnieIncydenty(
            $filtry['okno'],
            $filtry['zrodlo'],
            $filtry['ip'],
            $filtry['minWaga'],
            self::LISTA_MAX,
            null,
            $filtry['kategoria'],
            $filtry['port'],
            $ctx['grupyCidr'],
        );
        $ostatnie = $this->dolaczNowe($ostatnie, 'podmiot');
        $strona   = $this->stronaListy($ostatnie, 'dashboard/incydenty');

        return view('dashboard/incydenty', $this->daneWidoku('incydenty', array_merge(
            $this->daneFiltrow($ctx, 'dashboard/incydenty'),
            [
                'blad'          => null,
                'ostatnie'      => $strona['wiersze'],
                'pager'         => $strona['pager'],
                'listaOd'       => $strona['od'],
                'listaDo'       => $strona['do'],
                'listaTotal'    => $strona['total'],
                'listaNaStrone' => self::LISTA_NA_STRONE,
            ],
        )));
    }

    /**
     * Eksport CSV ostatnich incydentów z aktualnymi filtrami (max 1000 wierszy).
     */
    public function incydentyEksportCsv()
    {
        $ctx     = $this->przygotujKontekst(false);
        $filtry  = $ctx['filtry'];
        $wiersze = model(IncydentModel::class)->ostatnieIncydenty(
            $filtry['okno'],
            $filtry['zrodlo'],
            $filtry['ip'],
            $filtry['minWaga'],
            1000,
            null,
            $filtry['kategoria'],
            $filtry['port'],
            $ctx['grupyCidr'],
        );

        $wierszCsv = static function (array $pola): string {
            $out = [];
            foreach ($pola as $p) {
                $p = str_replace(["\r", "\n"], ' ', (string) $p);
                // CSV injection: komórka zaczynająca się od = + - @ (lub tab/CR) to formuła w Excelu.
                if ($p !== '' && str_contains("=+-@\t", $p[0])) {
                    $p = "'" . $p;
                }
                $out[] = '"' . str_replace('"', '""', $p) . '"';
            }

            return implode(';', $out) . "\n";
        };

        $csv  = "\xEF\xBB\xBF"; // BOM dla Excela
        $csv .= $wierszCsv(['ostatnio_widziane', 'podmiot_typ', 'ip', 'waga', 'zrodlo', 'kategoria', 'port', 'protokol', 'tytul', 'payload']);
        foreach ($wiersze as $w) {
            $payload = $w['payload'] ?? null;
            $csv .= $wierszCsv([
                $w['ostatnio_widziane'] ?? '',
                $w['podmiot_typ'] ?? '',
                $w['podmiot'] ?? '',
                $w['waga'] ?? '',
                $w['zrodlo'] ?? '',
                $w['kategoria'] ?? '',
                $w['port'] ?? '',
                $w['protokol'] ?? '',
                $w['tytul'] ?? '',
                is_string($payload) ? $payload : (string) json_encode($payload),
            ]);
        }

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="incydenty-' . gmdate('Ymd-His') . '.csv"')
            ->setBody($csv);
    }

    /**
     * Agregaty Speedtest /24 — enrichment poza indeksem/badge.
     * Filtry: okno, progi Mb/s (wysycenie), CIDR contains, sort, tylko AS, wszystkie pomiary.
     */
    public function speedtest()
    {
        $this->zwolnijSesje();

        $filtry = SpeedtestSerwis::parsujFiltry($this->request->getGet() ?? []);
        $serwis = new SpeedtestSerwis();

        // Osobne try/catch per sekcja (issue #468): jedna padnięta sekcja nie może zerować pozostałych.
        $pustyKpi = [
            'okno_dni'          => $filtry['okno'],
            'liczba_testow'     => 0,
            'liczba_cidr'       => 0,
            'avg_download_kbps' => null,
            'p50_download_kbps' => null,
            'avg_upload_kbps'   => null,
            'p50_upload_kbps'   => null,
            'avg_latency_ms'    => null,
            'p50_latency_ms'    => null,
        ];
        $pusteAnomalie = [
            'liczba_powyzej'    => 0,
            'liczba_pasujacych' => 0,
            'top_testy'         => [],
            'cidr_peaki'        => [],
        ];

        $kpi      = $pustyKpi;
        $agregaty = [];
        $dzienne  = [];
        $anomalie = $pusteAnomalie;
        $blad     = [];
        foreach ([
            'KPI'          => fn () => $serwis->kpi($filtry['okno'], $filtry['cidr'], $filtry['tylko_as']),
            'agregaty /24' => fn () => $serwis->agregaty($filtry['okno'], $filtry['cidr'], $filtry['sort'], $filtry['tylko_as']),
            'trend dzienny' => fn () => $serwis->agregatyDzienne($filtry['okno'], $filtry['cidr'], $filtry['tylko_as']),
            'anomalie'     => fn () => $serwis->anomalie($filtry),
        ] as $nazwa => $wywolanie) {
            try {
                $wynik = $wywolanie();
                if ($nazwa === 'KPI') {
                    $kpi = is_array($wynik) ? $wynik : $pustyKpi;
                } elseif ($nazwa === 'agregaty /24') {
                    $agregaty = is_array($wynik) ? $wynik : [];
                } elseif ($nazwa === 'trend dzienny') {
                    $dzienne = is_array($wynik) ? $wynik : [];
                } else {
                    $anomalie = is_array($wynik) ? $wynik : $pusteAnomalie;
                }
            } catch (\Throwable) {
                $blad[] = $nazwa;
            }
        }
        $blad = $blad === [] ? null : 'Nie udało się pobrać sekcji: ' . implode(', ', $blad) . '.';

        return view('dashboard/speedtest', $this->daneWidoku('speedtest', [
            'filtry'         => $filtry,
            'pokazWyczysc'   => $filtry !== SpeedtestSerwis::parsujFiltry([]),
            'okno'           => $filtry['okno'],
            'blad'           => $blad,
            'kpi'            => $kpi,
            'agregaty'       => $agregaty,
            'dzienne'        => $dzienne,
            'anomalie'       => $anomalie,
        ]));
    }

    /**
     * Pomiary klientów z apki „Sprawdź łącze” — enrichment poza indeksem/badge.
     * Filtry: okno (7/30/90), fragment IP, tylko słabe (ok=false).
     */
    public function pomiary()
    {
        $this->zwolnijSesje();

        $filtry = SprawdzPomiarySerwis::parsujFiltry($this->request->getGet() ?? []);
        $serwis = new SprawdzPomiarySerwis();

        // Osobne try/catch per sekcja (jak speedtest): jedna padnięta sekcja nie zeruje pozostałych.
        $pustyKpi = [
            'okno_dni'         => $filtry['okno'],
            'liczba_pomiarow'  => 0,
            'liczba_ip'        => 0,
            'liczba_ok'        => 0,
            'liczba_slabe'     => 0,
            'liczba_bez_planu' => 0,
            'mediana_down'     => null,
            'mediana_up'       => null,
        ];

        $kpi           = $pustyKpi;
        $lista         = [];
        $wgPolaczenia  = [];
        $slabeKablem   = ['sieci' => [], 'prefiksy' => []];
        $trend         = [];
        $wgGodziny     = [];
        $alerty        = [];
        $blad          = [];
        foreach ([
            'alerty'                   => fn () => $serwis->aktywneAlerty(),
            'KPI'                      => fn () => $serwis->kpi($filtry),
            'lista'                    => fn () => $serwis->lista($filtry),
            'statystyki połączenia'     => fn () => $serwis->wgPolaczenia($filtry),
            'słabe kablem'             => fn () => $serwis->slabeKablem($filtry),
            'trend tygodniowy'         => fn () => $serwis->trendTygodniowy($filtry),
            'pora dnia'                => fn () => $serwis->wgGodziny($filtry),
        ] as $nazwa => $wywolanie) {
            try {
                $wynik = $wywolanie();
                if ($nazwa === 'alerty') {
                    $alerty = is_array($wynik) ? $wynik : [];
                } elseif ($nazwa === 'KPI') {
                    $kpi = is_array($wynik) ? $wynik : $pustyKpi;
                } elseif ($nazwa === 'lista') {
                    $lista = is_array($wynik) ? $wynik : [];
                } elseif ($nazwa === 'statystyki połączenia') {
                    $wgPolaczenia = is_array($wynik) ? $wynik : [];
                } elseif ($nazwa === 'słabe kablem') {
                    $slabeKablem = is_array($wynik) ? $wynik : ['sieci' => [], 'prefiksy' => []];
                } elseif ($nazwa === 'pora dnia') {
                    $wgGodziny = is_array($wynik) ? $wynik : [];
                } else {
                    $trend = is_array($wynik) ? $wynik : [];
                }
            } catch (\Throwable) {
                $blad[] = $nazwa;
            }
        }
        $blad = $blad === [] ? null : 'Nie udało się pobrać sekcji: ' . implode(', ', $blad) . '.';

        return view('dashboard/pomiary', $this->daneWidoku('pomiary', [
            'filtry'         => $filtry,
            'pokazWyczysc'   => $filtry !== SprawdzPomiarySerwis::parsujFiltry([]),
            'blad'           => $blad,
            'kpi'            => $kpi,
            'lista'          => $lista,
            'wgPolaczenia'   => $wgPolaczenia,
            'slabeKablem'    => $slabeKablem,
            'trend'          => $trend,
            'wgGodziny'      => $wgGodziny,
            'alerty'         => $alerty,
            'raportUrl'      => $serwis->getRaportUrl(),
            'progAlertKlient' => OpcjeMcs::int('mcs.sprawdzPomiary.alertProgKlient'),
            'progAlertSiec'   => OpcjeMcs::int('mcs.sprawdzPomiary.alertProgSiec'),
        ]));
    }

    /**
     * Zbiorczy widok DNSBL — IP z AS aktualnie na listach spam.
     */
    public function dnsbl()
    {
        $this->zwolnijSesje();

        $lista = trim((string) ($this->request->getGet('lista') ?? ''));
        $cidr  = trim((string) ($this->request->getGet('cidr') ?? ''));

        $matcher    = new AsMatcher();
        $akceptujIp = $matcher->filtrAkceptujIp($cidr !== '' ? $cidr : null);

        $model = model(\App\Models\EnrichmentDnsblModel::class);
        $lms   = model(\App\Models\EnrichmentLmsModel::class);

        $wiersze = [];
        $blad    = null;
        try {
            $raw = $model->listedAktualne($akceptujIp, $lista !== '' ? $lista : null, 500);
            // zbiorczy lookup LMS (issue #445): jedno WHERE ip IN (…) zamiast N zapytań per IP
            $ipsLms = [];
            foreach ($raw as $row) {
                $ip = (string) ($row['ip'] ?? '');
                if ($ip !== '') {
                    $ipsLms[] = $ip;
                }
            }
            $lmsMapa = $lms->znajdzWiele($ipsLms);
            foreach ($raw as $row) {
                $ip   = (string) ($row['ip'] ?? '');
                $listy = $row['listy_json'] ?? [];
                if (is_string($listy)) {
                    $decoded = json_decode($listy, true);
                    $listy   = is_array($decoded) ? $decoded : [];
                }
                if (! is_array($listy)) {
                    $listy = [];
                }
                $hit = [];
                foreach ($listy as $id => $info) {
                    if (is_array($info) && ! empty($info['listed'])) {
                        $hit[] = (string) $id;
                    }
                }
                $lmsRow = $ip !== '' ? ($lmsMapa[$ip] ?? null) : null;
                $wiersze[] = [
                    'ip'           => $ip,
                    'listy'        => $hit,
                    'checked_at'   => $row['checked_at'] ?? null,
                    'zakres_skanu' => $row['zakres_skanu'] ?? null,
                    'abonent'      => is_array($lmsRow) ? (string) ($lmsRow['abonent'] ?? '') : '',
                    'komputer'     => is_array($lmsRow) ? (string) ($lmsRow['komputer'] ?? '') : '',
                ];
            }
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać cache DNSBL (czy migracje są uruchomione?).';
            $wiersze = [];
        }

        $kpiListy = [];
        foreach ($wiersze as $w) {
            foreach ($w['listy'] as $l) {
                $kpiListy[$l] = true;
            }
        }
        $kpi = [
            'listed'     => count($wiersze),
            'listy_uniq' => count($kpiListy),
        ];

        return view('dashboard/dnsbl', $this->daneWidoku('dnsbl', [
            'blad'         => $blad,
            'kpi'          => $kpi,
            'wiersze'      => $wiersze,
            'lista'        => $lista,
            'cidr'         => $cidr,
            'pokazWyczysc' => $lista !== '' || $cidr !== '',
            'skaner'       => $this->daneSkanera(),
        ]));
    }

    /**
     * Skaner DNSBL (plugin dnsbl, E2): wybrany skan, strefy, szczegóły per IP.
     *
     * @return array<string, mixed>
     */
    private function daneSkanera(): array
    {
        $filtr = (string) ($this->request->getGet('f') ?? 'listed');
        if (! in_array($filtr, \App\Libraries\Dnsbl\SkanyWidok::FILTRY, true)) {
            $filtr = 'listed';
        }
        $strona = max(1, (int) ($this->request->getGet('strona') ?? 1));
        $out    = ['blad' => null, 'skan' => null, 'strefy' => [], 'szczegoly' => null, 'ostatnie' => [], 'filtr' => $filtr, 'strona' => $strona, 'naStrone' => 50, 'prefiksy' => [], 'trend' => []];

        try {
            $w = new \App\Libraries\Dnsbl\SkanyWidok();
            $w->oznaczPorzucone();
            $out['prefiksy'] = \App\Libraries\Dnsbl\Skaner::prefiksyAs();
            $out['ostatnie'] = $w->ostatnie(10);
            $out['trend']    = $w->trend($out['prefiksy'], 30);
            $id              = (int) ($this->request->getGet('skan') ?? 0);
            $skan            = $id > 0 ? $w->skan($id) : ($out['ostatnie'][0] ?? null);
            if (is_array($skan)) {
                $out['skan'] = $skan;
                if ($skan['status'] === 'zakonczony') {
                    $out['strefy']    = $w->strefySkanu($skan);
                    $out['szczegoly'] = $w->szczegoly($skan, $filtr, $strona, $out['naStrone']);
                }
            }
        } catch (\Throwable $e) {
            $out['blad'] = 'Nie udało się odczytać skanów DNSBL (czy migracja CreateMcsDnsblSkaner jest uruchomiona?).';
        }

        return $out;
    }

    /**
     * POST dashboard/dnsbl/skan — zleca skan IP/CIDR w tle (cache TTL, blokada ponownego skanu).
     */
    public function dnsblSkan()
    {
        $wejscie = trim((string) ($this->request->getPost('zakres') ?? ''));
        $force   = (string) ($this->request->getPost('force') ?? '') === '1';
        $wroc    = site_url('dashboard/dnsbl');

        try {
            $prefiksy = \App\Libraries\Dnsbl\Skaner::prefiksyAs();
            $wal      = \App\Libraries\Dnsbl\ZakresSkanu::waliduj($wejscie, $prefiksy);
            if (! $wal['ok']) {
                return redirect()->to($wroc)->with('blad', $wal['blad'])->withInput();
            }
            $zakres = implode(',', $wal['cidry']);
            $limity = new \App\Libraries\Dnsbl\LimitySkanuWww();
            $bladIp = $limity->bladLiczbyIp(count(\App\Libraries\Dnsbl\ZakresSkanu::adresy($wal['cidry'])));
            if ($bladIp !== '') {
                return redirect()->to($wroc)->with('blad', $bladIp)->withInput();
            }
            $u      = \App\Libraries\Dnsbl\Skaner::ustawienia();
            $w      = new \App\Libraries\Dnsbl\SkanyWidok();
            $w->oznaczPorzucone();

            if (! $force) {
                $cache = $w->zCache($zakres, $u['cache_ttl']);
                if ($cache !== null) {
                    return redirect()->to($wroc . '?skan=' . $cache['id'])
                        ->with('komunikat', 'Wynik skanu #' . $cache['id'] . ' z ' . \App\Libraries\CzasUi::pokaz($cache['koniec_at']) . '.');
                }
            }

            // Sprawdzenia + INSERT pod flock: dwa równoległe POST nie uruchomią dwóch skanów.
            $email = (string) session()->get('mcs_user_email');
            $wynik = $limity->wSekcjiKrytycznej(static function () use ($w, $limity, $zakres, $u, $wal, $email, $wroc) {
                $trwa = $w->trwajacy();
                if ($trwa !== null) {
                    return redirect()->to($wroc . '?skan=' . $trwa['id'])
                        ->with('blad', 'Trwa inny skan (#' . $trwa['id'] . '). Poczekaj na jego koniec.');
                }

                $bladDoby = $limity->bladLimituDoby();
                if ($bladDoby !== '') {
                    return redirect()->to($wroc)->with('blad', $bladDoby);
                }

                $blokada = $w->blokadaS($zakres, $u['blokada_min']);
                if ($blokada > 0) {
                    return redirect()->to($wroc)
                        ->with('blad', 'Ten zakres skanowano niedawno. Ponowny skan za ' . (int) ceil($blokada / 60) . ' min.');
                }

                return (new \App\Libraries\Dnsbl\Skaner())->utworzSkan($wal['cidry'], null, \App\Libraries\Dnsbl\LimitySkanuWww::TRYB_WWW, $email);
            });
            if (! is_int($wynik)) {
                return $wynik;
            }
            $id = $wynik;
            $this->uruchomWTle($id);
        } catch (\Throwable $e) {
            log_message('error', 'dnsbl skan: ' . $e->getMessage());

            return redirect()->to($wroc)->with('blad', 'Nie udało się zlecić skanu DNSBL.');
        }

        return redirect()->to($wroc . '?skan=' . $id)->with('komunikat', 'Zlecono skan #' . $id . ' (' . $zakres . ').');
    }

    /**
     * GET dashboard/dnsbl/status/{id} — JSON dla pollingu co 2 s.
     * Read-only: tylko SELECT — oznaczPorzucone() wykonują render widoku
     * (daneSkanera/dnsblSkan) oraz cron (HarmonogramSkanera::krok).
     */
    public function dnsblStatus(int $id)
    {
        try {
            $w = new \App\Libraries\Dnsbl\SkanyWidok();
            $s = $w->skan($id);
        } catch (\Throwable) {
            $s = null;
        }
        if ($s === null) {
            return $this->response->setStatusCode(404)->setJSON(['ok' => false]);
        }

        return $this->response->setJSON([
            'ok'               => true,
            'id'               => $s['id'],
            'status'           => $s['status'],
            'zapytan_plan'     => (int) $s['zapytan_plan'],
            'zapytan_wykonano' => (int) $s['zapytan_wykonano'],
            'komunikat'        => (string) ($s['komunikat'] ?? ''),
        ]);
    }

    private function uruchomWTle(int $id): void
    {
        \App\Libraries\Dnsbl\Skaner::uruchomWTle($id);
    }

    /**
     * GET dashboard/dnsbl/skan/{id}/csv — wyniki skanu (listed + błędy).
     */
    public function dnsblSkanCsv(int $id)
    {
        $this->zwolnijSesje(false);

        try {
            $w    = new \App\Libraries\Dnsbl\SkanyWidok();
            $skan = $w->skan($id);
            if ($skan === null) {
                return $this->response->setStatusCode(404)->setBody('Brak skanu.');
            }
            $csv = \App\Libraries\Dnsbl\SkanyWidok::csv($w->wynikiCsv($id));
        } catch (\Throwable $e) {
            log_message('error', 'dnsbl csv: ' . $e->getMessage());
            $this->otworzSesje();

            return redirect()->to(site_url('dashboard/dnsbl'))->with('blad', 'Nie udało się przygotować CSV skanu.');
        }

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="mcs-dnsbl-skan-' . $id . '.csv"')
            ->setBody($csv);
    }

    /**
     * Spamhaus DROP — stan dopasowania prefiksów AS, pliki, trafienia, historia.
     */
    public function spamhaus()
    {
        $this->zwolnijSesje();

        $blad = null;
        try {
            $d = (new \McsPluginy\spamhaus\Widok())->dane();
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać danych Spamhaus DROP (czy migracje są uruchomione?).';
            $d    = [];
        }

        return view('dashboard/spamhaus', $this->daneWidoku('spamhaus', ['blad' => $blad, 'd' => $d]));
    }

    public function genieacs()
    {
        $this->zwolnijSesje();

        $blad = null;
        $trafienia = [];
        $topModele = [];
        $stan = null;
        try {
            $db = db_connect();
            $trafienia = $db->table('mcs_genieacs_cve_trafienia t')
                ->select('t.external_ip, t.device_id, u.producent, t.model, t.firmware, t.cve, t.kev, t.epss_score')
                ->join('mcs_genieacs_cve_urzadzenia u', 'u.device_id = t.device_id', 'left')
                ->where('t.aktywne', true)
                ->orderBy('t.kev', 'DESC')
                ->orderBy('t.epss_score', 'DESC')
                ->limit(200)
                ->get()->getResultArray();
            $topModele = $db->table('mcs_genieacs_cve_trafienia t')
                ->select('u.producent, t.model, count(*) AS liczba, count(*) FILTER (WHERE t.kev) AS kev')
                ->join('mcs_genieacs_cve_urzadzenia u', 'u.device_id = t.device_id', 'left')
                ->where('t.aktywne', true)
                ->groupBy('u.producent, t.model')
                ->orderBy('liczba', 'DESC')
                ->limit(10)
                ->get()->getResultArray();
            $stan = $db->table('mcs_genieacs_cve_stan')->where('id', 1)->get()->getRowArray() ?: null;
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać danych GenieACS CVE (czy migracje są uruchomione?).';
        }

        return view('dashboard/genieacs', $this->daneWidoku('genieacs', [
            'blad'       => $blad,
            'trafienia'  => $trafienia,
            'topModele'  => $topModele,
            'stan'       => $stan,
        ]));
    }

    public function ioda()
    {
        $this->zwolnijSesje();

        $blad    = null;
        $alerty  = [];
        $stan    = null;
        $historia = [];
        try {
            $db = db_connect();
            $alerty = $db->table('mcs_ioda_alerty')
                ->orderBy('aktywne', 'DESC')
                ->orderBy('event_from', 'DESC')
                ->limit(200)
                ->get()->getResultArray();
            $stan = $db->table('mcs_ioda_stan')->where('id', 1)->get()->getRowArray() ?: null;
            $historia = $db->table('mcs_ioda_historia')
                ->orderBy('started_at', 'DESC')
                ->limit(50)
                ->get()->getResultArray();
            $encje = (new \McsPluginy\ioda\Serwis($db))->encje();
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać danych IODA (czy migracje są uruchomione?).';
            $encje = [];
        }

        return view('dashboard/ioda', $this->daneWidoku('ioda', [
            'blad'     => $blad,
            'alerty'   => $alerty,
            'stan'     => $stan,
            'historia' => $historia,
            'encje'    => $encje,
        ]));
    }

    public function rpki()
    {
        $this->zwolnijSesje();

        $blad = null;
        $prefiksy = [];
        $stan = null;
        $historia = [];
        try {
            $db = db_connect();
            $prefiksy = $db->table('mcs_rpki_prefiksy')
                ->orderBy('problem', 'DESC')
                ->orderBy('prefix')
                ->get()->getResultArray();
            $stan = $db->table('mcs_rpki_stan')->where('id', 1)->get()->getRowArray() ?: null;
            $historia = $db->table('mcs_rpki_historia')
                ->orderBy('started_at', 'DESC')
                ->limit(50)
                ->get()->getResultArray();
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać danych RPKI (czy migracje są uruchomione?).';
        }

        return view('dashboard/rpki', $this->daneWidoku('rpki', [
            'blad'      => $blad,
            'prefiksy'  => $prefiksy,
            'stan'      => $stan,
            'historia'  => $historia,
        ]));
    }

    public function ptr()
    {
        $this->zwolnijSesje();

        $blad = null;
        $ipy = [];
        $grupy = [];
        $wybranyPrefiks = null;
        $stan = null;
        $historia = [];
        try {
            $db = db_connect();
            $ipy = $db->table('mcs_ptr_ip')
                ->orderBy("CASE status WHEN 'mismatch' THEN 0 WHEN 'brak_ptr' THEN 1 WHEN 'ok' THEN 2 WHEN 'bez_forward' THEN 3 ELSE 4 END")
                ->orderBy('ip')
                ->get()->getResultArray();
            $stan = $db->table('mcs_ptr_stan')->where('id', 1)->get()->getRowArray() ?: null;
            $historia = $db->table('mcs_ptr_historia')
                ->orderBy('started_at', 'DESC')
                ->limit(50)
                ->get()->getResultArray();

            // Grupowanie po /24 (dla IPv6 pojedynczy adres), żeby strona nie renderowała tysięcy wierszy.
            $wybranyPrefiks = trim((string) ($this->request->getGet('prefiks') ?? ''));
            if ($wybranyPrefiks !== '' && ! preg_match('/^(\d{1,3}\.){3}\d{1,3}\/24$/', $wybranyPrefiks)) {
                $wybranyPrefiks = '';
            }
            foreach ($ipy as $r) {
                $ip = (string) ($r['ip'] ?? '');
                $klucz = str_contains($ip, ':')
                    ? $ip
                    : implode('.', array_slice(explode('.', $ip), 0, 3)) . '.0/24';
                if (! isset($grupy[$klucz])) {
                    $grupy[$klucz] = [
                        'prefiks' => $klucz,
                        'razem' => 0,
                        'problemy' => 0,
                        'najgorszy' => 'ok',
                        'sprawdzone_at' => '',
                    ];
                }
                $grupy[$klucz]['razem']++;
                $st = (string) ($r['status'] ?? '');
                if ($st === 'mismatch' || $st === 'brak_ptr') {
                    $grupy[$klucz]['problemy']++;
                }
                $ranga = ['mismatch' => 0, 'brak_ptr' => 1, 'ok' => 2, 'bez_forward' => 3, 'pominiety' => 4][$st] ?? 5;
                $rangaG = ['mismatch' => 0, 'brak_ptr' => 1, 'ok' => 2, 'bez_forward' => 3, 'pominiety' => 4][$grupy[$klucz]['najgorszy']] ?? 5;
                if ($ranga < $rangaG) {
                    $grupy[$klucz]['najgorszy'] = $st !== '' ? $st : 'ok';
                }
                $grupy[$klucz]['sprawdzone_at'] = max($grupy[$klucz]['sprawdzone_at'], (string) ($r['sprawdzone_at'] ?? ''));
            }
            $grupy = array_values($grupy);
            usort($grupy, static function (array $a, array $b): int {
                if ($a['problemy'] !== $b['problemy']) {
                    return $b['problemy'] <=> $a['problemy'];
                }

                return strcmp($a['prefiks'], $b['prefiks']);
            });
            if ($wybranyPrefiks !== '') {
                $ipy = array_values(array_filter($ipy, static function (array $r) use ($wybranyPrefiks): bool {
                    $ip = (string) ($r['ip'] ?? '');
                    if (str_contains($ip, ':')) {
                        return $ip === $wybranyPrefiks;
                    }
                    $klucz = implode('.', array_slice(explode('.', $ip), 0, 3)) . '.0/24';

                    return $klucz === $wybranyPrefiks;
                }));
            }
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać danych PTR (czy migracje są uruchomione?).';
        }

        return view('dashboard/ptr', $this->daneWidoku('ptr_check', [
            'blad'      => $blad,
            'ipy'       => $ipy,
            'grupy'     => $grupy,
            'wybranyPrefiks' => $wybranyPrefiks,
            'stan'      => $stan,
            'historia'  => $historia,
        ]));
    }

    /**
     * POST: odświeżenie pojedynczego rekordu PTR (przycisk przy wierszu na /dashboard/ptr).
     */
    public function ptrOdswiez(string $ip)
    {
        $ip = trim(rawurldecode($ip));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return redirect()->to(site_url('dashboard/ptr'))->with('blad', 'Niepoprawny adres IP: ' . $ip);
        }
        $prefiks = trim((string) ($this->request->getPost('prefiks') ?? ''));
        $powrot = site_url('dashboard/ptr') . ($prefiks !== '' ? '?prefiks=' . rawurlencode($prefiks) : '');
        // Zapytania DNS potrafią trwać; sesję otwieramy ponownie tylko na komunikat.
        $this->zwolnijSesje(false);
        try {
            $serwis = new \McsPluginy\ptr_check\Serwis();
            $w = $serwis->odswiezJeden($ip);
            $this->otworzSesje();
            $msg = 'Odświeżono ' . $ip . ' — status: ' . $w['status']
                . ($w['problem_opis'] !== '' ? ' (' . $w['problem_opis'] . ')' : '');

            return redirect()->to($powrot)->with('komunikat', $msg);
        } catch (\Throwable $e) {
            $this->otworzSesje();

            return redirect()->to($powrot)
                ->with('blad', 'Nie udało się odświeżyć ' . $ip . ': ' . $e->getMessage());
        }
    }

    public function ripeAudit()
    {
        $this->zwolnijSesje();

        $blad = null;
        $obiekty = [];
        $stan = null;
        $historia = [];
        try {
            $db = db_connect();
            $stan = $db->table('mcs_ripe_audit_stan')->where('id', 1)->get()->getRowArray() ?: null;
            $asn  = (int) ($stan['asn'] ?? 0);
            $obiekty = $db->table('mcs_ripe_audit_obiekty')
                ->where('asn', $asn > 0 ? $asn : 0)
                ->orderBy('problem', 'DESC')
                ->orderBy('typ')->orderBy('klucz')
                ->get()->getResultArray();
            $historia = $db->table('mcs_ripe_audit_historia')
                ->orderBy('started_at', 'DESC')
                ->limit(50)
                ->get()->getResultArray();
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać danych RIPE audyt (czy migracje są uruchomione?).';
        }

        return view('dashboard/ripe_audit', $this->daneWidoku('ripe_audit', [
            'blad'      => $blad,
            'obiekty'   => $obiekty,
            'stan'      => $stan,
            'historia'  => $historia,
        ]));
    }

    public function siecSkan()
    {
        $this->zwolnijSesje();

        $blad = null;
        $wyniki = [];
        $stan = null;
        $historia = [];
        try {
            $db = db_connect();
            $wyniki = $db->table('mcs_siec_skan_wyniki')
                ->where('otwarta', true)
                ->orderBy('usluga')->orderBy('ip')
                ->get()->getResultArray();
            $stan = $db->table('mcs_siec_skan_stan')->where('id', 1)->get()->getRowArray() ?: null;
            $historia = $db->table('mcs_siec_skan_historia')
                ->orderBy('started_at', 'DESC')
                ->limit(50)
                ->get()->getResultArray();
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać danych skanu sieci (czy migracje są uruchomione?).';
        }

        return view('dashboard/siec_skan', $this->daneWidoku('siec_skan', [
            'blad'      => $blad,
            'wyniki'    => $wyniki,
            'stan'      => $stan,
            'historia'  => $historia,
        ]));
    }

    public function shadowserverApi()
    {
        $this->zwolnijSesje();

        $blad = null;
        $wiersze = [];
        $stan = null;
        $historia = [];
        try {
            $db = db_connect();
            $wiersze = $db->table('mcs_shadowserver_api_wiersze')
                ->orderBy('pierwszy_raz', 'DESC')
                ->limit(500)
                ->get()->getResultArray();
            $stan = $db->table('mcs_shadowserver_api_stan')->where('id', 1)->get()->getRowArray() ?: null;
            $historia = $db->table('mcs_shadowserver_api_historia')
                ->orderBy('started_at', 'DESC')
                ->limit(50)
                ->get()->getResultArray();
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać danych Shadowserver API (czy migracje są uruchomione?).';
        }

        return view('dashboard/shadowserver_api', $this->daneWidoku('shadowserver_api', [
            'blad'      => $blad,
            'wiersze'   => $wiersze,
            'stan'      => $stan,
            'historia'  => $historia,
        ]));
    }

    public function threatfox()
    {
        $this->zwolnijSesje();

        $blad = null;
        try {
            $d = (new \McsPluginy\threatfox\Widok())->dane();
        } catch (\Throwable $e) {
            $blad = 'Nie udało się odczytać danych ThreatFox (czy migracje są uruchomione?).';
            $d    = [];
        }

        return view('dashboard/threatfox', $this->daneWidoku('threatfox', ['blad' => $blad, 'd' => $d]));
    }

    /**
     * CSV ranking problematycznych IP — te same filtry co lista.
     * Logika eksportu (filtry, agregacja, CSV) w App\Libraries\Dashboard\EksportCsv (issue #464).
     */
    public function eksportCsv()
    {
        $get     = $this->request->getGet();
        $eksport = new EksportCsv();
        $filtry  = $eksport->filtry(is_array($get) ? $get : []);

        $bladFiltrow = $eksport->bladFiltrow($filtry);
        if ($bladFiltrow !== null) {
            return redirect()->to('/dashboard/problematyczne-ip')->with('blad', $bladFiltrow);
        }

        $this->zwolnijSesje(false);
        $csv = $eksport->csv($eksport->wiersze($filtry));
        if ($csv === null) {
            $this->otworzSesje();

            return redirect()->to('/dashboard/problematyczne-ip')->with('blad', 'Nie udało się przygotować eksportu CSV.');
        }

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $eksport->nazwaPliku() . '"')
            ->setBody($csv);
    }

    /**
     * @param list<array<string, mixed>> $wiersze
     *
     * @return list<array<string, mixed>>
     */
    /**
     * Lista problematycznych IP + kontekst/revDNS/paginacja — wspólna dla problematyczne-ip i kolejki.
     *
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $filtry
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function daneListyProblematycznych(array $ctx, array $filtry, string $sciezka, array $extra = []): array
    {
        $topIp = model(IncydentModel::class)->topProblematyczneIp(
            $filtry['okno'],
            $filtry['zrodlo'],
            $filtry['ip'],
            $filtry['minWaga'],
            $filtry['minZrodel'],
            self::LISTA_MAX,
            $ctx['grupyCidr'],
            $filtry['kategoria'],
            $filtry['port'],
        );
        $topIp  = $this->dolaczNowe($topIp);
        $tylkoNowe = $this->request->getGet('nowe') === '1';
        if ($tylkoNowe) {
            $topIp = array_values(array_filter($topIp, static fn (array $w): bool => ! empty($w['nowe'])));
        }
        $topIp  = $this->dolaczKontekstIp($topIp);
        $topIp  = $this->dolaczRevDns($topIp);
        $strona = $this->stronaListy($topIp, $sciezka);

        return array_merge(
            $this->daneFiltrow($ctx, $sciezka),
            [
                'blad'           => null,
                'revDnsWlaczone' => (new RevDns())->jestWlaczone(),
                'tylkoNowe'      => $tylkoNowe,
                'noweDni'        => OpcjeMcs::int('mcs.nowe.dni'),
                'topIp'          => $strona['wiersze'],
                'pager'          => $strona['pager'],
                'listaOd'        => $strona['od'],
                'listaDo'        => $strona['do'],
                'listaTotal'     => $strona['total'],
                'listaNaStrone'  => self::LISTA_NA_STRONE,
            ],
            $extra,
        );
    }

    /**
     * Ustawia `nowe` = IP pierwszy raz w MCS w ostatnich mcs.nowe.dni dniach.
     *
     * @param list<array<string, mixed>> $wiersze
     * @param string                     $poleIp  klucz z adresem IP w wierszu
     *
     * @return list<array<string, mixed>>
     */
    private function dolaczNowe(array $wiersze, string $poleIp = 'ip'): array
    {
        $ips = [];
        foreach ($wiersze as $w) {
            $ips[] = (string) ($w[$poleIp] ?? '');
        }
        $nowe = model(IncydentModel::class)->ipNowe($ips, OpcjeMcs::int('mcs.nowe.dni'));
        foreach ($wiersze as &$w) {
            $w['nowe'] = isset($nowe[(string) ($w[$poleIp] ?? '')]);
        }
        unset($w);

        return $wiersze;
    }

    private function dolaczKontekstIp(array $wiersze): array
    {
        $kontekst = new KontekstIp();
        foreach ($wiersze as &$w) {
            $w['kontekst'] = $kontekst->zbuduj($w);
        }
        unset($w);

        return $wiersze;
    }

    /**
     * Reverse DNS tylko z cache (bez cold DNS dla całej listy).
     *
     * @param list<array<string, mixed>> $wiersze
     *
     * @return list<array<string, mixed>>
     */
    private function dolaczRevDns(array $wiersze): array
    {
        $rev  = new RevDns();
        $ips  = [];
        foreach ($wiersze as $w) {
            $ip = (string) ($w['ip'] ?? '');
            if ($ip !== '') {
                $ips[] = $ip;
            }
        }
        $mapa = $rev->mapaZCache($ips);
        foreach ($wiersze as &$w) {
            $ip = (string) ($w['ip'] ?? '');
            $w['rev_dns'] = $mapa[$ip] ?? null;
        }
        unset($w);

        return $wiersze;
    }

    /**
     * Szybkie przejście z nawigacji: /szukaj?ip=…
     */
    public function szukaj()
    {
        $ip = trim((string) $this->request->getGet('ip'));
        if ($ip === '' || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            return redirect()->to('/')->with('blad', 'Podaj prawidłowy adres IP.');
        }

        return redirect()->to('/ip/' . rawurlencode($ip));
    }

    private function przekierujWyczysc(string $sciezka): ?RedirectResponse
    {
        if ((string) $this->request->getGet('wyczysc') === '1') {
            (new DashboardFiltry())->rozstrzygnij(['wyczysc' => '1']);

            return redirect()->to($sciezka);
        }

        return null;
    }

    /**
     * @return array{
     *   filtry: array{
     *     okno: int,
     *     zrodlo: ?string,
     *     ip: ?string,
     *     ipSurowy: string,
     *     minWaga: ?string,
     *     minZrodel: int,
     *     kategoria: ?string,
     *     port: ?int,
     *     bladIp: bool,
     *     cidr: ?string,
     *     cidrSurowy: string,
     *     bladCidr: bool
     *   },
     *   asMatchWlaczone: bool,
     *   akceptujIp: (callable(string): bool)|null,
     *   grupyCidr: list<list<string>>,
     *   zrodla: list<string>,
     *   kategorie: list<string>,
     *   podsieciAs: list<string>,
     *   queryEksport: string
     * }
     */
    private function przygotujKontekst(bool $strona = true): array
    {
        $filtry = $this->parsujFiltry();
        // Ostatni zapis do sesji to filtry wyżej; dalej tylko ciężki SQL i odczyty.
        $this->zwolnijSesje($strona);

        $matcher         = new AsMatcher();
        $asMatchWlaczone = $matcher->jestWlaczone();
        $cidr            = ! empty($filtry['bladCidr']) ? null : ($filtry['cidr'] ?? null);
        $akceptujIp      = $matcher->filtrAkceptujIp(is_string($cidr) ? $cidr : null);
        $grupyCidr       = $this->grupyCidr($matcher, is_string($cidr) ? $cidr : null);
        $model           = model(IncydentModel::class);

        return [
            'filtry'          => $filtry,
            'asMatchWlaczone' => $asMatchWlaczone,
            'akceptujIp'      => $akceptujIp,
            'grupyCidr'       => $grupyCidr,
            'zrodla'          => $model->widoczneZrodla(),
            'kategorie'       => $model->widoczneKategorie(),
            'podsieciAs'      => $matcher->cidryIpv4(),
            'queryEksport'    => $this->queryEksport($filtry),
        ];
    }

    /**
     * Grupy CIDR dla filtra SQL agregacji (KPI/top/trendy): prefiksy AS (gdy włączone)
     * oraz opcjonalny CIDR z filtra — AND między grupami, OR w grupie (jak filtrAkceptujIp).
     *
     * @return list<list<string>>
     */
    private function grupyCidr(AsMatcher $matcher, ?string $cidr): array
    {
        $grupy = [];
        if ($matcher->jestWlaczone()) {
            $cidryAs = $matcher->cidry();
            if ($cidryAs !== []) {
                $grupy[] = $cidryAs;
            }
        }
        $cidr = $cidr !== null ? trim($cidr) : '';
        if ($cidr !== '') {
            $grupy[] = [$cidr];
        }

        return $grupy;
    }

    /**
     * @param array<string, mixed> $ctx
     *
     * @return array<string, mixed>
     */
    private function daneFiltrow(array $ctx, string $sciezka): array
    {
        $filtry       = $ctx['filtry'];
        $akcja        = site_url($sciezka);
        $podsieci     = is_array($ctx['podsieciAs'] ?? null) ? $ctx['podsieciAs'] : [];
        $filtryHelper = new DashboardFiltry();
        $formularz    = $filtryHelper->doFormularza($filtry, $podsieci);

        return [
            'okno'            => $filtry['okno'],
            'filtrZrodlo'     => $filtry['zrodlo'],
            'filtrIp'         => $filtry['bladIp'] ? $filtry['ipSurowy'] : $filtry['ip'],
            'filtrMinWaga'    => $filtry['minWaga'],
            'filtrMinZrodel'  => $filtry['minZrodel'],
            'filtrKategoria'  => $filtry['kategoria'],
            'filtrPort'       => $filtry['port'],
            'filtrPodsiec'    => $formularz['podsiec'],
            'filtrCidr'       => $formularz['cidrPole'],
            'filtrCidrEfekt'  => ! empty($filtry['bladCidr']) ? null : ($filtry['cidr'] ?? null),
            'podsieciAs'      => $podsieci,
            'asMatchWlaczone' => $ctx['asMatchWlaczone'],
            'zrodla'          => $ctx['zrodla'],
            'kategorie'       => $ctx['kategorie'],
            'queryEksport'    => $ctx['queryEksport'],
            'formAkcja'       => $akcja,
            'wyczyscHref'     => $akcja . '?wyczysc=1',
            'pokazWyczysc'    => $filtryHelper->czyAktywne($filtry),
        ];
    }

    /**
     * @param list<array<string, mixed>> $lista
     *
     * @return array{wiersze: list, pager: Pager, od: int, do: int, total: int}
     */
    private function stronaListy(array $lista, string $sciezka): array
    {
        $perPage  = self::LISTA_NA_STRONE;
        $total    = count($lista);
        $ostatnia = $total > 0 ? (int) ceil($total / $perPage) : 1;
        $page     = max(1, (int) $this->request->getGet('page'));
        if ($page > $ostatnia) {
            $page = $ostatnia;
        }
        $offset  = ($page - 1) * $perPage;
        $wiersze = array_slice($lista, $offset, $perPage);
        $pager   = service('pager');
        $pager->store('default', $page, $perPage, $total);
        $pager->setPath($sciezka);

        return [
            'wiersze' => $wiersze,
            'pager'   => $pager,
            'od'      => $total === 0 ? 0 : $offset + 1,
            'do'      => $offset + count($wiersze),
            'total'   => $total,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pustaStronaListy(): array
    {
        return [
            'pager'         => null,
            'listaOd'       => 0,
            'listaDo'       => 0,
            'listaTotal'    => 0,
            'listaNaStrone' => self::LISTA_NA_STRONE,
        ];
    }

    /**
     * @return array{
     *   okno: int,
     *   zrodlo: ?string,
     *   ip: ?string,
     *   ipSurowy: string,
     *   minWaga: ?string,
     *   minZrodel: int,
     *   kategoria: ?string,
     *   port: ?int,
     *   bladIp: bool,
     *   cidr: ?string,
     *   cidrSurowy: string,
     *   bladCidr: bool
     * }
     */
    private function parsujFiltry(?DashboardFiltry $lib = null): array
    {
        $get = $this->request->getGet();
        if (! is_array($get)) {
            $get = [];
        }

        return ($lib ?? new DashboardFiltry())->rozstrzygnij($get);
    }

    /**
     * @param array<string, mixed> $filtry
     */
    private function bladFiltrow(array $filtry, bool $eksport = false): ?string
    {
        $dopisek = $eksport ? ' eksportu' : '';
        if (! empty($filtry['bladIp'])) {
            return 'Nieprawidłowy adres IP w filtrze' . $dopisek . '.';
        }
        if (! empty($filtry['bladCidr'])) {
            return 'Nieprawidłowy CIDR w filtrze' . $dopisek . '.';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $filtry
     */
    private function queryEksport(array $filtry): string
    {
        return (new DashboardFiltry())->doQuery($filtry);
    }

    /**
     * @param array<string, mixed> $dane
     *
     * @return array<string, mixed>
     */
    private function daneWidoku(string $nav, array $dane): array
    {
        $title = match ($nav) {
            'problematyczne-ip' => 'Problematyczne IP — MCS',
            'kolejka'           => 'Kolejka dnia — MCS',
            'incydenty'         => 'Ostatnie incydenty — MCS',
            'speedtest'         => 'Speedtest — MCS',
            'pomiary'           => 'Pomiary klientów — MCS',
            'dnsbl'             => 'DNSBL AS — MCS',
            'spamhaus'          => 'Spamhaus DROP — MCS',
            'threatfox'         => 'ThreatFox IOC — MCS',
            'genieacs'          => 'GenieACS CVE — MCS',
            'ioda'              => 'IODA outage — MCS',
            'rpki'              => 'RPKI/ROA — MCS',
            'ptr_check'         => 'PTR/reverse DNS — MCS',
            'ripe_audit'        => 'RIPE audyt — MCS',
            'siec_skan'         => 'Skan usług sieci — MCS',
            'shadowserver_api'  => 'Shadowserver API — MCS',
            default             => 'Przegląd — MCS',
        };

        return array_merge([
            'title'      => $title,
            'navAktywny' => $nav,
            'email'      => (string) session()->get('mcs_user_email'),
            'rola'       => (string) session()->get('mcs_user_rola'),
            'flashBlad'  => session()->getFlashdata('blad'),
            'flashOk'    => session()->getFlashdata('komunikat'),
        ], $dane);
    }

    /**
     * @return array{
     *   okno_dni: int,
     *   liczba_incydentow: int,
     *   liczba_ip: int,
     *   ip_wielozrodlowe: int,
     *   critical_high: int,
     *   max_waga: ?string
     * }
     */
    private function pusteKpi(int $okno): array
    {
        return [
            'okno_dni'          => $okno,
            'liczba_incydentow' => 0,
            'liczba_ip'         => 0,
            'ip_wielozrodlowe'  => 0,
            'critical_high'     => 0,
            'max_waga'          => null,
        ];
    }

    /**
     * @return array{
     *   okno_dni: int,
     *   dni: list,
     *   zrodla_suma: array,
     *   max_incydenty: int,
     *   suma_incydentow: int
     * }
     */
    private function pusteTrendy(int $okno): array
    {
        return [
            'okno_dni'        => $okno,
            'dni'             => [],
            'zrodla_suma'     => [],
            'max_incydenty'   => 0,
            'suma_incydentow' => 0,
        ];
    }
}
