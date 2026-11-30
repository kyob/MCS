<?php

namespace McsPluginy\siec_skan;

use App\Libraries\PluginOpisPolaczenia;
use App\Libraries\SourcePluginInterface;
use App\Models\PluginModel;
use RuntimeException;

/**
 * Plugin skan narażonych usług — co N godzin (mcs.siecSkan.coGodzin) skanuje własne
 * adresy z mcs.siecSkan.cidry: open resolver (53), open relay (25), monlist (123/udp),
 * SNMP public (161/udp), Redis bez auth (6379), Memcached (11211). Wykrycia → incydenty.
 * Widok: /dashboard/siec-skan. Bez klucza (własne gniazda).
 */
class Plugin implements SourcePluginInterface
{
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

        return ['ok' => (bool) ($ok ?? false), 'msg' => $msg !== '' ? $msg : 'brak przebiegu'];
    }

    public function opisPolaczenia(): array
    {
        return PluginOpisPolaczenia::plikIKanal(
            '',
            'własne gniazda TCP/UDP (probes read-only)',
            '',
            true,
            'tcp/udp',
            'TCP/UDP',
            [
                PluginOpisPolaczenia::pozycja('Klucz API', 'nie wymagany', true, true),
                PluginOpisPolaczenia::pozycja('Zakres', 'mcs.siecSkan.cidry (CIDR, tylko własny AS)', false, true),
                PluginOpisPolaczenia::pozycja('Harmonogram', 'co N godzin (mcs.siecSkan.coGodzin)', false, true),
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
