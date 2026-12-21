<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Database;

use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;
use PHPUnit\Framework\TestCase;

final class DatabaseSchemaTest extends TestCase {
    private const SAMPLE = ['id' => 'int unsigned', 'int' => 'int', 'bool' => 'tinyint(1)', 'text' => 'varchar(191)',
        'any' => 'varchar(30)', 'ts' => 'timestamp', 'dt' => 'datetime', 'm4' => 'double(15,4)',
        'm8' => 'double(15,8)', 'dbl' => 'double'];

    /** @return array{tables:array<string,array<string,mixed>>} */
    private static function metadata(): array {
        $specs = DatabaseSchema::tables() + ['companies' => ['columns' => ['id' => 'id', 'enabled' => 'bool',
            'created_at' => 'ts', 'updated_at' => 'ts', 'deleted_at' => 'ts']]];
        $tables = [];
        foreach ($specs as $name => $spec) {
            $columns = [];
            foreach ($spec['columns'] as $column => $class) {
                $columns[] = ['COLUMN_NAME' => $column, 'COLUMN_TYPE' => self::SAMPLE[$class], 'IS_NULLABLE' => 'NO',
                    'COLUMN_KEY' => $column === 'id' ? 'PRI' : '', 'EXTRA' => ''];
            }
            $tables[$name] = ['engine' => 'InnoDB', 'columns' => $columns];
        }
        return ['tables' => $tables];
    }

    public function testQualifiedLayoutIsAcceptedAndRecordsBinaryFloatStorage(): void {
        $result = DatabaseSchema::qualify(self::metadata());
        $this->assertTrue($result['ok'], implode(',', $result['problems']));
        $this->assertSame('double(15,4)', $result['storage']['documents.amount']);
        $this->assertSame('double', $result['storage']['items.sale_price']);
        $this->assertTrue(DatabaseSchema::isBinaryFloat('double(15,4)'));
        $this->assertFalse(DatabaseSchema::isBinaryFloat('decimal(15,4)'));
    }

    public function testMissingColumnTableEngineAndTypeAreRejectedWithNamesOnly(): void {
        $m = self::metadata();
        $m['tables']['accounts']['columns'] = array_values(array_filter($m['tables']['accounts']['columns'],
            static fn(array $c): bool => $c['COLUMN_NAME'] !== 'name'));
        $m['tables']['contacts']['engine'] = 'MyISAM';
        $m['tables']['items']['columns'][6]['COLUMN_TYPE'] = 'varchar(20)';
        unset($m['tables']['transactions']);
        $result = DatabaseSchema::qualify($m);
        $this->assertFalse($result['ok']);
        $this->assertContains('accounts.name:missing_column', $result['problems']);
        $this->assertContains('contacts:engine_not_innodb', $result['problems']);
        $this->assertContains('transactions:missing_table', $result['problems']);
        $this->assertNotEmpty(array_filter($result['problems'], static fn(string $p): bool => str_starts_with($p, 'items.')
            && str_ends_with($p, ':unexpected_type')));
    }

    public function testPrimaryKeyIsRequiredForKeysetTraversal(): void {
        $m = self::metadata();
        $m['tables']['categories']['columns'][0]['COLUMN_KEY'] = '';
        $this->assertContains('categories.id:not_primary_key', DatabaseSchema::qualify($m)['problems']);
    }

    public function testCompositePrimaryKeyIsRejectedBecauseKeysetPagingUsesIdAlone(): void {
        $m = self::metadata();
        foreach ($m['tables']['categories']['columns'] as &$column) {
            if ($column['COLUMN_NAME'] === 'name') {
                $column['COLUMN_KEY'] = 'PRI';
            }
        }
        unset($column);
        $this->assertContains('categories.id:not_unique_primary_key', DatabaseSchema::qualify($m)['problems']);
    }

    public function testDatetimeWhereAUtcInstantIsLabeledIsRejected(): void {
        $m = self::metadata();
        foreach ($m['tables']['accounts']['columns'] as &$column) {
            if ($column['COLUMN_NAME'] === 'created_at') {
                $column['COLUMN_TYPE'] = 'datetime';
            }
        }
        unset($column);
        $this->assertContains('accounts.created_at:unexpected_type', DatabaseSchema::qualify($m)['problems']);
    }

    public function testFinancialAndAttachmentMetadataTablesAreWithinTheQualifiedCapture(): void {
        foreach (['item_taxes', 'transfers', 'reconciliations', 'currencies', 'media'] as $table) {
            self::assertArrayHasKey($table, DatabaseSchema::tables());
            self::assertContains($table, DatabaseSchema::order());
            self::assertNotContains($table, DatabaseSchema::UNAVAILABLE);
        }
        self::assertContains('media_content', DatabaseSchema::UNAVAILABLE);
        self::assertContains('settings', DatabaseSchema::UNAVAILABLE);
    }

    /** @return array<string,array<string,mixed>> */
    private static function fieldStudioMetadata(string $json = 'json'): array {
        $tables = [];
        foreach (DatabaseSchema::fieldStudioTables() as $name => $spec) {
            $columns = [];
            foreach ($spec['columns'] as $column => $class) {
                $columns[] = ['COLUMN_NAME' => $column, 'COLUMN_TYPE' => $class === 'json' ? $json
                    : ($class === 'id' ? 'bigint unsigned' : self::SAMPLE[$class]), 'IS_NULLABLE' => 'NO',
                    'COLUMN_KEY' => $column === 'id' ? 'PRI' : '', 'EXTRA' => ''];
            }
            $tables[$name] = ['engine' => 'InnoDB', 'columns' => $columns];
        }
        return $tables;
    }

    public function testOptionalFieldStudioTablesAreReadOnlyWhenAllExistAndQualify(): void {
        $base = self::metadata();
        self::assertSame('absent', DatabaseSchema::fieldStudioState($base));
        self::assertTrue(DatabaseSchema::qualify($base)['ok']);
        $with = $base;
        $with['tables'] += self::fieldStudioMetadata();
        self::assertSame('present', DatabaseSchema::fieldStudioState($with));
        // The optional tables never change the qualification of the required layout.
        self::assertSame(DatabaseSchema::qualify($base), DatabaseSchema::qualify($with));
        $mariadb = $base;
        $mariadb['tables'] += self::fieldStudioMetadata('longtext');
        self::assertSame('present', DatabaseSchema::fieldStudioState($mariadb));
        $partial = $with;
        unset($partial['tables'][DatabaseSchema::FIELD_STUDIO_VALUES]);
        self::assertSame('unqualified', DatabaseSchema::fieldStudioState($partial));
        $drift = $with;
        $drift['tables'][DatabaseSchema::FIELD_STUDIO_DEFINITIONS]['columns'][3]['COLUMN_TYPE'] = 'int';
        self::assertSame('unqualified', DatabaseSchema::fieldStudioState($drift));
        self::assertSame(['id', 'company_id', 'entity_type', 'entity_id', 'definition_id', 'value'],
            DatabaseSchema::columns(DatabaseSchema::FIELD_STUDIO_VALUES));
        self::assertArrayNotHasKey('lcc_fieldstudio_audits', DatabaseSchema::fieldStudioTables());
        self::assertNotContains(DatabaseSchema::FIELD_STUDIO_VALUES, DatabaseSchema::order());
    }

    public function testSecretBearingTablesAreNeverSelected(): void {
        $this->assertNotContains('settings', array_keys(DatabaseSchema::tables()));
        $this->assertContains('settings', DatabaseSchema::UNAVAILABLE);
        foreach (array_keys(DatabaseSchema::tables()) as $table) {
            $this->assertContains('company_id', DatabaseSchema::columns($table));
            $this->assertSame([], preg_grep('/password|secret|token|credential/', DatabaseSchema::columns($table)));
        }
    }

    public function testOnlyDocumentNotesHaveTheLargerValueLimit(): void {
        $this->assertSame(DatabaseSchema::MAX_NOTES_BYTES, DatabaseSchema::valueLimit('documents', 'notes'));
        $this->assertSame(DatabaseSchema::MAX_VALUE_BYTES, DatabaseSchema::valueLimit('documents', 'document_number'));
        $this->assertSame(DatabaseSchema::MAX_VALUE_BYTES, DatabaseSchema::valueLimit('contacts', 'notes'));
    }
}
