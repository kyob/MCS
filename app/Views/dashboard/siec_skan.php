<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$wyniki   = is_array($wyniki ?? null) ? $wyniki : [];
$stan     = is_array($stan ?? null) ? $stan : [];
$historia = is_array($historia ?? null) ? $historia : [];
$blad     = $blad ?? null;
$fmtCzas  = static fn ($v): string => esc(\App\Libraries\CzasUi::wTekscie((string) $v));
$etykietyUslug = [
    'open_resolver' => 'Open resolver (53/udp)',
    'open_relay'    => 'Open relay (25/tcp)',
    'ntp_monlist'   => 'NTP monlist (123/udp)',
    'snmp_public'   => 'SNMP public (161/udp)',
    'redis_noauth'  => 'Redis bez auth (6379)',
    'memcached'     => 'Memcached (11211)',
];
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">Skan narażonych usług — własne adresy</h1>
        <p class="text-body-secondary mb-0">
            Zakresy: <code>mcs.siecSkan.cidry</code> (tylko własny AS), co <strong><?= (int) (\App\Libraries\OpcjeMcs::int('mcs.siecSkan.coGodzin') ?: 12) ?> h</strong>, bez klucza.
            <?php if ($stan !== []): ?>
                Ostatni skan: <strong><?= $fmtCzas($stan['wynik_at'] ?? '') ?></strong>
                — wynik <strong><?= esc((string) ($stan['wynik'] ?? 'brak')) ?></strong>,
                sprawdzono <strong><?= (int) ($stan['sprawdzone'] ?? 0) ?></strong>,
                wykrycia <strong><?= (int) ($stan['wykrycia'] ?? 0) ?></strong>.
            <?php endif; ?>
        </p>
    </div>
</div>

<?php if ($blad !== null): ?>
    <div class="alert alert-warning border-0 shadow-sm rounded-3"><?= esc($blad) ?></div>
<?php endif; ?>

<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Aktywne wykrycia</h2>
    </div>
    <div class="card-body p-0">
        <?php if ($wyniki === []): ?>
            <p class="text-body-secondary p-3 mb-0">Brak aktywnych wykryć — dobrze, albo skan jeszcze nie ruszył (ustaw <code>mcs.siecSkan.cidry</code> i „Pobierz teraz”).</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr><th>IP</th><th>Usługa</th><th>Szczegóły</th><th>Sprawdzono</th></tr></thead>
                <tbody>
                    <?php foreach ($wyniki as $w): ?>
                    <tr class="table-danger">
                        <td class="font-monospace"><a href="<?= site_url('ip/' . rawurlencode((string) $w['ip'])) ?>"><?= esc((string) $w['ip']) ?></a></td>
                        <td><span class="badge text-bg-danger"><?= esc($etykietyUslug[$w['usluga']] ?? (string) $w['usluga']) ?></span></td>
                        <td class="small"><?= esc((string) ($w['szczegoly'] ?? '')) ?></td>
                        <td class="font-monospace small"><?= $fmtCzas($w['sprawdzone_at'] ?? '') ?></td>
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
                <thead><tr><th>Start</th><th>Status</th><th>Sprawdzone</th><th>Wykrycia</th><th>Błąd</th></tr></thead>
                <tbody>
                    <?php foreach ($historia as $h): ?>
                    <tr>
                        <td class="font-monospace"><?= $fmtCzas($h['started_at'] ?? '') ?></td>
                        <td><span class="badge <?= ($h['status'] ?? '') === 'ok' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= esc((string) ($h['status'] ?? '')) ?></span></td>
                        <td><?= (int) ($h['sprawdzone'] ?? 0) ?></td>
                        <td><?= (int) ($h['wykrycia'] ?? 0) ?></td>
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
