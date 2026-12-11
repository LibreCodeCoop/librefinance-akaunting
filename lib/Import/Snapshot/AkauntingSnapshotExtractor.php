<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Snapshot;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/**
 * Read-only, offline extraction of historical commercial documents from one explicit SQLite
 * snapshot of Akaunting 3.3.2. Distinct from, and never consumed by, the REST profile.
 *
 * Semantics (see docs/SNAPSHOT-EXTRACTION.md):
 *  - cutoff filters on created_at only; later updates/deletions are flagged, not hidden;
 *  - stored datetimes carry no zone and are assumed UTC (unverified);
 *  - numeric columns keep storage class and original representation, status is always "unverified";
 *  - deleted rows are emitted with their deleted_at; nothing is inferred, rounded or defaulted.
 */
final class AkauntingSnapshotExtractor {
    public const DEFAULT_MAX_ROWS = 100000;
    private const PAGE = 200;

    /**
     * @param list<int|string> $companies nonempty authorized allowlist
     * @return array<string,mixed>
     */
    public function extract(string $path, array $companies, string $cutoff, string $sourceVersion, int $maxRows = self::DEFAULT_MAX_ROWS): array {
        if ($sourceVersion !== SnapshotSchema::SOURCE_VERSION) {
            throw new InvalidArgumentException('unsupported_source_version: only ' . SnapshotSchema::SOURCE_VERSION . ' is qualified');
        }
        if ($maxRows < 1 || $maxRows > 1000000) {
            throw new InvalidArgumentException('invalid_max_rows');
        }
        $allow = self::allowlist($companies);
        $cut = self::parseCutoff($cutoff);

        $reader = SnapshotReader::open($path);
        try {
            $observed = $reader->observedSchema();
            $extra = SnapshotSchema::verify($observed);
            $manifest = new SnapshotManifest();
            $read = 0;
            $data = [];
            foreach ($allow as $cid) {
                $data[$cid] = array_fill_keys(array_values(SnapshotSchema::COLLECTIONS), []);
            }
            foreach (SnapshotSchema::COLLECTIONS as $table => $collection) {
                foreach ($allow as $cid) {
                    $data[$cid][$collection] = $this->traverse($reader, $manifest, $table, $cid, $cut, $maxRows, $read);
                }
            }
            $this->link($data);
            $reader->assertUnchanged();

            $built = $manifest->build($data);
            return [
                'format' => SnapshotSchema::FORMAT,
                'engine' => 'sqlite',
                'sourceVersion' => ['declared' => $sourceVersion, 'revision' => SnapshotSchema::SOURCE_REVISION,
                    'proof' => 'declared by the operator; not recorded inside the database'],
                'cutoff' => $cut->format('Y-m-d\TH:i:s\Z'),
                'semantics' => [
                    'cutoff' => 'rows with created_at after the cutoff are excluded; null or unparseable created_at is kept and flagged',
                    'laterChanges' => 'updated_at/deleted_at after the cutoff are flagged; row values are the state of the snapshot file, not at the cutoff',
                    'timestampZone' => 'stored datetimes have no zone; UTC is assumed and unverified',
                    'money' => 'every numeric cell is unverified: float storage does not establish original decimal intent; historical tax rate may be backfilled from current tax rates',
                    'excluded' => 'contact details, notes, footers, titles, descriptions, SKUs, creator identities and every table outside the four document tables are never read',
                ],
                'companyAllowlist' => $allow,
                'source' => [
                    'sha256' => $reader->sha256(),
                    'sizeBytes' => $reader->size(),
                    'sqliteVersion' => $reader->sqliteVersion(),
                    'qualifiedSqliteVersion' => SnapshotSchema::QUALIFIED_SQLITE_VERSION,
                    'userVersion' => $reader->userVersion(),
                    'observedSchema' => $observed,
                    'extraColumnsNotExtracted' => $extra,
                ],
                'limits' => ['maxRows' => $maxRows, 'pageSize' => self::PAGE],
                'data' => ['companies' => $this->keyed($data)],
                'manifest' => $built + ['rowsRead' => $read],
            ];
        } finally {
            $reader->close();
        }
    }

    /** @param array<string,mixed> $doc */
    public static function toJson(array $doc): string {
        return json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT) . "\n";
    }

    /** @return list<int> */
    private static function allowlist(array $companies): array {
        $out = [];
        foreach ($companies as $c) {
            if (is_string($c)) {
                // Canonical decimal only, and it must survive the native-int round trip: on a platform
                // with a narrower int the cast would saturate into a different company id.
                if (preg_match('/^[1-9][0-9]{0,17}$/', $c) !== 1 || (string)(int)$c !== $c) {
                    throw new InvalidArgumentException('invalid_company_allowlist: company id is not an exactly representable positive integer');
                }
                $c = (int)$c;
            }
            if (!is_int($c) || $c < 1) {
                throw new InvalidArgumentException('invalid_company_allowlist: positive integer company ids required');
            }
            $out[$c] = $c;
        }
        if ($out === [] || count($out) > 64) {
            throw new InvalidArgumentException('invalid_company_allowlist: 1 to 64 distinct companies required');
        }
        ksort($out);
        return array_values($out);
    }

    private static function parseCutoff(string $cutoff): DateTimeImmutable {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:Z|[+-](\d{2}):(\d{2}))$/', $cutoff, $m) !== 1) {
            throw new InvalidArgumentException('invalid_cutoff: whole-second YYYY-MM-DDTHH:MM:SS followed by Z or +/-HH:MM required (fractional seconds are not accepted)');
        }
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59
            || (isset($m[7]) && ((int)$m[7] > 23 || (int)$m[8] > 59))) {
            throw new InvalidArgumentException('invalid_cutoff: calendar or clock component out of range');
        }
        try {
            return (new DateTimeImmutable($cutoff))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception) {
            throw new InvalidArgumentException('invalid_cutoff');
        }
    }

    /** UTF-8 validity via PCRE (always available); no mbstring dependency. NUL bytes are valid UTF-8. */
    private static function utf8(string $s): bool {
        return preg_match('//u', $s) === 1;
    }

    private static function stamp(mixed $v): ?DateTimeImmutable {
        if (!is_string($v) || str_contains($v, "\0")) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $v, new DateTimeZone('UTC'));
        return $d !== false && $d->format('Y-m-d H:i:s') === $v ? $d : null;
    }

    /** @return list<array<string,mixed>> */
    private function traverse(SnapshotReader $reader, SnapshotManifest $manifest, string $table, int $cid,
        DateTimeImmutable $cut, int $maxRows, int &$read): array {
        $cols = SnapshotSchema::EXTRACT[$table];
        $out = [];
        $after = PHP_INT_MIN; // rowid keys may legally be 0 or negative; none may be skipped
        do {
            $page = $reader->page($table, $cid, $after, self::PAGE);
            foreach ($page as $raw) {
                $read++;
                if ($read > $maxRows) {
                    throw new RuntimeException('row_limit_exceeded: raise --max-rows deliberately; output is never truncated');
                }
                $manifest->count($cid, $table, 'read');
                $anom = [];
                $row = [];
                foreach ($cols as $i => $col) {
                    $row[$col] = $this->value($table, $col, $raw[$i][0], $raw[$i][1], $anom);
                }
                if (!is_int($row['id']) || $row['id'] <= $after) {
                    throw new RuntimeException('invalid_source: non-advancing key traversal');
                }
                $after = $row['id'];
                if (!is_string($row['type']) || !in_array($row['type'], SnapshotSchema::DOCUMENT_TYPES, true)) {
                    $manifest->count($cid, $table, 'excludedUnsupportedType');
                    continue;
                }
                $created = $row['created_at'];
                if ($created === null) {
                    $anom[] = 'created_at_missing';
                } elseif (($d = self::stamp($created)) === null) {
                    $anom[] = 'created_at_unparseable';
                } elseif ($d > $cut) {
                    $manifest->count($cid, $table, 'excludedAfterCutoff');
                    continue;
                }
                foreach (['updated_at', 'deleted_at'] as $c) {
                    $d = self::stamp($row[$c]);
                    if ($row[$c] !== null && $d === null) {
                        $anom[] = $c . '_unparseable';
                    } elseif ($d !== null && $d > $cut) {
                        $anom[] = $c . '_after_cutoff';
                    }
                }
                $row['anomalies'] = $anom;
                $out[] = $row;
            }
        } while (count($page) === self::PAGE);
        return $out;
    }

    /** @param list<string> $anom */
    private function value(string $table, string $col, mixed $v, int $class, array &$anom): mixed {
        if (in_array($col, SnapshotSchema::NUMERIC[$table], true)) {
            return self::numeric($v, $class);
        }
        if (in_array($col, SnapshotSchema::KEYS, true)) {
            if ($class === SQLITE3_INTEGER || $class === SQLITE3_NULL) {
                return $v;
            }
            $anom[] = 'non_integer_' . $col;
            return self::wrapped($v, $class);
        }
        return match ($class) {
            SQLITE3_NULL, SQLITE3_INTEGER => $v,
            SQLITE3_TEXT => self::utf8((string)$v) ? $v : ['class' => 'text', 'invalidUtf8Hex' => bin2hex((string)$v)],
            default => self::wrapped($v, $class),
        };
    }

    private static function wrapped(mixed $v, int $class): array {
        return match ($class) {
            SQLITE3_FLOAT => ['class' => 'real', 'repr' => self::floatRepr((float)$v)],
            SQLITE3_BLOB => ['class' => 'blob', 'hex' => bin2hex((string)$v)],
            SQLITE3_TEXT => ['class' => 'text', 'repr' => self::utf8((string)$v) ? $v : null,
                'hex' => bin2hex((string)$v)],
            default => ['class' => 'integer', 'repr' => (string)$v],
        };
    }

    /** @return array<string,mixed> */
    private static function numeric(mixed $v, int $class): array {
        $base = ['class' => 'null', 'repr' => null, 'ieee754' => null, 'decimalPlaces' => null, 'hex' => null,
            'status' => 'unverified', 'reason' => null];
        switch ($class) {
            case SQLITE3_FLOAT:
                $repr = self::floatRepr((float)$v);
                $places = preg_match('/^-?\d+\.(\d+)$/', $repr, $m) === 1 ? ($m[1] === '0' ? 0 : strlen($m[1])) : null;
                return ['class' => 'real', 'repr' => $repr, 'ieee754' => bin2hex(pack('E', (float)$v)), 'decimalPlaces' => $places,
                    'reason' => 'binary_floating_point_storage_precision_is_shortest_roundtrip_not_original_scale'] + $base;
            case SQLITE3_INTEGER:
                return ['class' => 'integer', 'repr' => (string)$v, 'reason' => 'integer_storage_scale_unknown'] + $base;
            case SQLITE3_TEXT:
                $ok = self::utf8((string)$v);
                return ['class' => 'text', 'repr' => $ok ? $v : null, 'hex' => $ok ? null : bin2hex((string)$v),
                    'reason' => 'non_numeric_text_in_numeric_column'] + $base;
            case SQLITE3_BLOB:
                return ['class' => 'blob', 'hex' => bin2hex((string)$v), 'reason' => 'blob_in_numeric_column'] + $base;
            default:
                return ['reason' => 'null_in_numeric_column'] + $base;
        }
    }

    /** Shortest decimal text that round-trips the double; locale-independent. */
    private static function floatRepr(float $f): string {
        $s = null;
        if ($f === 0.0 || (abs($f) < 1e15 && abs($f) >= 1e-9)) {
            for ($p = 0; $p <= 30; $p++) {
                $c = sprintf('%.' . $p . 'F', $f);
                if ((float)$c === $f) {
                    $s = $c;
                    break;
                }
            }
        }
        if ($s === null) {
            for ($p = 1; $p <= 17; $p++) {
                $s = sprintf('%.' . $p . 'E', $f);
                if ((float)$s === $f) {
                    break;
                }
            }
        }
        return !str_contains($s, '.') ? $s . '.0' : $s;
    }

    /** @param array<int,array<string,list<array<string,mixed>>>> $data */
    private function link(array &$data): void {
        $docs = [];
        $lines = [];
        foreach ($data as $cid => $c) {
            foreach ($c['documents'] as $r) {
                $docs[$r['id']] = ['company' => $cid, 'type' => $r['type'], 'deleted' => $r['deleted_at'] !== null];
            }
            foreach ($c['lines'] as $r) {
                $lines[$r['id']] = ['company' => $cid, 'type' => $r['type'], 'document' => $r['document_id']];
            }
        }
        foreach ($data as $cid => &$c) {
            foreach ($c['documents'] as &$r) {
                $p = $r['parent_id'];
                if (is_int($p) && $p !== 0) { // 0 is the no-parent sentinel; negative keys are valid references
                    if ($p === $r['id']) {
                        $r['anomalies'][] = 'parent_self_reference';
                    } elseif (!isset($docs[$p])) {
                        $r['anomalies'][] = 'parent_not_extracted';
                    } elseif ($docs[$p]['company'] !== $cid) {
                        $r['anomalies'][] = 'parent_company_mismatch';
                    }
                }
            }
            unset($r);
            foreach (['lines', 'itemTaxes', 'totals'] as $k) {
                foreach ($c[$k] as &$r) {
                    $d = is_int($r['document_id']) ? ($docs[$r['document_id']] ?? null) : null;
                    if (is_int($r['document_id'])) {
                        if ($d === null) {
                            $r['anomalies'][] = 'document_not_extracted';
                        } else {
                            $d['company'] !== $cid && $r['anomalies'][] = 'document_company_mismatch';
                            $d['type'] !== $r['type'] && $r['anomalies'][] = 'document_type_mismatch';
                            $d['deleted'] && $r['deleted_at'] === null && $r['anomalies'][] = 'parent_deleted_child_active';
                        }
                    }
                    if ($k === 'itemTaxes' && is_int($r['document_item_id'])) {
                        $l = $lines[$r['document_item_id']] ?? null;
                        if ($l === null) {
                            $r['anomalies'][] = 'line_not_extracted';
                        } else {
                            $l['company'] !== $cid && $r['anomalies'][] = 'line_company_mismatch';
                            $l['type'] !== $r['type'] && $r['anomalies'][] = 'line_type_mismatch';
                            $l['document'] !== $r['document_id'] && $r['anomalies'][] = 'line_document_mismatch';
                        }
                    }
                }
                unset($r);
            }
            foreach ($c as &$rows) {
                foreach ($rows as &$r) {
                    $a = array_values(array_unique($r['anomalies']));
                    sort($a, SORT_STRING);
                    $r['anomalies'] = $a;
                }
                unset($r);
            }
            unset($rows);
        }
        unset($c);
    }

    /**
     * @param array<int,mixed> $data
     * @return array<string,mixed>
     */
    private function keyed(array $data): array {
        $out = [];
        foreach ($data as $cid => $v) {
            $out[(string)$cid] = $v;
        }
        return $out;
    }
}
