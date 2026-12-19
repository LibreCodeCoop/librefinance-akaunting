<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Interchange;

use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;

/**
 * Projection of the optional Field Studio custom-field module into the core neutral layouts
 * `custom_field_definitions` and `custom_field_values` (staged capture only). Pure: no I/O besides the
 * company-scoped lookup of the same read-only snapshot.
 *
 * - One definition per entity kind and key: a deleted or disabled definition, an unsupported entity, key,
 *   label, type or option list, and a second definition with the same kind and key are dropped and counted.
 *   A definition is never imported as required (its entities already exist without values).
 * - A value is carried only for a qualified definition of the same entity type, for an existing source
 *   record of that type (a document of the same type, archived history included, or a live transaction), and
 *   only when its text is exactly what the core type accepts; nothing is trimmed, rounded or defaulted.
 *   Anything else is dropped and counted under report.fieldStudio.dropped. A carried value whose entity the
 *   destination did not import (a withheld document, a transaction without a posted journal) is withheld by
 *   the core with its own reason. A value of a transfer transaction is dropped (value_entity_transfer): a
 *   transfer posts a transfer journal, never the transaction journal a value targets.
 * - Record IDs are the source row IDs; a journal value names the source transaction ID, which is the ID of
 *   its movement or historical payment and therefore of its historical journal.
 */
final class FieldStudioProjection {
    public const DEFINITION_LAYOUT = 'librefinance.neutral.custom_field_definition.v1';
    public const VALUE_LAYOUT = 'librefinance.neutral.custom_field_value.v1';
    /** Source entity type => core custom-field entity kind (a transaction's value goes to its journal). */
    public const ENTITIES = ['invoice' => 'invoice', 'bill' => 'bill', 'transaction' => 'journal'];
    /** Source field type => closest core field type. A percentage is a plain decimal number. */
    public const TYPES = ['text' => 'text', 'textarea' => 'textarea', 'percent' => 'number', 'number' => 'number',
        'decimal' => 'number', 'integer' => 'integer', 'boolean' => 'boolean', 'select' => 'select',
        'date' => 'date', 'email' => 'email', 'url' => 'url'];
    private const ID = '/^[1-9][0-9]{0,19}$/D';

    /** @var array<string,array<string,array{source:string,kind:string,key:string,type:string,options:list<string>}|string>> */
    private array $definitions = [];
    /** @var array<string,array<string,string>> company label => kind and key => definition ID */
    private array $identities = [];

    /**
     * @param list<array<string,?string>> $page rows of one Field Studio table, in primary-key order
     * @param callable(string,string,list<string>):iterable $lookup
     * @param array{definitions:int,values:int,dropped:array<string,int>} $stats
     * @return array<string,list<array<string,mixed>>>
     */
    public function page(string $table, array $page, callable $lookup, string $label, array &$stats): array {
        return $table === DatabaseSchema::FIELD_STUDIO_DEFINITIONS
            ? ['custom_field_definitions' => $this->definitions($page, $label, $stats)]
            : ['custom_field_values' => $this->values($page, $lookup, $label, $stats)];
    }

    private function definitions(array $page, string $label, array &$stats): array {
        $out = [];
        foreach ($page as $row) {
            $id = (string)$row['id'];
            $entity = self::text($row['entity_type'] ?? null);
            $key = self::text($row['field_key'] ?? null);
            $name = self::text($row['label'] ?? null);
            $sourceType = self::text($row['field_type'] ?? null);
            $type = self::TYPES[$sourceType ?? ''] ?? null;
            $options = $type === 'select' ? self::options(self::text($row['options'] ?? null)) : [];
            $reason = match (true) {
                ($row['deleted_at'] ?? null) !== null => 'definition_deleted',
                ($row['is_enabled'] ?? null) !== '1' => 'definition_disabled',
                !isset(self::ENTITIES[$entity ?? '']) => 'definition_entity_unsupported',
                $key === null || preg_match('/^[a-z][a-z0-9_]{1,39}$/D', $key) !== 1 => 'definition_key_unsupported',
                !self::exact($name, 100) => 'definition_label_unqualified',
                $type === null => 'definition_type_unsupported',
                $options === null => 'definition_options_unqualified',
                isset($this->identities[$label][self::ENTITIES[$entity] . "\0" . $key]) => 'definition_duplicate',
                default => null,
            };
            if ($reason !== null) {
                $this->definitions[$label][$id] = $reason;
                $stats['dropped'][$reason] = ($stats['dropped'][$reason] ?? 0) + 1;
                continue;
            }
            $kind = self::ENTITIES[$entity];
            $this->identities[$label][$kind . "\0" . $key] = $id;
            $this->definitions[$label][$id] = ['source' => $entity, 'kind' => $kind, 'key' => $key,
                'type' => $type, 'options' => $options];
            $canonical = ['layout' => self::DEFINITION_LAYOUT, 'key' => $key, 'label' => $name,
                'field_type' => $type, 'entity_kind' => $kind, 'required' => false]
                + ($type === 'select' ? ['options' => $options] : []);
            ksort($row, SORT_STRING);
            $out[] = ['id' => $id,
                'version' => 'cfd-' . substr(hash('sha256', 'custom_field_definitions|' . serialize([$row, $canonical])), 0, 32),
                'kind' => 'master_data', 'state' => 'active', 'createdAt' => null, 'updatedAt' => null,
                'money' => [], 'references' => [], 'artifacts' => [],
                'fields' => (object)($canonical + ['evidence' => (object)[
                    'table' => DatabaseSchema::FIELD_STUDIO_DEFINITIONS, 'protocol' => DatabaseSchema::PROTOCOL,
                    'source_attested' => false, 'source_entity_type' => $entity, 'source_field_type' => $sourceType]])];
            ++$stats['definitions'];
        }
        return $out;
    }

    private function values(array $page, callable $lookup, string $label, array &$stats): array {
        // Bounded, company-scoped lookups of the entities this page names (one source page at most).
        $wanted = ['documents' => [], 'transactions' => []];
        foreach ($page as $row) {
            $definition = $this->definitions[$label][(string)($row['definition_id'] ?? '')] ?? null;
            $entityId = (string)($row['entity_id'] ?? '');
            if (is_array($definition) && preg_match(self::ID, $entityId) === 1) {
                $wanted[$definition['kind'] === 'journal' ? 'transactions' : 'documents'][$entityId] = true;
            }
        }
        $found = ['documents' => [], 'transactions' => []];
        foreach ($wanted as $table => $ids) {
            foreach (array_chunk(array_map('strval', array_keys($ids)), DatabaseSchema::PAGE) as $part) {
                foreach ($lookup($table, 'id', $part) as $entity) {
                    $found[$table][(string)$entity['id']] = $entity;
                }
            }
        }
        // A transaction named by any transfer (verified or not, even deleted) is a transfer leg, never an
        // ordinary movement: its journal (if any) is a transfer journal, which never receives a value.
        $transfers = [];
        $transactionIds = array_map('strval', array_keys($found['transactions']));
        foreach (['expense_transaction_id', 'income_transaction_id'] as $column) {
            foreach (array_chunk($transactionIds, DatabaseSchema::PAGE) as $part) {
                foreach ($lookup('transfers', $column, $part) as $transfer) {
                    $transfers[(string)($transfer[$column] ?? '')] = true;
                }
            }
        }
        $out = [];
        foreach ($page as $row) {
            $id = (string)$row['id'];
            $definition = $this->definitions[$label][(string)($row['definition_id'] ?? '')] ?? null;
            $entityId = (string)($row['entity_id'] ?? '');
            $raw = $row['value'] ?? null;
            $entity = null;
            if (is_array($definition)) {
                $entity = $definition['kind'] === 'journal' ? ($found['transactions'][$entityId] ?? null)
                    : ($found['documents'][$entityId] ?? null);
            }
            $value = is_array($definition) && is_string($raw) ? self::typed($definition, self::text($raw)) : null;
            $reason = match (true) {
                $definition === null => 'value_definition_unknown',
                is_string($definition) => 'value_definition_withheld',
                ($row['entity_type'] ?? null) !== $definition['source'] => 'value_entity_type_mismatch',
                $raw === null || $raw === '' => 'value_empty',
                str_starts_with($raw, DatabaseSchema::OMITTED_MARKER) => 'value_omitted',
                $value === null => 'value_invalid',
                $entity === null => 'value_entity_unknown',
                $definition['kind'] !== 'journal' && ($entity['type'] ?? null) !== $definition['source']
                    => 'value_entity_type_mismatch',
                // A deleted transaction never becomes a movement or payment, so it has no journal.
                $definition['kind'] === 'journal' && ($entity['deleted_at'] ?? null) !== null => 'value_entity_deleted',
                $definition['kind'] === 'journal' && isset($transfers[$entityId]) => 'value_entity_transfer',
                default => null,
            };
            if ($reason !== null) {
                $stats['dropped'][$reason] = ($stats['dropped'][$reason] ?? 0) + 1;
                continue;
            }
            $canonical = ['layout' => self::VALUE_LAYOUT, 'entity_kind' => $definition['kind'],
                'entity_id' => $entityId, 'definition_key' => $definition['key'], 'value' => $value];
            ksort($row, SORT_STRING);
            $out[] = ['id' => $id,
                'version' => 'cfv-' . substr(hash('sha256', 'custom_field_values|' . serialize([$row, $canonical])), 0, 32),
                'kind' => 'master_data', 'state' => 'active', 'createdAt' => null, 'updatedAt' => null,
                'money' => [], 'references' => [], 'artifacts' => [],
                'fields' => (object)($canonical + ['evidence' => (object)[
                    'table' => DatabaseSchema::FIELD_STUDIO_VALUES, 'protocol' => DatabaseSchema::PROTOCOL,
                    'source_attested' => false, 'definition_id' => (string)$row['definition_id'],
                    'source_entity_type' => $definition['source']]])];
            ++$stats['values'];
        }
        return $out;
    }

    /** Source text with the extractor's NUL escape restored; an omitted (over-long) value stays a marker. */
    private static function text(?string $value): ?string {
        if ($value !== null && str_starts_with($value, DatabaseSchema::LITERAL_MARKER)) {
            return substr($value, strlen(DatabaseSchema::LITERAL_MARKER));
        }
        return $value;
    }

    /** Non-empty valid UTF-8 without control characters or outer spaces, within $max characters. */
    private static function exact(?string $value, int $max): bool {
        return $value !== null && $value !== '' && preg_match('//u', $value) === 1
            && preg_match('/[\x00-\x1F\x7F]/', $value) === 0 && trim($value) === $value && mb_strlen($value) <= $max;
    }

    /** @return ?list<string> Select options exactly as the core accepts them (1..15 distinct labels). */
    private static function options(?string $json): ?array {
        if ($json === null || str_starts_with($json, DatabaseSchema::OMITTED_MARKER)) {
            return null;
        }
        try {
            $options = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($options) || !array_is_list($options) || $options === [] || count($options) > 15) {
            return null;
        }
        foreach ($options as $option) {
            if (!is_string($option) || !self::exact($option, 80)) {
                return null;
            }
        }
        return count(array_unique($options)) === count($options) ? $options : null;
    }

    /**
     * The exact neutral text of a value for the core type, or null when the core would not accept it
     * unchanged (a boolean becomes exactly "true" or "false").
     *
     * @param array{type:string,options:list<string>} $definition
     */
    private static function typed(array $definition, ?string $v): ?string {
        if ($v === null || $v === '' || preg_match('//u', $v) !== 1) {
            return null;
        }
        $ok = match ($definition['type']) {
            'text' => trim($v) === $v && mb_strlen($v) <= 500,
            'textarea' => trim($v) === $v && mb_strlen($v) <= 2000,
            'number' => preg_match('/^-?(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,4})?$/D', $v) === 1,
            'integer' => preg_match('/^-?(?:0|[1-9][0-9]{0,11})$/D', $v) === 1,
            'boolean' => in_array($v, ['0', '1', 'true', 'false'], true),
            'select' => in_array($v, $definition['options'], true),
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]),
            'email' => mb_strlen($v) <= 190 && filter_var($v, FILTER_VALIDATE_EMAIL) !== false,
            'url' => strlen($v) <= 400 && preg_match('~^https?://~i', $v) === 1 && filter_var($v, FILTER_VALIDATE_URL) !== false,
            default => false,
        };
        if (!$ok) {
            return null;
        }
        return $definition['type'] === 'boolean' ? (in_array($v, ['1', 'true'], true) ? 'true' : 'false') : $v;
    }
}
