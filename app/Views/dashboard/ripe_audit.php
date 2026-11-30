<?= $this->extend('layouts/mcs') ?>
<?= $this->section('content') ?>

<?php
$obiekty  = is_array($obiekty ?? null) ? $obiekty : [];
$stan     = is_array($stan ?? null) ? $stan : [];
$historia = is_array($historia ?? null) ? $historia : [];
$blad     = $blad ?? null;
$fmtCzas  = static fn ($v): string => esc(\App\Libraries\CzasUi::wTekscie((string) $v));
$asn      = (int) ($stan['asn'] ?? 0);
?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">RIPE audyt — obiekty AS<?= $asn > 0 ? esc((string) $asn) : '?' ?></h1>
        <p class="text-body-secondary mb-0">
            Audyt RIPE DB (abuse-c, descr, ROA per route), bez klucza, raz na 12 h. ASN: opcja <code>mcs.ripeAudit.asn</code> (puste = własny AS).
            <?php if ($stan !== []): ?>
                Ostatnie sprawdzenie: <strong><?= $fmtCzas($stan['wynik_at'] ?? '') ?></strong>
                — wynik <strong><?= esc((string) ($stan['wynik'] ?? 'brak')) ?></strong>,
                obiektów <strong><?= (int) ($stan['obiekty'] ?? 0) ?></strong>,
                problemów <strong><?= (int) ($stan['problemy'] ?? 0) ?></strong>.
            <?php endif; ?>
        </p>
    </div>
    <a class="btn btn-outline-secondary" href="https://rest.db.ripe.net/" target="_blank" rel="noopener noreferrer">rest.db.ripe.net ↗</a>
</div>

<?php if ($blad !== null): ?>
    <div class="alert alert-warning border-0 shadow-sm rounded-3"><?= esc($blad) ?></div>
<?php endif; ?>

<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-body-secondary border-0 rounded-top-3 pt-3 px-3 pb-2">
        <h2 class="h5 mb-0 fw-semibold">Obiekty (problemy na górze)</h2>
    </div>
    <div class="card-body p-0">
        <?php if ($obiekty === []): ?>
            <p class="text-body-secondary p-3 mb-0">Brak danych — uruchom „Pobierz teraz” w Wtyczkach → RIPE audyt.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr>
                    <th>Typ</th><th>Obiekt</th><th>descr</th><th>abuse-c</th><th>ROA</th><th>Problem</th><th>Sprawdzono</th>
                </tr></thead>
                <tbody>
                    <?php foreach ($obiekty as $o): ?>
                    <?php $maProblem = filter_var($o['problem'] ?? false, FILTER_VALIDATE_BOOLEAN); ?>
                    <tr class="<?= $maProblem ? 'table-danger' : '' ?>">
                        <td><span class="badge text-bg-secondary"><?= esc((string) $o['typ']) ?></span></td>
                        <td class="font-monospace"><?= esc((string) $o['klucz']) ?></td>
                        <td class="small"><?= esc(mb_substr((string) ($o['descr'] ?? ''), 0, 60)) ?></td>
                        <td class="font-monospace"><?= esc((string) ($o['abuse_c'] ?? '—')) ?></td>
                        <td>
                            <?php $rs = (string) ($o['roa_status'] ?? ''); ?>
                            <?php if ($rs !== ''): ?>
                                <span class="badge <?= $rs === 'valid' ? 'text-bg-success' : ($rs === 'invalid' ? 'text-bg-danger' : 'text-bg-warning') ?>"><?= esc($rs) ?></span>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td class="small"><?= esc((string) ($o['problem_opis'] ?? '')) ?></td>
                        <td class="font-monospace small"><?= $fmtCzas($o['sprawdzone_at'] ?? '') ?></td>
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
                <thead><tr><th>Start</th><th>Status</th><th>ASN</th><th>Obiekty</th><th>Problemy</th><th>Błąd</th></tr></thead>
                <tbody>
                    <?php foreach ($historia as $h): ?>
                    <tr>
                        <td class="font-monospace"><?= $fmtCzas($h['started_at'] ?? '') ?></td>
                        <td><span class="badge <?= ($h['status'] ?? '') === 'ok' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= esc((string) ($h['status'] ?? '')) ?></span></td>
                        <td class="font-monospace"><?= (int) ($h['asn'] ?? 0) > 0 ? 'AS' . esc((string) $h['asn']) : '—' ?></td>
                        <td><?= (int) ($h['obiekty'] ?? 0) ?></td>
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
