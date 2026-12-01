<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$ipy      = is_array($ipy ?? null) ? $ipy : [];
$stan     = is_array($stan ?? null) ? $stan : [];
$historia = is_array($historia ?? null) ? $historia : [];
$blad     = $blad ?? null;
$fmtCzas  = static fn ($v): string => esc(\App\Libraries\CzasUi::wTekscie((string) $v));
$statusBadge = static function (string $s): string {
    return match ($s) {
        'ok'         => 'text-bg-success',
        'brak_ptr'   => 'text-bg-warning',
        'mismatch'   => 'text-bg-danger',
        'bez_forward' => 'text-bg-secondary',
        default      => 'text-bg-secondary',
    };
};
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">PTR/reverse DNS — własne IP klientów</h1>
        <p class="text-body-secondary mb-0">
            Reverse (PTR) + forward PTR→IP dla każdego własnego adresu, bez klucza, raz na 6 h.
            <?php if ($stan !== []): ?>
                Ostatnie sprawdzenie: <strong><?= $fmtCzas($stan['wynik_at'] ?? '') ?></strong>
                — wynik <strong><?= esc((string) ($stan['wynik'] ?? 'brak')) ?></strong>,
                sprawdzono <strong><?= (int) ($stan['sprawdzone'] ?? 0) ?></strong>,
                problemów <strong><?= (int) ($stan['problemy'] ?? 0) ?></strong>.
            <?php endif; ?>
        </p>
    </div>
</div>

<?php if ($blad !== null): ?>
    <div class="alert alert-warning border-0 shadow-sm rounded-3"><?= esc($blad) ?></div>
<?php endif; ?>
<?php if (! empty($flashOk)): ?>
    <div class="alert alert-success border-0 shadow-sm rounded-3" role="status"><?= esc((string) $flashOk) ?></div>
<?php endif; ?>
<?php if (! empty($flashBlad)): ?>
    <div class="alert alert-danger border-0 shadow-sm rounded-3" role="alert"><?= esc((string) $flashBlad) ?></div>
<?php endif; ?>

<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Adresy IP (problemy na górze)</h2>
    </div>
    <div class="card-body p-0">
        <?php if ($ipy === []): ?>
            <p class="text-body-secondary p-3 mb-0">Brak danych — uruchom „Pobierz teraz” w Wtyczkach → PTR/reverse DNS.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr>
                    <th>IP</th><th>Status</th><th>PTR</th><th>Forward</th><th>Problem</th><th>Sprawdzono</th><th></th>
                </tr></thead>
                <tbody>
                    <?php foreach ($ipy as $r): ?>
                    <?php $st = (string) ($r['status'] ?? ''); ?>
                    <tr class="<?= $st === 'mismatch' ? 'table-danger' : ($st === 'brak_ptr' ? 'table-warning' : '') ?>">
                        <?php // bez_forward: szare, bez incydentu ?>
                        <td class="font-monospace"><a href="<?= site_url('ip/' . rawurlencode((string) $r['ip'])) ?>"><?= esc((string) $r['ip']) ?></a></td>
                        <td><span class="badge <?= $statusBadge($st) ?>"><?= esc($st !== '' ? $st : '—') ?></span></td>
                        <td class="font-monospace"><?= esc((string) ($r['ptr'] ?? '—')) ?></td>
                        <td class="font-monospace"><?= esc((string) ($r['forward_ip'] ?? '—')) ?></td>
                        <td class="small"><?= esc((string) ($r['problem_opis'] ?? '')) ?></td>
                        <td class="font-monospace small"><?= $fmtCzas($r['sprawdzone_at'] ?? '') ?></td>
                        <td class="text-nowrap">
                            <form method="post" action="<?= site_url('dashboard/ptr/odswiez/' . rawurlencode((string) $r['ip'])) ?>" class="d-inline">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm btn-outline-secondary px-2 py-0 lh-1" title="Sprawdź teraz ten adres (PTR + forward)" aria-label="Odśwież <?= esc((string) $r['ip']) ?>">↻</button>
                            </form>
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
                <thead><tr><th>Start</th><th>Status</th><th>Sprawdzone</th><th>Problemy</th><th>Błąd</th></tr></thead>
                <tbody>
                    <?php foreach ($historia as $h): ?>
                    <tr>
                        <td class="font-monospace"><?= $fmtCzas($h['started_at'] ?? '') ?></td>
                        <td><span class="badge <?= ($h['status'] ?? '') === 'ok' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= esc((string) ($h['status'] ?? '')) ?></span></td>
                        <td><?= (int) ($h['sprawdzone'] ?? 0) ?></td>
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
