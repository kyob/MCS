<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$alerty   = is_array($alerty ?? null) ? $alerty : [];
$stan     = is_array($stan ?? null) ? $stan : [];
$historia = is_array($historia ?? null) ? $historia : [];
$blad     = $blad ?? null;
$fmtLiczba = static fn (int $n): string => number_format($n, 0, ',', "\u{00A0}");
$fmtCzas   = static fn ($v): string => esc(\App\Libraries\CzasUi::wTekscie((string) $v));
$fmtEvent  = static fn ($ts): string => $ts ? gmdate('Y-m-d H:i', (int) $ts) . ' UTC' : '—';
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">IODA — outage'y internetu (ASN + kraj)</h1>
        <p class="text-body-secondary mb-0">
            IODA (Georgia Tech, api.ioda.inetintel.cc.gatech.edu/v2) — dane bez klucza, raz na 1 h.
            <?php if ($stan !== []): ?>
                Ostatni przebieg: <strong><?= $fmtCzas($stan['wynik_at'] ?? '') ?></strong>
                — wynik <strong><?= esc((string) ($stan['wynik'] ?? 'brak')) ?></strong>,
                aktywne alerty <strong><?= $fmtLiczba((int) ($stan['aktywne_alerty'] ?? 0)) ?></strong>.
            <?php endif; ?>
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php foreach (($encje ?? []) as $e): ?>
            <?php
            $kod = $e['typ'] === 'asn' ? ltrim($e['kod'], 'AaSs') : $e['kod'];
            $url = 'https://ioda.inetintel.cc.gatech.edu/' . $e['typ'] . '/' . rawurlencode($kod);
            ?>
            <a class="btn btn-outline-secondary" href="<?= esc($url) ?>" target="_blank" rel="noopener noreferrer">
                IODA <?= esc($e['kod']) ?> ↗
            </a>
        <?php endforeach; ?>
        <a class="btn btn-outline-secondary" href="https://ioda.inetintel.cc.gatech.edu/" target="_blank" rel="noopener noreferrer">IODA ↗</a>
    </div>
</div>

<?php if ($blad !== null): ?>
    <div class="alert alert-warning border-0 shadow-sm rounded-3"><?= esc($blad) ?></div>
<?php endif; ?>

<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Alerty outage (ostatnie 24 h, aktywne na górze)</h2>
    </div>
    <div class="card-body p-0">
        <?php if ($alerty === []): ?>
            <p class="text-body-secondary p-3 mb-0">Brak alertów — uruchom „Pobierz teraz” w Wtyczkach → IODA outage.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr>
                    <th>Encja</th><th>Źródło</th><th>Od</th><th>Level</th><th>Score</th><th>Stan</th><th></th>
                </tr></thead>
                <tbody>
                    <?php foreach ($alerty as $a): ?>
                    <?php
                    $iodaUrl = null;
                    if (($a['entity_typ'] ?? '') === 'asn') {
                        $iodaUrl = 'https://ioda.inetintel.cc.gatech.edu/asn/' . rawurlencode(ltrim((string) $a['entity_kod'], 'AaSs'));
                    } elseif (($a['entity_typ'] ?? '') === 'country') {
                        $iodaUrl = 'https://ioda.inetintel.cc.gatech.edu/country/' . rawurlencode((string) $a['entity_kod']);
                    }
                    ?>
                    <tr class="<?= ($a['aktywne'] ?? false) ? 'table-danger' : '' ?>">
                        <td><span class="badge text-bg-secondary me-1"><?= esc((string) $a['entity_typ']) ?></span><?= esc((string) $a['entity_kod']) ?></td>
                        <td class="font-monospace"><?= esc((string) $a['datasource']) ?></td>
                        <td class="font-monospace"><?= $fmtEvent($a['event_from'] ?? 0) ?></td>
                        <td>
                            <?php $lvl = (string) ($a['severity'] ?? ''); ?>
                            <span class="badge <?= $lvl === 'critical' ? 'text-bg-danger' : ($lvl === 'warning' ? 'text-bg-warning' : 'text-bg-secondary') ?>"><?= esc($lvl !== '' ? $lvl : '—') ?></span>
                        </td>
                        <td class="font-monospace"><?= esc((string) ($a['score'] ?? '—')) ?></td>
                        <td><?= ($a['aktywne'] ?? false) ? '<span class="badge text-bg-danger">aktywny</span>' : '<span class="badge text-bg-light text-body-secondary">zdjęty</span>' ?></td>
                        <td>
                            <?php if ($iodaUrl !== null): ?>
                                <a href="<?= esc($iodaUrl) ?>" target="_blank" rel="noopener noreferrer" class="small">IODA ↗</a>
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

<?php if ($historia !== []): ?>
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Historia przebiegów</h2>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr><th>Start</th><th>Status</th><th>Pobrano</th><th>Aktywne</th><th>Nowe</th><th>Zdjęte</th><th>Błąd</th></tr></thead>
                <tbody>
                    <?php foreach ($historia as $h): ?>
                    <tr>
                        <td class="font-monospace"><?= $fmtCzas($h['started_at'] ?? '') ?></td>
                        <td><span class="badge <?= ($h['status'] ?? '') === 'ok' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= esc((string) ($h['status'] ?? '')) ?></span></td>
                        <td><?= (int) ($h['pobrano'] ?? 0) ?></td>
                        <td><?= (int) ($h['aktywne'] ?? 0) ?></td>
                        <td><?= (int) ($h['nowe'] ?? 0) ?></td>
                        <td><?= (int) ($h['zdjete'] ?? 0) ?></td>
                        <td class="small text-body-secondary"><?= esc(mb_substr((string) ($h['blad'] ?? ''), 0, 120)) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<?= $this->endSection() ?>
