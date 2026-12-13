<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Interchange;

use DomainException;
use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;
use OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter;
use PHPUnit\Framework\TestCase;

final class AkauntingDatabaseBundleConverterTest extends TestCase {
    private const CUTOFF = '2026-12-02T23:23:01Z';

    /** @return array<string,?string> */
    private static function row(string $table, array $values): array {
        $row = [];
        foreach (array_keys(DatabaseSchema::tables()[$table]['columns']) as $column) {
            $row[$column] = null;
        }
        if (array_key_exists('enabled', $row)) {
            $row['enabled'] = '1';
        }
        $row['company_id'] = '1';
        return $values + $row;
    }

    /** @return array<string,mixed> */
    private static function extraction(array $companies): array {
        $full = [];
        foreach ($companies as $company => $tables) {
            foreach (DatabaseSchema::order() as $table) {
                $full[$company][$table] = $tables[$table] ?? [];
            }
        }
        return ['cutoff' => self::CUTOFF, 'companies' => $full,
            'storage' => ['documents.amount' => 'double(15,4)', 'document_items.price' => 'double(15,4)'],
            'unavailable' => DatabaseSchema::UNAVAILABLE];
    }

    /** @return list<array<string,mixed>> */
    private static function records(array $result, string $resource, string $workspace = 'synthetic-alpha:1'): array {
        $out = [];
        foreach (json_decode($result['manifest'], true)['chunks'] as $d) {
            if ($d['resource'] === $resource && $d['workspaceId'] === $workspace) {
                $out = array_merge($out, json_decode($result['chunks'][$d['id']], true)['records']);
            }
        }
        return $out;
    }

    private static function sample(string $amount = '10.1'): array {
        return self::extraction([1 => [
            'accounts' => [self::row('accounts', ['id' => '1', 'name' => 'Cash', 'currency_code' => 'USD',
                'opening_balance' => '5', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'])],
            'categories' => [self::row('categories', ['id' => '1', 'name' => 'Sales', 'type' => 'income']),
                self::row('categories', ['id' => '2', 'name' => 'Sub', 'type' => 'income', 'parent_id' => '1',
                    'enabled' => '0'])],
            'contacts' => [self::row('contacts', ['id' => '1', 'name' => 'Acme', 'deleted_at' => '2026-02-01 00:00:00'])],
            'documents' => [self::row('documents', ['id' => '1', 'type' => 'bill', 'document_number' => 'B-1',
                'amount' => $amount, 'currency_code' => 'USD', 'contact_id' => '1', 'category_id' => '1',
                'issued_at' => '2026-03-01 00:00:00'])],
            'document_items' => [self::row('document_items', ['id' => '1', 'document_id' => '1', 'name' => 'Line',
                'price' => '10.1', 'total' => '10.1'])],
            'transactions' => [self::row('transactions', ['id' => '1', 'type' => 'expense', 'amount' => '10.1',
                'currency_code' => 'USD', 'account_id' => '1', 'document_id' => '1'])],
        ]]);
    }

    public function testConvertsSupportedResourcesWithStableOriginsAndExactMoney(): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::sample(), 'synthetic-alpha');
        $this->assertSame('complete', $result['inspection']['status']);
        $this->assertFalse($result['inspection']['applyAuthorized']);
        $this->assertFalse($result['inspection']['sourceAttested']);
        $this->assertSame(7, $result['report']['records']);
        $bill = self::records($result, 'bills')[0];
        $this->assertSame('1', $bill['id']);
        $this->assertSame([['role' => 'amount', 'minor' => '101000', 'currency' => 'USD', 'scale' => 4]], $bill['money']);
        $this->assertSame('10.1', $bill['fields']['observed']['amount']);
        $this->assertSame('double(15,4)', $bill['fields']['evidence']['numeric_storage']['amount']);
        $this->assertSame('commercial_document', $bill['kind']);
        $line = self::records($result, 'bill_lines')[0];
        $this->assertSame('USD', $line['money'][0]['currency']);
        $this->assertContains(['workspaceId' => 'synthetic-alpha:1', 'resource' => 'bills', 'id' => '1',
            'role' => 'document', 'type' => 'parent'], $line['references']);
        $settlement = self::records($result, 'settlements')[0];
        $this->assertSame('settlement', $settlement['kind']);
        $states = array_column(self::records($result, 'categories'), 'state', 'id');
        $this->assertSame(['1' => 'active', '2' => 'archived'], $states);
        $this->assertSame('deleted', self::records($result, 'contacts')[0]['state']);
        $this->assertArrayNotHasKey('layout', $bill['fields']);
    }

    public function testAmbiguousFloatRenderingIsNotEmittedAsMoney(): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::sample('0.30000000000000004'), 'synthetic-alpha');
        $bill = self::records($result, 'bills')[0];
        $this->assertSame([], $bill['money']);
        $this->assertSame('ambiguous_amount', $bill['fields']['absent']['amount']);
        $this->assertSame('0.30000000000000004', $bill['fields']['observed']['amount']);
        $this->assertSame(1, $result['report']['ambiguityCount']);
        $this->assertSame('amount', $result['report']['ambiguities'][0]['column']);
        foreach (['1e-5', '12345678901.12345', '1,5', ' 1'] as $text) {
            $r = (new AkauntingDatabaseBundleConverter())->convert(self::sample($text), 'synthetic-alpha');
            $this->assertSame([], self::records($r, 'bills')[0]['money'], $text);
        }
        $r = (new AkauntingDatabaseBundleConverter())->convert(self::sample('-0.0000'), 'synthetic-alpha');
        $this->assertSame('0', self::records($r, 'bills')[0]['money'][0]['minor']);
    }

    public function testRepeatableAndCompanyScopedWorkspaces(): void {
        $a = (new AkauntingDatabaseBundleConverter())->convert(self::sample(), 'synthetic-alpha');
        $b = (new AkauntingDatabaseBundleConverter())->convert(self::sample(), 'synthetic-alpha');
        $this->assertSame($a['manifest'], $b['manifest']);
        $this->assertSame($a['chunks'], $b['chunks']);
        $this->assertSame(['synthetic-alpha:1'], array_column(json_decode($a['manifest'], true)['workspaces'], 'id'));
        $other = (new AkauntingDatabaseBundleConverter())->convert(self::sample(), 'synthetic-beta');
        $this->assertNotSame($a['manifest'], $other['manifest']);
    }

    public function testDanglingAndCrossCompanyReferencesAreReportedNotLinked(): void {
        $x = self::sample();
        $x['companies'][1]['documents'][0]['contact_id'] = '99';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha');
        $bill = self::records($result, 'bills')[0];
        $this->assertSame('unresolved_reference', $bill['fields']['absent']['contact_id']);
        $this->assertSame('99', $bill['fields']['observed']['contact_id']);
        $this->assertSame(1, $result['report']['unresolvedReferences']);
    }

    public function testOversizeTextIsOmittedWithDigestNotTruncated(): void {
        $x = self::sample();
        $long = str_repeat('a', 5000);
        $x['companies'][1]['documents'][0]['notes'] = $long;
        $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha'), 'bills')[0];
        $this->assertArrayNotHasKey('notes', $bill['fields']['observed']);
        $this->assertSame('omitted_length_5000_sha256_' . hash('sha256', $long), $bill['fields']['absent']['notes']);
    }

    public function testServerOmissionMarkerIsReportedWithLengthAndDigest(): void {
        $x = self::sample();
        $digest = hash('sha256', 'synthetic');
        $x['companies'][1]['documents'][0]['notes'] = "\0lfa-omitted:5000000:" . $digest;
        $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha'), 'bills')[0];
        $this->assertArrayNotHasKey('notes', $bill['fields']['observed']);
        $this->assertSame('omitted_length_5000000_sha256_' . $digest, $bill['fields']['absent']['notes']);
    }

    /** @return array<string,mixed> */
    private static function quoteHeavy(int $count): array {
        $x = self::sample();
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            // Quotes are escaped once in a chunk and again inside the envelope string: the envelope roughly
            // doubles while the raw chunk bytes stay below the limit.
            $rows[] = self::row('contacts', ['id' => (string)$i, 'name' => 'C', 'address' => str_repeat('"', 4000)]);
        }
        $x['companies'][1]['contacts'] = $rows;
        return $x;
    }

    public function testEnvelopeOverCoreLimitFailsWithBundleLimitEvenWhenChunksFit(): void {
        $limit = AkauntingDatabaseBundleConverter::MAX_ENVELOPE_BYTES;
        $small = (new AkauntingDatabaseBundleConverter())->convert(self::quoteHeavy(300), 'synthetic-alpha');
        $chunkBytes = array_sum(array_map('strlen', $small['chunks']));
        $envelopeBytes = strlen(AkauntingDatabaseBundleConverter::envelope($small));
        // At 700 rows the summed chunk bytes stay under the limit but the envelope exceeds it, so only the
        // envelope guard (not the chunk accumulation check) can reject the bundle.
        $this->assertLessThan($limit, (int)($chunkBytes / 300 * 700));
        $this->assertGreaterThan($limit, (int)($envelopeBytes / 300 * 700));
        $this->expectExceptionMessage('database_bundle_limit');
        (new AkauntingDatabaseBundleConverter())->convert(self::quoteHeavy(700), 'synthetic-alpha');
    }

    public function testShortValueResemblingTheMarkerStaysObservedWhenEscapedByTheExtractor(): void {
        $x = self::sample();
        $lookalike = "\0lfa-omitted:5000:" . str_repeat('a', 64);
        $x['companies'][1]['documents'][0]['notes'] = DatabaseSchema::LITERAL_MARKER . $lookalike;
        $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha'), 'bills')[0];
        $this->assertSame($lookalike, $bill['fields']['observed']['notes']);
        $this->assertArrayNotHasKey('notes', $bill['fields']['absent']);
    }

    public function testInvalidTimestampsAreUnqualifiedNotInvented(): void {
        $x = self::sample();
        $x['companies'][1]['accounts'][0]['created_at'] = '0000-00-00 00:00:00';
        $x['companies'][1]['accounts'][0]['updated_at'] = '2099-01-01 00:00:00';
        $account = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha'), 'accounts')[0];
        $this->assertNull($account['createdAt']);
        $this->assertNull($account['updatedAt']);
        $this->assertSame('timestamp_unqualified', $account['fields']['absent']['created_at']);
    }

    public function testEmptyResourcesAreDeclaredEmptyNeverUnavailable(): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::sample(), 'synthetic-alpha');
        $declared = array_column(json_decode($result['manifest'], true)['workspaces'][0]['resources'], 'status', 'resource');
        $this->assertSame('empty', $declared['invoices']);
        $this->assertSame('complete', $declared['bills']);
        $this->assertContains('taxes', $result['report']['unavailable']);
        $this->assertArrayNotHasKey('taxes', $declared);
    }

    public function testTransferLegsSplitsAndChildrenAreSourceOnlyWithoutMoney(): void {
        $x = self::sample();
        $base = ['currency_code' => 'USD', 'account_id' => '1', 'amount' => '100.0000'];
        $x['companies'][1]['transactions'] = [
            self::row('transactions', ['id' => '1', 'type' => 'expense', 'parent_id' => '0'] + $base),
            self::row('transactions', ['id' => '2', 'type' => 'income-transfer', 'parent_id' => '0'] + $base),
            self::row('transactions', ['id' => '3', 'type' => 'expense-transfer', 'parent_id' => '0'] + $base),
            self::row('transactions', ['id' => '4', 'type' => 'income', 'parent_id' => '0', 'split_id' => '1'] + $base),
            self::row('transactions', ['id' => '5', 'type' => 'income', 'parent_id' => '1'] + $base),
            self::row('transactions', ['id' => '6', 'type' => 'unknown-type', 'parent_id' => '0'] + $base),
        ];
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha');
        $byId = array_column(self::records($result, 'settlements'), null, 'id');
        $this->assertSame('settlement', $byId['1']['kind']);
        $this->assertSame('1000000', $byId['1']['money'][0]['minor']);
        foreach (['2', '3', '4', '5', '6'] as $id) {
            $this->assertSame('source_only', $byId[$id]['kind'], $id);
            $this->assertSame([], $byId[$id]['money'], $id);
            $this->assertSame('100.0000', $byId[$id]['fields']['observed']['amount'], $id);
        }
        $this->assertSame('unsupported_transfer_leg', $byId['2']['fields']['absent']['amount']);
        $this->assertSame('unsupported_split_or_child', $byId['4']['fields']['absent']['amount']);
        $this->assertSame('unsupported_transaction_type', $byId['6']['fields']['absent']['amount']);
        $this->assertSame(5, $result['report']['ambiguityCount']);
        $this->assertSame('complete', $result['inspection']['status']);
    }

    public function testInvalidStateAndInstanceFailClosedWithoutValues(): void {
        $x = self::sample();
        $x['companies'][1]['accounts'][0]['enabled'] = '2';
        try {
            (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha');
            $this->fail('state accepted');
        } catch (DomainException $e) {
            $this->assertSame('database_invalid_state', $e->getMessage());
        }
        $this->expectExceptionMessage('database_invalid_instance');
        (new AkauntingDatabaseBundleConverter())->convert(self::sample(), 'bad:instance');
    }
}
