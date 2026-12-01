<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$agregat = is_array($agregat ?? null) ? $agregat : ['krytyczne' => 0, 'uwaga' => 0, 'ok' => 0, 'brak_danych' => 0];
$osie    = is_array($osie ?? null) ? $osie : [];
$blad    = $blad ?? null;
$fmtLiczba = static fn (int $n): string => number_format($n, 0, ',', "\u{00A0}");
$fmtCzas   = static fn ($v): string => esc(\App\Libraries\CzasUi::wTekscie((string) $v));

$badgeStatus = static function (string $st): string {
    return match ($st) {
        'ok'          => 'text-bg-success',
        'uwaga'       => 'text-bg-warning',
        'krytyczne'   => 'text-bg-danger',
        'brak_danych' => 'text-bg-secondary',
        default       => 'text-bg-light',
    };
};

$etykietaStatus = static function (string $st): string {
    return match ($st) {
        'ok'          => 'OK',
        'uwaga'       => 'Uwaga',
        'krytyczne'   => 'Krytyczne',
        'brak_danych' => 'Brak danych',
        default       => $st,
    };
};

$borderOs = static function (string $st): string {
    return match ($st) {
        'krytyczne' => 'border-danger',
        'uwaga'     => 'border-warning',
        'ok'        => 'border-success',
        default     => '',
    };
};
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">Zdrowie AS</h1>
        <p class="text-body-secondary mb-0">
            Higiena AS z sygnałów o dokładnym IP lub prefiksie (RPKI, RIPE, PTR, skan usług, GenieACS, IODA, Spamhaus DROP, ThreatFox, Spoofer).
            Speedtest poza wskaźnikiem. Spoofer: najnowszy wynik per prefiks (<code>received</code>). RIPE: tylko ≥medium — <code>pusty descr</code> nie psuje agregatu.
        </p>
    </div>
</div>

<?php if ($blad !== null): ?>
    <div class="alert alert-warning border-0 shadow-sm rounded-3"><?= esc((string) $blad) ?></div>
<?php endif; ?>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body">
                <div class="text-body-secondary small mb-1">Krytyczne</div>
                <div class="fs-3 fw-semibold text-danger"><?= $fmtLiczba((int) ($agregat['krytyczne'] ?? 0)) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body">
                <div class="text-body-secondary small mb-1">Uwaga</div>
                <div class="fs-3 fw-semibold text-warning-emphasis"><?= $fmtLiczba((int) ($agregat['uwaga'] ?? 0)) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body">
                <div class="text-body-secondary small mb-1">OK</div>
                <div class="fs-3 fw-semibold text-success"><?= $fmtLiczba((int) ($agregat['ok'] ?? 0)) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body">
                <div class="text-body-secondary small mb-1">Brak danych</div>
                <div class="fs-3 fw-semibold text-body-secondary"><?= $fmtLiczba((int) ($agregat['brak_danych'] ?? 0)) ?></div>
            </div>
        </div>
    </div>
</div>

<?php if ($osie === []): ?>
    <div class="alert alert-secondary border-0 shadow-sm rounded-3" role="status">
        Brak widocznych osi higieny — włącz wtyczki w panelu Wtyczki albo uzupełnij konfigurację (GenieACS, Speedtest).
    </div>
<?php else: ?>
<div class="row g-3">
    <?php foreach ($osie as $os): ?>
        <?php
        $st = (string) ($os['status'] ?? 'brak_danych');
        $border = $borderOs($st);
        ?>
        <div class="col-12 col-md-6 col-xl-4">
            <div class="card border-0 shadow-sm rounded-3 h-100 <?= $border !== '' ? 'border-start border-4 ' . $border : '' ?>">
                <div class="card-body d-flex flex-column">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                        <h2 class="h5 mb-0 fw-semibold"><?= esc((string) ($os['etykieta'] ?? $os['id'] ?? '')) ?></h2>
                        <span class="badge <?= $badgeStatus($st) ?>"><?= esc($etykietaStatus($st)) ?></span>
                    </div>
                    <p class="mb-1">
                        Problemy: <strong><?= $fmtLiczba((int) ($os['problemy'] ?? 0)) ?></strong>
                    </p>
                    <p class="small text-body-secondary mb-2">
                        Ostatni wynik:
                        <?php if (($os['wynik_at'] ?? '') !== '' && $os['wynik_at'] !== null): ?>
                            <strong><?= $fmtCzas($os['wynik_at']) ?></strong>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </p>
                    <?php if (trim((string) ($os['msg'] ?? '')) !== ''): ?>
                        <p class="small text-body-secondary mb-2"><?= esc((string) $os['msg']) ?></p>
                    <?php endif; ?>
                    <div class="mt-auto">
                        <a class="btn btn-sm btn-outline-secondary" href="<?= esc((string) ($os['link'] ?? '#')) ?>">Szczegóły →</a>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?= $this->endSection() ?>
