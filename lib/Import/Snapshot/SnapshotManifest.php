<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Snapshot;

/** Counts, source identities and hashes for one extraction. Contains no row values. */
final class SnapshotManifest {
    /** @var array<int,array<string,array<string,int>>> company => table => counter => n */
    private array $counters = [];

    public static function canonical(mixed $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function sha(mixed $value): string {
        return hash('sha256', self::canonical($value));
    }

    public function count(int $company, string $table, string $counter, int $by = 1): void {
        $this->counters[$company][$table][$counter] = ($this->counters[$company][$table][$counter] ?? 0) + $by;
    }

    /**
     * @param array<int,array<string,list<array<string,mixed>>>> $data company => collection => rows
     * @return array<string,mixed>
     */
    public function build(array $data): array {
        $companies = [];
        foreach ($data as $company => $collections) {
            $tables = [];
            foreach (SnapshotSchema::COLLECTIONS as $table => $collection) {
                $rows = $collections[$collection] ?? [];
                $ids = array_map(static fn(array $r) => $r['id'], $rows);
                $anomalies = [];
                $deleted = 0;
                $withAnomaly = 0;
                $numeric = [];
                foreach ($rows as $row) {
                    if (($row['deleted_at'] ?? null) !== null) {
                        $deleted++;
                    }
                    if ($row['anomalies'] !== []) {
                        $withAnomaly++;
                    }
                    foreach ($row['anomalies'] as $a) {
                        $anomalies[$a] = ($anomalies[$a] ?? 0) + 1;
                    }
                    foreach (SnapshotSchema::NUMERIC[$table] as $col) {
                        $class = is_array($row[$col] ?? null) ? (string)$row[$col]['class'] : 'null';
                        $numeric[$class] = ($numeric[$class] ?? 0) + 1;
                    }
                }
                ksort($anomalies);
                ksort($numeric);
                $c = $this->counters[$company][$table] ?? [];
                $tables[$collection] = [
                    'sourceTable' => $table,
                    'read' => $c['read'] ?? 0,
                    'emitted' => count($rows),
                    'excludedAfterCutoff' => $c['excludedAfterCutoff'] ?? 0,
                    'excludedUnsupportedType' => $c['excludedUnsupportedType'] ?? 0,
                    'deletedRowsEmitted' => $deleted,
                    'rowsWithAnomalies' => $withAnomaly,
                    'anomalyCounts' => $anomalies,
                    'numericCellsByStorageClass' => $numeric,
                    'firstId' => $ids[0] ?? null,
                    'lastId' => $ids === [] ? null : $ids[count($ids) - 1],
                    'idsSha256' => hash('sha256', implode(',', $ids)),
                    'rowsSha256' => self::sha($rows),
                ];
            }
            $companies[(string)$company] = $tables;
        }
        return ['companies' => $companies, 'contentSha256' => self::sha($data)];
    }
}
