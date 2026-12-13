<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Interchange;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;

/**
 * Pure conversion of the rows read by AkauntingDatabaseExtractor into the existing neutral
 * `librefinance.interchange.v1` manifest and chunks (same source system `akaunting`, same workspace
 * `<instance>:<company>` and native record IDs as the REST converter, so origins are stable across
 * both paths). No DB, network or filesystem access; no apply authority; no completeness claim beyond
 * the declared resources.
 *
 * - Every selected column is preserved verbatim as text under `fields.observed`.
 * - A money value becomes a money row only when its server text is a plain decimal with at most 4
 *   fractional digits and 15 significant digits and a three-letter currency exists in the row (or its
 *   parent document). FLOAT/DOUBLE columns never prove decimal intent, so anything else is NOT emitted
 *   as money: it is listed under `fields.absent` and in `report.ambiguities`.
 * - Over-long (>4096 bytes) or non-UTF-8 text is omitted with its length and SHA-256, never truncated.
 * - Dangling or cross-company references are omitted, marked `unresolved_reference` and counted.
 * - Layouts are not claimed (`fields.layout` is never set): every record stays unqualified evidence for
 *   core's review, mapping and confirmation.
 * - Exceeding a core bundle limit fails with `database_bundle_limit`; nothing is truncated.
 */
final class AkauntingDatabaseBundleConverter {
    public const SOURCE_SYSTEM = 'akaunting';
    private const RESOURCES = ['accounts', 'categories', 'items', 'contacts', 'bills', 'bill_lines', 'invoices',
        'invoice_lines', 'other_documents', 'other_document_lines', 'settlements'];
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;
    private const CHUNK_BYTES = 1000000;
    /** Core rejects a bundleJson string over this many bytes (stated by the pinned handoff; not read from core). */
    public const MAX_ENVELOPE_BYTES = 8388608;
    private const MAX_AMBIGUITY_LIST = 100;

    public function __construct(private readonly BundleValidator $validator = new BundleValidator()) {
    }

    /**
     * @param array{cutoff:string,companies:array<int,array<string,list<array<string,?string>>>>,
     *     storage:array<string,string>,unavailable:list<string>} $extraction
     * @return array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>,
     *     inspection:array<string,mixed>,report:array<string,mixed>}
     * @throws DomainException Stable code, never a source value.
     */
    public function convert(array $extraction, string $instanceId): array {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/D', $instanceId) !== 1) {
            $this->fail('database_invalid_instance');
        }
        $cutoff = $extraction['cutoff'] ?? '';
        if (!is_string($cutoff) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $cutoff) !== 1) {
            $this->fail('database_invalid_cutoff');
        }
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'records' => 0,
            'companies' => [], 'unavailable' => array_values($extraction['unavailable'] ?? []),
            'numericStorage' => $extraction['storage'] ?? []];
        $companies = $extraction['companies'] ?? [];
        ksort($companies, SORT_NUMERIC);
        $workspaces = [];
        $descriptors = [];
        $chunks = [];
        $total = 0;
        foreach ($companies as $company => $tables) {
            $label = $instanceId . ':' . (int)$company;
            $built = $this->company($label, $tables, $cutoff, $report);
            $resources = [];
            $counts = [];
            foreach (self::RESOURCES as $resource) {
                $records = $built[$resource] ?? [];
                $counts[$resource] = count($records);
                $resources[] = ['resource' => $resource, 'status' => $records === [] ? 'empty' : 'complete',
                    'count' => count($records)];
                $part = [];
                $size = 0;
                $flush = function () use (&$part, &$size, &$descriptors, &$chunks, &$total, $label, $resource): void {
                    if ($part === []) {
                        return;
                    }
                    $id = sprintf('chunk-%03d', count($descriptors) + 1);
                    $head = substr($this->encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $id,
                        'workspaceId' => $label, 'resource' => $resource, 'records' => []]), 0, -2);
                    $bytes = $head . implode(',', $part) . ']}';
                    $total += strlen($bytes);
                    if (count($descriptors) >= 256 || $total > self::MAX_ENVELOPE_BYTES) {
                        $this->fail('database_bundle_limit');
                    }
                    $chunks[$id] = $bytes;
                    $descriptors[] = ['id' => $id, 'workspaceId' => $label, 'resource' => $resource,
                        'count' => count($part), 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
                    $part = [];
                    $size = 0;
                };
                foreach ($records as $json) {
                    if (count($part) >= 250 || ($part !== [] && $size + strlen($json) + 200 > self::CHUNK_BYTES)) {
                        $flush();
                    }
                    $part[] = $json;
                    $size += strlen($json) + 1;
                }
                $flush();
            }
            $workspaces[] = ['id' => $label, 'resources' => $resources];
            $report['companies'][(string)$company] = $counts;
            $report['records'] += array_sum($counts);
        }
        $digest = hash('sha256', $cutoff . '|' . implode('|', array_column($descriptors, 'sha256')));
        $manifest = $this->encode(['format' => BundleValidator::FORMAT,
            'source' => ['system' => self::SOURCE_SYSTEM, 'instanceId' => $instanceId, 'version' => DatabaseSchema::PROTOCOL],
            'snapshotId' => 'db-' . substr($digest, 0, 32), 'cutoff' => $cutoff,
            'workspaces' => $workspaces, 'chunks' => $descriptors, 'artifacts' => []]);
        // The envelope (escaped manifest and chunks inside one JSON document) is what core receives.
        if (strlen(self::envelope(['manifest' => $manifest, 'chunks' => $chunks, 'artifacts' => []]))
            > self::MAX_ENVELOPE_BYTES) {
            $this->fail('database_bundle_limit');
        }
        $inspection = $this->validator->inspect($manifest, $chunks, []);
        if (($inspection['status'] ?? null) !== 'complete' || ($inspection['applyAuthorized'] ?? null) !== false
            || ($inspection['sourceAttested'] ?? null) !== false) {
            $this->fail('database_conversion_not_complete');
        }
        $report['sourceAttested'] = false;
        $report['applyAuthorized'] = false;
        return ['manifest' => $manifest, 'chunks' => $chunks, 'artifacts' => [], 'inspection' => $inspection,
            'report' => $report];
    }

    /** Single JSON document that carries the exact byte strings for supplying to core's review UI. */
    public static function envelope(array $result): string {
        return json_encode(['manifest' => $result['manifest'], 'chunks' => (object)$result['chunks'],
            'artifacts' => (object)$result['artifacts']], self::FLAGS);
    }

    /**
     * @param array<string,list<array<string,?string>>> $tables
     * @return array<string,list<string>> resource => encoded records
     */
    private function company(string $label, array $tables, string $cutoff, array &$report): array {
        $docRes = [];
        $docCurrency = [];
        foreach ($tables['documents'] ?? [] as $d) {
            $docRes[(string)$d['id']] = ['bill' => 'bills', 'invoice' => 'invoices'][(string)$d['type']] ?? 'other_documents';
            $docCurrency[(string)$d['id']] = $d['currency_code'];
        }
        $ids = [];
        $plan = [];
        foreach (DatabaseSchema::order() as $table) {
            $cfg = DatabaseSchema::tables()[$table];
            foreach ($tables[$table] ?? [] as $row) {
                if (preg_match('/^[0-9]{1,19}$/D', (string)$row['id']) !== 1) {
                    $this->fail('database_invalid_identity');
                }
                $resource = match ($table) {
                    'documents' => $docRes[(string)$row['id']],
                    'document_items' => ['bills' => 'bill_lines', 'invoices' => 'invoice_lines']
                        [$docRes[(string)$row['document_id']] ?? ''] ?? 'other_document_lines',
                    default => $cfg['resource'],
                };
                if (isset($ids[$resource][(string)$row['id']])) {
                    $this->fail('database_duplicate_identity');
                }
                $ids[$resource][(string)$row['id']] = true;
                $plan[] = [$table, $resource, $row];
            }
        }
        $context = ['ids' => $ids, 'docRes' => $docRes, 'docCurrency' => $docCurrency];
        $built = [];
        foreach ($plan as [$table, $resource, $row]) {
            $built[$resource][] = $this->encode($this->record($label, $table, $resource, $row, $context, $cutoff, $report));
        }
        return $built;
    }

    /** @return array<string,mixed> */
    private function record(string $label, string $table, string $resource, array $row, array $context,
        string $cutoff, array &$report): array {
        $cfg = DatabaseSchema::tables()[$table];
        $id = (string)$row['id'];
        $observed = [];
        $absent = [];
        foreach (array_keys($cfg['columns']) as $column) {
            $value = $row[$column] ?? null;
            if ($value !== null && str_starts_with($value, DatabaseSchema::LITERAL_MARKER)) {
                // The extractor escaped a genuine value that starts with NUL, so it cannot be confused with
                // an omission marker: restore it verbatim.
                $value = substr($value, strlen(DatabaseSchema::LITERAL_MARKER));
            } elseif ($value !== null
                && preg_match('/^\x00lfa-omitted:([0-9]{1,10}):([a-f0-9]{64})$/D', $value, $marker) === 1) {
                // The server withheld an over-long value and returned only its length and SHA-256.
                $absent[$column] = 'omitted_length_' . $marker[1] . '_sha256_' . $marker[2];
                continue;
            }
            if ($value === null) {
                $observed[$column] = null;
            } elseif (strlen($value) > 4096 || preg_match('//u', $value) !== 1) {
                // Never truncate: keep the length and digest as evidence of what was not carried.
                $absent[$column] = 'omitted_length_' . strlen($value) . '_sha256_' . hash('sha256', $value);
            } else {
                $observed[$column] = $value;
            }
        }
        $money = [];
        $shape = $this->unsupportedShape($table, $row);
        foreach ($cfg['money'] as $column => $currencySource) {
            $text = $row[$column] ?? null;
            if ($text === null) {
                $absent[$column] = 'null';
                continue;
            }
            if ($shape !== null) {
                // Transfer legs, splits and child rows cannot be proven complete (the transfers table is
                // not read): keep the raw text as evidence, never as ordinary settlement money.
                $absent[$column] = $shape;
                ++$report['ambiguityCount'];
                if (count($report['ambiguities']) < self::MAX_AMBIGUITY_LIST) {
                    $report['ambiguities'][] = ['workspaceId' => $label, 'resource' => $resource, 'id' => $id,
                        'column' => $column, 'reason' => $shape];
                }
                continue;
            }
            $currency = $this->currency($currencySource, $row, $context);
            $minor = $currency === null ? null : $this->minor($text);
            if ($minor === null) {
                // Not provably exact (or no currency evidence): kept as raw text, never emitted as money.
                $reason = $currency === null ? 'currency_unavailable' : 'ambiguous_amount';
                $absent[$column] = $reason;
                ++$report['ambiguityCount'];
                if (count($report['ambiguities']) < self::MAX_AMBIGUITY_LIST) {
                    $report['ambiguities'][] = ['workspaceId' => $label, 'resource' => $resource, 'id' => $id,
                        'column' => $column, 'reason' => $reason];
                }
                continue;
            }
            $money[] = ['role' => $column, 'minor' => $minor, 'currency' => $currency, 'scale' => 4];
        }
        $references = [];
        foreach ($cfg['refs'] as $column => [$target, $role, $type]) {
            $value = $row[$column] ?? null;
            if ($value === null || $value === '' || $value === '0') {
                continue;
            }
            $targetResource = $target === 'documents' ? ($context['docRes'][$value] ?? null) : $target;
            if ($targetResource === null || !isset($context['ids'][$targetResource][$value])) {
                // Absent or in another company: not a reference of this workspace.
                $absent[$column] = 'unresolved_reference';
                ++$report['unresolvedReferences'];
                continue;
            }
            $references[] = ['workspaceId' => $label, 'resource' => $targetResource, 'id' => $value,
                'role' => $role, 'type' => $type];
        }
        $enabled = array_key_exists('enabled', $cfg['columns']) ? ($row['enabled'] ?? null) : '1';
        if (!in_array($enabled, ['0', '1'], true)) {
            $this->fail('database_invalid_state');
        }
        $state = ($row['deleted_at'] ?? null) !== null ? 'deleted' : ($enabled === '0' ? 'archived' : 'active');
        $createdAt = $this->instant($row['created_at'] ?? null, $cutoff);
        $updatedAt = $this->instant($row['updated_at'] ?? null, $cutoff);
        if ($createdAt !== null && $updatedAt !== null && $updatedAt < $createdAt) {
            $updatedAt = null;
        }
        foreach (['created_at' => $createdAt, 'updated_at' => $updatedAt] as $column => $value) {
            if ($value === null && ($row[$column] ?? null) !== null) {
                $absent[$column] = 'timestamp_unqualified';
            }
        }
        ksort($row, SORT_STRING);
        $storage = [];
        foreach ($cfg['columns'] as $column => $class) {
            if (isset($report['numericStorage'][$table . '.' . $column])) {
                $storage[$column] = $report['numericStorage'][$table . '.' . $column];
            }
        }
        return ['id' => $id, 'version' => 'row-' . substr(hash('sha256', $table . '|' . serialize($row)), 0, 32),
            'kind' => (str_starts_with($resource, 'other_') || $shape !== null) ? 'source_only' : $cfg['kind'],
            'state' => $state,
            'createdAt' => $createdAt, 'updatedAt' => $updatedAt,
            'money' => $money, 'references' => $references, 'artifacts' => [],
            'fields' => (object)['observed' => (object)$observed,
                'unmapped' => (object)['status' => 'none', 'fields' => (object)[]],
                'absent' => (object)$absent,
                'evidence' => (object)['table' => $table, 'protocol' => DatabaseSchema::PROTOCOL,
                    'numeric_storage' => (object)$storage]]];
    }

    /**
     * Only plain `income`/`expense` transactions without parent or split are ordinary settlements.
     * Anything else (transfer legs, splits, children, unknown types) is unproven evidence.
     */
    private function unsupportedShape(string $table, array $row): ?string {
        if ($table !== 'transactions') {
            return null;
        }
        $type = $row['type'] ?? null;
        if (in_array($type, ['income-transfer', 'expense-transfer'], true)) {
            return 'unsupported_transfer_leg';
        }
        if (!in_array($type, ['income', 'expense'], true)) {
            return 'unsupported_transaction_type';
        }
        if (!in_array($row['parent_id'] ?? null, [null, '', '0'], true)
            || !in_array($row['split_id'] ?? null, [null, '', '0'], true)) {
            return 'unsupported_split_or_child';
        }
        return null;
    }

    private function currency(?string $source, array $row, array $context): ?string {
        if ($source === null) {
            return null;
        }
        $parts = explode(':', $source);
        $code = $parts[0] === 'col' ? ($row[$parts[1]] ?? null)
            : ($context['docCurrency'][(string)($row[$parts[1]] ?? '')] ?? null);
        return is_string($code) && preg_match('/^[A-Z]{3}$/D', $code) === 1 ? $code : null;
    }

    /** Exact minor units at scale 4 for a plain decimal text, or null when exactness is not provable. */
    private function minor(string $text): ?string {
        if (preg_match('/^(-?)(0|[1-9][0-9]*)(?:\.([0-9]{1,4}))?$/D', $text, $m) !== 1) {
            return null;
        }
        $fraction = $m[3] ?? '';
        if (strlen(ltrim($m[2] . $fraction, '0')) > 15) {
            return null;
        }
        $digits = ltrim($m[2] . str_pad($fraction, 4, '0'), '0');
        return $digits === '' ? '0' : $m[1] . $digits;
    }

    private function instant(?string $value, string $cutoff): ?string {
        if ($value === null) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $value) {
            return null;
        }
        $iso = $date->format('Y-m-d\TH:i:s\Z');
        return $iso <= $cutoff ? $iso : null;
    }

    private function encode(mixed $value): string {
        return json_encode($value, self::FLAGS);
    }

    private function fail(string $code): never {
        throw new DomainException($code);
    }
}
