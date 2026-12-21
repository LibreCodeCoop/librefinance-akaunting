<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Database;

/**
 * Pure description of the Akaunting tables read by the direct MySQL extractor and
 * the qualification of observed column metadata against it. No I/O, no framework.
 *
 * Column type classes (see TYPES): the observed COLUMN_TYPE must match exactly one
 * accepted spelling; anything else rejects the whole layout (fail closed).
 * `m4`/`m8`/`dbl` are monetary or numeric columns. FLOAT/DOUBLE storage is binary
 * floating point, so decimal intent is never proven by the schema: the converter
 * keeps the raw textual rendering and reports values it cannot read exactly.
 *
 * Settings (may hold secrets), company domains, attachment bytes and attachment
 * relationships are not extracted. Financial auxiliary rows and media metadata
 * are captured as source evidence, not inferred destination operations.
 * `transfers` and `reconciliations` are additionally verified as source-only
 * relationship evidence by CashRelationshipExtractor.
 */
final class DatabaseSchema {
    public const PROTOCOL = 'akaunting-direct-mysql-schema-v1';
    /** Legacy single-envelope collector limit, not a source scan or logical migration limit. */
    public const MAX_ROWS = 10000;
    public const PAGE = 100;
    /** Text values longer than this are never transferred: the server returns a length and SHA-256 marker. */
    public const MAX_VALUE_BYTES = 4096;
    /** Document notes are carried whole up to this many bytes (10000 characters of up to 4 bytes). */
    public const MAX_NOTES_BYTES = 40000;
    /** Input value bytes buffered by the legacy single-envelope collector only. */
    public const MAX_BYTES = 8388608;
    /** Prefix of the server-built marker standing in for an over-long value (starts with a NUL byte). */
    public const OMITTED_MARKER = "\0lfa-omitted:";
    /** Prefix the server adds to a genuine value that itself starts with NUL, so it can never look like a marker. */
    public const LITERAL_MARKER = "\0lfa-literal:";

    /** Data deliberately outside this extractor's verified coverage. */
    public const UNAVAILABLE = ['media_content', 'media_relationships', 'settings'];

    private const TYPES = [
        'id' => '/^(?:int|bigint)(?:\(\d{1,2}\))?(?: unsigned)?$/D',
        'int' => '/^(?:int|bigint|smallint)(?:\(\d{1,2}\))?(?: unsigned)?$/D',
        'bool' => '/^tinyint(?:\(\d{1,2}\))?$/D',
        'text' => '/^(?:varchar\(\d{1,5}\)|char\(\d{1,3}\)|text|mediumtext|longtext)$/D',
        'any' => '/^(?:varchar\(\d{1,5}\)|(?:int|bigint)(?:\(\d{1,2}\))?(?: unsigned)?)$/D',
        // Only TIMESTAMP is converted by the UTC session; a DATETIME holds an unlabeled local time, so it is
        // never accepted where the converter would label the value as a UTC instant.
        'ts' => '/^timestamp(?:\(\d\))?$/D',
        'dt' => '/^(?:timestamp|datetime)(?:\(\d\))?$/D',
        'm4' => '/^(?:double\(15,4\)|decimal\(\d{1,2},4\))$/D',
        'm8' => '/^(?:double\(15,8\)|decimal\(\d{1,2},8\))$/D',
        'dbl' => '/^double$/D',
        // MySQL JSON, or the LONGTEXT alias MariaDB uses for it.
        'json' => '/^(?:json|longtext|mediumtext|text)$/D',
    ];

    /**
     * Optional Field Studio custom-field module (per-record custom fields of invoices, bills and transactions).
     * Most installations do not have it: the extractor reads these tables only when every one of them exists
     * and qualifies; otherwise nothing of it is read and the extraction is unchanged. Only definitions and
     * values are read (never audits), and only the listed columns.
     */
    public const FIELD_STUDIO = 'field_studio';
    public const FIELD_STUDIO_DEFINITIONS = 'lcc_fieldstudio_definitions';
    public const FIELD_STUDIO_VALUES = 'lcc_fieldstudio_values';

    /** @return array<string,array{columns:array<string,string>}> Definitions before values. */
    public static function fieldStudioTables(): array {
        return [
            self::FIELD_STUDIO_DEFINITIONS => ['columns' => ['id' => 'id', 'company_id' => 'id',
                'entity_type' => 'text', 'field_key' => 'text', 'label' => 'text', 'field_type' => 'text',
                'options' => 'json', 'is_enabled' => 'bool', 'deleted_at' => 'ts']],
            self::FIELD_STUDIO_VALUES => ['columns' => ['id' => 'id', 'company_id' => 'id', 'entity_type' => 'text',
                'entity_id' => 'id', 'definition_id' => 'id', 'value' => 'text']],
        ];
    }

    /**
     * Optional extension state from the same observed metadata: `absent` (no table of it exists), `present`
     * (every table exists and qualifies like a required table) or `unqualified` (some exist but not all, or
     * a layout differs: it is then reported unavailable and never read).
     *
     * @param array<string,mixed> $metadata
     * @return 'absent'|'present'|'unqualified'
     */
    public static function fieldStudioState(array $metadata): string {
        $tables = is_array($metadata['tables'] ?? null) ? $metadata['tables'] : [];
        $found = array_intersect_key($tables, self::fieldStudioTables());
        if ($found === []) {
            return 'absent';
        }
        if (count($found) !== count(self::fieldStudioTables())) {
            return 'unqualified';
        }
        return self::qualifyTables(self::fieldStudioTables(), $tables)['problems'] === [] ? 'present' : 'unqualified';
    }

    private const STAMPS = ['created_from' => 'text', 'created_by' => 'any', 'created_at' => 'ts',
        'updated_at' => 'ts', 'deleted_at' => 'ts'];

    /**
     * table => resource (null: chosen per row), kind, columns, money (column => currency source), refs.
     * Currency source: `col:<column>`, `parent:<fk column>:<table>` or null (no currency evidence in the row).
     * Reference spec: [target table, role, type]; target `documents` resolves per document type.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function tables(): array {
        $stamps = self::STAMPS;
        return [
            'accounts' => ['resource' => 'accounts', 'kind' => 'master_data', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'type' => 'text', 'name' => 'text',
                    'number' => 'text', 'currency_code' => 'text', 'opening_balance' => 'm4',
                    'bank_name' => 'text', 'bank_phone' => 'text', 'bank_address' => 'text', 'enabled' => 'bool'] + $stamps,
                'money' => ['opening_balance' => 'col:currency_code'], 'refs' => []],
            'categories' => ['resource' => 'categories', 'kind' => 'master_data', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'code' => 'text', 'name' => 'text', 'type' => 'text',
                    'color' => 'text', 'description' => 'text', 'enabled' => 'bool', 'parent_id' => 'id'] + $stamps,
                'money' => [], 'refs' => ['parent_id' => ['categories', 'parent_category', 'reference']]],
            'items' => ['resource' => 'items', 'kind' => 'master_data', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'type' => 'text', 'name' => 'text', 'sku' => 'text',
                    'description' => 'text', 'sale_price' => 'dbl', 'purchase_price' => 'dbl', 'category_id' => 'id',
                    'enabled' => 'bool'] + $stamps,
                'money' => ['sale_price' => null, 'purchase_price' => null],
                'refs' => ['category_id' => ['categories', 'category', 'reference']]],
            'contacts' => ['resource' => 'contacts', 'kind' => 'master_data', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'type' => 'text', 'name' => 'text', 'email' => 'text',
                    'user_id' => 'int', 'category_id' => 'id', 'tax_number' => 'text', 'phone' => 'text',
                    'address' => 'text', 'city' => 'text', 'zip_code' => 'text', 'state' => 'text',
                    'country' => 'text', 'website' => 'text', 'currency_code' => 'text', 'enabled' => 'bool',
                    'reference' => 'text'] + $stamps,
                'money' => [], 'refs' => ['category_id' => ['categories', 'category', 'reference']]],
            'documents' => ['resource' => null, 'kind' => 'commercial_document', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'type' => 'text', 'document_number' => 'text',
                    'order_number' => 'text', 'status' => 'text', 'issued_at' => 'dt', 'due_at' => 'dt',
                    'amount' => 'm4', 'currency_code' => 'text', 'currency_rate' => 'm8', 'discount_type' => 'text',
                    'discount_rate' => 'm4', 'category_id' => 'id', 'contact_id' => 'id', 'contact_name' => 'text',
                    'contact_email' => 'text', 'contact_tax_number' => 'text', 'contact_phone' => 'text',
                    'contact_address' => 'text', 'contact_city' => 'text', 'contact_zip_code' => 'text',
                    'contact_state' => 'text', 'contact_country' => 'text', 'title' => 'text', 'subheading' => 'text',
                    'notes' => 'text', 'footer' => 'text', 'template' => 'text', 'color' => 'text',
                    'parent_id' => 'id'] + $stamps,
                'money' => ['amount' => 'col:currency_code'],
                'refs' => ['category_id' => ['categories', 'category', 'reference'],
                    'contact_id' => ['contacts', 'contact', 'reference']]],
            'document_items' => ['resource' => null, 'kind' => 'commercial_document', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'type' => 'text', 'document_id' => 'id',
                    'item_id' => 'id', 'category_id' => 'id', 'name' => 'text', 'description' => 'text', 'sku' => 'text',
                    'quantity' => 'dbl', 'price' => 'm4', 'tax' => 'm4', 'discount_type' => 'text',
                    'discount_rate' => 'm4', 'total' => 'm4'] + $stamps,
                'money' => ['price' => 'parent:document_id:documents', 'tax' => 'parent:document_id:documents',
                    'total' => 'parent:document_id:documents'],
                'refs' => ['document_id' => ['documents', 'document', 'parent'],
                    'item_id' => ['items', 'item', 'reference'],
                    'category_id' => ['categories', 'category', 'reference']]],
            // Auxiliary source evidence; no canonical fiscal or payment semantics are inferred.
            'taxes' => ['resource' => 'taxes', 'kind' => 'source_only', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'name' => 'text', 'rate' => 'm4',
                    'type' => 'text', 'enabled' => 'bool'] + $stamps,
                'money' => [], 'refs' => []],
            'document_totals' => ['resource' => 'document_totals', 'kind' => 'source_only', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'type' => 'text', 'document_id' => 'id',
                    'code' => 'text', 'name' => 'text', 'amount' => 'm4', 'sort_order' => 'int'] + $stamps,
                'money' => [], 'refs' => ['document_id' => ['documents', 'document', 'reference']]],
            'document_item_taxes' => ['resource' => 'document_item_taxes', 'kind' => 'source_only', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'type' => 'text', 'document_id' => 'id',
                    'document_item_id' => 'id', 'tax_id' => 'id', 'name' => 'text', 'rate' => 'm4',
                    'amount' => 'm4'] + $stamps,
                'money' => [], 'refs' => ['document_id' => ['documents', 'document', 'reference'],
                    'document_item_id' => ['document_items', 'document_item', 'reference'],
                    'tax_id' => ['taxes', 'tax', 'reference']]],
            'transactions' => ['resource' => 'settlements', 'kind' => 'settlement', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'type' => 'text', 'number' => 'text',
                    'paid_at' => 'dt', 'amount' => 'm4', 'currency_code' => 'text', 'currency_rate' => 'm8',
                    'account_id' => 'id', 'document_id' => 'id', 'contact_id' => 'id', 'category_id' => 'id',
                    'description' => 'text', 'payment_method' => 'text', 'reference' => 'text', 'parent_id' => 'int',
                    'split_id' => 'id', 'reconciled' => 'bool'] + $stamps,
                'money' => ['amount' => 'col:currency_code'],
                'refs' => ['account_id' => ['accounts', 'account', 'reference'],
                    'category_id' => ['categories', 'category', 'reference'],
                    'contact_id' => ['contacts', 'contact', 'reference'],
                    'document_id' => ['documents', 'document', 'reference']]],
            'item_taxes' => ['resource' => 'item_taxes', 'kind' => 'source_only', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'item_id' => 'id', 'tax_id' => 'id'] + $stamps,
                'money' => [], 'refs' => ['item_id' => ['items', 'item', 'reference'],
                    'tax_id' => ['taxes', 'tax', 'reference']]],
            // Explicit transfer rows: the only evidence that two transactions are the legs of one transfer.
            // Source-only: no posting, balance or destination journal is derived from them.
            'transfers' => ['resource' => 'transfers', 'kind' => 'source_only', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'expense_transaction_id' => 'id',
                    'income_transaction_id' => 'id'] + $stamps,
                'money' => [],
                'refs' => ['expense_transaction_id' => ['transactions', 'expense_leg', 'reference'],
                    'income_transaction_id' => ['transactions', 'income_leg', 'reference']]],
            // Historical reconciliation sessions. The `transactions` membership text is kept verbatim; only a
            // format the analyzer positively recognizes is ever turned into member references.
            'reconciliations' => ['resource' => 'reconciliations', 'kind' => 'source_only', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'account_id' => 'id', 'started_at' => 'dt',
                    'ended_at' => 'dt', 'closing_balance' => 'm4', 'transactions' => 'text',
                    'reconciled' => 'bool'] + $stamps,
                'money' => [],
                'refs' => ['account_id' => ['accounts', 'account', 'reference']]],
            'currencies' => ['resource' => 'currencies', 'kind' => 'source_only', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'name' => 'text', 'code' => 'text',
                    'rate' => 'm8', 'precision' => 'text', 'symbol' => 'text', 'symbol_first' => 'int',
                    'decimal_mark' => 'text', 'thousands_separator' => 'text', 'enabled' => 'bool'] + $stamps,
                'money' => [], 'refs' => []],
            'media' => ['resource' => 'media', 'kind' => 'source_only', 'scope' => 'company_id',
                'columns' => ['id' => 'id', 'company_id' => 'id', 'disk' => 'text', 'directory' => 'text',
                    'filename' => 'text', 'extension' => 'text', 'mime_type' => 'text', 'aggregate_type' => 'text',
                    'size' => 'int', 'variant_name' => 'text', 'original_media_id' => 'id'] + $stamps,
                'money' => [], 'refs' => ['original_media_id' => ['media', 'original_media', 'reference']]],
        ];
    }

    /** Extraction order: parents before children (documents before their lines before settlements). */
    public static function order(): array {
        return ['accounts', 'categories', 'items', 'contacts', 'documents', 'document_items',
            'taxes', 'document_totals', 'document_item_taxes', 'transactions',
            'item_taxes', 'transfers', 'reconciliations', 'currencies', 'media'];
    }

    /** @return list<string> Stable per-table select list (explicit columns only). */
    public static function columns(string $table): array {
        return array_keys((self::tables()[$table] ?? self::fieldStudioTables()[$table])['columns']);
    }

    /**
     * @param array<string,mixed> $metadata `tables` => name (without prefix) => [engine, columns[]] where each
     *     column carries COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY and EXTRA, as in information_schema.
     * @return array{ok:bool,problems:list<string>,storage:array<string,string>}
     *     problems are `table`, `table.column` or `table.column:reason` names only, never values.
     */
    public static function qualify(array $metadata): array {
        $tables = is_array($metadata['tables'] ?? null) ? $metadata['tables'] : [];
        $required = self::tables() + ['companies' => ['columns' => ['id' => 'id', 'enabled' => 'bool',
            'created_at' => 'ts', 'updated_at' => 'ts', 'deleted_at' => 'ts'], 'money' => []]];
        $q = self::qualifyTables($required, $tables);
        return ['ok' => $q['problems'] === [], 'problems' => $q['problems'], 'storage' => $q['storage']];
    }

    /**
     * @param array<string,array<string,mixed>> $required
     * @param array<string,mixed> $tables
     * @return array{problems:list<string>,storage:array<string,string>}
     */
    private static function qualifyTables(array $required, array $tables): array {
        $problems = [];
        $storage = [];
        foreach ($required as $table => $spec) {
            $observed = $tables[$table] ?? null;
            if (!is_array($observed) || !is_array($observed['columns'] ?? null)) {
                $problems[] = $table . ':missing_table';
                continue;
            }
            if (strtolower((string)($observed['engine'] ?? '')) !== 'innodb') {
                // Only a transactional engine can provide the consistent snapshot this extractor promises.
                $problems[] = $table . ':engine_not_innodb';
            }
            $byName = [];
            foreach ($observed['columns'] as $column) {
                if (is_array($column) && is_string($column['COLUMN_NAME'] ?? null)) {
                    $byName[strtolower($column['COLUMN_NAME'])] = $column;
                }
            }
            foreach ($spec['columns'] as $name => $class) {
                $column = $byName[$name] ?? null;
                if ($column === null) {
                    $problems[] = $table . '.' . $name . ':missing_column';
                    continue;
                }
                $type = strtolower((string)($column['COLUMN_TYPE'] ?? ''));
                if (preg_match(self::TYPES[$class], $type) !== 1) {
                    $problems[] = $table . '.' . $name . ':unexpected_type';
                    continue;
                }
                if (in_array($class, ['m4', 'm8', 'dbl'], true)) {
                    $storage[$table . '.' . $name] = $type;
                }
            }
            if (($byName['id']['COLUMN_KEY'] ?? null) !== 'PRI') {
                $problems[] = $table . '.id:not_primary_key';
            } else {
                // COLUMN_KEY is PRI for every member of a composite key; keyset paging on `id` alone would
                // then skip rows that share the boundary id.
                foreach ($byName as $name => $column) {
                    if ($name !== 'id' && ($column['COLUMN_KEY'] ?? null) === 'PRI') {
                        $problems[] = $table . '.id:not_unique_primary_key';
                        break;
                    }
                }
            }
        }
        sort($problems, SORT_STRING);
        return ['problems' => $problems, 'storage' => $storage];
    }

    /** True when the stored type is a binary float, whose decimal intent the schema cannot prove. */
    public static function isBinaryFloat(string $columnType): bool {
        return str_starts_with(strtolower($columnType), 'double') || str_starts_with(strtolower($columnType), 'float');
    }

    /** Largest text value of a column that the server transfers; longer values come back as a length and digest. */
    public static function valueLimit(string $table, string $column): int {
        return $table === 'documents' && $column === 'notes' ? self::MAX_NOTES_BYTES : self::MAX_VALUE_BYTES;
    }
}
