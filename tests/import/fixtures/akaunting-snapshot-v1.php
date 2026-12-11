<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/*
 * Disposable SYNTHETIC SQLite snapshot for the snapshot extractor. Every value is invented.
 * The DDL below is written by hand, independently of lib/Import/Snapshot/SnapshotSchema.php,
 * and the expectations are hand-listed from the rows (not produced by the extractor).
 *
 * 'build' => static function (string $path, array $options = []): void
 *   options: skipTable (string), skipColumn ([table, column]), retype ([table, column, newType])
 */
$ddl = [
    'documents' => ['id INTEGER NOT NULL PRIMARY KEY', 'company_id INTEGER NOT NULL', 'type varchar NOT NULL',
        'document_number varchar NOT NULL', 'order_number varchar', 'status varchar NOT NULL', 'issued_at datetime NOT NULL',
        'due_at datetime NOT NULL', 'amount float NOT NULL', 'currency_code varchar NOT NULL', 'currency_rate float NOT NULL',
        'category_id INTEGER NOT NULL', 'contact_id INTEGER NOT NULL', 'contact_name varchar NOT NULL', 'contact_email varchar',
        'contact_tax_number varchar', 'contact_phone varchar', 'contact_address TEXT', 'contact_city varchar',
        'contact_zip_code varchar', 'contact_state varchar', 'contact_country varchar', 'notes TEXT', 'footer TEXT',
        'parent_id INTEGER NOT NULL', 'created_from varchar', 'created_by INTEGER', 'created_at datetime', 'updated_at datetime',
        'deleted_at datetime', 'title varchar', 'subheading varchar', 'template varchar', 'color varchar',
        'discount_type varchar', 'discount_rate float'],
    'document_items' => ['id INTEGER NOT NULL PRIMARY KEY', 'company_id INTEGER NOT NULL', 'type varchar NOT NULL',
        'document_id INTEGER NOT NULL', 'item_id INTEGER', 'name varchar NOT NULL', 'description TEXT', 'sku varchar',
        'quantity float NOT NULL', 'price float NOT NULL', 'tax float NOT NULL', 'discount_type varchar NOT NULL',
        'discount_rate float NOT NULL', 'total float NOT NULL', 'created_from varchar', 'created_by INTEGER',
        'created_at datetime', 'updated_at datetime', 'deleted_at datetime', 'category_id INTEGER'],
    'document_item_taxes' => ['id INTEGER NOT NULL PRIMARY KEY', 'company_id INTEGER NOT NULL', 'type varchar NOT NULL',
        'document_id INTEGER NOT NULL', 'document_item_id INTEGER NOT NULL', 'tax_id INTEGER NOT NULL', 'name varchar NOT NULL',
        'amount float NOT NULL', 'created_from varchar', 'created_by INTEGER', 'created_at datetime', 'updated_at datetime',
        'deleted_at datetime', 'rate float NOT NULL'],
    'document_totals' => ['id INTEGER NOT NULL PRIMARY KEY', 'company_id INTEGER NOT NULL', 'type varchar NOT NULL',
        'document_id INTEGER NOT NULL', 'code varchar', 'name varchar NOT NULL', 'amount float NOT NULL',
        'sort_order INTEGER NOT NULL', 'created_from varchar', 'created_by INTEGER', 'created_at datetime',
        'updated_at datetime', 'deleted_at datetime'],
];

$t = static fn(string $date): string => $date . ' 00:00:00';
$doc = static fn(int $id, int $company, string $type, string $number, array $more = []): array => $more + [
    'id' => $id, 'company_id' => $company, 'type' => $type, 'document_number' => $number, 'status' => 'sent',
    'issued_at' => $t('2025-01-10'), 'due_at' => $t('2025-02-10'), 'amount' => 10.1, 'currency_code' => 'USD',
    'currency_rate' => 1.0, 'contact_id' => 7, 'contact_name' => 'SYNTHETIC-CONTACT-NAME',
    'contact_email' => 'private@example.invalid', 'notes' => 'PRIVATE-NOTE', 'parent_id' => 0,
    'created_at' => '2025-01-10 09:00:00',
];
$line = static fn(int $id, int $company, string $type, int $document, array $more = []): array => $more + [
    'id' => $id, 'company_id' => $company, 'type' => $type, 'document_id' => $document, 'name' => 'Line ' . $id,
    'description' => 'PRIVATE-DESCRIPTION', 'sku' => 'PRIVATE-SKU', 'quantity' => 1.0, 'price' => 1.0, 'total' => 1.0,
    'created_at' => '2025-01-10 09:00:00',
];
$tax = static fn(int $id, int $company, string $type, int $document, int $itemId, array $more = []): array => $more + [
    'id' => $id, 'company_id' => $company, 'type' => $type, 'document_id' => $document, 'document_item_id' => $itemId,
    'tax_id' => 5, 'name' => 'VAT', 'amount' => 0.6, 'rate' => 10.0, 'created_at' => '2025-01-10 09:00:00',
];
$total = static fn(int $id, int $company, string $type, int $document, ?string $code, array $more = []): array => $more + [
    'id' => $id, 'company_id' => $company, 'type' => $type, 'document_id' => $document, 'code' => $code,
    'name' => 'Total ' . $id, 'amount' => 1.0, 'sort_order' => $id, 'created_at' => '2025-01-10 09:00:00',
];

$rows = [
    'documents' => [
        $doc(1, 1, 'invoice', 'INV-001', ['discount_type' => 'percentage', 'discount_rate' => 10.0]),
        $doc(2, 1, 'bill', 'BILL-001', ['amount' => 0.1 + 0.2, 'status' => 'paid']),
        $doc(3, 1, 'invoice', 'INV-DEL', ['amount' => 'n/a', 'status' => 'cancelled', 'deleted_at' => '2025-06-01 00:00:00']),
        $doc(4, 1, 'invoice', 'INV-LATE', ['created_at' => '2026-02-01 00:00:00']),
        $doc(5, 1, 'estimate', 'EST-001'),
        $doc(6, 1, 'invoice', 'INV-ORPHAN', ['parent_id' => 99, 'created_at' => '2025-12-31 23:59:59',
            'updated_at' => '2026-03-01 00:00:00']),
        $doc(7, 1, 'invoice', 'INV-NODATE', ['created_at' => null]),
        $doc(8, 2, 'invoice', 'INV-B1', ['amount' => 25.5, 'currency_code' => 'EUR']),
        $doc(9, 2, 'bill', 'BILL-B1', ['parent_id' => 1]),
        $doc(10, 3, 'invoice', 'FOREIGN-TENANT-MARKER', ['amount' => 999.99]),
    ],
    'document_items' => [
        $line(1, 1, 'invoice', 1, ['quantity' => 1.5, 'price' => 4.0, 'total' => 6.0, 'discount_type' => 'percentage', 'discount_rate' => 10.0]),
        $line(2, 1, 'invoice', 1, ['quantity' => 0.333, 'price' => 10.1, 'total' => 3.3633]),
        $line(3, 1, 'bill', 2, ['quantity' => 2.0, 'price' => 0.1, 'total' => 0.2]),
        $line(4, 1, 'invoice', 3),
        $line(5, 1, 'invoice', 10),
        $line(6, 2, 'invoice', 1),
        $line(7, 1, 'bill', 1),
        $line(8, 1, 'invoice', 1, ['created_at' => '2026-03-01 00:00:00']),
        $line(9, 3, 'invoice', 10, ['name' => 'FOREIGN-TENANT-MARKER']),
        $line(10, 3, 'invoice', 1),
        $line(11, 2, 'invoice', 8, ['quantity' => 'two', 'price' => 8.5, 'total' => 25.5]),
    ],
    'document_item_taxes' => [
        $tax(1, 1, 'invoice', 1, 1),
        $tax(2, 1, 'invoice', 1, 2, ['tax_id' => 6, 'name' => 'Service', 'amount' => 0.33633, 'rate' => 5.0]),
        $tax(3, 1, 'invoice', 1, 3),
        $tax(4, 1, 'invoice', 1, 99),
        $tax(5, 3, 'invoice', 10, 9, ['name' => 'FOREIGN-TENANT-MARKER']),
    ],
    'document_totals' => [
        $total(1, 1, 'invoice', 1, 'sub_total', ['amount' => 10.1]),
        $total(2, 1, 'invoice', 1, 'tax', ['amount' => 0.93633]),
        $total(3, 1, 'invoice', 1, 'total', ['amount' => 10.1]),
        $total(4, 1, 'bill', 2, 'total', ['amount' => 0.2]),
        $total(5, 2, 'invoice', 8, 'total', ['amount' => 25.5]),
        $total(6, 3, 'invoice', 10, 'total', ['amount' => 999.99, 'name' => 'FOREIGN-TENANT-MARKER']),
        $total(7, 1, 'invoice', 1, null, ['name' => 'Discount', 'amount' => 1.01]),
    ],
];

return [
    'ddl' => $ddl,
    'rows' => $rows,
    'cutoff' => '2026-01-01T00:00:00Z',
    'allowlist' => [2, 1, 1, 9],
    'privateMarkers' => ['SYNTHETIC-CONTACT-NAME', 'private@example.invalid', 'PRIVATE-NOTE', 'PRIVATE-DESCRIPTION',
        'PRIVATE-SKU', 'FOREIGN-TENANT-MARKER', '999.99'],
    // Hand-listed from the rows above: allowlist 1, 2, 9; cutoff 2026-01-01; types invoice/bill only.
    'expected' => [
        'ids' => [
            '1' => ['documents' => [1, 2, 3, 6, 7], 'lines' => [1, 2, 3, 4, 5, 7], 'itemTaxes' => [1, 2, 3, 4], 'totals' => [1, 2, 3, 4, 7]],
            '2' => ['documents' => [8, 9], 'lines' => [6, 11], 'itemTaxes' => [], 'totals' => [5]],
            '9' => ['documents' => [], 'lines' => [], 'itemTaxes' => [], 'totals' => []],
        ],
        'excludedAfterCutoff' => ['1' => ['documents' => 1, 'lines' => 1]],
        'excludedUnsupportedType' => ['1' => ['documents' => 1]],
        'anomalies' => [
            'documents' => [6 => ['parent_not_extracted', 'updated_at_after_cutoff'], 7 => ['created_at_missing'],
                9 => ['parent_company_mismatch']],
            'lines' => [4 => ['parent_deleted_child_active'], 5 => ['document_not_extracted'], 6 => ['document_company_mismatch'],
                7 => ['document_type_mismatch']],
            'itemTaxes' => [3 => ['line_document_mismatch', 'line_type_mismatch'], 4 => ['line_not_extracted']],
        ],
        'deleted' => ['1' => ['documents' => 1]],
    ],
    'build' => static function (string $path, array $options = []) use ($ddl, $rows): void {
        $db = new SQLite3($path);
        $db->enableExceptions(true);
        foreach ($ddl as $table => $columns) {
            if (($options['skipTable'] ?? null) === $table) {
                continue;
            }
            $defs = [];
            foreach ($columns as $def) {
                $name = strtok($def, ' ');
                if (($options['skipColumn'] ?? null) === [$table, $name]) {
                    continue;
                }
                if (($options['retype'] ?? null) !== null && array_slice($options['retype'], 0, 2) === [$table, $name]) {
                    $def = $name . ' ' . $options['retype'][2] . (str_contains($def, 'NOT NULL') ? ' NOT NULL' : '');
                }
                $defs[] = $def;
            }
            $db->exec('CREATE TABLE ' . $table . ' (' . implode(', ', $defs) . ')');
            $have = array_map(static fn(string $d): string => strtok($d, ' '), $defs);
            foreach ($rows[$table] as $row) {
                $values = [];
                foreach ($defs as $def) {
                    $name = strtok($def, ' ');
                    if (array_key_exists($name, $row)) {
                        $values[$name] = $row[$name];
                    } elseif (str_contains($def, 'NOT NULL')) {
                        $type = explode(' ', $def)[1];
                        $values[$name] = match (strtolower($type)) {
                            'integer' => 0, 'float' => 0.0, 'datetime' => '2020-01-01 00:00:00', default => '',
                        };
                    } else {
                        $values[$name] = null;
                    }
                }
                $stmt = $db->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($values)) . ') VALUES (:'
                    . implode(',:', array_keys($values)) . ')');
                foreach ($values as $name => $v) {
                    $stmt->bindValue(':' . $name, $v, match (true) {
                        is_int($v) => SQLITE3_INTEGER, is_float($v) => SQLITE3_FLOAT, $v === null => SQLITE3_NULL, default => SQLITE3_TEXT,
                    });
                }
                $stmt->execute();
            }
        }
        $db->close();
    },
];
