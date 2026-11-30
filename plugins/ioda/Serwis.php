<?php

namespace McsPluginy\ioda;

use App\Libraries\BladUi;
use App\Libraries\IncydentZapis;
use App\Libraries\OpcjeMcs;
use App\Libraries\ZapisBatch;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Przebieg pluginu ioda: harmonogram (raz na 1 h) → IODA outages/alerts dla ASN + kraju
 * (ostatnie 24 h) → upsert mcs_ioda_alerty → incydenty dla aktywnych outage'ów.
 *
 * Alert aktywny = level inny niż „normal”. Incydent powyżej progu score (mcs.ioda.minScore).
 */
class Serwis
{
    public const ZRODLO = 'ioda';

    private const MIN_ODSTEP_S = 3600;   // nigdy częściej niż 1 próba / h
    private const MAX_BACKOFF_S = 86400;
    private const OKNO_S = 86400;        // alerty z ostatnich 24 h

    private BaseConnection $db;
    private Klient $klient;
    private Parser $parser;
    private IncydentZapis $zapis;

    /** @var callable(): int */
    private $zegar;

    public function __construct(
        ?BaseConnection $db = null,
        ?Klient $klient = null,
        ?IncydentZapis $zapis = null,
        ?callable $zegar = null,
    ) {
        $this->db     = $db ?? Database::connect();
        $this->klient = $klient ?? Klient::fromOpcje();
        $this->parser = new Parser();
        $this->zapis  = $zapis ?? new IncydentZapis($this->db);
        $this->zegar  = $zegar ?? static fn (): int => time();
    }

    /**
     * @return array{status: string, msg: string, alerty?: int, aktywne?: int, incydenty?: int}
     *         status: pominieto | ok | blad
     */
    public function uruchom(): array
    {
        $teraz = ($this->zegar)();
        $stan  = $this->stan();

        $nastepne = self::ts($stan['nastepne_po'] ?? null);
        $proba    = self::ts($stan['ostatnia_proba_at'] ?? null);
        if ($proba !== null && $teraz - $proba < self::MIN_ODSTEP_S) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (harmonogram, raz na 1 h)'];
        }
        if ($nastepne !== null && $teraz < $nastepne) {
            return ['status' => 'pominieto', 'msg' => 'pominięto (backoff po błędzie)'];
        }

        $this->zapiszStan(['ostatnia_proba_at' => self::fmt($teraz)]);

        try {
            $encje = $this->encje();
            if ($encje === []) {
                throw new \RuntimeException('ioda: brak encji — ustaw mcs.ioda.asn albo mcs.ioda.kraj');
            }

            $minScore = (float) OpcjeMcs::tekst('mcs.ioda.minScore');
            $from     = $teraz - self::OKNO_S;
            $alerty   = [];
            foreach ($encje as $e) {
                $res = $this->klient->pobierzAlerty($e['typ'], $e['kod'], $from, $teraz);
                if (! $res['ok']) {
                    throw new \RuntimeException('IODA ' . $e['kod'] . ': ' . ($res['blad'] !== '' ? $res['blad'] : 'HTTP ' . $res['http_code']));
                }
                foreach ($res['data'] as $raw) {
                    $a = $this->parser->alert($raw);
                    if ($a !== null) {
                        $alerty[] = $a;
                    }
                }
            }

            $wynik     = $this->zapiszAlerty($teraz, $alerty);
            $incydenty = $this->zapiszIncydenty($teraz, $minScore);

            $aktywne = $wynik['aktywne'];
            $msg = sprintf(
                'IODA %s: alerty=%d (aktywne outage=%d, nowe=%d, zdjęte=%d), encje=%d, incydenty=%d',
                $aktywne > 0 ? 'OUTAGE' : 'czysto',
                count($alerty),
                $aktywne,
                $wynik['nowe'],
                $wynik['zdjete'],
                count($encje),
                $incydenty,
            );

            $this->zapiszStan([
                'ostatnie_ok_at' => self::fmt($teraz),
                'nastepne_po'    => self::fmt($teraz + self::MIN_ODSTEP_S),
                'bledy_z_rzedu'  => 0,
                'wynik'          => $aktywne > 0 ? 'trafienie' : 'czysto',
                'wynik_at'       => self::fmt($teraz),
                'aktywne_alerty' => $aktywne,
                'alerty_razem'   => count($alerty),
            ]);
            $this->historia($teraz, 'ok', count($alerty), $aktywne, $wynik['nowe'], $wynik['zdjete'], null);

            return ['status' => 'ok', 'msg' => $msg, 'alerty' => count($alerty), 'aktywne' => $aktywne, 'incydenty' => $incydenty];
        } catch (\Throwable $e) {
            $bladUi = BladUi::komunikat($e, 'ioda pobieranie');
            $bledy  = (int) ($stan['bledy_z_rzedu'] ?? 0) + 1;
            $po     = $teraz + min(self::MAX_BACKOFF_S, self::MIN_ODSTEP_S * (2 ** min(10, $bledy - 1)));
            $this->zapiszStan([
                'bledy_z_rzedu'   => $bledy,
                'ostatni_blad'    => mb_substr($bladUi, 0, 1000),
                'ostatni_blad_at' => self::fmt($teraz),
                'nastepne_po'     => self::fmt($po),
            ]);
            $this->historia($teraz, 'blad', null, null, null, null, $bladUi);

            return ['status' => 'blad', 'msg' => $bladUi . ' — wynik bez zmian, ponowna próba po ' . gmdate('Y-m-d H:i', $po) . ' UTC'];
        }
    }

    /**
     * Encje do monitoringu: ASN (mcs.ioda.asn, fallback AS z as_cidry) + kraj (mcs.ioda.kraj, puste = off).
     *
     * @return list<array{typ: string, kod: string}>
     */
    public function encje(): array
    {
        $out = [];
        $asn = trim(OpcjeMcs::tekst('mcs.ioda.asn'));
        if ($asn === '') {
            $asn = 'AS' . (string) \App\Libraries\Siec\AsMatcher::asn();
        }
        $asn = strtoupper($asn);
        if ($asn !== '' && $asn !== 'AS0') {
            $out[] = ['typ' => 'asn', 'kod' => $asn];
        }
        $kraj = strtoupper(trim(OpcjeMcs::tekst('mcs.ioda.kraj')));
        if ($kraj !== '') {
            $out[] = ['typ' => 'country', 'kod' => $kraj];
        }

        return $out;
    }

    /**
     * Upsert alertów; alerty bez bieżącego odpowiednika (poza oknem lub level normal) → zdjęte.
     *
     * @param list<array<string, mixed>> $alerty
     *
     * @return array{nowe: int, zdjete: int, aktywne: int}
     */
    private function zapiszAlerty(int $teraz, array $alerty): array
    {
        $terazFmt = self::fmt($teraz);
        $klucze   = [];
        $nowe     = 0;
        foreach ($alerty as $a) {
            $key = $a['entity_typ'] . '|' . $a['entity_kod'] . '|' . $a['datasource'] . '|' . $a['event_from'];
            $klucze[$key] = true;
            $istnieje = $this->db->table('mcs_ioda_alerty')
                ->where('entity_typ', $a['entity_typ'])
                ->where('entity_kod', $a['entity_kod'])
                ->where('datasource', $a['datasource'])
                ->where('event_from', $a['event_from'])
                ->get()->getRowArray();
            $aktywne = $this->parser->czyOutage($a);
            if ($istnieje === null) {
                $nowe++;
                $this->db->table('mcs_ioda_alerty')->insert([
                    'entity_typ'   => $a['entity_typ'],
                    'entity_kod'   => $a['entity_kod'],
                    'datasource'   => $a['datasource'],
                    'event_from'   => $a['event_from'],
                    'score'        => $a['value'],
                    'severity'     => $a['level'],
                    'aktywne'      => $aktywne,
                    'pierwsze_at'  => $terazFmt,
                    'ostatnie_at'  => $terazFmt,
                    'payload_json' => json_encode($a, JSON_UNESCAPED_UNICODE),
                ]);
            } else {
                $this->db->table('mcs_ioda_alerty')
                    ->where('id', (int) $istnieje['id'])
                    ->update([
                        'score'        => $a['value'],
                        'severity'     => $a['level'],
                        'aktywne'      => $aktywne,
                        'zdjete_at'    => $aktywne ? null : $terazFmt,
                        'ostatnie_at'  => $terazFmt,
                        'payload_json' => json_encode($a, JSON_UNESCAPED_UNICODE),
                    ]);
            }
        }

        // zdjęcie alertów aktywnych, których nie ma w bieżącym oknie
        $zdjete = 0;
        $stare = $this->db->table('mcs_ioda_alerty')->where('aktywne', true)->get()->getResultArray();
        foreach ($stare as $s) {
            $key = $s['entity_typ'] . '|' . $s['entity_kod'] . '|' . $s['datasource'] . '|' . $s['event_from'];
            if (! isset($klucze[$key])) {
                $zdjete++;
                $this->db->table('mcs_ioda_alerty')->where('id', (int) $s['id'])->update([
                    'aktywne'   => false,
                    'zdjete_at' => $terazFmt,
                ]);
            }
        }

        $aktywne = (int) $this->db->table('mcs_ioda_alerty')->where('aktywne', true)->countAllResults();

        return ['nowe' => $nowe, 'zdjete' => $zdjete, 'aktywne' => $aktywne];
    }

    /**
     * Incydent per aktywny alert powyżej progu score. Dedup przez klucz_dedupu w IncydentZapis.
     */
    private function zapiszIncydenty(int $teraz, float $minScore): int
    {
        $aktywne = $this->db->table('mcs_ioda_alerty')->where('aktywne', true)->get()->getResultArray();
        $dane    = [];
        foreach ($aktywne as $a) {
            $score = $a['score'] !== null && $a['score'] !== '' ? (float) $a['score'] : 0.0;
            if ($score < $minScore) {
                continue;
            }
            $waga = ($a['severity'] === 'critical') ? 'critical' : 'high';
            $dane[] = [
                'zrodlo'           => self::ZRODLO,
                'klucz_dedupu'     => self::ZRODLO . '|' . $a['entity_typ'] . '|' . $a['entity_kod'] . '|' . $a['datasource'] . '|' . $a['event_from'],
                'podmiot_typ'      => $a['entity_typ'] === 'asn' ? 'asn' : 'country',
                'podmiot'          => (string) $a['entity_kod'],
                'zaobserwowano_at' => self::fmt($teraz),
                'waga'             => $waga,
                'wersja_wagi'      => 'v1',
                'kategoria'        => 'other',
                'tytul'            => mb_substr(sprintf('IODA outage: %s %s (%s, score=%s)', $a['entity_kod'], $a['datasource'], $a['severity'], (string) $a['score']), 0, 255),
                'payload'          => [
                    'entity_typ' => $a['entity_typ'],
                    'entity_kod' => $a['entity_kod'],
                    'datasource' => $a['datasource'],
                    'event_from' => $a['event_from'],
                    'level'      => $a['severity'],
                    'score'      => $a['score'],
                ],
            ];
        }

        if ($dane === []) {
            return 0;
        }

        $wyniki = $this->zapis->zapiszWiele($dane);

        $mapa = [];
        foreach ($aktywne as $i => $a) {
            $score = $a['score'] !== null && $a['score'] !== '' ? (float) $a['score'] : 0.0;
            if ($score < $minScore) {
                continue;
            }
            $mapa[(int) $a['id']] = $wyniki[count($mapa)]['incydent_id'];
        }
        foreach (array_chunk($mapa, 500, true) as $paczka) {
            ZapisBatch::updateCaseWhereIn($this->db, 'mcs_ioda_alerty', 'incydent_id', 'id', $paczka);
        }

        return count($wyniki);
    }

    /** @return array<string, mixed> */
    public function stan(): array
    {
        $w = $this->db->table('mcs_ioda_stan')->where('id', 1)->get()->getRowArray();

        return is_array($w) ? $w : [];
    }

    /** @param array<string, mixed> $dane */
    private function zapiszStan(array $dane): void
    {
        $this->db->table('mcs_ioda_stan')->where('id', 1)->update($dane);
    }

    private function historia(int $teraz, string $status, ?int $pobrano, ?int $aktywne, ?int $nowe, ?int $zdjete, ?string $blad): void
    {
        $this->db->table('mcs_ioda_historia')->insert([
            'started_at' => self::fmt($teraz),
            'zakonczono' => self::fmt($teraz),
            'status'     => $status,
            'pobrano'    => $pobrano ?? 0,
            'aktywne'    => $aktywne ?? 0,
            'nowe'       => $nowe ?? 0,
            'zdjete'     => $zdjete ?? 0,
            'blad'       => $blad !== null ? mb_substr($blad, 0, 2000) : null,
        ]);
    }

    public static function fmt(int $ts): string
    {
        return gmdate('Y-m-d H:i:sP', $ts);
    }

    public static function ts(mixed $v): ?int
    {
        if (is_string($v) && $v !== '') {
            $t = strtotime($v);

            return $t === false ? null : $t;
        }

        return null;
    }
}
