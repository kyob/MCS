<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$ipy      = is_array($ipy ?? null) ? $ipy : [];
$grupy    = is_array($grupy ?? null) ? $grupy : [];
$wybrany  = (string) ($wybranyPrefiks ?? '');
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

<?php if ($wybrany === ''): ?>
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Prefiksy /24 (z problemami na górze) — kliknij, aby zobaczyć adresy</h2>
    </div>
    <div class="card-body p-0">
        <?php if ($grupy === []): ?>
            <p class="text-body-secondary p-3 mb-0">Brak danych — uruchom „Pobierz teraz” w Wtyczkach → PTR/reverse DNS.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr>
                    <th>Prefiks /24</th><th>Adresów</th><th>Problemów</th><th>Najgorszy status</th><th>Ostatnie sprawdzenie</th>
                </tr></thead>
                <tbody>
                    <?php foreach ($grupy as $g): ?>
                    <?php $ng = (string) ($g['najgorszy'] ?? 'ok'); ?>
                    <tr class="<?= $ng === 'mismatch' ? 'table-danger' : ($ng === 'brak_ptr' ? 'table-warning' : '') ?>">
                        <td class="font-monospace">
                            <a href="<?= site_url('dashboard/ptr?prefiks=' . rawurlencode((string) $g['prefiks'])) ?>"><?= esc((string) $g['prefiks']) ?></a>
                        </td>
                        <td><?= (int) $g['razem'] ?></td>
                        <td><?= (int) $g['problemy'] > 0 ? '<span class="badge text-bg-danger">' . (int) $g['problemy'] . '</span>' : '0' ?></td>
                        <td><span class="badge <?= $statusBadge($ng) ?>"><?= esc($ng) ?></span></td>
                        <td class="font-monospace small"><?= $fmtCzas($g['sprawdzone_at'] ?? '') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php else: ?>
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0 fw-semibold">Adresy IP w <?= esc($wybrany) ?> (problemy na górze)</h2>
        <a href="<?= site_url('dashboard/ptr') ?>" class="btn btn-sm btn-outline-secondary">← wszystkie prefiksy</a>
    </div>
    <div class="card-body p-0">
        <?php if ($ipy === []): ?>
            <p class="text-body-secondary p-3 mb-0">Brak adresów w tym prefiksie.</p>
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
                                <input type="hidden" name="prefiks" value="<?= esc($wybrany) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap px-2 py-0" title="Sprawdź teraz ten adres (PTR + forward)">↻ odśwież</button>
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
<?php endif; ?>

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
