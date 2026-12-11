<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Snapshot;

use RuntimeException;

/**
 * Documented physical layout of the ONE qualified snapshot schema:
 * Akaunting 3.3.2 (revision 99c9c22799ae637c1ded44139301b23494fd99ab) document tables,
 * as produced by the pinned migrations in an isolated in-memory SQLite 3.46.1 database.
 *
 * This is schema evidence for SQLite only. It does not establish the schema deployed at any
 * site, nor MariaDB/MySQL/PostgreSQL compatibility. Table and column names are fixed constants:
 * nothing supplied by a caller ever reaches an SQL identifier.
 */
final class SnapshotSchema {
    public const FORMAT = 'akaunting-sqlite-snapshot-v1';
    public const SOURCE_VERSION = '3.3.2';
    public const SOURCE_REVISION = '99c9c22799ae637c1ded44139301b23494fd99ab';
    public const QUALIFIED_SQLITE_VERSION = '3.46.1';

    /** Only these document types are extracted. Every other type is counted and skipped. */
    public const DOCUMENT_TYPES = ['invoice', 'bill'];

    /** Extraction order; parents before children. Value is the output collection name. */
    public const COLLECTIONS = [
        'documents' => 'documents',
        'document_items' => 'lines',
        'document_item_taxes' => 'itemTaxes',
        'document_totals' => 'totals',
    ];

    /** table => column => [declared type, notnull, pk] (PRAGMA table_info). */
    public const TABLES = [
        'documents' => [
            'id' => ['INTEGER', 1, 1], 'company_id' => ['INTEGER', 1, 0], 'type' => ['varchar', 1, 0],
            'document_number' => ['varchar', 1, 0], 'order_number' => ['varchar', 0, 0], 'status' => ['varchar', 1, 0],
            'issued_at' => ['datetime', 1, 0], 'due_at' => ['datetime', 1, 0], 'amount' => ['float', 1, 0],
            'currency_code' => ['varchar', 1, 0], 'currency_rate' => ['float', 1, 0], 'category_id' => ['INTEGER', 1, 0],
            'contact_id' => ['INTEGER', 1, 0], 'contact_name' => ['varchar', 1, 0], 'contact_email' => ['varchar', 0, 0],
            'contact_tax_number' => ['varchar', 0, 0], 'contact_phone' => ['varchar', 0, 0], 'contact_address' => ['TEXT', 0, 0],
            'contact_city' => ['varchar', 0, 0], 'contact_zip_code' => ['varchar', 0, 0], 'contact_state' => ['varchar', 0, 0],
            'contact_country' => ['varchar', 0, 0], 'notes' => ['TEXT', 0, 0], 'footer' => ['TEXT', 0, 0],
            'parent_id' => ['INTEGER', 1, 0], 'created_from' => ['varchar', 0, 0], 'created_by' => ['INTEGER', 0, 0],
            'created_at' => ['datetime', 0, 0], 'updated_at' => ['datetime', 0, 0], 'deleted_at' => ['datetime', 0, 0],
            'title' => ['varchar', 0, 0], 'subheading' => ['varchar', 0, 0], 'template' => ['varchar', 0, 0],
            'color' => ['varchar', 0, 0], 'discount_type' => ['varchar', 0, 0], 'discount_rate' => ['float', 0, 0],
        ],
        'document_items' => [
            'id' => ['INTEGER', 1, 1], 'company_id' => ['INTEGER', 1, 0], 'type' => ['varchar', 1, 0],
            'document_id' => ['INTEGER', 1, 0], 'item_id' => ['INTEGER', 0, 0], 'name' => ['varchar', 1, 0],
            'description' => ['TEXT', 0, 0], 'sku' => ['varchar', 0, 0], 'quantity' => ['float', 1, 0],
            'price' => ['float', 1, 0], 'tax' => ['float', 1, 0], 'discount_type' => ['varchar', 1, 0],
            'discount_rate' => ['float', 1, 0], 'total' => ['float', 1, 0], 'created_from' => ['varchar', 0, 0],
            'created_by' => ['INTEGER', 0, 0], 'created_at' => ['datetime', 0, 0], 'updated_at' => ['datetime', 0, 0],
            'deleted_at' => ['datetime', 0, 0], 'category_id' => ['INTEGER', 0, 0],
        ],
        'document_item_taxes' => [
            'id' => ['INTEGER', 1, 1], 'company_id' => ['INTEGER', 1, 0], 'type' => ['varchar', 1, 0],
            'document_id' => ['INTEGER', 1, 0], 'document_item_id' => ['INTEGER', 1, 0], 'tax_id' => ['INTEGER', 1, 0],
            'name' => ['varchar', 1, 0], 'amount' => ['float', 1, 0], 'created_from' => ['varchar', 0, 0],
            'created_by' => ['INTEGER', 0, 0], 'created_at' => ['datetime', 0, 0], 'updated_at' => ['datetime', 0, 0],
            'deleted_at' => ['datetime', 0, 0], 'rate' => ['float', 1, 0],
        ],
        'document_totals' => [
            'id' => ['INTEGER', 1, 1], 'company_id' => ['INTEGER', 1, 0], 'type' => ['varchar', 1, 0],
            'document_id' => ['INTEGER', 1, 0], 'code' => ['varchar', 0, 0], 'name' => ['varchar', 1, 0],
            'amount' => ['float', 1, 0], 'sort_order' => ['INTEGER', 1, 0], 'created_from' => ['varchar', 0, 0],
            'created_by' => ['INTEGER', 0, 0], 'created_at' => ['datetime', 0, 0], 'updated_at' => ['datetime', 0, 0],
            'deleted_at' => ['datetime', 0, 0],
        ],
    ];

    /**
     * Allowlist of columns that are read and emitted. Contact details, notes, footers, titles,
     * descriptions, SKUs and creator identities are deliberately never selected.
     */
    public const EXTRACT = [
        'documents' => ['id', 'company_id', 'type', 'document_number', 'status', 'issued_at', 'due_at', 'amount',
            'currency_code', 'currency_rate', 'category_id', 'contact_id', 'parent_id', 'created_at', 'updated_at',
            'deleted_at', 'discount_type', 'discount_rate'],
        'document_items' => ['id', 'company_id', 'type', 'document_id', 'item_id', 'name', 'quantity', 'price', 'tax',
            'discount_type', 'discount_rate', 'total', 'category_id', 'created_at', 'updated_at', 'deleted_at'],
        'document_item_taxes' => ['id', 'company_id', 'type', 'document_id', 'document_item_id', 'tax_id', 'name',
            'amount', 'rate', 'created_at', 'updated_at', 'deleted_at'],
        'document_totals' => ['id', 'company_id', 'type', 'document_id', 'code', 'name', 'amount', 'sort_order',
            'created_at', 'updated_at', 'deleted_at'],
    ];

    /** Numeric evidence columns: emitted with storage class and original representation, never rounded. */
    public const NUMERIC = [
        'documents' => ['amount', 'currency_rate', 'discount_rate'],
        'document_items' => ['quantity', 'price', 'tax', 'discount_rate', 'total'],
        'document_item_taxes' => ['amount', 'rate'],
        'document_totals' => ['amount'],
    ];

    /** Identifier/reference columns expected to hold integers. */
    public const KEYS = ['id', 'company_id', 'category_id', 'contact_id', 'parent_id', 'item_id', 'document_id',
        'document_item_id', 'tax_id', 'sort_order'];

    /**
     * Every required column must be an ordinary physical column (table_xinfo hidden = 0); extra generated
     * columns are tolerated and only listed by name.
     * @param array<string,array<string,array{type:string,notnull:int,pk:int,hidden:int}>> $observed
     * @return array<string,list<string>> extra (never extracted) column names per table
     * @throws RuntimeException unsupported_schema when any table or column is missing or differs
     */
    public static function verify(array $observed): array {
        $problems = [];
        $extra = [];
        foreach (self::TABLES as $table => $columns) {
            if (!isset($observed[$table])) {
                $problems[] = "missing table $table";
                continue;
            }
            foreach ($columns as $name => [$type, $notnull, $pk]) {
                $o = $observed[$table][$name] ?? null;
                if ($o === null) {
                    $problems[] = "missing column $table.$name";
                } elseif (($o['hidden'] ?? -1) !== 0) {
                    // Required columns must be ordinary physical columns; generated (VIRTUAL/STORED) values are computed, not stored evidence.
                    $problems[] = "column $table.$name is not an ordinary physical column (generated or unknown hidden flag)";
                } elseif (strtolower($o['type']) !== strtolower($type) || $o['notnull'] !== $notnull || $o['pk'] !== $pk) {
                    $problems[] = "column $table.$name is {$o['type']}/{$o['notnull']}/{$o['pk']}, expected $type/$notnull/$pk";
                }
            }
            $extra[$table] = array_values(array_diff(array_keys($observed[$table]), array_keys($columns)));
            foreach ($extra[$table] as $name) {
                // A composite primary key makes `id` non-unique, which keyset paging on id cannot traverse completely.
                if ($observed[$table][$name]['pk'] > 0) {
                    $problems[] = "extra column $table.$name is part of the primary key";
                }
            }
        }
        if ($problems !== []) {
            throw new RuntimeException('unsupported_schema: ' . implode('; ', $problems));
        }
        return $extra;
    }
}
