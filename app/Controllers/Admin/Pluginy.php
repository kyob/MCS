<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\DziennikAudytu;
use App\Libraries\OpcjeMcs;
use App\Libraries\PluginOpisPolaczenia;
use App\Libraries\PluginRegistry;
use App\Libraries\PobierzSerwis;
use App\Models\ImportModel;
use App\Models\PluginModel;
use App\Models\UstawieniaModel;

/**
 * Panel stanów wtyczek źródeł + „Pobierz teraz” + podgląd historii importów.
 * Chronione filtrami mcsAuth + mcsRola (admin i superadmin).
 */
class Pluginy extends BaseController
{
    private const HISTORIA_PODGLAD = 8;

    private const HISTORIA_NA_STRONE = 25;

    /**
     * Klucze wpisywane przyciskiem Klucz, nie w pliku .env.
     *
     * @var array<string, array{opcja: string, pole: string, nazwa: string, poZapisie: string}>
     */
    private const KLUCZE_PANELU = [
        'greynoise' => [
            'opcja'     => 'mcs.greynoise.apiKey',
            'pole'      => 'mcs_greynoise_key',
            'nazwa'     => 'GreyNoise',
            'poZapisie' => 'Na karcie IP użyj „Sprawdź GreyNoise”.',
        ],
        'urlhaus' => [
            'opcja'     => 'mcs.urlhaus.authKey',
            'pole'      => 'mcs_urlhaus_key',
            'nazwa'     => 'URLhaus',
            'poZapisie' => 'Włącz import i uruchom „Pobierz teraz”.',
        ],
        'threatfox' => [
            'opcja'     => 'mcs.threatfox.authKey',
            'pole'      => 'mcs_threatfox_key',
            'nazwa'     => 'ThreatFox',
            'poZapisie' => 'Uruchom „Pobierz teraz”.',
        ],
        'shadowserver_api' => [
            'opcja'       => 'mcs.shadowserver.apiKey',
            'pole'        => 'mcs_shadowserver_api_key',
            'opcjaSekret' => 'mcs.shadowserver.apiSecret',
            'poleSekret'  => 'mcs_shadowserver_api_secret',
            'nazwa'       => 'Shadowserver API',
            'poZapisie'   => 'Po zapisaniu klucza i sekretu użyj „Pobierz teraz”. Jeśli oba są też w .env, wartość z panelu ma pierwszeństwo.',
        ],
    ];

    public function index()
    {
        OpcjeMcs::ustawModel(model(UstawieniaModel::class));
        $sndsOdczyt = OpcjeMcs::odczyt('mcs.snds.key');

        return view('admin/pluginy/index', [
            'title'      => 'Wtyczki źródeł — MCS',
            'navAktywny' => 'pluginy',
            'pluginy'    => PluginOpisPolaczenia::dolaczDoWierszy(
                model(PluginModel::class)->wszystkie(),
                (new PluginRegistry())->zaladuj(),
            ),
            'importy'    => model(ImportModel::class)->ostatnie(self::HISTORIA_PODGLAD),
            'email'      => (string) session()->get('mcs_user_email'),
            'rola'       => (string) session()->get('mcs_user_rola'),
            'komunikat'  => session()->getFlashdata('komunikat'),
            'blad'       => session()->getFlashdata('blad'),
            'sndsKlucz'  => [
                'ustawiony' => $sndsOdczyt['wartosc'] !== '',
                'zrodlo'    => $sndsOdczyt['zrodlo'],
                'skrot'     => OpcjeMcs::skrotSekretu($sndsOdczyt['wartosc']),
            ],
            'kluczeZrodel' => [
                'greynoise' => $this->stanKlucza('mcs.greynoise.apiKey'),
                'shadowserver_api' => [
                    'klucz'  => $this->stanKlucza('mcs.shadowserver.apiKey'),
                    'sekret' => $this->stanKlucza('mcs.shadowserver.apiSecret'),
                ],
                'urlhaus'   => $this->stanKlucza('mcs.urlhaus.authKey'),
                'threatfox' => $this->stanKlucza('mcs.threatfox.authKey'),
            ],
            'genieacs' => [
                'baseUrl'  => OpcjeMcs::odczyt('mcs.genieacs.nbi'),
                'username' => OpcjeMcs::odczyt('mcs.genieacs.login'),
                'password' => $this->stanKlucza('mcs.genieacs.password'),
            ],
            'sprawdzPomiary' => [
                'url'       => OpcjeMcs::odczyt('mcs.sprawdzPomiary.url'),
                'raportUrl' => OpcjeMcs::odczyt('mcs.sprawdzPomiary.raportUrl'),
                'token'     => $this->stanKlucza('mcs.sprawdzPomiary.token'),
            ],
        ]);
    }

    /**
     * Pełna historia importów z paginacją i filtrami.
     */
    public function historiaImportow()
    {
        $zrodlo = trim((string) $this->request->getGet('zrodlo'));
        $status = trim((string) $this->request->getGet('status'));
        $q      = trim((string) $this->request->getGet('q'));
        $od     = trim((string) $this->request->getGet('od'));
        $do     = trim((string) $this->request->getGet('do'));

        $importModel = model(ImportModel::class);
        $zrodla      = $importModel->listaZrodel();
        $importy     = $importModel->szukaj(
            $zrodlo !== '' ? $zrodlo : null,
            $status !== '' ? $status : null,
            $q !== '' ? $q : null,
            $od !== '' ? $od : null,
            $do !== '' ? $do : null,
            self::HISTORIA_NA_STRONE,
        );

        return view('admin/pluginy/historia_importow', [
            'title'       => 'Historia importów — MCS',
            'navAktywny'  => 'pluginy',
            'importy'     => $importy,
            'pager'       => $importModel->pager,
            'zrodla'      => $zrodla,
            'filtrZrodlo' => $zrodlo,
            'filtrStatus' => $status,
            'filtrQ'      => $q,
            'filtrOd'     => $od,
            'filtrDo'     => $do,
            'pokazWyczysc' => $zrodlo !== '' || $status !== '' || $q !== '' || $od !== '' || $do !== '',
            'email'       => (string) session()->get('mcs_user_email'),
            'rola'        => (string) session()->get('mcs_user_rola'),
        ]);
    }

    public function zapisz()
    {
        $zrodlo = trim((string) $this->request->getPost('zrodlo'));
        $importWstrzymany = $this->request->getPost('import_wstrzymany') === '1';
        $ukrytyWUi        = $this->request->getPost('ukryty_w_ui') === '1';

        if ($zrodlo === '') {
            return redirect()->to('/admin/pluginy')->with('blad', 'Brak identyfikatora źródła.');
        }

        $ok = model(PluginModel::class)->ustawStany($zrodlo, $importWstrzymany, $ukrytyWUi);

        if (! $ok) {
            return redirect()->to('/admin/pluginy')->with(
                'blad',
                'Nie udało się zapisać stanów dla źródła: ' . $zrodlo,
            );
        }

        DziennikAudytu::zapisz('wtyczka stan zmieniony', [
            'zrodlo'            => $zrodlo,
            'import_wstrzymany' => $importWstrzymany,
            'ukryty_w_ui'       => $ukrytyWUi,
        ]);

        return redirect()->to('/admin/pluginy')->with(
            'komunikat',
            'Zapisano stany wtyczki: ' . $zrodlo,
        );
    }

    /**
     * Zapis UUID Automated Data Access SNDS (override w mcs_ustawienia).
     * Puste pole = usuń override (wraca mcs.snds.key z .env).
     */
    public function zapiszKluczSnds()
    {
        $klucz = trim((string) $this->request->getPost('mcs_snds_key'));
        $wynik = OpcjeMcs::zapisz(
            model(UstawieniaModel::class),
            ['mcs.snds.key' => $klucz],
        );

        if (! $wynik['ok']) {
            $blad = $wynik['bledy']['mcs.snds.key']
                ?? ($wynik['bledy']['_'] ?? 'Nie udało się zapisać klucza SNDS.');

            return redirect()->to('/admin/pluginy')->with('blad', $blad);
        }

        if ($klucz === '') {
            return redirect()->to('/admin/pluginy')->with(
                'komunikat',
                'Usunięto klucz SNDS z bazy — obowiązuje wartość z .env (jeśli jest). Uruchom „Pobierz teraz”, żeby sprawdzić import.',
            );
        }

        return redirect()->to('/admin/pluginy')->with(
            'komunikat',
            'Zapisano klucz SNDS. Uruchom „Pobierz teraz”, żeby sprawdzić import.',
        );
    }

    /**
     * Dane połączenia GenieACS NBI z panelu (baseUrl, username, password).
     * Puste pola usuwają override — wraca wartość z .env.
     */
    public function zapiszGenieacs()
    {
        $wartosci = [
            'mcs.genieacs.nbi'  => trim((string) $this->request->getPost('mcs_genieacs_nbi')),
            'mcs.genieacs.login' => trim((string) $this->request->getPost('mcs_genieacs_login')),
            'mcs.genieacs.password' => trim((string) $this->request->getPost('mcs_genieacs_password')),
        ];
        $wynik = OpcjeMcs::zapisz(model(UstawieniaModel::class), $wartosci);

        if (! $wynik['ok']) {
            $blad = $wynik['bledy']['_'] ?? 'Nie udało się zapisać danych GenieACS.';
            foreach ($wynik['bledy'] as $k => $b) {
                if ($k !== '_' && $b !== '') {
                    $blad = $b . ' (' . $k . ')';
                    break;
                }
            }

            return redirect()->to('/admin/pluginy')->with('blad', $blad);
        }

        return redirect()->to('/admin/pluginy')->with(
            'komunikat',
            'Zapisano dane połączenia GenieACS. Puste pole wraca do wartości z .env. Uruchom „Pobierz teraz”.',
        );
    }

    /**
     * Połączenie wtyczki Pomiary klientów: adres API, adres strony raportu, token.
     * Puste pole tokenu = bez zmian; checkbox usun_token usuwa token z panelu (wraca .env).
     */
    public function zapiszSprawdzPomiary()
    {
        $wartosci = [
            'mcs.sprawdzPomiary.url'       => trim((string) $this->request->getPost('mcs_sprawdz_pomiary_url')),
            'mcs.sprawdzPomiary.raportUrl' => trim((string) $this->request->getPost('mcs_sprawdz_pomiary_raport_url')),
        ];
        $token = trim((string) $this->request->getPost('mcs_sprawdz_pomiary_token'));
        if ((string) $this->request->getPost('usun_token') === '1') {
            $wartosci['mcs.sprawdzPomiary.token'] = '';
        } elseif ($token !== '') {
            $wartosci['mcs.sprawdzPomiary.token'] = $token;
        }

        $wynik = OpcjeMcs::zapisz(model(UstawieniaModel::class), $wartosci);
        if (! $wynik['ok']) {
            $blad = $wynik['bledy']['_'] ?? 'Nie udało się zapisać połączenia.';
            foreach ($wynik['bledy'] as $k => $b) {
                if ($k !== '_' && $b !== '') {
                    $blad = $k === 'mcs.sprawdzPomiary.token' ? 'Token ma mieć od 32 do 256 znaków, bez spacji.' : $b;
                    break;
                }
            }

            return redirect()->to('/admin/pluginy')->with('blad', $blad);
        }

        return redirect()->to('/admin/pluginy')->with(
            'komunikat',
            'Pomiary klientów: zapisano połączenie. Uruchom „Pobierz teraz”.',
        );
    }

    /**
     * Klucz (i opcjonalnie sekret) źródła z panelu. Puste pole = bez zmian; checkbox usun_<pole> usuwa wpis z bazy.
     */
    public function zapiszKluczZrodla()
    {
        $zrodlo = trim((string) $this->request->getPost('zrodlo'));
        $def    = self::KLUCZE_PANELU[$zrodlo] ?? null;
        if ($def === null) {
            return redirect()->to('/admin/pluginy')->with('blad', 'To źródło nie ma klucza w panelu.');
        }

        // Puste pole = bez zmian; checkbox usun_<pole> = usuń wpis z panelu (wraca .env).
        $pola = [$def['opcja'] => ['pole' => $def['pole'], 'co' => 'klucz']];
        if (isset($def['opcjaSekret'], $def['poleSekret'])) {
            $pola[$def['opcjaSekret']] = ['pole' => $def['poleSekret'], 'co' => 'sekret'];
        }
        $doZapisu = [];
        $zmiany   = [];
        foreach ($pola as $opcja => $p) {
            $wartosc = trim((string) $this->request->getPost($p['pole']));
            $usun    = (string) $this->request->getPost('usun_' . $p['pole']) === '1';
            if ($usun) {
                $doZapisu[$opcja] = '';
                $zmiany[]         = 'usunięto ' . $p['co'] . ' z panelu';
            } elseif ($wartosc !== '') {
                $doZapisu[$opcja] = $wartosc;
                $zmiany[]         = 'zapisano ' . $p['co'];
            }
        }

        $nazwa = $def['nazwa'];
        if ($doZapisu === []) {
            return redirect()->to('/admin/pluginy')->with('komunikat', $nazwa . ': bez zmian (puste pola).');
        }

        $wynik = OpcjeMcs::zapisz(model(UstawieniaModel::class), $doZapisu);
        if (! $wynik['ok']) {
            $blad = $wynik['bledy'][$def['opcja']]
                ?? $wynik['bledy'][$def['opcjaSekret'] ?? '']
                ?? ($wynik['bledy']['_'] ?? 'Nie udało się zapisać klucza.');
            if ($blad === 'nieprawidłowy format tokenu') {
                $blad = 'Klucz ma mieć od 8 do 256 znaków, bez spacji.';
            }

            return redirect()->to('/admin/pluginy')->with('blad', $blad);
        }

        $komunikat = $nazwa . ': ' . implode(', ', $zmiany) . '.';
        if (in_array('', $doZapisu, true)) {
            $komunikat .= ' Jeśli wartość jest w pliku .env, wraca ta z pliku.';
        } else {
            $komunikat .= ' ' . $def['poZapisie'];
        }

        return redirect()->to('/admin/pluginy')->with('komunikat', $komunikat);
    }

    /**
     * @return array{ustawiony: bool, zrodlo: string, skrot: string}
     */
    private function stanKlucza(string $opcja): array
    {
        $odczyt = OpcjeMcs::odczyt($opcja);

        return [
            'ustawiony' => $odczyt['wartosc'] !== '',
            'zrodlo'    => $odczyt['zrodlo'],
            'skrot'     => OpcjeMcs::skrotSekretu($odczyt['wartosc']),
        ];
    }

    /**
     * Ręczne „Pobierz teraz” — zleca `php spark mcs:pobierz <źródło>` w tle (bez czekania na koniec).
     */
    public function pobierz()
    {
        $zrodlo = trim((string) $this->request->getPost('zrodlo'));
        if ($zrodlo === '') {
            return redirect()->to('/admin/pluginy')->with('blad', 'Brak identyfikatora źródła.');
        }

        $w      = $this->serwisPobierz()->zlecWTle($zrodlo);
        $status = (string) ($w['status'] ?? '');
        $msg    = (string) ($w['msg'] ?? '');

        return match ($status) {
            'zlecono' => redirect()->to('/admin/pluginy')->with(
                'komunikat',
                'Zlecono pobieranie w tle: ' . $zrodlo . '. Wynik zobaczysz w kolumnie Status po odświeżeniu strony (log: writable/logs/mcs-pobierz-tlo.log).',
            ),
            'zajety' => redirect()->to('/admin/pluginy')->with('blad', 'Pobieranie już trwa: ' . $zrodlo),
            'pominiety' => redirect()->to('/admin/pluginy')->with('blad', 'Import wstrzymany — ' . $zrodlo . ': ' . $msg),
            default => redirect()->to('/admin/pluginy')->with('blad', 'Błąd pobierania — ' . $zrodlo . ': ' . $msg),
        };
    }

    protected function serwisPobierz(): PobierzSerwis
    {
        return new PobierzSerwis();
    }
}
