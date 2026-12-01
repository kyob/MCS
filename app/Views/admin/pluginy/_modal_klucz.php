<?php
$stan = is_array($stan ?? null) ? $stan : [];
$ustawiony = (bool) ($stan['ustawiony'] ?? false);
$skrot = (string) ($stan['skrot'] ?? '');
$id = (string) ($id ?? 'modalKlucz');
$pole = (string) ($pole ?? 'klucz');
$poleSekret  = (string) ($poleSekret ?? '');
$stanSekret  = is_array($stanSekret ?? null) ? $stanSekret : [];
$labelSekret = (string) ($labelSekret ?? 'Sekret');
$wartosc       = (string) ($wartosc ?? '');
$wartoscSekret = (string) ($wartoscSekret ?? '');
?>
<div class="modal fade" id="<?= esc($id, 'attr') ?>" tabindex="-1" aria-labelledby="<?= esc($id, 'attr') ?>Label" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" action="<?= site_url('admin/pluginy/klucz') ?>" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="zrodlo" value="<?= esc((string) ($zrodlo ?? ''), 'attr') ?>">
            <div class="modal-header">
                <h2 class="modal-title h5" id="<?= esc($id, 'attr') ?>Label"><?= esc((string) ($tytul ?? 'Klucz')) ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
            </div>
            <div class="modal-body">
                <p class="small text-body-secondary mb-3">
                    Status:
                    <?php if ($ustawiony): ?>
                        <span class="badge text-bg-success"><?= esc((string) ($etykietaZrodla ?? 'ustawiony')) ?></span>
                        <?php if ($skrot !== ''): ?>
                            <code class="ms-1"><?= esc($skrot) ?></code>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="badge text-bg-secondary">brak klucza</span>
                    <?php endif; ?>
                </p>
                <div class="mb-3">
                    <a class="btn btn-sm btn-outline-secondary"
                       href="<?= esc((string) ($link ?? '#')) ?>"
                       target="_blank" rel="noopener noreferrer">
                        <?= esc((string) ($linkTekst ?? 'Skąd wziąć klucz')) ?>
                    </a>
                    <div class="form-text mt-1"><?= esc((string) ($opisLinku ?? '')) ?></div>
                </div>
                <label class="form-label" for="<?= esc($pole, 'attr') ?>"><?= esc((string) ($labelPola ?? 'Klucz')) ?></label>
                <div class="input-group">
                    <input type="password" class="form-control font-monospace" id="<?= esc($pole, 'attr') ?>"
                           name="<?= esc($pole, 'attr') ?>" autocomplete="off" value="<?= esc($wartosc, 'attr') ?>"
                           placeholder="<?= esc((string) ($placeholder ?? ''), 'attr') ?>">
                    <button type="button" class="btn btn-outline-secondary" data-sekret-toggle="<?= esc($pole, 'attr') ?>"
                            title="Pokaż / ukryj" aria-label="Pokaż lub ukryj klucz">
                        <i class="bi bi-eye" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="form-text">
                    <?php if ($ustawiony): ?>
                        <span class="text-success fw-semibold"><i class="bi bi-check-circle-fill me-1" aria-hidden="true"></i>Ustawiony (<?= esc((string) ($stan['zrodlo'] ?? '')) ?>): <code><?= esc($skrot) ?></code></span>
                    <?php else: ?>
                        <span class="text-body-secondary">Brak klucza.</span>
                    <?php endif; ?>
                    Wyczyść pole i zapisz, aby usunąć klucz z panelu.
                </div>
                <?php if ($poleSekret !== ''): ?>
                    <label class="form-label mt-3" for="<?= esc($poleSekret, 'attr') ?>"><?= esc($labelSekret) ?></label>
                    <div class="input-group">
                        <input type="password" class="form-control font-monospace" id="<?= esc($poleSekret, 'attr') ?>"
                               name="<?= esc($poleSekret, 'attr') ?>" autocomplete="off" value="<?= esc($wartoscSekret, 'attr') ?>"
                               placeholder="<?= esc((string) ($placeholderSekret ?? ''), 'attr') ?>">
                        <button type="button" class="btn btn-outline-secondary" data-sekret-toggle="<?= esc($poleSekret, 'attr') ?>"
                                title="Pokaż / ukryj" aria-label="Pokaż lub ukryj sekret">
                            <i class="bi bi-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="form-text">
                        <?php if ((bool) ($stanSekret['ustawiony'] ?? false)): ?>
                            <span class="text-success fw-semibold"><i class="bi bi-check-circle-fill me-1" aria-hidden="true"></i>Ustawiony (<?= esc((string) ($stanSekret['zrodlo'] ?? '')) ?>): <code><?= esc((string) ($stanSekret['skrot'] ?? '')) ?></code></span>
                        <?php else: ?>
                            <span class="text-body-secondary">Brak sekretu.</span>
                        <?php endif; ?>
                        Wyczyść pole i zapisz, aby usunąć sekret z panelu (wraca wartość z .env, jeśli jest).
                    </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-lg me-1" aria-hidden="true"></i>Zapisz klucz
                </button>
            </div>
        </form>
    </div>
</div>
