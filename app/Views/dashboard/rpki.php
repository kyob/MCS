<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$prefiksy = is_array($prefiksy ?? null) ? $prefiksy : [];
$stan     = is_array($stan ?? null) ? $stan : [];
$historia = is_array($historia ?? null) ? $historia : [];
$blad     = $blad ?? null;
$fmtCzas  = static fn ($v): string => esc(\App\Libraries\CzasUi::wTekscie((string) $v));
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">RPKI/ROA — prefiksy własnego AS</h1>
        <p class="text-body-secondary mb-0">
            Walidacja ROA (RIPEstat/routinator) + widoczność RIS, bez klucza, raz na 1 h.
            <?php if ($stan !== []): ?>
                Ostatnie sprawdzenie: <strong><?= $fmtCzas($stan['wynik_at'] ?? '') ?></strong>
                — wynik <strong><?= esc((string) ($stan['wynik'] ?? 'brak')) ?></strong>,
                prefiksów <strong><?= (int) ($stan['prefiksy'] ?? 0) ?></strong>,
                problemów <strong><?= (int) ($stan['problemy'] ?? 0) ?></strong>.
            <?php endif; ?>
        </p>
    </div>
    <a class="btn btn-outline-secondary" href="https://stat.ripe.net/" target="_blank" rel="noopener noreferrer">stat.ripe.net ↗</a>
</div>

<?php if ($blad !== null): ?>
    <div class="alert alert-warning border-0 shadow-sm rounded-3"><?= esc($blad) ?></div>
<?php endif; ?>

<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Prefiksy (problemy na górze)</h2>
    </div>
    <div class="card-body p-0">
        <?php if ($prefiksy === []): ?>
            <p class="text-body-secondary p-3 mb-0">Brak danych — uruchom „Pobierz teraz” w Wtyczkach → RPKI/ROA.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr>
                    <th>Prefiks</th><th>RPKI</th><th>ROA origin</th><th>MaxLen</th><th>Ogłoszony</th><th>RIS</th><th>Problem</th><th>Sprawdzono</th>
                </tr></thead>
                <tbody>
                    <?php foreach ($prefiksy as $p): ?>
                    <?php $maProblem = filter_var($p['problem'] ?? false, FILTER_VALIDATE_BOOLEAN); ?>
                    <tr class="<?= $maProblem ? 'table-danger' : '' ?>">
                        <td class="font-monospace"><?= esc((string) $p['prefix']) ?></td>
                        <td>
                            <?php $st = (string) ($p['rpki_status'] ?? ''); ?>
                            <span class="badge <?= $st === 'valid' ? 'text-bg-success' : ($st === 'invalid' ? 'text-bg-danger' : 'text-bg-secondary') ?>"><?= esc($st !== '' ? $st : '—') ?></span>
                        </td>
                        <td class="font-monospace"><?= esc((string) ($p['roa_origin'] ?? '—')) ?></td>
                        <td><?= esc((string) ($p['roa_maxlen'] ?? '—')) ?></td>
                        <td><?= ($p['announced'] ?? null) === null || $p['announced'] === '' ? '—' : (filter_var($p['announced'], FILTER_VALIDATE_BOOLEAN) ? 'tak' : 'NIE') ?></td>
                        <td class="font-monospace"><?= esc(($p['ris_peers'] ?? '—') . '/' . ($p['ris_total'] ?? '—')) ?></td>
                        <td class="small"><?= esc((string) ($p['problem_opis'] ?? '')) ?></td>
                        <td class="font-monospace small"><?= $fmtCzas($p['sprawdzone_at'] ?? '') ?></td>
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
                <thead><tr><th>Start</th><th>Status</th><th>Prefiksy</th><th>Problemy</th><th>Błąd</th></tr></thead>
                <tbody>
                    <?php foreach ($historia as $h): ?>
                    <tr>
                        <td class="font-monospace"><?= $fmtCzas($h['started_at'] ?? '') ?></td>
                        <td><span class="badge <?= ($h['status'] ?? '') === 'ok' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= esc((string) ($h['status'] ?? '')) ?></span></td>
                        <td><?= (int) ($h['prefiksy'] ?? 0) ?></td>
                        <td><?= (int) ($h['problemy'] ?? 0) ?></td>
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
