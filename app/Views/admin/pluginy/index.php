<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">Wtyczki źródeł</h1>
        <p class="text-body-secondary mb-0">Kliknij stan, żeby go przełączyć.</p>
    </div>
    <?php if ($pluginy !== []): ?>
        <span class="badge text-bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle px-3 py-2">
            <?= count($pluginy) ?> źródeł
        </span>
    <?php endif; ?>
</div>

<?php if (! empty($blad)): ?>
    <div class="alert alert-danger border-0 shadow-sm rounded-3" role="alert"><?= esc($blad) ?></div>
<?php endif; ?>
<?php if (! empty($komunikat)): ?>
    <div class="alert alert-success border-0 shadow-sm rounded-3" role="status"><?= esc($komunikat) ?></div>
<?php endif; ?>

<?php if ($pluginy === []): ?>
    <div class="card border-0 shadow-sm rounded-3 mb-4">
        <div class="card-body">
            <p class="text-body-secondary mb-0">Brak wtyczek. Uruchom <code>php spark mcs:seed-pluginy</code>.</p>
        </div>
    </div>
<?php else: ?>
    <?php $kluczeZrodel = is_array($kluczeZrodel ?? null) ? $kluczeZrodel : []; ?>
    <div class="card border-0 shadow-sm rounded-3 mb-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                    <tr>
                        <th scope="col" class="text-nowrap ps-3">Lp.</th>
                        <th scope="col">Nazwa</th>
                        <th scope="col" title="Kliknij stan, żeby włączyć lub wstrzymać pobieranie (cron i Pobierz teraz).">Import</th>
                        <th scope="col" title="Kliknij, żeby pokazać lub ukryć źródło w listach i badge.">UI</th>
                        <th scope="col" class="text-nowrap">Ostatnia aktualizacja</th>
                        <th scope="col" title="Najedź, żeby zobaczyć komunikat.">Status</th>
                        <th scope="col" class="pe-3">Akcje</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php $lp = 0; ?>
                    <?php foreach ($pluginy as $wiersz): ?>
                        <?php
                        $lp++;
                        $zrodlo = (string) ($wiersz['zrodlo'] ?? '');
                        $nazwa  = (string) ($wiersz['nazwa'] ?? $zrodlo);
                        $opis   = trim((string) ($wiersz['opis'] ?? ''));
                        $importWstrzymany = (bool) ($wiersz['import_wstrzymany'] ?? false);
                        $ukrytyWUi        = (bool) ($wiersz['ukryty_w_ui'] ?? false);
                        $healthOk         = $wiersz['health_ok'] ?? null;
                        $healthMsg        = \App\Libraries\CzasUi::wTekscie(
                            \App\Libraries\PluginOpisPolaczenia::bezZargonu(
                                (string) ($wiersz['health_msg'] ?? ''),
                            ),
                        );
                        $healthAt         = (string) ($wiersz['health_at'] ?? '');
                        $opisPol          = is_array($wiersz['opis_polaczenia'] ?? null) ? $wiersz['opis_polaczenia'] : [];
                        $polSkrot         = (string) ($opisPol['skrot'] ?? '');
                        $polPozycje       = is_array($opisPol['pozycje'] ?? null) ? $opisPol['pozycje'] : [];
                        $dataUp           = \App\Libraries\CzasUi::dataGodzina($healthAt);
                        $ileTemu          = \App\Libraries\CzasUi::wzglednie($healthAt);

                        $szczegolyHtml = '';
                        if ($opis !== '') {
                            $szczegolyHtml .= '<p class="mb-2">' . esc($opis) . '</p>';
                        }
                        if ($zrodlo === 'dnsbl') {
                            $szczegolyHtml .= '<p class="mb-2"><a href="' . site_url('admin/ustawienia/opcje')
                                . '">Konfiguracja list i skanu DNSBL</a> (Ustawienia → Opcje strojenia → grupa DNSBL)</p>';
                        }
                        if ($polSkrot !== '') {
                            $szczegolyHtml .= '<p class="mb-2"><span class="text-body-secondary">Połączenie:</span> '
                                . '<code>' . esc($polSkrot) . '</code></p>';
                        }
                        if ($polPozycje !== []) {
                            $szczegolyHtml .= '<ul class="list-unstyled small mb-0">';
                            foreach ($polPozycje as $poz) {
                                $pozNazwa   = (string) ($poz['nazwa'] ?? '');
                                $pozWartosc = (string) ($poz['wartosc'] ?? '');
                                $pozAktywna = (bool) ($poz['aktywna'] ?? false);
                                $szczegolyHtml .= '<li class="mb-2"><div class="text-body-secondary">' . esc($pozNazwa);
                                if ($pozAktywna) {
                                    $szczegolyHtml .= ' <span class="badge text-bg-primary">Aktywny</span>';
                                }
                                $szczegolyHtml .= '</div><div class="font-monospace text-break">'
                                    . esc($pozWartosc) . '</div></li>';
                            }
                            $szczegolyHtml .= '</ul>';
                        }

                        if ($healthOk === true) {
                            $statusIkona  = 'bi-check-circle-fill text-success';
                            $statusEtykieta = 'OK';
                        } elseif ($healthOk === false) {
                            $statusIkona  = 'bi-x-circle-fill text-danger';
                            $statusEtykieta = 'błąd';
                        } else {
                            $statusIkona  = 'bi-dash-circle text-secondary';
                            $statusEtykieta = 'brak danych';
                        }
                        $statusTitle = $healthMsg !== '' ? $healthMsg : $statusEtykieta;
                        $paryStatusu = \App\Libraries\MetrykiTekstu::pary($healthMsg);
                        $szczegolyId = 'plugin-szcz-' . preg_replace('/[^a-z0-9_-]+/i', '-', $zrodlo);
                        $szczegolySkrot = $polSkrot !== '' ? $polSkrot : $opis;
                        ?>
                        <tr>
                            <td class="text-body-secondary ps-3"><?= $lp ?></td>
                            <td>
                                <span class="fw-semibold" title="<?= esc($zrodlo) ?>"><?= esc($nazwa) ?></span>
                                <?php if ($szczegolyHtml !== ''): ?>
                                    <button type="button"
                                            class="btn btn-link btn-sm p-0 ms-1 align-baseline"
                                            data-bs-toggle="popover"
                                            data-bs-html="true"
                                            data-bs-placement="bottom"
                                            data-bs-title="<?= esc($nazwa) ?>"
                                            data-mcs-popover="<?= esc($szczegolyId, 'attr') ?>"
                                            title="<?= esc($szczegolySkrot) ?>"
                                            aria-label="Szczegóły połączenia">
                                        <i class="bi bi-info-circle" aria-hidden="true"></i>
                                    </button>
                                    <div id="<?= esc($szczegolyId, 'attr') ?>" hidden>
                                        <?= $szczegolyHtml ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <form method="post" action="<?= site_url('admin/pluginy') ?>" class="mb-0">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="zrodlo" value="<?= esc($zrodlo, 'attr') ?>">
                                    <input type="hidden" name="import_wstrzymany" value="<?= $importWstrzymany ? '0' : '1' ?>">
                                    <input type="hidden" name="ukryty_w_ui" value="<?= $ukrytyWUi ? '1' : '0' ?>">
                                    <button type="submit"
                                            class="badge rounded-pill border-0 <?= $importWstrzymany ? 'text-bg-secondary' : 'text-bg-success' ?>"
                                            title="<?= $importWstrzymany ? 'Kliknij, aby włączyć import' : 'Kliknij, aby wstrzymać import' ?>"><?= $importWstrzymany ? 'nieaktywny' : 'aktywny' ?></button>
                                </form>
                            </td>
                            <td>
                                <form method="post" action="<?= site_url('admin/pluginy') ?>" class="mb-0">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="zrodlo" value="<?= esc($zrodlo, 'attr') ?>">
                                    <input type="hidden" name="import_wstrzymany" value="<?= $importWstrzymany ? '1' : '0' ?>">
                                    <input type="hidden" name="ukryty_w_ui" value="<?= $ukrytyWUi ? '0' : '1' ?>">
                                    <button type="submit"
                                            class="badge rounded-pill border-0 <?= $ukrytyWUi ? 'text-bg-secondary' : 'text-bg-primary' ?>"
                                            title="<?= $ukrytyWUi ? 'Kliknij, aby pokazać w UI' : 'Kliknij, aby ukryć w listach i badge' ?>"><?= $ukrytyWUi ? 'niewidoczny' : 'widoczny' ?></button>
                                </form>
                            </td>
                            <td class="small text-nowrap">
                                <?php if ($dataUp === ''): ?>
                                    <span class="text-body-secondary">—</span>
                                <?php else: ?>
                                    <div><?= esc($dataUp) ?></div>
                                    <div class="text-body-secondary"><?= esc($ileTemu) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <div class="d-flex align-items-start gap-2">
                                    <span class="fs-5 flex-shrink-0"
                                          data-bs-toggle="tooltip"
                                          data-bs-title="<?= esc($statusTitle) ?>"
                                          title="<?= esc($statusTitle) ?>">
                                        <i class="bi <?= $statusIkona ?>" aria-hidden="true"></i>
                                        <span class="visually-hidden"><?= esc($statusEtykieta) ?></span>
                                    </span>
                                    <?php if ($paryStatusu !== null): ?>
                                        <?= view('partials/_metryki', ['pary' => $paryStatusu]) ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="pe-3">
                                <div class="d-inline-flex align-items-center gap-1 text-nowrap">
                                    <?php if ($zrodlo === 'snds'): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                data-bs-toggle="modal" data-bs-target="#modalSndsKlucz"
                                                title="Klucz Automated Data Access (UUID)">
                                            <i class="bi bi-key me-1" aria-hidden="true"></i>Klucz
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($zrodlo === 'sprawdz_pomiary'): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                data-bs-toggle="modal" data-bs-target="#modalSprawdzPomiaryPolaczenie"
                                                title="Adres API, token i strona raportu">
                                            <i class="bi bi-plug me-1" aria-hidden="true"></i>Połączenie
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($zrodlo === 'genieacs_cve'): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                data-bs-toggle="modal" data-bs-target="#modalGenieacsPolaczenie"
                                                title="Adres NBI, użytkownik i hasło GenieACS">
                                            <i class="bi bi-plug me-1" aria-hidden="true"></i>Połączenie
                                        </button>
                                    <?php endif; ?>
                                    <?php
                                    $stanKlucza = is_array(($kluczeZrodel[$zrodlo] ?? null)) ? $kluczeZrodel[$zrodlo] : null;
                                    $modalKlucza = match ($zrodlo) {
                                        'greynoise' => 'modalGreynoiseKlucz',
                                        'urlhaus'   => 'modalUrlhausKlucz',
                                        'threatfox' => 'modalThreatfoxKlucz',
                                        'shadowserver_api' => 'modalShadowserverApiKlucz',
                                        default     => '',
                                    };
                                    ?>
                                    <?php if ($modalKlucza !== ''): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                data-bs-toggle="modal" data-bs-target="#<?= esc($modalKlucza, 'attr') ?>"
                                                title="Wklej klucz API">
                                            <i class="bi bi-key me-1" aria-hidden="true"></i>Klucz
                                        </button>
                                        <?php
                                        // Źródło z kluczem i sekretem (shadowserver_api): oba muszą być ustawione.
                                        $kluczUstawiony = isset($stanKlucza['klucz'])
                                            ? ! empty($stanKlucza['klucz']['ustawiony']) && ! empty($stanKlucza['sekret']['ustawiony'])
                                            : ! empty($stanKlucza['ustawiony']);
                                        ?>
                                        <?php if ($stanKlucza !== null && ! $kluczUstawiony): ?>
                                            <span class="badge text-bg-warning">brak klucza</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (($wiersz['ma_plugin'] ?? true)): // tylko źródła z pluginem w plugins/ można pobrać ręcznie ?>
                                    <form method="post" action="<?= site_url('admin/pluginy/pobierz') ?>" class="mb-0"
                                          onsubmit="return confirm('Pobrać teraz: <?= esc($nazwa, 'js') ?>?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="zrodlo" value="<?= esc($zrodlo, 'attr') ?>">
                                        <button type="submit" class="btn btn-sm btn-success"
                                            <?= $importWstrzymany ? 'disabled title="Najpierw włącz import"' : '' ?>>
                                            <i class="bi bi-download me-1" aria-hidden="true"></i>Pobierz teraz
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php
$sndsKlucz = is_array($sndsKlucz ?? null) ? $sndsKlucz : [];
$sndsUstawiony = (bool) ($sndsKlucz['ustawiony'] ?? false);
$sndsZrodlo = (string) ($sndsKlucz['zrodlo'] ?? '');
$sndsSkrot = (string) ($sndsKlucz['skrot'] ?? '');
$sndsZrodloEtykieta = match ($sndsZrodlo) {
    \App\Libraries\OpcjeMcs::ZRODLO_DB  => 'z bazy',
    \App\Libraries\OpcjeMcs::ZRODLO_ENV => 'z .env',
    default                             => 'brak',
};
?>
<div class="modal fade" id="modalSndsKlucz" tabindex="-1" aria-labelledby="modalSndsKluczLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" action="<?= site_url('admin/pluginy/snds-klucz') ?>" class="modal-content">
            <?= csrf_field() ?>
            <div class="modal-header">
                <h2 class="modal-title h5" id="modalSndsKluczLabel">Klucz SNDS (Auto Data Access)</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
            </div>
            <div class="modal-body">
                <p class="small text-body-secondary mb-3">
                    Status:
                    <?php if ($sndsUstawiony): ?>
                        <span class="badge text-bg-success"><?= esc($sndsZrodloEtykieta) ?></span>
                        <code class="ms-1"><?= esc($sndsSkrot) ?></code>
                    <?php else: ?>
                        <span class="badge text-bg-secondary">brak</span>
                    <?php endif; ?>
                </p>
                <div class="mb-3">
                    <a class="btn btn-sm btn-outline-secondary"
                       href="https://substrate.office.com/ip-domain-management-snds/SNDS/Auto"
                       target="_blank" rel="noopener noreferrer">
                        Pobierz klucz z portalu Auto
                    </a>
                    <div class="form-text mt-1">Klucz wygasa zwykle po ~30 dniach.</div>
                </div>
                <label class="form-label" for="mcs_snds_key">Nowy klucz (UUID)</label>
                <div class="input-group">
                    <input type="password" class="form-control font-monospace" id="mcs_snds_key"
                           name="mcs_snds_key" autocomplete="off"
                           placeholder="<?= $sndsUstawiony ? '••••••••-••••-••••-••••-••••••••••••' : 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx' ?>">
                    <button type="button" class="btn btn-outline-secondary" id="mcs_snds_key_toggle"
                            data-sekret-toggle="mcs_snds_key"
                            title="Pokaż / ukryj" aria-label="Pokaż lub ukryj klucz">
                        <i class="bi bi-eye" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="form-text">Puste pole usuwa klucz z panelu.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-lg me-1" aria-hidden="true"></i>Zapisz klucz
                </button>
            </div>
        </form>
    </div>
</div>
<?php
$kluczeZrodel = is_array($kluczeZrodel ?? null) ? $kluczeZrodel : [];
$etykietaZrodlaKlucza = static function (string $zrodlo): string {
    return match ($zrodlo) {
        \App\Libraries\OpcjeMcs::ZRODLO_DB  => 'z panelu',
        \App\Libraries\OpcjeMcs::ZRODLO_ENV => 'z pliku .env',
        default                             => 'brak',
    };
};
?>
<?= view('admin/pluginy/_modal_klucz', [
    'id'          => 'modalGreynoiseKlucz',
    'tytul'       => 'Klucz API GreyNoise',
    'zrodlo'      => 'greynoise',
    'pole'        => 'mcs_greynoise_key',
    'stan'        => is_array($kluczeZrodel['greynoise'] ?? null) ? $kluczeZrodel['greynoise'] : [],
    'etykietaZrodla' => $etykietaZrodlaKlucza((string) ($kluczeZrodel['greynoise']['zrodlo'] ?? '')),
    'link'        => 'https://viz.greynoise.io/account',
    'linkTekst'   => 'Otwórz konto GreyNoise',
    'opisLinku'   => 'Zaloguj się i skopiuj klucz API (Community). Darmowe konto to około 50 zapytań tygodniowo.',
    'labelPola'   => 'Klucz API',
    'placeholder' => 'wklej klucz z konta GreyNoise',
]) ?>
<?= view('admin/pluginy/_modal_klucz', [
    'id'          => 'modalUrlhausKlucz',
    'tytul'       => 'Klucz URLhaus (abuse.ch)',
    'zrodlo'      => 'urlhaus',
    'pole'        => 'mcs_urlhaus_key',
    'stan'        => is_array($kluczeZrodel['urlhaus'] ?? null) ? $kluczeZrodel['urlhaus'] : [],
    'etykietaZrodla' => $etykietaZrodlaKlucza((string) ($kluczeZrodel['urlhaus']['zrodlo'] ?? '')),
    'link'        => 'https://auth.abuse.ch/',
    'linkTekst'   => 'Otwórz auth.abuse.ch',
    'opisLinku'   => 'Załóż darmowe konto i skopiuj Auth-Key. Ten sam klucz działa dla URLhaus.',
    'labelPola'   => 'Auth-Key',
    'placeholder' => 'wklej Auth-Key z abuse.ch',
]) ?>
<?= view('admin/pluginy/_modal_klucz', [
    'id'          => 'modalThreatfoxKlucz',
    'tytul'       => 'Auth-Key ThreatFox (abuse.ch)',
    'zrodlo'      => 'threatfox',
    'pole'        => 'mcs_threatfox_key',
    'stan'        => is_array($kluczeZrodel['threatfox'] ?? null) ? $kluczeZrodel['threatfox'] : [],
    'etykietaZrodla' => $etykietaZrodlaKlucza((string) ($kluczeZrodel['threatfox']['zrodlo'] ?? '')),
    'link'        => 'https://auth.abuse.ch/',
    'linkTekst'   => 'Otwórz auth.abuse.ch',
    'opisLinku'   => 'Załóż darmowe konto i skopiuj Auth-Key. Ten sam klucz działa dla URLhaus i ThreatFox.',
    'labelPola'   => 'Auth-Key',
    'placeholder' => 'wklej Auth-Key z abuse.ch',
]) ?>
<?= view('admin/pluginy/_modal_klucz', [
    'id'          => 'modalShadowserverApiKlucz',
    'tytul'       => 'API Key Shadowserver',
    'zrodlo'      => 'shadowserver_api',
    'pole'        => 'mcs_shadowserver_api_key',
    'stan'        => is_array($kluczeZrodel['shadowserver_api']['klucz'] ?? null) ? $kluczeZrodel['shadowserver_api']['klucz'] : [],
    'etykietaZrodla' => $etykietaZrodlaKlucza((string) ($kluczeZrodel['shadowserver_api']['klucz']['zrodlo'] ?? '')),
    'poleSekret'  => 'mcs_shadowserver_api_secret',
    'stanSekret'  => is_array($kluczeZrodel['shadowserver_api']['sekret'] ?? null) ? $kluczeZrodel['shadowserver_api']['sekret'] : [],
    'labelSekret' => 'API Secret (HMAC)',
    'placeholderSekret' => 'wklej API Secret z Shadowserver',
    'link'        => 'https://www.shadowserver.org/contact/',
    'linkTekst'   => 'Zgłoś dostęp (shadowserver.org/contact)',
    'opisLinku'   => 'Darmowy klucz API dostaje subskrybent raportów po weryfikacji ASN. Oba pola zapisują się w panelu (WWW ma pierwszeństwo przed .env).',
    'labelPola'   => 'API Key',
    'placeholder' => 'wklej API Key z Shadowserver',
]) ?>
<script>
(function () {
    document.querySelectorAll('[data-sekret-toggle]').forEach(function (btn) {
        var inp = document.getElementById(btn.getAttribute('data-sekret-toggle'));
        if (!inp) return;
        btn.addEventListener('click', function () {
            var show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            var ikona = btn.querySelector('i');
            if (!ikona) return;
            ikona.classList.toggle('bi-eye', !show);
            ikona.classList.toggle('bi-eye-slash', show);
        });
    });
})();
</script>

<section class="mb-4">
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-transparent border-0 pt-3 px-3 pb-0 d-flex flex-wrap justify-content-between align-items-start gap-2">
            <h2 class="h5 mb-0">Historia importów</h2>
            <a href="<?= site_url('admin/pluginy/historia-importow') ?>" class="btn btn-outline-primary btn-sm">
                Pełna historia importów
            </a>
        </div>
        <div class="card-body pt-3">
            <?php if (empty($importy)): ?>
                <?= view('partials/_pusty_stan', [
                    'tekst' => 'Brak przebiegów importu.',
                    'ikona' => 'bi-clock-history',
                ], ['saveData' => false]) ?>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                        <tr>
                            <th scope="col">ID</th>
                            <th scope="col">Źródło</th>
                            <th scope="col">Status</th>
                            <th scope="col">Start</th>
                            <th scope="col">Koniec</th>
                            <th scope="col">Szczegóły</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($importy as $imp): ?>
                            <?= view('admin/pluginy/_import_wiersz', ['imp' => $imp]) ?>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php
$genieacs = is_array($genieacs ?? null) ? $genieacs : [];
$genieacsBaseUrl = is_array($genieacs['baseUrl'] ?? null) ? $genieacs['baseUrl'] : ['wartosc' => '', 'zrodlo' => 'env'];
$genieacsUsername = is_array($genieacs['username'] ?? null) ? $genieacs['username'] : ['wartosc' => '', 'zrodlo' => 'env'];
$genieacsPassword = is_array($genieacs['password'] ?? null) ? $genieacs['password'] : ['ustawiony' => false, 'zrodlo' => 'env', 'skrot' => ''];
?>
<div class="modal fade" id="modalGenieacsPolaczenie" tabindex="-1" aria-labelledby="modalGenieacsPolaczenieLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" action="<?= site_url('admin/pluginy/genieacs-polaczenie') ?>" class="modal-content">
            <?= csrf_field() ?>
            <div class="modal-header">
                <h2 class="modal-title h5" id="modalGenieacsPolaczenieLabel">Połączenie GenieACS (NBI)</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
            </div>
            <div class="modal-body">
                <p class="small text-body-secondary">
                    Dane z panelu mają pierwszeństwo przed <code>.env</code>. Puste pole wraca do wartości z <code>.env</code>.
                </p>
                <div class="mb-3">
                    <label class="form-label" for="mcs_genieacs_nbi">Adres NBI (baseUrl)</label>
                    <input type="text" class="form-control font-monospace" id="mcs_genieacs_nbi"
                           name="mcs_genieacs_nbi" autocomplete="off"
                           placeholder="https://genieacs.example.net:7557"
                           value="<?= esc($genieacsBaseUrl['wartosc'], 'attr') ?>">
                    <div class="form-text">Port NBI API (zazwyczaj 7557), nie port UI (7547). Źródło: <?= esc($genieacsBaseUrl['zrodlo']) ?>.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="mcs_genieacs_login">Użytkownik NBI</label>
                    <input type="text" class="form-control font-monospace" id="mcs_genieacs_login"
                           name="mcs_genieacs_login" autocomplete="off"
                           value="<?= esc($genieacsUsername['wartosc'], 'attr') ?>">
                    <div class="form-text">Konto z uprawnieniem odczytu urządzeń. Źródło: <?= esc($genieacsUsername['zrodlo']) ?>.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="mcs_genieacs_password">Hasło NBI</label>
                    <div class="input-group">
                        <input type="password" class="form-control font-monospace" id="mcs_genieacs_password"
                               name="mcs_genieacs_password" autocomplete="off" placeholder="wklej hasło">
                        <button type="button" class="btn btn-outline-secondary" data-sekret-toggle="mcs_genieacs_password"
                                title="Pokaż / ukryj" aria-label="Pokaż lub ukryj hasło">
                            <i class="bi bi-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="form-text">
                        Status:
                        <?php if ($genieacsPassword['ustawiony']): ?>
                            <span class="badge text-bg-success"><?= esc($genieacsPassword['zrodlo']) ?></span>
                            <?php if ($genieacsPassword['skrot'] !== ''): ?><code class="ms-1"><?= esc($genieacsPassword['skrot']) ?></code><?php endif; ?>
                        <?php else: ?>
                            <span class="badge text-bg-secondary">nie ustawione</span>
                        <?php endif; ?>
                        — puste pole usuwa hasło z panelu. Zmiana adresu wymaga podania hasła.
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-lg me-1" aria-hidden="true"></i>Zapisz połączenie
                </button>
            </div>
        </form>
    </div>
</div>

<?php
$sp = is_array($sprawdzPomiary ?? null) ? $sprawdzPomiary : [];
$spUrl = is_array($sp['url'] ?? null) ? $sp['url'] : ['wartosc' => '', 'zrodlo' => 'env'];
$spRaport = is_array($sp['raportUrl'] ?? null) ? $sp['raportUrl'] : ['wartosc' => '', 'zrodlo' => 'env'];
$spToken = is_array($sp['token'] ?? null) ? $sp['token'] : ['ustawiony' => false, 'zrodlo' => 'env', 'skrot' => ''];
?>
<div class="modal fade" id="modalSprawdzPomiaryPolaczenie" tabindex="-1" aria-labelledby="modalSprawdzPomiaryPolaczenieLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" action="<?= site_url('admin/pluginy/sprawdz-pomiary-polaczenie') ?>" class="modal-content">
            <?= csrf_field() ?>
            <div class="modal-header">
                <h2 class="modal-title h5" id="modalSprawdzPomiaryPolaczenieLabel">Połączenie — Pomiary klientów</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
            </div>
            <div class="modal-body">
                <p class="small text-body-secondary">
                    Dane z panelu mają pierwszeństwo przed <code>.env</code>. Puste pole adresu wraca do wartości z <code>.env</code>.
                </p>
                <div class="mb-3">
                    <label class="form-label" for="mcs_sprawdz_pomiary_url">Adres API pomiarów</label>
                    <input type="text" class="form-control font-monospace" id="mcs_sprawdz_pomiary_url"
                           name="mcs_sprawdz_pomiary_url" autocomplete="off"
                           placeholder="https://sprawdz.example.net/api.php"
                           value="<?= esc($spUrl['wartosc'], 'attr') ?>">
                    <div class="form-text">Pełny adres https do api.php, host publiczny. Źródło: <?= esc($spUrl['zrodlo']) ?>.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="mcs_sprawdz_pomiary_token">Token API</label>
                    <div class="input-group">
                        <input type="password" class="form-control font-monospace" id="mcs_sprawdz_pomiary_token"
                               name="mcs_sprawdz_pomiary_token" autocomplete="off" placeholder="wklej token (min. 32 znaki)">
                        <button type="button" class="btn btn-outline-secondary" data-sekret-toggle="mcs_sprawdz_pomiary_token"
                                title="Pokaż / ukryj" aria-label="Pokaż lub ukryj token">
                            <i class="bi bi-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="form-text">
                        Status:
                        <?php if ($spToken['ustawiony']): ?>
                            <span class="badge text-bg-success"><?= esc($spToken['zrodlo']) ?></span>
                            <?php if ($spToken['skrot'] !== ''): ?><code class="ms-1"><?= esc($spToken['skrot']) ?></code><?php endif; ?>
                        <?php else: ?>
                            <span class="badge text-bg-secondary">nie ustawiony</span>
                        <?php endif; ?>
                        — puste pole zostawia obecny token. Zmiana adresu wymaga podania tokenu.
                    </div>
                    <div class="form-check mt-1">
                        <input class="form-check-input" type="checkbox" value="1" id="usun_token_sp" name="usun_token">
                        <label class="form-check-label small" for="usun_token_sp">Usuń token z panelu</label>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="mcs_sprawdz_pomiary_raport_url">Adres strony raportu klienta</label>
                    <input type="text" class="form-control font-monospace" id="mcs_sprawdz_pomiary_raport_url"
                           name="mcs_sprawdz_pomiary_raport_url" autocomplete="off"
                           placeholder="https://sprawdz.example.net/"
                           value="<?= esc($spRaport['wartosc'], 'attr') ?>">
                    <div class="form-text">Baza linku <code>?raport=</code>. Puste = tabela bez linku do raportu. Źródło: <?= esc($spRaport['zrodlo']) ?>.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-lg me-1" aria-hidden="true"></i>Zapisz połączenie
                </button>
            </div>
        </form>
    </div>
</div>

<?= $this->endSection() ?>
