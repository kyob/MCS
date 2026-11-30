<?php

namespace McsPluginy\genieacs_cve;

use App\Libraries\PluginOpisPolaczenia;
use App\Libraries\SourcePluginInterface;
use App\Models\PluginModel;
use RuntimeException;

/**
 * GenieACS CVE — inwentarz CPE klientów (TR-069) dopasowany do CISA KEV/EPSS.
 * Incydenty per IP klienta, gdy external_ip CPE należy do naszego AS.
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

        return [
            'ok'  => (bool) ($ok ?? false),
            'msg' => $msg !== '' ? $msg : 'brak przebiegu (raz na 6 h)',
        ];
    }

    /**
     * @return array{
     *   skrot: string,
     *   tryb_aktywny: string,
     *   tryb_etykieta: string,
     *   pozycje: list<array{nazwa: string, wartosc: string, aktywna: bool, ustawiona: bool}>
     * }
     */
    public function opisPolaczenia(): array
    {
        $baseUrl  = \App\Libraries\OpcjeMcs::odczyt('mcs.genieacs.baseUrl');
        $username = \App\Libraries\OpcjeMcs::odczyt('mcs.genieacs.username');
        $password = \App\Libraries\OpcjeMcs::odczyt('mcs.genieacs.password');
        $minEpss  = \App\Libraries\OpcjeMcs::tekst('mcs.genieacs.minEpss');
        $pozycje = [
            PluginOpisPolaczenia::pozycja('GenieACS NBI', $baseUrl['wartosc'] !== '' ? $baseUrl['wartosc'] . '/devices' : '', true, $baseUrl['wartosc'] !== ''),
            PluginOpisPolaczenia::pozycja('Użytkownik', $username['wartosc'], true, $username['wartosc'] !== ''),
            PluginOpisPolaczenia::pozycja('Hasło', $password['wartosc'] !== '' ? \App\Libraries\OpcjeMcs::skrotSekretu($password['wartosc']) : '', false, $password['wartosc'] !== ''),
            PluginOpisPolaczenia::pozycja('Harmonogram', 'raz na 6 h', false, true),
            PluginOpisPolaczenia::pozycja('Próg EPSS', $minEpss, false, true),
        ];

        return PluginOpisPolaczenia::zloz(
            'http',
            'HTTPS + Basic Auth',
            'GenieACS NBI /devices × mcs_kev_epss',
            $pozycje,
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
