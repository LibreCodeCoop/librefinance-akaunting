<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Synthetic Akaunting-shaped MySQL fixture (no real data, no credentials). Column names and types follow the
 * schema-only observation recorded in docs/DATABASE-IMPORT.md; every value below is invented.
 * Used only by tests/import/mysql-integration.php with a disposable database, never by the extractor.
 */

use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;

$mysqlType = [
    'id' => 'int unsigned', 'int' => 'int', 'bool' => 'tinyint(1)', 'text' => 'varchar(191)', 'any' => 'varchar(30)',
    'ts' => 'timestamp NULL', 'dt' => 'datetime', 'm4' => 'double(15,4)', 'm8' => 'double(15,8)', 'dbl' => 'double',
];

$quote = static fn(string $name): string => '`' . $name . '`';

return [
    /** @return list<string> */
    'ddl' => static function (string $prefix) use ($mysqlType, $quote): array {
        $statements = [];
        foreach (DatabaseSchema::tables() as $table => $spec) {
            $columns = [];
            foreach ($spec['columns'] as $column => $class) {
                $columns[] = $quote($column) . ' ' . $mysqlType[$class] . ($column === 'id' ? ' NOT NULL' : ' NULL');
            }
            $statements[] = 'CREATE TABLE ' . $quote($prefix . $table) . ' (' . implode(', ', $columns)
                . ', PRIMARY KEY (`id`), KEY `company_id` (`company_id`)) ENGINE=InnoDB';
        }
        $statements[] = 'CREATE TABLE ' . $quote($prefix . 'companies') . ' (`id` int unsigned NOT NULL, '
            . '`domain` varchar(191) NULL, `enabled` tinyint(1) NOT NULL DEFAULT 1, `created_at` timestamp NULL, '
            . '`updated_at` timestamp NULL, `deleted_at` timestamp NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB';
        $statements[] = 'CREATE TABLE ' . $quote($prefix . 'settings') . ' (`id` int unsigned NOT NULL, '
            . '`company_id` int NOT NULL, `key` varchar(191) NOT NULL, `value` text NULL, `deleted_at` timestamp NULL, '
            . 'PRIMARY KEY (`id`)) ENGINE=InnoDB';
        return $statements;
    },

    /** Tables that exist in an installation but are outside the extracted layout. */
    'drop' => static function (string $prefix) use ($quote): array {
        $tables = array_merge(array_keys(DatabaseSchema::tables()), ['companies', 'settings']);
        return array_map(static fn(string $t): string => 'DROP TABLE IF EXISTS ' . $quote($prefix . $t), $tables);
    },

    /** @return list<array{0:string,1:list<?string>}> */
    'seed' => static function (string $prefix) use ($quote): array {
        $insert = static function (string $table, array $row) use ($prefix, $quote): array {
            $columns = array_keys($row);
            return ['INSERT INTO ' . $quote($prefix . $table) . ' (' . implode(',', array_map($quote, $columns))
                . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')', array_values($row)];
        };
        $stamp = ['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'];
        return [
            $insert('companies', ['id' => '1', 'domain' => 'domain-one.synthetic.invalid', 'enabled' => '1'] + $stamp),
            $insert('companies', ['id' => '2', 'domain' => 'domain-two.synthetic.invalid', 'enabled' => '1'] + $stamp),
            $insert('settings', ['id' => '1', 'company_id' => '1', 'key' => 'synthetic.secret', 'value' => 'synthetic-secret-value-xyz']),
            $insert('accounts', ['id' => '1', 'company_id' => '1', 'type' => 'bank', 'name' => 'Synthetic Cash',
                'number' => 'A-1', 'currency_code' => 'USD', 'opening_balance' => '100.5', 'enabled' => '1'] + $stamp),
            $insert('accounts', ['id' => '5', 'company_id' => '2', 'type' => 'bank', 'name' => 'Other Company Account',
                'number' => 'B-1', 'currency_code' => 'EUR', 'opening_balance' => '7', 'enabled' => '1'] + $stamp),
            $insert('categories', ['id' => '1', 'company_id' => '1', 'code' => 'SALES', 'name' => 'Sales', 'type' => 'income',
                'color' => '#000000', 'enabled' => '1'] + $stamp),
            $insert('categories', ['id' => '2', 'company_id' => '1', 'code' => 'SUB', 'name' => 'Sub', 'type' => 'income',
                'color' => '#000000', 'enabled' => '0', 'parent_id' => '1'] + $stamp),
            $insert('contacts', ['id' => '1', 'company_id' => '1', 'type' => 'vendor', 'name' => 'Acme Synthetic',
                'email' => 'acme@example.invalid', 'currency_code' => 'USD', 'enabled' => '1',
                'deleted_at' => '2026-02-01 00:00:00'] + $stamp),
            $insert('contacts', ['id' => '6', 'company_id' => '2', 'type' => 'customer', 'name' => 'Other Customer',
                'currency_code' => 'EUR', 'enabled' => '1'] + $stamp),
            // FLOAT/DOUBLE rendering that is not an exact decimal: preserved as text, never emitted as money.
            $insert('items', ['id' => '1', 'company_id' => '1', 'type' => 'product', 'name' => 'Widget', 'sku' => 'W-1',
                'sale_price' => '0.30000000000000004', 'purchase_price' => '0.1', 'category_id' => '1', 'enabled' => '1'] + $stamp),
            $insert('documents', ['id' => '1', 'company_id' => '1', 'type' => 'bill', 'document_number' => 'B-1',
                'status' => 'draft', 'issued_at' => '2026-03-01 00:00:00', 'due_at' => '2026-03-31 00:00:00',
                'amount' => '10.1', 'currency_code' => 'USD', 'currency_rate' => '1', 'contact_id' => '1',
                'category_id' => '1', 'parent_id' => '0'] + $stamp),
            $insert('documents', ['id' => '2', 'company_id' => '1', 'type' => 'invoice', 'document_number' => 'I-1',
                'status' => 'sent', 'issued_at' => '2026-03-02 00:00:00', 'due_at' => '2026-04-01 00:00:00',
                'amount' => '20.25', 'currency_code' => 'USD', 'currency_rate' => '1', 'contact_id' => '1',
                'category_id' => '1', 'parent_id' => '0'] + $stamp),
            $insert('documents', ['id' => '3', 'company_id' => '1', 'type' => 'estimate', 'document_number' => 'E-1',
                'status' => 'draft', 'issued_at' => '2026-03-03 00:00:00', 'due_at' => '2026-04-02 00:00:00',
                'amount' => '3', 'currency_code' => 'USD', 'currency_rate' => '1', 'contact_id' => '1',
                'category_id' => '1', 'parent_id' => '0'] + $stamp),
            // References a contact of the OTHER company: must stay unresolved, never linked across tenants.
            $insert('documents', ['id' => '4', 'company_id' => '1', 'type' => 'bill', 'document_number' => 'B-2',
                'status' => 'draft', 'issued_at' => '2026-03-04 00:00:00', 'due_at' => '2026-04-03 00:00:00',
                'amount' => '1.5', 'currency_code' => 'USD', 'currency_rate' => '1', 'contact_id' => '6',
                'category_id' => '1', 'parent_id' => '0'] + $stamp),
            $insert('documents', ['id' => '7', 'company_id' => '2', 'type' => 'bill', 'document_number' => 'OTHER-1',
                'status' => 'draft', 'issued_at' => '2026-03-05 00:00:00', 'due_at' => '2026-04-04 00:00:00',
                'amount' => '99', 'currency_code' => 'EUR', 'currency_rate' => '1', 'contact_id' => '6',
                'category_id' => '1', 'parent_id' => '0'] + $stamp),
            $insert('document_items', ['id' => '1', 'company_id' => '1', 'type' => 'bill', 'document_id' => '1',
                'name' => 'Line one', 'quantity' => '1', 'price' => '10.1', 'tax' => '0', 'discount_type' => 'normal',
                'discount_rate' => '0', 'total' => '10.1'] + $stamp),
            $insert('document_items', ['id' => '2', 'company_id' => '1', 'type' => 'invoice', 'document_id' => '2',
                'name' => 'Line two', 'quantity' => '2', 'price' => '10.125', 'tax' => '0', 'discount_type' => 'normal',
                'discount_rate' => '0', 'total' => '20.25'] + $stamp),
            $insert('taxes', ['id' => '10', 'company_id' => '1', 'name' => 'Synthetic observed tax',
                'rate' => '7.25', 'type' => 'normal', 'enabled' => '1'] + $stamp),
            $insert('taxes', ['id' => '20', 'company_id' => '2', 'name' => 'Foreign synthetic tax',
                'rate' => '3', 'type' => 'normal', 'enabled' => '1'] + $stamp),
            $insert('document_totals', ['id' => '11', 'company_id' => '1', 'type' => 'bill',
                'document_id' => '1', 'code' => 'sub_total', 'name' => 'Synthetic observed subtotal',
                'amount' => '9.50', 'sort_order' => '1'] + $stamp),
            $insert('document_totals', ['id' => '21', 'company_id' => '2', 'type' => 'bill',
                'document_id' => '7', 'code' => 'total', 'name' => 'Foreign synthetic total',
                'amount' => '99', 'sort_order' => '1'] + $stamp),
            $insert('document_item_taxes', ['id' => '12', 'company_id' => '1', 'type' => 'bill',
                'document_id' => '1', 'document_item_id' => '1', 'tax_id' => '10',
                'name' => 'Synthetic line tax', 'rate' => '7.25', 'amount' => '0.60'] + $stamp),
            $insert('transactions', ['id' => '1', 'company_id' => '1', 'type' => 'expense', 'number' => 'T-1',
                'paid_at' => '2026-03-10 00:00:00', 'amount' => '10.1', 'currency_code' => 'USD', 'currency_rate' => '1',
                'account_id' => '1', 'document_id' => '1', 'category_id' => '1', 'payment_method' => 'offline-payments.cash.1',
                'parent_id' => '0', 'reconciled' => '0'] + $stamp),
            $insert('item_taxes', ['id' => '13', 'company_id' => '1', 'item_id' => '1', 'tax_id' => '20'] + $stamp),
            $insert('transfers', ['id' => '14', 'company_id' => '1',
                'expense_transaction_id' => '1', 'income_transaction_id' => '999'] + $stamp),
            $insert('reconciliations', ['id' => '15', 'company_id' => '1', 'account_id' => '1',
                'started_at' => '2026-03-01 00:00:00', 'ended_at' => '2026-03-31 00:00:00',
                'closing_balance' => '90.4000', 'transactions' => '[1]', 'reconciled' => '1'] + $stamp),
            $insert('currencies', ['id' => '16', 'company_id' => '1', 'code' => 'USD', 'name' => 'Synthetic USD',
                'rate' => '1.12345678', 'precision' => '2', 'symbol_first' => '1', 'enabled' => '1'] + $stamp),
            $insert('media', ['id' => '17', 'company_id' => '1', 'filename' => 'synthetic.pdf',
                'extension' => 'pdf', 'size' => '123'] + $stamp),
        ];
    },
    /** Expected record counts for company 1. */
    'expected1' => ['accounts' => 1, 'categories' => 2, 'items' => 1, 'contacts' => 1, 'bills' => 2, 'bill_lines' => 1,
        'invoices' => 1, 'invoice_lines' => 1, 'other_documents' => 1, 'other_document_lines' => 0, 'settlements' => 1,
        'taxes' => 1, 'document_totals' => 1, 'document_item_taxes' => 1,
        'item_taxes' => 1, 'transfers' => 1, 'reconciliations' => 1, 'currencies' => 1, 'media' => 1],
];
