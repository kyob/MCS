<?php

namespace McsPluginy\ripe_audit;

use App\Libraries\PluginOpisPolaczenia;
use App\Libraries\SourcePluginInterface;
use App\Models\PluginModel;
use RuntimeException;

/**
 * Plugin RIPE audyt — raz na 12 h audyt obiektów RIPE DB dla ASN z opcji
 * mcs.ripeAudit.asn (puste = własny AS). brak abuse-c / pusty descr / RPKI invalid /
 * brak ROA → incydenty. Widok: /dashboard/ripe-audit. Bez klucza.
 */
class Plugin implements SourcePluginInterface
{
    public const ATRYBUCJA = '© RIPE NCC (rest.db.ripe.net), RIPEstat (stat.ripe.net)';

    private ?Serwis $serwis;

    private ?string $pominiecie = null;

    public function __construct(?Serwis $serwis = null)
    {
        $this->serwis = $serwis;
    }

    public function zrodlo(): string
    {
        return Serwis::ZRODLO;
    }

    public function pobierz(): void
    {
        $this->pominiecie = null;
        $wynik            = $this->serwis()->uruchom();
        if ($wynik['status'] === 'pominieto') {
            $this->pominiecie = $wynik['msg'];

            return;
        }
        $ok = $wynik['status'] === 'ok';
        $this->aktualizujHealth($ok, $wynik['msg']);
        if (! $ok) {
            throw new RuntimeException($wynik['msg']);
        }
    }

    public function komunikatPominiecia(): ?string
    {
        return $this->pominiecie;
    }

    /**
     * @return array{ok: bool, msg: string}
     */
    public function health(): array
    {
        $wiersz = model(PluginModel::class)->find($this->zrodlo());
        if (! is_array($wiersz)) {
            return ['ok' => false, 'msg' => 'brak w rejestrze mcs_pluginy'];
        }
        $ok  = array_key_exists('health_ok', $wiersz) ? $wiersz['health_ok'] : null;
        $msg = (string) ($wiersz['health_msg'] ?? '');

        return ['ok' => (bool) ($ok ?? false), 'msg' => $msg !== '' ? $msg : 'brak przebiegu (raz na 12 h)'];
    }

    public function opisPolaczenia(): array
    {
        return PluginOpisPolaczenia::plikIKanal(
            '',
            'RIPE REST DB + RIPEstat (bez klucza)',
            'https://rest.db.ripe.net',
            true,
            'https',
            'HTTPS',
            [
                PluginOpisPolaczenia::pozycja('Klucz API', 'nie wymagany', true, true),
                PluginOpisPolaczenia::pozycja('ASN', 'mcs.ripeAudit.asn (puste = własny AS)', false, true),
                PluginOpisPolaczenia::pozycja('Harmonogram', 'raz na 12 h', false, true),
            ],
        );
    }

    private function serwis(): Serwis
    {
        return $this->serwis ??= new Serwis();
    }

    private function aktualizujHealth(bool $ok, string $msg): void
    {
        model(PluginModel::class)->update($this->zrodlo(), [
            'health_ok'  => $ok,
            'health_msg' => mb_substr($msg, 0, 500),
            'health_at'  => gmdate('Y-m-d H:i:sP'),
        ]);
    }
}
