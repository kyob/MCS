<?php

namespace McsPluginy\ioda;

/**
 * Parsowanie alertów IODA do płaskiej struktury.
 */
final class Parser
{
    /**
     * Alert IODA → płaski wiersz. Zwraca null gdy brak kluczowych pól.
     *
     * @param array<string, mixed> $alert surowy alert z data[]
     *
     * @return array{entity_typ: string, entity_kod: string, datasource: string, event_from: int, level: string, value: ?float, condition: string, nazwa: string}|null
     */
    public function alert(array $alert): ?array
    {
        $entity = is_array($alert['entity'] ?? null) ? $alert['entity'] : [];
        $kod    = trim((string) ($entity['code'] ?? ''));
        $typ    = trim((string) ($entity['type'] ?? ''));
        $source = trim((string) ($alert['datasource'] ?? ''));
        $time   = (int) ($alert['time'] ?? 0);
        if ($kod === '' || $typ === '' || $source === '' || $time <= 0) {
            return null;
        }

        return [
            'entity_typ' => $typ,
            'entity_kod' => $kod,
            'datasource' => mb_substr($source, 0, 32),
            'event_from' => $time,
            'level'      => mb_substr(strtolower(trim((string) ($alert['level'] ?? 'normal'))), 0, 16),
            'value'      => isset($alert['value']) && is_numeric($alert['value']) ? (float) $alert['value'] : null,
            'condition'  => mb_substr((string) ($alert['condition'] ?? ''), 0, 64),
            'nazwa'      => mb_substr((string) ($entity['name'] ?? $kod), 0, 128),
        ];
    }

    /**
     * Czy alert oznacza trwający/poważny outage (level inny niż normal).
     *
     * @param array{level: string, value: ?float} $a
     */
    public function czyOutage(array $a): bool
    {
        return $a['level'] !== '' && $a['level'] !== 'normal';
    }
}
