<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$filtry = is_array($filtry ?? null) ? $filtry : ['okno' => 30, 'ip' => '', 'tylko_slabe' => false];
$okno         = (int) ($filtry['okno'] ?? 30);
$ipFiltr      = (string) ($filtry['ip'] ?? '');
$tylkoSlabe   = (bool) ($filtry['tylko_slabe'] ?? false);
$kpi          = is_array($kpi ?? null) ? $kpi : [];
$lista        = is_array($lista ?? null) ? $lista : [];
$wgPolaczenia = is_array($wgPolaczenia ?? null) ? $wgPolaczenia : [];
$slabeKablem  = is_array($slabeKablem ?? null) ? $slabeKablem : ['sieci' => [], 'prefiksy' => []];
$trend        = is_array($trend ?? null) ? $trend : [];
$wgGodziny    = is_array($wgGodziny ?? null) ? $wgGodziny : [];
$msTxt        = static function ($v): string { return is_numeric($v) ? (string) (int) round((float) $v) : '—'; };
$raportUrl    = trim((string) ($raportUrl ?? ''));
$progAlertKlient = max(2, (int) ($progAlertKlient ?? 3));
$progAlertSiec   = max(2, (int) ($progAlertSiec ?? 3));
$formAkcja    = site_url('dashboard/pomiary');
$wyczyscHref  = site_url('dashboard/pomiary') . '?okno=30';
$pokazWyczysc = isset($pokazWyczysc)
    ? (bool) $pokazWyczysc
    : $filtry !== \App\Libraries\Enrichment\SprawdzPomiarySerwis::parsujFiltry([]);

$mbps = static function (mixed $v): string {
    if ($v === null || $v === '') {
        return '—';
    }
    $x = (float) $v;
    if ($x >= 1000) {
        return number_format($x / 1000, 2, ',', ' ') . ' Gb/s';
    }

    return number_format($x, 1, ',', ' ') . ' Mb/s';
};
$oknoEtykieta = match ($okno) {
    7   => '7 dni',
    30  => '30 dni',
    90  => '90 dni',
    default => $okno . ' dni',
};
$pct = static function (?float $v): string {
    return $v === null ? '—' : number_format($v, 1, ',', ' ') . '%';
};
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <nav aria-label="Okruszki" class="mb-2">
            <ol class="breadcrumb mb-0 small">
                <li class="breadcrumb-item"><a href="<?= site_url('/') ?>">Przegląd</a></li>
                <li class="breadcrumb-item active" aria-current="page">Pomiary klientów</li>
            </ol>
        </nav>
        <h1 class="h3 mb-1">Pomiary klientów — Sprawdź łącze</h1>
        <p class="text-body-secondary mb-0">
            Pomiary prędkości z apki „Sprawdź łącze”. Abonent/komputer tylko z mapowania LMS.
        </p>
        <p class="small text-body-secondary mb-0 mt-1">
            Alerty: klient ≥ <?= $progAlertKlient ?> słabych pomiarów kablem w 7 dni; sieć ≥ <?= $progAlertSiec ?> klientów w 24 h. Wi-Fi bez alertów.
        </p>
    </div>
    <span class="badge text-bg-primary-subtle text-primary-emphasis border border-primary-subtle px-3 py-2">
        Okno: <?= esc($oknoEtykieta) ?>
    </span>
</div>

<?php if (! empty($flashOk)): ?>
    <div class="alert alert-success border-0 shadow-sm rounded-3" role="status"><?= esc($flashOk) ?></div>
<?php endif; ?>
<?php if (! empty($flashBlad)): ?>
    <div class="alert alert-danger border-0 shadow-sm rounded-3" role="alert"><?= esc($flashBlad) ?></div>
<?php endif; ?>
<?php if (! empty($blad)): ?>
    <div class="alert alert-warning border-0 shadow-sm rounded-3" role="alert"><?= esc($blad) ?></div>
<?php endif; ?>

<div class="card border-0 shadow-sm rounded-3 mb-4 mcs-filter-card">
    <div class="card-body">
        <form class="row g-3 align-items-end" method="get" action="<?= esc($formAkcja) ?>" aria-label="Filtry pomiarów">
            <div class="col-6 col-md-auto">
                <label class="form-label mb-1" for="filtr-okno">Okno</label>
                <select class="form-select" id="filtr-okno" name="okno">
                    <option value="7" <?= $okno === 7 ? 'selected' : '' ?>>7 dni</option>
                    <option value="30" <?= $okno === 30 ? 'selected' : '' ?>>30 dni</option>
                    <option value="90" <?= $okno === 90 ? 'selected' : '' ?>>90 dni</option>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label mb-1" for="filtr-ip">IP (fragment)</label>
                <input class="form-control font-monospace" id="filtr-ip" type="text" name="ip"
                       value="<?= esc($ipFiltr, 'attr') ?>"
                       maxlength="45" placeholder="np. 203.0.113" autocomplete="off">
            </div>
            <div class="col-12 col-md-auto">
                <div class="form-check mt-md-4">
                    <input type="hidden" name="tylko_slabe" value="0">
                    <input class="form-check-input" type="checkbox" value="1" name="tylko_slabe"
                           id="filtr-tylko-slabe" <?= $tylkoSlabe ? 'checked' : '' ?>>
                    <label class="form-check-label" for="filtr-tylko-slabe">
                        Tylko słabe
                        <span class="text-body-secondary small">(werdykt „Słabo”)</span>
                    </label>
                </div>
            </div>
            <div class="col-12 col-md-auto d-flex flex-wrap gap-2">
                <?= view('partials/_akcje_filtrow', [
                    'wyczyscHref'  => $wyczyscHref,
                    'pokazWyczysc' => $pokazWyczysc,
                ], ['saveData' => false]) ?>
            </div>
        </form>
    </div>
</div>

<div class="row g-3 g-lg-4 mb-4" aria-label="Wskaźniki pomiarów">
    <div class="col-6 col-lg">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body d-flex align-items-start gap-3">
                <div class="rounded-3 bg-primary-subtle text-primary p-3">
                    <i class="bi bi-speedometer2 fs-5" aria-hidden="true"></i>
                </div>
                <div>
                    <div class="text-body-secondary small">Pomiary</div>
                    <div class="fs-3 fw-semibold lh-1 mt-1"><?= (int) ($kpi['liczba_pomiarow'] ?? 0) ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body d-flex align-items-start gap-3">
                <div class="rounded-3 bg-info-subtle text-info p-3">
                    <i class="bi bi-hdd-network-fill fs-5" aria-hidden="true"></i>
                </div>
                <div>
                    <div class="text-body-secondary small">Unikalne IP</div>
                    <div class="fs-3 fw-semibold lh-1 mt-1"><?= (int) ($kpi['liczba_ip'] ?? 0) ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body d-flex align-items-start gap-3">
                <div class="rounded-3 bg-success-subtle text-success p-3">
                    <i class="bi bi-check-circle-fill fs-5" aria-hidden="true"></i>
                </div>
                <div>
                    <div class="text-body-secondary small">OK</div>
                    <div class="fs-3 fw-semibold lh-1 mt-1"><?= (int) ($kpi['liczba_ok'] ?? 0) ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body d-flex align-items-start gap-3">
                <div class="rounded-3 bg-danger-subtle text-danger p-3">
                    <i class="bi bi-exclamation-triangle-fill fs-5" aria-hidden="true"></i>
                </div>
                <div>
                    <div class="text-body-secondary small">Słabe</div>
                    <div class="fs-3 fw-semibold lh-1 mt-1"><?= (int) ($kpi['liczba_slabe'] ?? 0) ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body d-flex align-items-start gap-3">
                <div class="rounded-3 bg-secondary-subtle text-secondary p-3">
                    <i class="bi bi-question-circle-fill fs-5" aria-hidden="true"></i>
                </div>
                <div>
                    <div class="text-body-secondary small">Bez planu</div>
                    <div class="fs-3 fw-semibold lh-1 mt-1"><?= (int) ($kpi['liczba_bez_planu'] ?? 0) ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body d-flex align-items-start gap-3">
                <div class="rounded-3 bg-warning-subtle text-warning-emphasis p-3">
                    <i class="bi bi-arrow-down-up fs-5" aria-hidden="true"></i>
                </div>
                <div>
                    <div class="text-body-secondary small">Mediana ↓ / ↑</div>
                    <div class="fs-5 fw-semibold lh-1 mt-1">
                        <?= esc($mbps($kpi['mediana_down'] ?? null)) ?>
                        <span class="text-body-secondary fw-normal small">/</span>
                        <?= esc($mbps($kpi['mediana_up'] ?? null)) ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php $alerty = is_array($alerty ?? null) ? $alerty : []; ?>
<section class="mb-4" aria-label="Aktywne alerty pomiarów">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h2 class="h5 mb-0">Aktywne alerty (7 dni)</h2>
                <span class="badge text-bg-<?= $alerty === [] ? 'success' : 'warning' ?>"><?= count($alerty) ?></span>
            </div>
            <?php if ($alerty === []): ?>
                <p class="text-body-secondary small mb-0">Brak alertów.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Waga</th>
                                <th scope="col">Typ</th>
                                <th scope="col">Alert</th>
                                <th scope="col">Ostatnio</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($alerty as $a): ?>
                            <?php
                            $wagaA = (string) ($a['waga'] ?? '');
                            $klasaA = $wagaA === 'medium' ? 'text-bg-warning' : ($wagaA === 'low' ? 'text-bg-secondary' : 'text-bg-danger');
                            $typA  = ($a['podmiot_typ'] ?? '') === 'siec' ? 'sieć' : 'klient';
                            $podA  = (string) ($a['podmiot'] ?? '');
                            ?>
                            <tr>
                                <td><span class="badge <?= esc($klasaA, 'attr') ?>"><?= esc($wagaA) ?></span></td>
                                <td class="small"><?= esc($typA) ?></td>
                                <td>
                                    <?= esc((string) ($a['tytul'] ?? '')) ?>
                                    <?php if (str_starts_with($podA, 'ip:')): ?>
                                        <a class="small font-monospace ms-1" href="<?= site_url('ip/' . rawurlencode(substr($podA, 3))) ?>"><?= esc(substr($podA, 3)) ?></a>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-nowrap"><?= esc(\App\Libraries\CzasUi::pokaz((string) ($a['ostatnio_widziane'] ?? ''), '—')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="mb-4" aria-label="Statystyki pomiarów">
    <h2 class="h5 mb-3">Statystyki</h2>
    <div class="row g-3 g-lg-4">
        <div class="col-12 col-lg-6">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-header bg-transparent border-0 pt-3 px-3 pb-0">
                    <h3 class="h6 mb-1">Wg rodzaju połączenia</h3>
                </div>
                <div class="card-body pt-3">
                    <?php if ($wgPolaczenia === []): ?>
                        <p class="text-body-secondary small mb-0">Brak danych w tym okresie.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-2">
                                <thead class="table-light">
                                <tr>
                                    <th scope="col">Połączenie</th>
                                    <th scope="col" class="text-end">Pomiary</th>
                                    <th scope="col" class="text-end">Z planem</th>
                                    <th scope="col" class="text-end">Słabe</th>
                                    <th scope="col" class="text-end">% słabych</th>
                                    <th scope="col" class="text-end">Mediana ↓</th>
                                    <th scope="col" class="text-end">Mediana ↑</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($wgPolaczenia as $g): ?>
                                    <tr>
                                        <td><?= esc((string) ($g['etykieta'] ?? $g['env_conn'] ?? '')) ?></td>
                                        <td class="text-end"><?= (int) ($g['liczba'] ?? 0) ?></td>
                                        <td class="text-end"><?= (int) ($g['z_planem'] ?? 0) ?></td>
                                        <td class="text-end"><?= (int) ($g['slabe'] ?? 0) ?></td>
                                        <td class="text-end"><?= esc($pct($g['pct_slabych'] ?? null)) ?></td>
                                        <td class="text-end"><?= esc($mbps($g['med_down'] ?? null)) ?></td>
                                        <td class="text-end"><?= esc($mbps($g['med_up'] ?? null)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="text-body-secondary small mb-0">Wi-Fi zwykle obniża wynik — alerty (E3) liczą tylko pomiary kablem.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-12 col-lg-6">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-header bg-transparent border-0 pt-3 px-3 pb-0">
                    <h3 class="h6 mb-1">Trend tygodniowy</h3>
                    <p class="text-body-secondary small mb-0">Słupki: liczba pomiarów. Linia: % słabych (prawa oś 0–100%).</p>
                </div>
                <div class="card-body pt-3">
                    <?php if ($trend === []): ?>
                        <p class="text-body-secondary small mb-0">Brak danych w tym okresie.</p>
                    <?php else: ?>
                        <?php
                        $nT       = count($trend);
                        $szerT    = 720;
                        $wysT     = 160;
                        $dolkT    = 26;
                        $krokT    = $szerT / max(1, $nT);
                        $slupT    = max(2, min(28, $krokT - 4));
                        $maxLiczba = max(1, max(array_map(static function (array $t): int { return (int) $t['liczba']; }, $trend)));
                        $pusteEtykiety = $nT > 8;
                        ?>
                        <svg viewBox="0 0 <?= $szerT ?> <?= $wysT + $dolkT ?>" width="100%" height="<?= $wysT + $dolkT ?>" role="img"
                             aria-label="Trend tygodniowy: słupki to liczba pomiarów, linia to procent słabych pomiarów"
                             preserveAspectRatio="none">
                            <line x1="0" y1="<?= $wysT ?>" x2="<?= $szerT ?>" y2="<?= $wysT ?>" stroke="currentColor" stroke-opacity=".25" stroke-width="1"/>
                            <text x="0" y="10" font-size="10" fill="currentColor" fill-opacity=".6"><?= (int) $maxLiczba ?></text>
                            <text x="<?= $szerT ?>" y="10" font-size="10" text-anchor="end" fill="var(--bs-danger)">100%</text>
                            <text x="<?= $szerT ?>" y="<?= $wysT ?>" font-size="10" text-anchor="end" fill="currentColor" fill-opacity=".6">0</text>
                            <?php foreach ($trend as $i => $t): ?>
                                <?php
                                $liczbaW = (int) ($t['liczba'] ?? 0);
                                $h = $liczbaW > 0 ? max(2, ($wysT - 8) * $liczbaW / $maxLiczba) : 0;
                                $x = $i * $krokT + ($krokT - $slupT) / 2;
                                $pctW = $t['pct_slabych'] ?? null;
                                ?>
                                <rect x="<?= round($x, 1) ?>" y="<?= round($wysT - $h, 1) ?>" width="<?= round($slupT, 1) ?>" height="<?= round($h, 1) ?>" rx="2" fill="var(--bs-primary)">
                                    <title><?= esc((string) $t['tydzien']) ?> (od <?= esc((string) $t['od']) ?>): <?= $liczbaW ?> pomiarów, <?= (int) ($t['slabe'] ?? 0) ?> słabych<?= $pctW !== null ? ', ' . number_format((float) $pctW, 1, ',', ' ') . '%' : '' ?>, mediana ↓ <?= esc($mbps($t['med_down'] ?? null)) ?> / ↑ <?= esc($mbps($t['med_up'] ?? null)) ?></title>
                                </rect>
                                <?php if (! $pusteEtykiety || $i % 2 === 0): ?>
                                    <text x="<?= round($i * $krokT + $krokT / 2, 1) ?>" y="<?= $wysT + 14 ?>" font-size="10" text-anchor="middle" fill="currentColor" fill-opacity=".6"><?= esc((string) $t['tydzien']) ?></text>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php
                            $punkty = [];
                            foreach ($trend as $i => $t) {
                                $pctW = $t['pct_slabych'] ?? null;
                                if ($pctW !== null) {
                                    $punkty[] = round($i * $krokT + $krokT / 2, 1) . ',' . round($wysT - 6 - ((float) $pctW / 100) * ($wysT - 12), 1);
                                }
                            }
                            ?>
                            <?php if (count($punkty) >= 2): ?>
                                <polyline points="<?= esc(implode(' ', $punkty), 'attr') ?>" fill="none" stroke="var(--bs-danger)" stroke-width="2"/>
                            <?php elseif (count($punkty) === 1): ?>
                                <circle cx="<?= esc(explode(',', $punkty[0])[0]) ?>" cy="<?= esc(explode(',', $punkty[0])[1]) ?>" r="3" fill="var(--bs-danger)"/>
                            <?php endif; ?>
                        </svg>
                        <details class="mt-2">
                            <summary class="small text-body-secondary">Dane tygodniowe (<?= $nT ?>)</summary>
                            <div class="table-responsive mt-2">
                                <table class="table table-sm small mb-0">
                                    <thead class="table-light">
                                    <tr>
                                        <th scope="col">Tydzień</th>
                                        <th scope="col">Od</th>
                                        <th scope="col" class="text-end">Pomiary</th>
                                        <th scope="col" class="text-end">Z planem</th>
                                        <th scope="col" class="text-end">Słabe</th>
                                        <th scope="col" class="text-end">% słabych</th>
                                        <th scope="col" class="text-end">Mediana ↓</th>
                                        <th scope="col" class="text-end">Mediana ↑</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($trend as $t): ?>
                                        <tr>
                                            <td class="font-monospace"><?= esc((string) ($t['tydzien'] ?? '')) ?></td>
                                            <td class="font-monospace"><?= esc((string) ($t['od'] ?? '')) ?></td>
                                            <td class="text-end"><?= (int) ($t['liczba'] ?? 0) ?></td>
                                            <td class="text-end"><?= (int) ($t['z_planem'] ?? 0) ?></td>
                                            <td class="text-end"><?= (int) ($t['slabe'] ?? 0) ?></td>
                                            <td class="text-end"><?= esc($pct($t['pct_slabych'] ?? null)) ?></td>
                                            <td class="text-end"><?= esc($mbps($t['med_down'] ?? null)) ?></td>
                                            <td class="text-end"><?= esc($mbps($t['med_up'] ?? null)) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-12">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-transparent border-0 pt-3 px-3 pb-0">
                    <h3 class="h6 mb-1">Pora dnia</h3>
                    <p class="text-body-secondary small mb-0">Godzina pomiaru (czas polski). Wzrost czasu reakcji = mediana z max(ping przy pobieraniu, przy wysyłaniu) − ping bez obciążenia; powyżej 30 ms łącze lub węzeł się zapycha.</p>
                </div>
                <div class="card-body pt-3">
                    <?php $godzZDanymi = array_values(array_filter($wgGodziny, static fn (array $g): bool => (int) ($g['liczba'] ?? 0) > 0)); ?>
                    <?php if ($godzZDanymi === []): ?>
                        <p class="text-body-secondary small mb-0">Brak danych w tym okresie.</p>
                    <?php else: ?>
                        <?php $maxG = max(1, max(array_map(static fn (array $g): int => (int) $g['liczba'], $wgGodziny))); ?>
                        <div class="d-flex align-items-end gap-1 mb-3" style="height:72px" role="img" aria-label="Liczba pomiarów wg godziny">
                            <?php foreach ($wgGodziny as $g): ?>
                                <?php $hPx = (int) round((int) $g['liczba'] / $maxG * 60); $slab = $g['pct_slabych'] ?? null; ?>
                                <div class="flex-fill text-center" title="<?= esc(sprintf('%02d:00 — pomiary: %d, %% słabych: %s', (int) $g['godzina'], (int) $g['liczba'], $pct($slab))) ?>">
                                    <div class="mx-auto rounded-top <?= $slab !== null && (float) $slab >= 30 ? 'bg-danger' : 'bg-primary' ?>" style="width:70%;height:<?= max((int) $g['liczba'] > 0 ? 2 : 0, $hPx) ?>px"></div>
                                    <div class="text-body-secondary" style="font-size:.65rem"><?= (int) $g['godzina'] % 3 === 0 ? (int) $g['godzina'] : '&nbsp;' ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th scope="col">Godzina</th>
                                    <th scope="col" class="text-end">Pomiary</th>
                                    <th scope="col" class="text-end">% słabych</th>
                                    <th scope="col" class="text-end">Mediana ↓</th>
                                    <th scope="col" class="text-end">Mediana ↑</th>
                                    <th scope="col" class="text-end">Wzrost reakcji (ms)</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($godzZDanymi as $g): ?>
                                    <?php $wz = $g['med_wzrost_ms'] ?? null; ?>
                                    <tr>
                                        <td><?= sprintf('%02d:00–%02d:59', (int) $g['godzina'], (int) $g['godzina']) ?></td>
                                        <td class="text-end"><?= (int) $g['liczba'] ?></td>
                                        <td class="text-end"><?= esc($pct($g['pct_slabych'] ?? null)) ?></td>
                                        <td class="text-end"><?= esc($mbps($g['med_down'] ?? null)) ?></td>
                                        <td class="text-end"><?= esc($mbps($g['med_up'] ?? null)) ?></td>
                                        <td class="text-end <?= is_numeric($wz) && (float) $wz > 30 ? 'text-danger fw-semibold' : '' ?>"><?= esc($msTxt($wz)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-12">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-transparent border-0 pt-3 px-3 pb-0">
                    <h3 class="h6 mb-1">Słabe pomiary kablem</h3>
                    <p class="text-body-secondary small mb-0">Tylko pomiary przez kabel z planem, wg sieci LMS i prefiksu.</p>
                </div>
                <div class="card-body pt-3">
                    <?php if (($slabeKablem['sieci'] ?? []) === [] && ($slabeKablem['prefiksy'] ?? []) === []): ?>
                        <p class="text-body-secondary small mb-0">Brak danych w tym okresie.</p>
                    <?php else: ?>
                        <div class="row g-3">
                            <div class="col-12 col-lg-6">
                                <h4 class="h6 text-body-secondary">Wg sieci LMS</h4>
                                <?php if (($slabeKablem['sieci'] ?? []) === []): ?>
                                    <p class="text-body-secondary small">Brak danych w tym okresie.</p>
                                <?php else: ?>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th scope="col">Sieć</th>
                                                <th scope="col" class="text-end">Pomiary</th>
                                                <th scope="col" class="text-end">Słabe</th>
                                                <th scope="col" class="text-end">%</th>
                                                <th scope="col" class="text-end">Klienci</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            <?php foreach ($slabeKablem['sieci'] as $s): ?>
                                                <tr>
                                                    <td><?= $s['netid'] !== null ? 'sieć #' . (int) $s['netid'] : 'bez mapowania LMS' ?></td>
                                                    <td class="text-end"><?= (int) ($s['liczba'] ?? 0) ?></td>
                                                    <td class="text-end"><?= (int) ($s['slabe'] ?? 0) ?></td>
                                                    <td class="text-end"><?= esc($pct($s['pct_slabych'] ?? null)) ?></td>
                                                    <td class="text-end"><?= (int) ($s['klienci_slabi'] ?? 0) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="col-12 col-lg-6">
                                <h4 class="h6 text-body-secondary">Wg prefiksu</h4>
                                <?php if (($slabeKablem['prefiksy'] ?? []) === []): ?>
                                    <p class="text-body-secondary small">Brak danych w tym okresie.</p>
                                <?php else: ?>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th scope="col">Prefiks</th>
                                                <th scope="col" class="text-end">Pomiary</th>
                                                <th scope="col" class="text-end">Słabe</th>
                                                <th scope="col" class="text-end">%</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            <?php foreach ($slabeKablem['prefiksy'] as $p): ?>
                                                <?php
                                                $prefiksW = (string) ($p['prefiks'] ?? '');
                                                $ipLink   = null;
                                                if (str_contains($prefiksW, '.')) {
                                                    $cz = explode('.', $prefiksW);
                                                    $ipLink = $cz[0] . '.' . $cz[1] . '.' . $cz[2] . '.';
                                                }
                                                ?>
                                                <tr>
                                                    <td class="font-monospace">
                                                        <?php if ($ipLink !== null): ?>
                                                            <a href="<?= site_url('dashboard/pomiary') ?>?ip=<?= esc(rawurlencode($ipLink), 'attr') ?>"><?= esc($prefiksW) ?></a>
                                                        <?php else: ?>
                                                            <?= esc($prefiksW) ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-end"><?= (int) ($p['liczba'] ?? 0) ?></td>
                                                    <td class="text-end"><?= (int) ($p['slabe'] ?? 0) ?></td>
                                                    <td class="text-end"><?= esc($pct($p['pct_slabych'] ?? null)) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="mb-4">
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-transparent border-0 pt-3 px-3 pb-0 d-flex flex-wrap justify-content-between gap-2">
            <div>
                <h2 class="h5 mb-1">Ostatnie pomiary</h2>
                <p class="text-body-secondary small mb-0">Najnowsze pomiary w wybranym filtrze.</p>
            </div>
            <span class="badge text-bg-primary-subtle text-primary-emphasis border border-primary-subtle align-self-start">
                pokazano <?= count($lista) ?>
            </span>
        </div>
        <div class="card-body pt-3">
            <?php if ($lista === []): ?>
                <?= view('partials/_pusty_stan', [
                    'tekst' => 'Brak pomiarów w wybranym filtrze.',
                    'opis'  => 'Gdy wtyczka nie jest skonfigurowana: Wtyczki źródeł → Pomiary klientów → Połączenie (adres API i token).',
                    'ikona' => 'bi-speedometer2',
                ], ['saveData' => false]) ?>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                        <tr>
                            <th scope="col">Czas</th>
                            <th scope="col">IP</th>
                            <th scope="col">Abonent / komputer</th>
                            <th scope="col" class="text-end">↓ Mb/s</th>
                            <th scope="col" class="text-end">↑ Mb/s</th>
                            <th scope="col">Plan</th>
                            <th scope="col" class="text-end">% planu</th>
                            <th scope="col">Werdykt</th>
                            <th scope="col">Połączenie</th>
                            <th scope="col" class="text-end" title="Ping: bez obciążenia / przy pobieraniu / przy wysyłaniu">Reakcja ms</th>
                            <th scope="col" class="text-end" title="Przerwy w teście stabilności (30 s) / zmienność (jitter)">Stabilność</th>
                            <th scope="col">Raport</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($lista as $w): ?>
                            <?php
                            $ipW     = (string) ($w['ip'] ?? '');
                            $abonW   = trim((string) ($w['abonent'] ?? ''));
                            $kompW   = trim((string) ($w['komputer'] ?? ''));
                            $okW     = \App\Libraries\Enrichment\SprawdzPomiarySerwis::okBool($w['ok'] ?? null);
                            $reportW = trim((string) ($w['report_id'] ?? ''));
                            ?>
                            <tr>
                                <td class="text-nowrap small"><?= esc(\App\Libraries\CzasUi::pokaz((string) ($w['zmierzono_at'] ?? ''), '—')) ?></td>
                                <td class="font-monospace">
                                    <a href="<?= site_url('ip/' . rawurlencode($ipW)) ?>"><?= esc($ipW) ?></a>
                                </td>
                                <td class="small">
                                    <?php if ($abonW === '' && $kompW === ''): ?>—<?php endif; ?>
                                    <?php if ($abonW !== ''): ?><div><?= esc($abonW) ?></div><?php endif; ?>
                                    <?php if ($kompW !== ''): ?><div class="text-body-secondary"><?= esc($kompW) ?></div><?php endif; ?>
                                </td>
                                <td class="text-end fw-semibold"><?= esc($mbps($w['down_mbps'] ?? null)) ?></td>
                                <td class="text-end fw-semibold"><?= esc($mbps($w['up_mbps'] ?? null)) ?></td>
                                <td class="small"><?= esc((string) ($w['plan'] ?? '') !== '' ? (string) $w['plan'] : '—') ?></td>
                                <td class="text-end small">
                                    <?php if ($w['pct_down'] !== null || $w['pct_up'] !== null): ?>
                                        <?= $w['pct_down'] !== null ? (int) $w['pct_down'] . '%' : '—' ?>
                                        /
                                        <?= $w['pct_up'] !== null ? (int) $w['pct_up'] . '%' : '—' ?>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($okW === true): ?>
                                        <span class="badge text-bg-success">OK</span>
                                    <?php elseif ($okW === false): ?>
                                        <span class="badge text-bg-danger">Słabo</span>
                                    <?php else: ?>
                                        <span class="badge text-bg-secondary">bez planu</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small"><?= esc((string) ($w['env_conn'] ?? '') !== '' ? (string) $w['env_conn'] : '—') ?></td>
                                <td class="text-end small text-nowrap">
                                    <?php if (is_numeric($w['lat_idle_ms'] ?? null)): ?>
                                        <?= esc($msTxt($w['lat_idle_ms'])) ?> / <?= esc($msTxt($w['lat_down_ms'] ?? null)) ?> / <?= esc($msTxt($w['lat_up_ms'] ?? null)) ?>
                                    <?php else: ?>—<?php endif; ?>
                                </td>
                                <td class="text-end small text-nowrap">
                                    <?php if (is_numeric($w['przerwy'] ?? null)): ?>
                                        <span class="<?= (int) $w['przerwy'] > 0 ? 'text-danger fw-semibold' : '' ?>">przerwy: <?= (int) $w['przerwy'] ?></span>
                                        <span class="text-body-secondary">· <?= esc($msTxt($w['jitter_ms'] ?? null)) ?> ms</span>
                                    <?php else: ?>—<?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($reportW !== '' && $raportUrl !== ''): ?>
                                        <a class="btn btn-sm btn-outline-secondary"
                                           href="<?= esc(rtrim($raportUrl, '/') . '/?raport=' . rawurlencode($reportW)) ?>"
                                           target="_blank" rel="noopener noreferrer">raport</a>
                                    <?php elseif ($reportW !== ''): ?>
                                        <span class="font-monospace small" title="Ustaw adres strony raportu w Ustawieniach"><?= esc($reportW) ?></span>
                                    <?php else: ?>
                                        <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<?= $this->endSection() ?>
