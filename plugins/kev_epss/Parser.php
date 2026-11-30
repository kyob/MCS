<?php

namespace McsPluginy\kev_epss;

/**
 * Parsowanie CISA KEV (JSON) i FIRST EPSS (CSV gzip).
 */
final class Parser
{
    /**
     * @return array{ok: bool, rekordy: list<array{cve: string, date_released: ?string, due_date: ?string, vulnerability: string, action: string, ransomware: string}>, blad: string}
     */
    public function kev(string $json): array
    {
        $data = json_decode($json, true);
        if (! is_array($data) || ! isset($data['vulnerabilities']) || ! is_array($data['vulnerabilities'])) {
            return ['ok' => false, 'rekordy' => [], 'blad' => 'nieprawidłowy JSON KEV'];
        }

        $rekordy = [];
        foreach ($data['vulnerabilities'] as $v) {
            $cve = (string) ($v['cveID'] ?? '');
            if ($cve === '' || ! str_starts_with($cve, 'CVE-')) {
                continue;
            }
            $rekordy[] = [
                'cve'          => $cve,
                'date_released' => $this->data($v['dateAdded'] ?? null),
                'due_date'     => $this->data($v['dueDate'] ?? null),
                'vulnerability' => mb_substr((string) ($v['vulnerabilityName'] ?? ''), 0, 2000),
                'action'       => mb_substr((string) ($v['requiredAction'] ?? ''), 0, 2000),
                'ransomware'   => (string) ($v['knownRansomwareCampaignUse'] ?? 'Unknown'),
            ];
        }

        return ['ok' => true, 'rekordy' => $rekordy, 'blad' => ''];
    }

    /**
     * @return array{ok: bool, rekordy: array<string, array{score: ?float, percentile: ?float}>, blad: string}
     */
    public function epss(string $csvGz): array
    {
        $csv = @gzdecode($csvGz);
        if ($csv === false) {
            // Może być już rozwinięte (testy / fixture).
            $csv = $csvGz;
        }
        if (! is_string($csv) || $csv === '') {
            return ['ok' => false, 'rekordy' => [], 'blad' => 'pusty CSV EPSS'];
        }

        $rekordy = [];
        $linie   = explode("\n", $csv);
        foreach ($linie as $i => $linia) {
            $linia = trim($linia);
            if ($linia === '') {
                continue;
            }
            // Nagłówek: #model_version,... lub cve,score,percentile
            if ($i === 0 && str_starts_with($linia, '#')) {
                continue;
            }
            if (str_starts_with($linia, 'cve,')) {
                continue;
            }
            $czesci = explode(',', $linia);
            if (count($czesci) < 3) {
                continue;
            }
            $cve = trim($czesci[0]);
            if (! str_starts_with($cve, 'CVE-')) {
                continue;
            }
            $score = is_numeric($czesci[1]) ? (float) $czesci[1] : null;
            $pct   = is_numeric($czesci[2]) ? (float) $czesci[2] : null;
            $rekordy[$cve] = ['score' => $score, 'percentile' => $pct];
        }

        return ['ok' => count($rekordy) > 0, 'rekordy' => $rekordy, 'blad' => count($rekordy) > 0 ? '' : 'brak rekordów EPSS'];
    }

    private function data(?string $d): ?string
    {
        if ($d === null || $d === '') {
            return null;
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
    }
}
