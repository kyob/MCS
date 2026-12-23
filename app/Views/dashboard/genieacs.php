<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$trafienia = is_array($trafienia ?? null) ? $trafienia : [];
$topModele = is_array($topModele ?? null) ? $topModele : [];
$stan      = is_array($stan ?? null) ? $stan : [];
$blad      = $blad ?? null;
$uiUrl     = rtrim(trim((string) env('mcs.genieacs.uiUrl', '')), '/');
if (preg_match('#^https?://#i', $uiUrl) !== 1) {
    $uiUrl = '';
}
$fmtLiczba = static fn (int $n): string => number_format($n, 0, ',', "\u{00A0}");
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">GenieACS CVE — podatne CPE klientów</h1>
        <p class="text-body-secondary mb-0">
            Inwentarz CPE z GenieACS (TR-069) dopasowany do CISA KEV/EPSS.
            <?php if ($stan !== []): ?>
                Ostatni import: <strong><?= esc(\App\Libraries\CzasUi::wTekscie((string) ($stan['wynik_at'] ?? ''))) ?></strong>
                — urządzenia <strong><?= $fmtLiczba((int) ($stan['urzadzenia'] ?? 0)) ?></strong>,
                trafienia <strong><?= $fmtLiczba((int) ($stan['trafienia'] ?? 0)) ?></strong>.
            <?php endif; ?>
        </p>
    </div>
</div>

<?php if ($blad !== null): ?>
    <div class="alert alert-warning border-0 shadow-sm rounded-3"><?= esc($blad) ?></div>
<?php endif; ?>

<?php if ($topModele !== []): ?>
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Top modele z trafieniami</h2>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr><th>Producent</th><th>Model</th><th>Trafienia</th><th>KEV</th></tr></thead>
                <tbody>
                    <?php foreach ($topModele as $m): ?>
                        <tr>
                            <td><?= esc((string) ($m['producent'] ?? '')) ?></td>
                            <td><?= esc((string) ($m['model'] ?? '')) ?></td>
                            <td><?= $fmtLiczba((int) ($m['liczba'] ?? 0)) ?></td>
                            <td><?= (int) ($m['kev'] ?? 0) > 0 ? '<span class="badge text-bg-danger">' . (int) $m['kev'] . '</span>' : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Trafienia CVE (aktywne, top 200 po KEV/EPSS)</h2>
    </div>
    <div class="card-body p-0">
        <?php if ($trafienia === []): ?>
            <p class="text-body-secondary p-3 mb-0">Brak aktywnych trafień — uruchom „Pobierz teraz” w Wtyczkach → GenieACS CVE.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr><th>IP klienta / urządzenie</th><th>Model</th><th>Firmware</th><th>CVE</th><th>KEV</th><th>EPSS</th></tr></thead>
                <tbody>
                    <?php foreach ($trafienia as $t): ?>
                        <tr>
                            <td>
                                <?php if (! empty($t['external_ip'])): ?>
                                    <a class="font-monospace" href="<?= site_url('ip/' . rawurlencode((string) $t['external_ip'])) ?>"><?= esc((string) $t['external_ip']) ?></a>
                                <?php elseif ($uiUrl !== '' && ! empty($t['device_id'])): ?>
                                    <a class="font-monospace small" target="_blank" rel="noopener noreferrer"
                                       href="<?= esc($uiUrl . '/#!/devices/' . rawurlencode((string) $t['device_id'])) ?>"
                                       title="Otwórz urządzenie w GenieACS UI (brak IP — znajdź klienta po serialu w LMS)"><?= esc((string) $t['device_id']) ?></a>
                                <?php else: ?>
                                    <span class="font-monospace small"><?= esc((string) ($t['device_id'] ?? '—')) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= esc(trim(($t['producent'] ?? '') . ' ' . ($t['model'] ?? '')) ?: '—') ?></td>
                            <td class="small text-body-secondary"><?= esc((string) ($t['firmware'] ?? '')) ?: '—' ?></td>
                            <td class="font-monospace small"><?= esc((string) ($t['cve'] ?? '')) ?></td>
                            <td><?= ! empty($t['kev']) ? '<span class="badge text-bg-danger">KEV</span>' : '<span class="text-body-secondary">—</span>' ?></td>
                            <td class="small"><?= isset($t['epss_score']) ? esc(number_format((float) $t['epss_score'], 4)) : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?= $this->endSection() ?>
