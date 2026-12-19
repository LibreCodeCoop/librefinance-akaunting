<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Interchange;

use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayout;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayoutValidator;
use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;
use OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter;
use OCA\LibreFinanceAkaunting\Import\Interchange\FieldStudioProjection;
use PHPUnit\Framework\TestCase;

/** Synthetic Field Studio rows only: every key, label and value below is invented. */
final class FieldStudioProjectionTest extends TestCase {
    private const LABEL = 'synthetic-alpha:1';
    private const OPTIONS = '["Synthetic automatic","Synthetic include","Synthetic ignore"]';

    private static function definition(string $id, string $entity, string $key, string $type,
        array $over = []): array {
        return array_replace(['id' => $id, 'company_id' => '1', 'entity_type' => $entity, 'field_key' => $key,
            'label' => 'Synthetic ' . $key, 'field_type' => $type, 'options' => $type === 'select' ? self::OPTIONS : null,
            'is_enabled' => '1', 'deleted_at' => null], $over);
    }

    private static function value(string $id, string $entity, string $entityId, string $definition, ?string $value): array {
        return ['id' => $id, 'company_id' => '1', 'entity_type' => $entity, 'entity_id' => $entityId,
            'definition_id' => $definition, 'value' => $value];
    }

    /** @return array{0:FieldStudioProjection,1:array,2:array,3:list<array{0:string,1:list<string>}>} */
    private static function project(array $definitions, array $values): array {
        $source = [
            'documents' => ['501' => ['id' => '501', 'company_id' => '1', 'type' => 'invoice', 'deleted_at' => null],
                '502' => ['id' => '502', 'company_id' => '1', 'type' => 'bill', 'deleted_at' => null],
                '503' => ['id' => '503', 'company_id' => '1', 'type' => 'invoice', 'deleted_at' => '2026-02-01 00:00:00']],
            'transactions' => ['701' => ['id' => '701', 'company_id' => '1', 'deleted_at' => null],
                '702' => ['id' => '702', 'company_id' => '1', 'deleted_at' => '2026-02-01 00:00:00'],
                '703' => ['id' => '703', 'company_id' => '1', 'deleted_at' => null],
                '704' => ['id' => '704', 'company_id' => '1', 'deleted_at' => null]],
            // 703 and 704 are the two legs of one transfer.
            'transfers' => ['801' => ['id' => '801', 'company_id' => '1', 'expense_transaction_id' => '703',
                'income_transaction_id' => '704', 'deleted_at' => null]],
        ];
        $calls = [];
        $lookup = static function (string $table, string $column, array $ids) use ($source, &$calls): iterable {
            $calls[] = [$table . '.' . $column, $ids];
            foreach ($source[$table] ?? [] as $row) {
                if (in_array((string)($row[$column] ?? ''), $ids, true)) yield $row;
            }
        };
        $projection = new FieldStudioProjection();
        $stats = ['definitions' => 0, 'values' => 0, 'dropped' => []];
        $d = $projection->page(DatabaseSchema::FIELD_STUDIO_DEFINITIONS, $definitions, $lookup, self::LABEL, $stats);
        $v = $projection->page(DatabaseSchema::FIELD_STUDIO_VALUES, $values, $lookup, self::LABEL, $stats);
        ksort($stats['dropped']);
        return [$stats, $d['custom_field_definitions'], $v['custom_field_values'], $calls];
    }

    private static function json(array $records): array {
        return json_decode(json_encode($records, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    }

    public function testDefinitionsMapToTheClosestCoreTypeOncePerEntityKindAndKey(): void {
        [$stats, $definitions] = self::project([
            self::definition('1', 'invoice', 'transaction_of_month', 'text'),
            self::definition('2', 'bill', 'transaction_of_month', 'text'),
            self::definition('3', 'transaction', 'transaction_of_month', 'text'),
            self::definition('4', 'invoice', 'discount_percentage', 'percent'),
            self::definition('5', 'bill', 'archive', 'boolean'),
            self::definition('6', 'invoice', 'production_treatment', 'select'),
            self::definition('7', 'transaction', 'legacy_flag_retired', 'boolean',
                ['is_enabled' => '0', 'deleted_at' => '2026-01-01 00:00:00']),
            self::definition('8', 'invoice', 'disabled_note', 'text', ['is_enabled' => '0']),
            self::definition('9', 'contact', 'segment', 'text'),
            self::definition('10', 'invoice', 'Bad-Key', 'text'),
            self::definition('11', 'invoice', 'long_label', 'text', ['label' => str_repeat('L', 101)]),
            self::definition('12', 'invoice', 'spaced_label', 'text', ['label' => ' Synthetic ']),
            self::definition('13', 'invoice', 'rating', 'stars'),
            self::definition('14', 'invoice', 'broken_options', 'select', ['options' => '{"a":1}']),
            self::definition('15', 'invoice', 'repeated_options', 'select', ['options' => '["A","A"]']),
            self::definition('16', 'invoice', 'transaction_of_month', 'text'),
        ], []);
        self::assertSame(['1', '2', '3', '4', '5', '6'], array_column($definitions, 'id'));
        $fields = array_column(self::json($definitions), 'fields', 'id');
        self::assertSame(['journal', 'text'], [$fields['3']['entity_kind'], $fields['3']['field_type']]);
        self::assertSame('number', $fields['4']['field_type'], 'a percentage is a decimal number');
        self::assertSame('boolean', $fields['5']['field_type']);
        self::assertSame(['Synthetic automatic', 'Synthetic include', 'Synthetic ignore'], $fields['6']['options']);
        self::assertArrayNotHasKey('options', $fields['1']);
        foreach ($fields as $f) {
            self::assertFalse($f['required'], 'never imported as required');
            self::assertSame(FieldStudioProjection::DEFINITION_LAYOUT, $f['layout']);
        }
        self::assertSame(['definition_deleted' => 1, 'definition_disabled' => 1, 'definition_duplicate' => 1,
            'definition_entity_unsupported' => 1, 'definition_key_unsupported' => 1,
            'definition_label_unqualified' => 2, 'definition_options_unqualified' => 2,
            'definition_type_unsupported' => 1], $stats['dropped']);
        self::assertSame(6, $stats['definitions']);
    }

    public function testValuesAreExactForTheirCoreTypeAndOnlyForKnownRecordsOfTheSameType(): void {
        $definitions = [
            self::definition('1', 'invoice', 'transaction_of_month', 'text'),
            self::definition('2', 'invoice', 'discount_percentage', 'percent'),
            self::definition('3', 'bill', 'archive', 'boolean'),
            self::definition('4', 'invoice', 'production_treatment', 'select'),
            self::definition('5', 'transaction', 'transaction_of_month', 'text'),
            self::definition('6', 'transaction', 'legacy_flag_retired', 'boolean', ['is_enabled' => '0']),
        ];
        [$stats, , $values, $calls] = self::project($definitions, [
            self::value('101', 'invoice', '501', '1', '2026-03'),
            self::value('102', 'invoice', '501', '2', '30'),
            self::value('103', 'bill', '502', '3', '1'),
            self::value('104', 'invoice', '501', '4', 'Synthetic ignore'),
            self::value('105', 'transaction', '701', '5', '2026-02'),
            // Archived (deleted in the source) invoice: carried, the core imports it as history.
            self::value('106', 'invoice', '503', '2', '12.5'),
            self::value('110', 'invoice', '501', '2', '30%'),
            self::value('111', 'invoice', '501', '4', 'Unknown option'),
            self::value('112', 'bill', '502', '3', 'yes'),
            self::value('113', 'invoice', '501', '1', ' 2026-03'),
            self::value('114', 'invoice', '501', '1', ''),
            self::value('115', 'invoice', '501', '1', null),
            self::value('116', 'transaction', '702', '5', '2026-02'),
            self::value('117', 'invoice', '999', '1', '2026-03'),
            self::value('118', 'invoice', '502', '1', '2026-03'),
            self::value('119', 'bill', '501', '1', '2026-03'),
            self::value('120', 'transaction', '701', '6', '1'),
            self::value('121', 'invoice', '501', '77', '2026-03'),
            self::value('122', 'invoice', '501', '1', DatabaseSchema::OMITTED_MARKER . '5000:' . str_repeat('a', 64)),
            // Both legs of a transfer: a transfer journal never receives a transaction value.
            self::value('123', 'transaction', '703', '5', '2026-02'),
            self::value('124', 'transaction', '704', '5', '2026-02'),
        ]);
        self::assertSame(['101', '102', '103', '104', '105', '106'], array_column($values, 'id'));
        $fields = array_column(self::json($values), 'fields', 'id');
        self::assertSame(['invoice', '501', 'transaction_of_month', '2026-03'], [$fields['101']['entity_kind'],
            $fields['101']['entity_id'], $fields['101']['definition_key'], $fields['101']['value']]);
        self::assertSame('30', $fields['102']['value']);
        self::assertSame('true', $fields['103']['value']);
        self::assertSame(['journal', '701', '2026-02'], [$fields['105']['entity_kind'], $fields['105']['entity_id'],
            $fields['105']['value']]);
        self::assertSame(['definition_disabled' => 1, 'value_definition_unknown' => 1,
            'value_definition_withheld' => 1, 'value_empty' => 2,
            'value_entity_deleted' => 1, 'value_entity_transfer' => 2, 'value_entity_type_mismatch' => 2,
            'value_entity_unknown' => 1,
            'value_invalid' => 4, 'value_omitted' => 1], $stats['dropped']);
        self::assertSame(6, $stats['values']);
        // One bounded, company-scoped lookup per entity table (and transfer leg column) for the whole page.
        self::assertSame(['documents.id', 'transactions.id', 'transfers.expense_transaction_id',
            'transfers.income_transaction_id'], array_column($calls, 0));
    }

    public function testRecordsQualifyAgainstTheCoreLayoutsAndReplayIdentically(): void {
        $definitions = [self::definition('1', 'transaction', 'transaction_of_month', 'text'),
            self::definition('2', 'invoice', 'production_treatment', 'select')];
        $values = [self::value('101', 'transaction', '701', '1', '2026-03'),
            self::value('102', 'invoice', '501', '2', 'Synthetic include')];
        [, $d1, $v1] = self::project($definitions, $values);
        [, $d2, $v2] = self::project($definitions, $values);
        self::assertSame(json_encode($d1), json_encode($d2));
        self::assertSame(json_encode($v1), json_encode($v2));
        $entries = [];
        foreach (['custom_field_definitions' => $d1, 'custom_field_values' => $v1] as $resource => $records) {
            foreach (self::json($records) as $record) {
                $entries[self::LABEL . '/' . $resource . '/' . $record['id']] = ['workspaceId' => self::LABEL,
                    'resource' => $resource, 'id' => $record['id'], 'version' => $record['version'],
                    'sha256' => hash('sha256', json_encode($record)), 'state' => 'active', 'record' => $record];
            }
        }
        $qualified = (new NeutralRecordLayoutValidator())->qualify($entries, [
            self::LABEL . '/custom_field_definitions' => 'complete', self::LABEL . '/custom_field_values' => 'complete'], []);
        foreach ($qualified['items'] as $item) {
            self::assertTrue($item['qualified'], $item['id'] . ': ' . implode(',', $item['reasons']));
        }
        self::assertCount(4, $qualified['items']);
        self::assertNotNull(NeutralRecordLayout::forResource('custom_field_values'));
        self::assertNotEmpty(BundleValidator::CHUNK_FORMAT);
    }

    public function testStagedResourcesAreUnchangedWithoutTheModule(): void {
        $converter = new AkauntingDatabaseBundleConverter();
        self::assertSame($converter->stagedResources(), $converter->stagedResources([]));
        self::assertNotContains('custom_field_values', $converter->stagedResources());
        self::assertSame([...$converter->stagedResources(), 'custom_field_definitions', 'custom_field_values'],
            $converter->stagedResources([DatabaseSchema::FIELD_STUDIO]));
    }
}
