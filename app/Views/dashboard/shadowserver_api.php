<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$wiersze  = is_array($wiersze ?? null) ? $wiersze : [];
$stan     = is_array($stan ?? null) ? $stan : [];
$historia = is_array($historia ?? null) ? $historia : [];
$blad     = $blad ?? null;
$fmtCzas  = static fn ($v): string => esc(\App\Libraries\CzasUi::wTekscie((string) $v));
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">Shadowserver API — raport scan (własny ASN)</h1>
        <p class="text-body-secondary mb-0">
            API v2 (transform.shadowserver.org/api2, POST + HMAC2), raz na 12 h. Uzupełnienie importu IMAP (shadowserver).
            <?php if ($stan !== []): ?>
                Ostatni przebieg: <strong><?= $fmtCzas($stan['wynik_at'] ?? '') ?></strong>
                — wynik <strong><?= esc((string) ($stan['wynik'] ?? 'brak')) ?></strong>,
                wierszy <strong><?= (int) ($stan['wiersze'] ?? 0) ?></strong>,
                incydentów <strong><?= (int) ($stan['incydenty'] ?? 0) ?></strong>.
            <?php endif; ?>
        </p>
    </div>
    <a class="btn btn-outline-secondary" href="https://github.com/The-Shadowserver-Foundation/api_utils/wiki" target="_blank" rel="noopener noreferrer">api_utils wiki ↗</a>
</div>

<?php if ($blad !== null): ?>
    <div class="alert alert-warning border-0 shadow-sm rounded-3"><?= esc($blad) ?></div>
<?php endif; ?>

<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Wiersze raportu (ostatnie 500)</h2>
    </div>
    <div class="card-body p-0">
        <?php if ($wiersze === []): ?>
            <p class="text-body-secondary p-3 mb-0">Brak danych — ustaw klucz API (Wtyczki → Shadowserver API → Klucz + <code>mcs.shadowserver.apiSecret</code> w .env) i „Pobierz teraz”.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr><th>IP</th><th>Port</th><th>Protokół</th><th>Tag</th><th>Timestamp</th><th>Pierwszy raz</th></tr></thead>
                <tbody>
                    <?php foreach ($wiersze as $w): ?>
                    <tr>
                        <td class="font-monospace"><a href="<?= site_url('ip/' . rawurlencode((string) $w['ip'])) ?>"><?= esc((string) $w['ip']) ?></a></td>
                        <td class="font-monospace"><?= esc((string) ($w['port'] ?? '—')) ?></td>
                        <td><?= esc((string) ($w['protocol'] ?? '—')) ?></td>
                        <td><span class="badge text-bg-secondary"><?= esc((string) ($w['tag'] ?? '')) ?></span></td>
                        <td class="font-monospace small"><?= esc((string) ($w['timestamp'] ?? '')) ?></td>
                        <td class="font-monospace small"><?= $fmtCzas($w['pierwszy_raz'] ?? '') ?></td>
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
                <thead><tr><th>Start</th><th>Status</th><th>Wiersze</th><th>Incydenty</th><th>Błąd</th></tr></thead>
                <tbody>
                    <?php foreach ($historia as $h): ?>
                    <tr>
                        <td class="font-monospace"><?= $fmtCzas($h['started_at'] ?? '') ?></td>
                        <td><span class="badge <?= ($h['status'] ?? '') === 'ok' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= esc((string) ($h['status'] ?? '')) ?></span></td>
                        <td><?= (int) ($h['wiersze'] ?? 0) ?></td>
                        <td><?= (int) ($h['incydenty'] ?? 0) ?></td>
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
