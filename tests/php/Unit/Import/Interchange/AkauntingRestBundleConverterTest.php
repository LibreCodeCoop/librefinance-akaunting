<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Interchange;

use DomainException;
use OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingRestBundleConverter;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\ControlTotalComparator;
use PHPUnit\Framework\TestCase;

final class AkauntingRestBundleConverterTest extends TestCase {
    private const ALPHA = 'synthetic-alpha:1';
    private const BETA = 'synthetic-beta:1';
    private const CUTOFF = '2026-12-02T23:23:01Z';
    private const SNAPSHOT = 'synthetic-snapshot';

    private AkauntingRestBundleConverter $converter;

    protected function setUp(): void {
        parent::setUp();
        $this->converter = new AkauntingRestBundleConverter();
    }

    /** @return array<string,mixed> */
    private static function fixture(): array {
        return (require dirname(__DIR__, 4) . '/import/fixtures/akaunting-profile-v1.php')['observed']['instances'];
    }

    private static function single(array $data): array {
        return ['pages' => [['cursor' => null, 'next' => null, 'total' => count($data), 'data' => $data]]];
    }

    /** Builds REST-named rows from the independent synthetic fixture (neutral names there). */
    private static function bundle(): array {
        $instances = [];
        foreach (self::fixture() as $label => $f) {
            $lines = [];
            $bills = [];
            foreach ($f['bills'] as $b) {
                $lines = [];
                foreach ($b['lines'] as $l) {
                    $lines[] = ['id' => (int)$l['id'], 'document_id' => (int)$b['id'], 'item_id' => (int)$l['item'],
                        'price' => $l['price'], 'total' => $l['total']];
                }
                $bills[] = ['id' => (int)$b['id'], 'type' => 'bill', 'document_number' => $b['number'],
                    'status' => $b['status'], 'issued_at' => $b['issuedAt'], 'due_at' => $b['dueAt'],
                    'amount' => $b['amount'], 'currency_code' => $b['currency'],
                    'category_id' => (int)$b['category'], 'contact_id' => (int)$b['contact'],
                    'items' => ['data' => $lines]];
            }
            $instances[$label] = ['collections' => [
                'accounts' => self::single(array_map(static fn(array $a): array => ['id' => (int)$a['id'],
                    'name' => $a['name'], 'type' => $a['type'], 'currency_code' => $a['currency']], $f['accounts'])),
                'categories' => self::single(array_map(static fn(array $c): array => ['id' => (int)$c['id'],
                    'name' => $c['name'], 'type' => $c['type'], 'parent_id' => null], $f['categories'])),
                'items' => self::single(array_map(static fn(array $i): array => ['id' => (int)$i['id'],
                    'name' => $i['name'], 'category_id' => (int)$i['category'],
                    'sale_price' => $i['salePrice'], 'purchase_price' => $i['purchasePrice']], $f['items'])),
                'contacts' => self::single(array_map(static fn(array $c): array => ['id' => (int)$c['id'],
                    'name' => $c['name'], 'type' => $c['type']], $f['contacts'])),
                'transactions' => self::single(array_map(static fn(array $t): array => ['id' => (int)$t['id'],
                    'type' => $t['type'], 'number' => $t['number'], 'paid_at' => $t['paidAt'],
                    'amount' => $t['amount'], 'currency_code' => $t['currency'],
                    'account_id' => (int)$t['account'], 'category_id' => (int)$t['category'],
                    'contact_id' => $t['contact'] === null ? null : (int)$t['contact'],
                    'document_id' => $t['document'] === null ? null : (int)$t['document'],
                    'parent_id' => null, 'split_id' => null], $f['transactions'])),
                'bills' => self::single($bills),
                'invoices' => self::single([]), 'taxes' => self::single([]),
                'transfers' => self::single([]), 'reconciliations' => self::single([]),
            ]];
        }
        return ['profile' => 'akaunting-3.3.2-public-rest-json', 'sourceVersion' => '3.3.2',
            'cutoff' => self::CUTOFF, 'snapshotId' => self::SNAPSHOT, 'unavailable' => ['extension.example'],
            'instances' => $instances];
    }

    private static function evidence(array $override = []): array {
        $unit = ['currency' => 'USD', 'scale' => 2];
        $money = [];
        foreach ([self::ALPHA, self::BETA] as $label) {
            $money[$label] = ['accounts' => $unit, 'items' => $unit, 'transactions' => $unit,
                'bills' => $unit, 'bill_lines' => $unit];
        }
        return $override + ['instanceId' => 'synthetic-akaunting', 'snapshotId' => self::SNAPSHOT,
            'cutoff' => self::CUTOFF, 'money' => $money];
    }

    private function expectCode(string $code, callable $operation, string $leak = ''): void {
        try {
            $operation();
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
            if ($leak !== '') {
                $this->assertStringNotContainsString($leak, $e->getMessage());
            }
            return;
        }
        $this->fail('Unexpected acceptance, expected ' . $code);
    }

    /** @return list<array<string,mixed>> */
    private static function records(array $converted, string $workspace, string $resource): array {
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $records = [];
        foreach ($manifest['chunks'] as $desc) {
            if ($desc['workspaceId'] === $workspace && $desc['resource'] === $resource) {
                $chunk = json_decode($converted['chunks'][$desc['id']], true, 32, JSON_THROW_ON_ERROR);
                array_push($records, ...$chunk['records']);
            }
        }
        return $records;
    }

    /** Independent decimal-string arithmetic over the fixture rows; no converter code. */
    private static function cents(string $decimal): int {
        [$whole, $fraction] = explode('.', $decimal);
        return (int)$whole * 100 + (int)$fraction;
    }

    public function testIdNormalizationDoesNotMutateCallerReferences(): void {
        $bundle = self::bundle();
        $id = $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['id'];
        $account = $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['account_id'];
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['id'] = &$id;
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['account_id'] = &$account;
        $expectedId = $id;
        $expectedAccount = $account;
        $before = $this->converter->convert(self::bundle(), self::evidence());
        $after = $this->converter->convert($bundle, self::evidence());
        $this->assertSame($expectedId, $id);
        $this->assertSame($expectedAccount, $account);
        $this->assertSame($before['inspection']['recordIndex'], $after['inspection']['recordIndex']);
        // The same protection must hold if conversion subsequently fails.
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['enabled'] = null;
        $this->expectCode('akaunting_invalid_state', fn() => $this->converter->convert($bundle, self::evidence()));
        $this->assertSame($expectedId, $id);
        $this->assertSame($expectedAccount, $account);
    }

    /** Synthetic nonempty paginated sales invoices (3.3.2 Document resource names; no real values). */
    private static function withInvoices(): array {
        $bundle = self::bundle();
        $bill = $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0];
        $invoice = static fn(int $id, int $lineId): array => [
            'id' => $id, 'company_id' => 1, 'type' => 'invoice', 'document_number' => 'INV-' . $id,
            'status' => 'sent', 'issued_at' => '2026-01-05T00:00:00Z', 'due_at' => '2026-02-05T00:00:00Z',
            'amount' => '12.50', 'currency_code' => $bill['currency_code'], 'currency_rate' => 1,
            'category_id' => $bill['category_id'], 'contact_id' => $bill['contact_id'],
            'item_taxes' => ['data' => [['id' => 5, 'document_id' => $id, 'amount' => '0.50']]],
            'totals' => ['data' => [['id' => 6, 'code' => 'sub_total', 'name' => 'Subtotal', 'amount' => '12.00',
                'sort_order' => 1]]],
            'items' => ['data' => [['id' => $lineId, 'company_id' => 1, 'document_id' => $id, 'item_id' => null,
                'type' => 'item', 'name' => 'Synthetic', 'price' => '12.00', 'total' => '12.00']]],
        ];
        $bundle['instances'][self::ALPHA]['collections']['invoices'] = ['pages' => [
            ['cursor' => null, 'next' => 'p2', 'total' => 2, 'data' => [$invoice(901, 9001)]],
            ['cursor' => 'p2', 'next' => null, 'total' => 2, 'data' => [$invoice(902, 9002)]],
        ]];
        return $bundle;
    }

    private static function salesEvidence(): array {
        $evidence = self::evidence();
        $unit = ['currency' => 'USD', 'scale' => 2];
        $evidence['money'][self::ALPHA]['invoices'] = $unit;
        $evidence['money'][self::ALPHA]['invoice_lines'] = $unit;
        return $evidence;
    }

    public function testVerifiedSalesInvoiceLayoutIsConvertedWithoutInventingSettlement(): void {
        $converted = $this->converter->convert(self::withInvoices(), self::salesEvidence());
        $this->assertSame('complete', $converted['inspection']['status']);
        $this->assertFalse($converted['inspection']['applyAuthorized']);
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $status = array_column(array_column($manifest['workspaces'], 'resources', 'id')[self::ALPHA], 'status', 'resource');
        $this->assertSame('complete', $status['invoices']);
        $this->assertSame('complete', $status['invoice_lines']);
        // The other workspace keeps the legacy empty-invoice handling.
        $beta = array_column(array_column($manifest['workspaces'], 'resources', 'id')[self::BETA], 'status', 'resource');
        $this->assertSame('empty', $beta['invoices']);
        // A verified-empty parent declares its derived lines verified-empty (needed for replay accounting).
        $this->assertSame('empty', $beta['invoice_lines']);
        $invoices = self::records($converted, self::ALPHA, 'invoices');
        $this->assertCount(2, $invoices);
        $this->assertSame('commercial_document', $invoices[0]['kind']);
        $this->assertSame([['role' => 'amount', 'minor' => '1250', 'currency' => 'USD', 'scale' => 2]], $invoices[0]['money']);
        // Status, dates, taxes and totals are preserved as observed evidence, never interpreted.
        $this->assertSame('sent', $invoices[0]['fields']['observed']['status']);
        $this->assertSame('preserved_unmapped', $invoices[0]['fields']['unmapped']['status']);
        $this->assertArrayHasKey('item_taxes', $invoices[0]['fields']['unmapped']['fields']);
        $this->assertArrayHasKey('totals', $invoices[0]['fields']['unmapped']['fields']);
        $line = self::records($converted, self::ALPHA, 'invoice_lines')[0];
        $this->assertSame([['role' => 'price', 'minor' => '1200', 'currency' => 'USD', 'scale' => 2],
            ['role' => 'total', 'minor' => '1200', 'currency' => 'USD', 'scale' => 2]], $line['money']);
        $this->assertSame('parent', $line['references'][0]['type']);
        $this->assertSame('invoices', $line['references'][0]['resource']);
        // Quantity and discount are absent from the observed resource: never invented.
        $this->assertArrayNotHasKey('quantity', $line['fields']['observed']);
        $this->assertArrayNotHasKey('invoices', $converted['unavailable'][self::ALPHA]);
        $this->assertSame($converted, $this->converter->convert(self::withInvoices(), self::salesEvidence()));
    }

    public function testDecodedEmptyInvoiceLinesAreAmbiguousNotVerifiedEmpty(): void {
        $bundle = self::withInvoices();
        $bundle['instances'][self::ALPHA]['collections']['invoices']['pages'][0]['data'][0]['items'] = ['data' => []];
        // A bare [] may have been {} before decoding: no verified-empty line claim.
        $this->expectCode('akaunting_field_shape_ambiguous',
            fn() => $this->converter->convert($bundle, self::salesEvidence()));
        // Control: a nonempty line list still converts.
        $this->assertSame('complete',
            $this->converter->convert(self::withInvoices(), self::salesEvidence())['inspection']['status']);
    }

    public function testPopulatedToEmptyInvoiceReplayCountsRemovedLines(): void {
        $before = $this->converter->convert(self::withInvoices(), self::salesEvidence());
        $emptied = self::withInvoices();
        $emptied['instances'][self::ALPHA]['collections']['invoices'] = self::single([]);
        $after = $this->converter->convert($emptied, self::salesEvidence());
        $manifest = json_decode($after['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $status = array_column(array_column($manifest['workspaces'], 'resources', 'id')[self::ALPHA], 'status', 'resource');
        $this->assertSame('empty', $status['invoices']);
        $this->assertSame('empty', $status['invoice_lines']);
        $comparison = (new BundleValidator())->inspect($after['manifest'], $after['chunks'], $after['artifacts'],
            null, $before['inspection']);
        $this->assertFalse($comparison['applyAuthorized']);
        // Two invoices and their two lines are all reported absent, not only the invoices.
        $this->assertSame(4, $comparison['absentFromSnapshot']);
        // A missing parent stays unavailable and declares no lines at all.
        $missing = self::withInvoices();
        unset($missing['instances'][self::ALPHA]['collections']['invoices']);
        $converted = $this->converter->convert($missing, self::salesEvidence());
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $status = array_column(array_column($manifest['workspaces'], 'resources', 'id')[self::ALPHA], 'status', 'resource');
        $this->assertArrayNotHasKey('invoice_lines', $status);
        $this->assertSame('unavailable', $converted['unavailable'][self::ALPHA]['invoices']);
    }

    public function testSalesInvoiceFailuresAreClosed(): void {
        $this->expectCode('akaunting_money_evidence_missing',
            fn() => $this->converter->convert(self::withInvoices(), self::evidence()));
        $float = self::withInvoices();
        $float['instances'][self::ALPHA]['collections']['invoices']['pages'][0]['data'][0]['amount'] = 12.5;
        $this->expectCode('akaunting_money_inexact', fn() => $this->converter->convert($float, self::salesEvidence()));
        $missing = self::withInvoices();
        $missing['instances'][self::ALPHA]['collections']['invoices']['pages'][0]['data'][0]['contact_id'] = 999999;
        $this->expectCode('akaunting_missing_reference', fn() => $this->converter->convert($missing, self::salesEvidence()));
        $partial = self::withInvoices();
        $partial['instances'][self::ALPHA]['collections']['invoices']['pages'][1]['cursor'] = 'orphan';
        $this->expectCode('akaunting_collection_truncated', fn() => $this->converter->convert($partial, self::salesEvidence()));
        $currency = self::withInvoices();
        $currency['instances'][self::ALPHA]['collections']['invoices']['pages'][0]['data'][0]['currency_code'] = 'EUR';
        $this->expectCode('akaunting_currency_mismatch', fn() => $this->converter->convert($currency, self::salesEvidence()));
        $unverified = self::withInvoices();
        $unverified['instances'][self::ALPHA]['collections']['invoices']['pages'][0]['data'][0]['type'] = 'estimate';
        $this->expectCode('akaunting_collection_unsupported', fn() => $this->converter->convert($unverified, self::salesEvidence()));
    }

    public function testRawStructuralPageCountKeepsTheAdapterBoundary(): void {
        $bundle = self::bundle();
        $collection = &$bundle['instances'][self::ALPHA]['collections']['contacts'];
        $rows = $collection['pages'][0]['data'];
        $collection['pages'] = [];
        for ($i = 0; $i < 200; ++$i) {
            $collection['pages'][] = ['cursor' => $i === 0 ? null : 'page-' . $i,
                'next' => $i === 199 ? null : 'page-' . ($i + 1),
                'total' => count($rows), 'data' => $i === 0 ? $rows : []];
        }
        $this->assertSame('complete', $this->converter->convertJson(
            json_encode($bundle, JSON_THROW_ON_ERROR), self::evidence())['inspection']['status']);
        $collection['pages'][199]['next'] = 'page-200';
        $collection['pages'][] = ['cursor' => 'page-200', 'next' => null,
            'total' => count($rows), 'data' => []];
        $this->expectCode('akaunting_collection_invalid_response', fn() => $this->converter->convertJson(
            json_encode($bundle, JSON_THROW_ON_ERROR), self::evidence()));
    }

    public function testCorrectedProjectionEvidenceRemainsAConflictAgainstPriorInventory(): void {
        $before = $this->converter->convert(self::bundle(), self::evidence());
        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['transactions']['scale'] = 3;
        $after = $this->converter->convert(self::bundle(), $evidence);
        $key = self::ALPHA . '/settlements/1';
        $this->assertSame($before['inspection']['recordIndex'][$key]['version'], $after['inspection']['recordIndex'][$key]['version']);
        $this->assertNotSame($before['inspection']['recordIndex'][$key]['sha256'], $after['inspection']['recordIndex'][$key]['sha256']);
        $comparison = (new BundleValidator())->inspect($after['manifest'], $after['chunks'], $after['artifacts'], null, $before['inspection']);
        $this->assertGreaterThan(0, $comparison['conflicts']);
        $this->assertFalse($comparison['applyAuthorized']);
    }

    public function testIdentityContentIndexAndExactMinorUnits(): void {
        $converted = $this->converter->convert(self::bundle(), self::evidence());
        $inspection = $converted['inspection'];
        $this->assertSame('complete', $inspection['status']);
        $this->assertFalse($inspection['applyAuthorized']);
        $this->assertFalse($inspection['sourceAttested']);
        $this->assertTrue($inspection['mappingRequired']);
        $this->assertSame(2, $inspection['workspaceCount']);
        $this->assertSame(30, $inspection['observedRecords']);
        $this->assertSame(['system' => 'akaunting', 'instanceId' => 'synthetic-akaunting'],
            $inspection['sourceIdentity']);
        $this->assertSame('3.3.2', $inspection['sourceVersion']);
        $index = $inspection['recordIndex'];
        // Overlapping native IDs stay apart; the bill payment is emitted once, as a payment.
        $this->assertArrayHasKey('synthetic-alpha:1/settlements/1', $index);
        $this->assertArrayHasKey('synthetic-beta:1/settlements/1', $index);
        $this->assertNotSame($index['synthetic-alpha:1/settlements/1']['sha256'],
            $index['synthetic-beta:1/settlements/1']['sha256']);
        $this->assertArrayHasKey('synthetic-alpha:1/settlements/3', $index);
        $this->assertArrayNotHasKey('synthetic-alpha:1/payments/3', $index);
        $this->assertSame('settlement', $index['synthetic-alpha:1/settlements/3']['kind']);
        $this->assertSame('commercial_document', $index['synthetic-alpha:1/bills/1']['kind']);
        $this->assertSame('master_data', $index['synthetic-alpha:1/contacts/2']['kind']);

        $income = self::records($converted, self::ALPHA, 'settlements')[0];
        $this->assertSame([['role' => 'amount', 'minor' => '12345', 'currency' => 'USD', 'scale' => 2]], $income['money']);
        $payment = self::records($converted, self::ALPHA, 'settlements')[2];
        $this->assertContains(['workspaceId' => self::ALPHA, 'resource' => 'bills', 'id' => '1',
            'role' => 'bill', 'type' => 'parent'], $payment['references']);
        $this->assertContains(['workspaceId' => self::ALPHA, 'resource' => 'contacts', 'id' => '2',
            'role' => 'contact', 'type' => 'reference'], $payment['references']);
        $this->assertContains(['workspaceId' => self::ALPHA, 'resource' => 'accounts', 'id' => '1',
            'role' => 'account', 'type' => 'reference'], $payment['references']);
        $line = self::records($converted, self::ALPHA, 'bill_lines')[0];
        $this->assertSame([['role' => 'price', 'minor' => '525', 'currency' => 'USD', 'scale' => 2],
            ['role' => 'total', 'minor' => '1050', 'currency' => 'USD', 'scale' => 2]], $line['money']);
        $this->assertSame('parent', $line['references'][0]['type']);

        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $resources = array_column($manifest['workspaces'], 'resources', 'id')[self::ALPHA];
        $status = array_column($resources, 'status', 'resource');
        $this->assertSame('empty', $status['invoices']);
        $this->assertSame('complete', $status['settlements']);
        $this->assertArrayNotHasKey('payments', $status);
        $this->assertArrayNotHasKey('reports', $status);
        $this->assertSame('missing_capability', $converted['unavailable'][self::ALPHA]['reports']);
        $this->assertSame('missing_capability', $converted['unavailable'][self::ALPHA]['extension.example']);
        $this->assertArrayNotHasKey('invoices', $converted['unavailable'][self::ALPHA]);
        foreach ($manifest['chunks'] as $desc) {
            $this->assertLessThanOrEqual(250, $desc['count']);
        }
        $this->assertSame($converted, $this->converter->convert(self::bundle(), self::evidence()));
    }

    public function testHandCalculatedControlsMatchPerCompanyAndCurrency(): void {
        $converted = $this->converter->convert(self::bundle(), self::evidence());
        $source = [];
        $destination = [];
        $plan = [];
        foreach (self::fixture() as $label => $f) {
            // Re-derived from the synthetic rows by decimal-string arithmetic.
            $income = 0;
            $expense = 0;
            $linked = 0;
            foreach ($f['transactions'] as $t) {
                if ($t['type'] === 'income') {
                    $income += self::cents($t['amount']);
                } else {
                    $expense += self::cents($t['amount']);
                    if ($t['document'] !== null) {
                        $linked += self::cents($t['amount']);
                    }
                }
            }
            $bill = array_sum(array_map(static fn(array $b): int => self::cents($b['amount']), $f['bills']));
            $this->assertSame([$f['controls']['incomeMinor'], $f['controls']['expenseMinor'], $f['controls']['billMinor'],
                $f['controls']['netMinor']], [$income, $expense, $bill, $income - $expense]);

            $neutralIncome = 0;
            $neutralExpense = 0;
            $neutralLinked = 0;
            foreach (['settlements'] as $resource) {
                foreach (self::records($converted, $label, $resource) as $record) {
                    $this->assertCount(1, $record['money']);
                    $this->assertSame(['amount', 'USD', 2], [$record['money'][0]['role'],
                        $record['money'][0]['currency'], $record['money'][0]['scale']]);
                    $minor = (int)$record['money'][0]['minor'];
                    $this->assertContains($record['fields']['observed']['type'] ?? null, ['income', 'expense']);
                    if ($record['fields']['observed']['type'] === 'income') {
                        $neutralIncome += $minor;
                    } else {
                        $neutralExpense += $minor;
                        foreach ($record['references'] as $reference) {
                            $neutralLinked += $reference['type'] === 'parent' && $reference['resource'] === 'bills' ? $minor : 0;
                        }
                    }
                }
            }
            $billMoney = self::records($converted, $label, 'bills')[0]['money'][0];
            $this->assertSame(['amount', 'USD', 2], [$billMoney['role'], $billMoney['currency'], $billMoney['scale']]);
            $neutralBill = (int)$billMoney['minor'];
            $this->assertSame([$f['controls']['incomeMinor'], $f['controls']['expenseMinor'],
                $f['controls']['billMinor']], [$neutralIncome, $neutralExpense, $neutralBill]);

            $plan[] = ['sourceWorkspaceId' => $label, 'destinationWorkspaceId' => $label, 'currency' => 'USD',
                'scale' => 2, 'requiredControls' => ['settlement_net', 'obligation_outstanding']];
            $source[] = ['workspaceId' => $label, 'currency' => 'USD', 'scale' => 2, 'controls' => [
                ['name' => 'settlement_net', 'minor' => (string)$f['controls']['netMinor']],
                ['name' => 'obligation_outstanding', 'minor' => (string)$f['controls']['billOutstandingMinor']]]];
            $destination[] = ['workspaceId' => $label, 'currency' => 'USD', 'scale' => 2, 'controls' => [
                ['name' => 'settlement_net', 'minor' => (string)($neutralIncome - $neutralExpense)],
                ['name' => 'obligation_outstanding', 'minor' => (string)($neutralBill - $neutralLinked)]]];
        }
        $comparator = new ControlTotalComparator();
        $result = $comparator->compare(self::CUTOFF, $plan, ['cutoff' => self::CUTOFF, 'scopes' => $source],
            ['cutoff' => self::CUTOFF, 'scopes' => $destination]);
        $this->assertSame(['status' => 'matched', 'diagnostics' => []], $result);
        // A changed control for one company is a difference; companies are never combined.
        $destination[0]['controls'][0]['minor'] = '1';
        $different = $comparator->compare(self::CUTOFF, $plan, ['cutoff' => self::CUTOFF, 'scopes' => $source],
            ['cutoff' => self::CUTOFF, 'scopes' => $destination]);
        $this->assertSame('different', $different['status']);
    }

    public function testControlsMatchForTwoCompaniesInDifferentCurrenciesAndScales(): void {
        $bundle = self::bundle();
        $evidence = self::evidence();
        foreach (['accounts', 'transactions', 'bills'] as $resource) {
            foreach ($bundle['instances'][self::BETA]['collections'][$resource]['pages'][0]['data'] as $i => $row) {
                $bundle['instances'][self::BETA]['collections'][$resource]['pages'][0]['data'][$i]['currency_code'] = 'EUR';
            }
        }
        foreach (array_keys($evidence['money'][self::BETA]) as $resource) {
            $evidence['money'][self::BETA][$resource] = ['currency' => 'EUR', 'scale' => 3];
        }
        $converted = $this->converter->convert($bundle, $evidence);
        $units = [self::ALPHA => ['USD', 2, 100], self::BETA => ['EUR', 3, 1000]];
        $plan = [];
        $source = [];
        $destination = [];
        foreach (self::fixture() as $label => $f) {
            [$currency, $scale, $factor] = $units[$label];
            $income = 0;
            $expense = 0;
            foreach ($f['transactions'] as $t) {
                $minor = intdiv(self::cents($t['amount']) * $factor, 100);
                if ($t['type'] === 'income') {
                    $income += $minor;
                } else {
                    $expense += $minor;
                }
            }
            $neutralIncome = 0;
            $neutralExpense = 0;
            foreach (self::records($converted, $label, 'settlements') as $record) {
                $this->assertSame(['amount', $currency, $scale], [$record['money'][0]['role'],
                    $record['money'][0]['currency'], $record['money'][0]['scale']]);
                $this->assertContains($record['fields']['observed']['type'] ?? null, ['income', 'expense']);
                if ($record['fields']['observed']['type'] === 'income') {
                    $neutralIncome += (int)$record['money'][0]['minor'];
                } else {
                    $neutralExpense += (int)$record['money'][0]['minor'];
                }
            }
            $this->assertSame([$income, $expense], [$neutralIncome, $neutralExpense]);
            $plan[] = ['sourceWorkspaceId' => $label, 'destinationWorkspaceId' => $label, 'currency' => $currency,
                'scale' => $scale, 'requiredControls' => ['settlement_net']];
            $source[] = ['workspaceId' => $label, 'currency' => $currency, 'scale' => $scale,
                'controls' => [['name' => 'settlement_net', 'minor' => (string)intdiv($f['controls']['netMinor'] * $factor, 100)]]];
            $destination[] = ['workspaceId' => $label, 'currency' => $currency, 'scale' => $scale,
                'controls' => [['name' => 'settlement_net', 'minor' => (string)($neutralIncome - $neutralExpense)]]];
        }
        $this->assertSame('72310', $source[1]['controls'][0]['minor']);
        $result = (new ControlTotalComparator())->compare(self::CUTOFF, $plan,
            ['cutoff' => self::CUTOFF, 'scopes' => $source], ['cutoff' => self::CUTOFF, 'scopes' => $destination]);
        $this->assertSame(['status' => 'matched', 'diagnostics' => []], $result);
    }

    public function testExplicitNullEnabledIsRejectedAndAbsentEnabledDefaultsToActive(): void {
        $bundle = self::bundle();
        $this->assertSame('active', self::records($this->converter->convert($bundle, self::evidence()),
            self::ALPHA, 'contacts')[0]['state']);
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['enabled'] = null;
        $this->expectCode('akaunting_invalid_state', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testConvertJsonRejectsObjectShapedListsAndListLikeObjects(): void {
        $json = json_encode(self::bundle(), JSON_THROW_ON_ERROR);
        $this->assertSame('complete', $this->converter->convertJson($json, self::evidence())['inspection']['status']);
        $objectData = str_replace('"invoices":{"pages":[{"cursor":null,"next":null,"total":0,"data":[]}]}',
            '"invoices":{"pages":[{"cursor":null,"next":null,"total":0,"data":{}}]}', $json);
        $this->assertNotSame($json, $objectData);
        $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convertJson($objectData,
            self::evidence()));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_tags'] = 'MARK';
        $listLike = str_replace('"MARK"', '{"0":"red","1":"blue"}', json_encode($bundle, JSON_THROW_ON_ERROR));
        $this->expectCode('akaunting_field_shape_ambiguous', fn() => $this->converter->convertJson($listLike,
            self::evidence()));
    }

    public function testUnknownFieldsLifecycleTimestampsAndAbsentAmountsArePreserved(): void {
        $bundle = self::bundle();
        $c = &$bundle['instances'][self::ALPHA]['collections'];
        $c['transactions']['pages'][0]['data'][1]['x_unmapped_flag'] = 'kept-a';
        $c['transactions']['pages'][0]['data'][1]['x_nested'] = ['n' => 'kept-b', 'list' => [1, null, true]];
        $c['transactions']['pages'][0]['data'][1]['created_at'] = '2026-01-10T20:00:00-03:00';
        $c['transactions']['pages'][0]['data'][1]['updated_at'] = '2026-01-10 21:00:00';
        $c['items']['pages'][0]['data'][0]['purchase_price'] = null;
        $c['items']['pages'][0]['data'][0]['enabled'] = false;
        unset($c['items']['pages'][0]['data'][0]['sale_price']);
        $c['contacts']['pages'][0]['data'][0]['deleted_at'] = '2026-01-12T00:00:00+00:00';
        $c['bills']['pages'][0]['data'][0]['totals'] = ['data' => [['code' => 'sub_total', 'amount' => '10.50']]];
        $c['bills']['pages'][0]['data'][0]['amount'] = ['unexpected' => 'shape'];
        unset($c);
        $converted = $this->converter->convert($bundle, self::evidence());

        $tx = self::records($converted, self::ALPHA, 'settlements')[1];
        $this->assertSame('preserved_unmapped', $tx['fields']['unmapped']['status']);
        $this->assertSame(['x_unmapped_flag' => 'kept-a', 'x_nested' => ['n' => 'kept-b', 'list' => [1, null, true]]],
            $tx['fields']['unmapped']['fields']);
        $this->assertSame('2026-01-10T23:00:00Z', $tx['createdAt']);
        $this->assertNull($tx['updatedAt']);
        $this->assertSame('none', self::records($converted, self::BETA, 'settlements')[0]['fields']['unmapped']['status']);

        $item = self::records($converted, self::ALPHA, 'items')[0];
        $this->assertSame([], $item['money']);
        $this->assertSame(['sale_price' => 'absent', 'purchase_price' => 'null'], $item['fields']['absent']);
        $this->assertSame('archived', $item['state']);
        $this->assertSame('deleted', self::records($converted, self::ALPHA, 'contacts')[0]['state']);
        $this->assertSame('active', self::records($converted, self::ALPHA, 'contacts')[1]['state']);

        $bill = self::records($converted, self::ALPHA, 'bills')[0];
        $this->assertSame('partial', $bill['fields']['observed']['status']);
        $this->assertSame([], $bill['money']);
        $this->assertSame(['amount' => 'unsupported'], $bill['fields']['absent']);
        $this->assertSame(['unexpected' => 'shape'], $bill['fields']['unmapped']['fields']['amount']);
        $this->assertSame(['data' => [['code' => 'sub_total', 'amount' => '10.50']]],
            $bill['fields']['unmapped']['fields']['totals']);
        $this->assertSame('complete', $converted['inspection']['status']);
    }

    public function testSourceIdentityIsCallerSuppliedAndStableAcrossRosterChanges(): void {
        $full = $this->converter->convert(self::bundle(), self::evidence());
        $bundle = self::bundle();
        unset($bundle['instances'][self::BETA]);
        $evidence = self::evidence();
        unset($evidence['money'][self::BETA]);
        $alphaOnly = $this->converter->convert($bundle, $evidence);
        $this->assertSame($full['inspection']['sourceIdentity'], $alphaOnly['inspection']['sourceIdentity']);
        $replay = (new BundleValidator())->inspect($alphaOnly['manifest'], $alphaOnly['chunks'],
            $alphaOnly['artifacts'], null, $full['inspection']);
        $this->assertSame(15, $replay['unchanged']);
        $this->assertSame(0, $replay['absentFromSnapshot']);
        $this->assertSame(0, $replay['conflicts']);
        // Long workspace labels never leak into the identity, and the identity must be explicit and bounded.
        $labels = [];
        $bundle = self::bundle();
        $template = $bundle['instances'][self::ALPHA];
        $bundle['instances'] = [];
        $evidence = self::evidence();
        $evidence['money'] = [];
        foreach (['p', 'q', 'r'] as $letter) {
            $label = $letter . str_repeat('a', 49) . ':1';
            $labels[] = $label;
            $bundle['instances'][$label] = $template;
            $evidence['money'][$label] = self::evidence()['money'][self::ALPHA];
        }
        $converted = $this->converter->convert($bundle, $evidence);
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame($labels, array_column($manifest['workspaces'], 'id'));
        $this->assertSame('synthetic-akaunting', $converted['inspection']['sourceIdentity']['instanceId']);
        foreach ([str_repeat('a', 129), 'bad id', '', 7, null] as $invalid) {
            $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(),
                self::evidence(['instanceId' => $invalid])));
        }
        $missing = self::evidence();
        unset($missing['instanceId']);
        $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(), $missing));
    }

    public function testSnapshotIdOutsideTheWireFormatIsRejectedExplicitly(): void {
        $bundle = self::bundle();
        $bundle['snapshotId'] = 'rest/2026-12-02';
        $this->expectCode('akaunting_snapshot_id_unsupported', fn() => $this->converter->convert($bundle,
            self::evidence(['snapshotId' => 'rest/2026-12-02'])));
        $bundle['snapshotId'] = 'rest-2026-12-02';
        $converted = $this->converter->convert($bundle, self::evidence(['snapshotId' => 'rest-2026-12-02']));
        $this->assertSame('complete', $converted['inspection']['status']);
    }

    public function testBillLineMoneyMustAgreeWithTheParentBillCurrency(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['currency_code'] = 'EUR';
        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['bills']['currency'] = 'EUR';
        $this->expectCode('akaunting_currency_mismatch', fn() => $this->converter->convert($bundle, $evidence));
        $evidence['money'][self::ALPHA]['bill_lines']['currency'] = 'EUR';
        $line = self::records($this->converter->convert($bundle, $evidence), self::ALPHA, 'bill_lines')[0];
        $this->assertSame('EUR', $line['money'][0]['currency']);
        $this->assertSame('525', $line['money'][0]['minor']);
        // A parent without a verifiable currency cannot vouch for line money.
        $bundle = self::bundle();
        $row = &$bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0];
        unset($row['currency_code']);
        $row['amount'] = null;
        unset($row);
        $this->expectCode('akaunting_currency_mismatch', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testTransactionIdentityIsStableWhenItsBillLinkChanges(): void {
        $pinned = ['versions' => [self::ALPHA => ['transactions' => ['2' => 'v-2']]]];
        $before = $this->converter->convert(self::bundle(), self::evidence($pinned));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][1]['document_id'] = 1;
        $after = $this->converter->convert($bundle, self::evidence($pinned));
        $this->assertSame(array_keys($before['inspection']['recordIndex']), array_keys($after['inspection']['recordIndex']));
        $tx = self::records($after, self::ALPHA, 'settlements')[1];
        $this->assertContains(['workspaceId' => self::ALPHA, 'resource' => 'bills', 'id' => '1',
            'role' => 'bill', 'type' => 'parent'], $tx['references']);
        $replay = (new BundleValidator())->inspect($after['manifest'], $after['chunks'], $after['artifacts'], null,
            $before['inspection']);
        $this->assertSame(1, $replay['conflicts']);
        $this->assertSame(0, $replay['absentFromSnapshot']);
        $this->assertSame(29, $replay['unchanged']);
    }

    public function testChunksRespectTheByteLimitAndPreserveRecordOrder(): void {
        $bundle = self::bundle();
        $contacts = [];
        for ($i = 1; $i <= 250; ++$i) {
            $contacts[] = ['id' => $i, 'name' => 'Synthetic contact ' . $i, 'type' => 'vendor',
                'x_note' => str_repeat('n', 4000)];
        }
        $bundle['instances'][self::ALPHA]['collections']['contacts'] = self::single($contacts);
        $converted = $this->converter->convert($bundle, self::evidence());
        $this->assertSame('complete', $converted['inspection']['status']);
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $parts = array_values(array_filter($manifest['chunks'],
            static fn(array $d): bool => $d['workspaceId'] === self::ALPHA && $d['resource'] === 'contacts'));
        $this->assertGreaterThan(1, count($parts));
        foreach ($parts as $desc) {
            // Headroom for the longest ID BundleRepacker can assign.
            $this->assertLessThanOrEqual(1048576 - 3, $desc['bytes']);
            $this->assertLessThanOrEqual(250, $desc['count']);
        }
        $ids = array_map(static fn(array $r): string => $r['id'], self::records($converted, self::ALPHA, 'contacts'));
        $this->assertSame(array_map('strval', range(1, 250)), $ids);
        $repacked = $this->converter->repartition($converted, 50);
        $after = (new BundleValidator())->inspect($repacked['manifest'], $repacked['chunks'], $repacked['artifacts'],
            null, $converted['inspection']);
        $this->assertSame($converted['inspection']['recordIndex'], $after['recordIndex']);
    }

    public function testRepartitionIsLosslessAndKeepsIdenticalIndex(): void {
        $converted = $this->converter->convert(self::bundle(), self::evidence());
        $repacked = $this->converter->repartition($converted, 1);
        $this->assertGreaterThan(count($converted['chunks']), count($repacked['chunks']));
        $after = (new BundleValidator())->inspect($repacked['manifest'], $repacked['chunks'], $repacked['artifacts'],
            null, $converted['inspection']);
        $this->assertSame($converted['inspection']['recordIndex'], $after['recordIndex']);
        $this->assertSame(30, $after['unchanged']);
        $this->assertSame(0, $after['conflicts']);
    }

    public function testModifiedContentChangesHashAndIsAConflictAgainstPreviousInventory(): void {
        $versions = ['versions' => [self::ALPHA => ['transactions' => ['1' => 'v-1']]]];
        $before = $this->converter->convert(self::bundle(), self::evidence($versions));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['amount'] = '123.46';
        $after = $this->converter->convert($bundle, self::evidence($versions));
        $key = 'synthetic-alpha:1/settlements/1';
        $this->assertSame('v-1', $after['inspection']['recordIndex'][$key]['version']);
        $this->assertNotSame($before['inspection']['recordIndex'][$key]['sha256'],
            $after['inspection']['recordIndex'][$key]['sha256']);
        $replay = (new BundleValidator())->inspect($after['manifest'], $after['chunks'], $after['artifacts'],
            null, $before['inspection']);
        $this->assertSame(1, $replay['conflicts']);
        $this->assertSame(29, $replay['unchanged']);
        $this->assertFalse($replay['applyAuthorized']);
        // Without pinned evidence the version is derived from the observed row, never invented.
        $derived = $this->converter->convert($bundle, self::evidence());
        $this->assertStringStartsWith('row-', $derived['inspection']['recordIndex'][$key]['version']);
    }

    public function testMissingRelationsAreRejected(): void {
        foreach ([
            'bills' => ['bills', 0],
            'accounts' => ['accounts', 0],
            'contacts' => ['contacts', 1],
        ] as $name => [$collection, $row]) {
            $bundle = self::bundle();
            $page = &$bundle['instances'][self::ALPHA]['collections'][$collection]['pages'][0];
            array_splice($page['data'], $row, 1);
            $page['total'] = count($page['data']);
            unset($page);
            $this->expectCode('akaunting_missing_reference', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['items']['data'][0]['item_id'] = 9;
        $this->expectCode('akaunting_missing_reference', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testAbsentAmountIsNeverZero(): void {
        $bundle = self::bundle();
        unset($bundle['instances'][self::BETA]['collections']['transactions']['pages'][0]['data'][1]['amount']);
        $converted = $this->converter->convert($bundle, self::evidence());
        $record = self::records($converted, self::BETA, 'settlements')[1];
        $this->assertSame([], $record['money']);
        $this->assertSame(['amount' => 'absent'], $record['fields']['absent']);
        $bundle['instances'][self::BETA]['collections']['transactions']['pages'][0]['data'][1]['amount'] = '0.00';
        $zero = self::records($this->converter->convert($bundle, self::evidence()), self::BETA, 'settlements')[1];
        $this->assertSame('0', $zero['money'][0]['minor']);
    }

    public function testEmbeddedBillPaymentMustAgreeWithTheStandaloneTransaction(): void {
        $embed = static function (?string $amount): array {
            $bundle = self::bundle();
            $entry = ['id' => 3];
            if ($amount !== null) {
                $entry['amount'] = $amount;
            }
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']
                = ['data' => [$entry]];
            return $bundle;
        };
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($embed('6.00'), self::evidence()));
        // Controls: the same value at another notation, an absent embedded amount, an unknown embedded id and
        // a bill without the key all convert; the settlement is still emitted once at 500 minor units.
        foreach (['5.00', '5.0', null] as $amount) {
            $converted = $this->converter->convert($embed($amount), self::evidence());
            $this->assertSame('complete', $converted['inspection']['status']);
            $this->assertSame('500', self::records($converted, self::ALPHA, 'settlements')[2]['money'][0]['minor']);
            $this->assertArrayNotHasKey('synthetic-alpha:1/payments/3', $converted['inspection']['recordIndex']);
        }
        // An embed without an amount is preserved even when its id is unresolvable and never validated.
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']
            = ['data' => [['id' => 'unresolved']]];
        $this->assertSame('complete', $this->converter->convert($bundle, self::evidence())['inspection']['status']);
        // An unresolvable id with an amount is preserved, not a source disagreement.
        $bundle = $embed('6.00');
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']['data'][0]['id'] = 'unresolved';
        $this->assertSame('complete', $this->converter->convert($bundle, self::evidence())['inspection']['status']);
        // Bill A embeds transaction 3 although transaction 3 names bill B with the same amount.
        $bundle = $embed('5.00');
        $page = &$bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0];
        $second = $page['data'][0];
        $second['id'] = 2;
        $second['document_number'] = 'SYN-ALPHA-BILL-002';
        $second['items'] = ['data' => []];
        unset($second['transactions']);
        $page['data'][] = $second;
        $page['total'] = 2;
        unset($page);
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][2]['document_id'] = 2;
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = $embed('6.00');
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']['data'][0]['id'] = 99;
        $this->assertSame('complete', $this->converter->convert($bundle, self::evidence())['inspection']['status']);
        // The other company's transaction 3 is a separate workspace and does not collide.
        $bundle = $embed('5.00');
        $bundle['instances'][self::BETA]['collections']['bills']['pages'][0]['data'][0]['transactions']
            = ['data' => [['id' => 3, 'amount' => '5.00']]];
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testEmbeddedPaymentContainerShapesParentCheckWithoutEvidenceAndObjectEntries(): void {
        // An empty-object container is preserved, not an Error.
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions'] = new \stdClass();
        $converted = $this->converter->convert($bundle, self::evidence());
        $this->assertSame('complete', $converted['inspection']['status']);
        // Decoded without associative mode so {} is distinguishable from [].
        $manifest = json_decode($converted['manifest'], false, 32, JSON_THROW_ON_ERROR);
        $preserved = null;
        foreach ($manifest->chunks as $desc) {
            if ($desc->workspaceId === self::ALPHA && $desc->resource === 'bills') {
                $chunk = json_decode($converted['chunks'][$desc->id], false, 32, JSON_THROW_ON_ERROR);
                $preserved = $chunk->records[0]->fields->unmapped->fields->transactions;
            }
        }
        $this->assertInstanceOf(\stdClass::class, $preserved);
        $this->assertSame([], get_object_vars($preserved));
        // An object container with a data list is checked like an array container.
        $objectContainer = static function (string $amount): array {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']
                = (object)['data' => [['id' => 3, 'amount' => $amount]]];
            return $bundle;
        };
        $this->assertSame('complete', $this->converter->convert($objectContainer('5.0'), self::evidence())['inspection']['status']);
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($objectContainer('6.00'), self::evidence()));
        // A non-list `data` value is rejected (an empty PHP array stays ambiguous for convert() and is covered by
        // the empty-shape test; absent embeds are covered above).
        $shape = static function (mixed $data): array {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']
                = ['data' => $data];
            return $bundle;
        };
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($shape(['id' => 3, 'amount' => '6.00']), self::evidence()));
        // A supplied embedded document_id must name the enclosing bill; an omitted one is accepted.
        $document = static function (?int $id): array {
            $entry = ['id' => 3, 'amount' => '5.00'];
            if ($id !== null) {
                $entry['document_id'] = $id;
            }
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']
                = ['data' => [$entry]];
            return $bundle;
        };
        $this->assertSame('complete', $this->converter->convert($document(1), self::evidence())['inspection']['status']);
        $this->assertSame('complete', $this->converter->convert($document(null), self::evidence())['inspection']['status']);
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($document(2), self::evidence()));
        // A currency that disagrees with the standalone transaction is a conflict at an equal amount.
        $currency = static function (string|int $code): array {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']
                = ['data' => [['id' => 3, 'amount' => '5.00', 'currency_code' => $code]]];
            return $bundle;
        };
        $this->assertSame('complete', $this->converter->convert($currency('USD'), self::evidence())['inspection']['status']);
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($currency('EUR'), self::evidence()));
        // Explicit null/malformed embedded document_id, currency_code and null data are rejected, never skipped.
        $this->expectCode('akaunting_payment_amount_conflict', function () use ($document): void {
            $bundle = $document(null);
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']['data'][0]['document_id'] = null;
            $this->converter->convert($bundle, self::evidence());
        });
        $this->expectCode('akaunting_payment_amount_conflict', fn() => $this->converter->convert($currency(7), self::evidence()));
        $this->expectCode('akaunting_payment_amount_conflict', function (): void {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions'] = ['data' => null];
            $this->converter->convert($bundle, self::evidence());
        });
        // An unknown transaction ID still has its supplied document_id checked; consistent/absent ones are preserved.
        $unknown = static function (array $entry, bool $object = false): array {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']
                = ['data' => [$object ? (object)$entry : $entry]];
            return $bundle;
        };
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($unknown(['id' => 99, 'document_id' => 2]), self::evidence()));
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($unknown(['id' => 99, 'document_id' => null]), self::evidence()));
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($unknown(['id' => 99, 'document_id' => 2], true), self::evidence()));
        // A supplied embedded company_id must name the enclosing company; an omitted one is inherited.
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($unknown(['id' => 3, 'amount' => '5.00', 'company_id' => 2]), self::evidence()));
        $this->assertSame('complete', $this->converter->convert(
            $unknown(['id' => 3, 'amount' => '5.00', 'company_id' => 1]), self::evidence())['inspection']['status']);
        // A supplied non-exact embedded amount cannot agree with a known exact standalone amount.
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($unknown(['id' => 3, 'amount' => true]), self::evidence()));
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($unknown(['id' => 3, 'amount' => null]), self::evidence()));
        $this->assertSame('complete', $this->converter->convert(
            $unknown(['id' => 3, 'amount' => '5.0']), self::evidence())['inspection']['status']);
        // A non-object embedded entry is rejected; an object without an id stays valid.
        $this->expectCode('akaunting_payment_amount_conflict', function (): void {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions'] = ['data' => ['x']];
            $this->converter->convert($bundle, self::evidence());
        });
        $this->assertSame('complete', $this->converter->convert(
            $unknown(['note' => 'no id']), self::evidence())['inspection']['status']);
        // A preserved list wider than 64 entries is rejected from the text, before the document is decoded.
        foreach ([64 => 'complete', 65 => null] as $width => $status) {
            $wide = self::bundle();
            $wide['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['tags'] = range(1, $width);
            $json = json_encode($wide, JSON_THROW_ON_ERROR);
            if ($status === null) {
                $this->expectCode('akaunting_field_not_representable',
                    fn() => $this->converter->convertJson($json, self::evidence()));
            } else {
                $this->assertSame($status, $this->converter->convertJson($json, self::evidence())['inspection']['status']);
            }
        }
        // An entry without a usable id is still checked for a contradictory bill link.
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($unknown(['document_id' => 2]), self::evidence()));
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($unknown(['id' => null, 'document_id' => 2]), self::evidence()));
        foreach ([['id' => 99, 'document_id' => 1], ['id' => 99]] as $entry) {
            $this->assertSame('complete',
                $this->converter->convert($unknown($entry), self::evidence())['inspection']['status']);
        }
        // Stdclass entries are compared like arrays; the preserved entry stays an object on the wire.
        $withEntry = static function (string $amount): array {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']
                = ['data' => [(object)['id' => 3, 'amount' => $amount]]];
            return $bundle;
        };
        $this->assertSame('complete', $this->converter->convert($withEntry('5.00'), self::evidence())['inspection']['status']);
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($withEntry('6.00'), self::evidence()));
        // The parent check needs no amount evidence: transaction 3 naming bill 2 conflicts with bill 1's embed.
        $bundle = self::bundle();
        $page = &$bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0];
        $second = $page['data'][0];
        $second['id'] = 2;
        $second['document_number'] = 'SYN-ALPHA-BILL-002';
        $second['items'] = ['data' => []];
        $page['data'][0]['transactions'] = ['data' => [['id' => 3]]];
        $page['data'][] = $second;
        $page['total'] = 2;
        unset($page);
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][2]['document_id'] = 2;
        $noEvidence = self::evidence();
        unset($noEvidence['money'][self::ALPHA]['transactions']);
        $this->expectCode('akaunting_payment_amount_conflict',
            fn() => $this->converter->convert($bundle, $noEvidence));
    }

    public function testEmbeddedPaymentEnvelopeMustBeAnObject(): void {
        $with = static function (mixed $envelope): array {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions'] = $envelope;
            return $bundle;
        };
        // A list of payment rows (even with a mismatching amount), a scalar and [] are rejected.
        foreach ([[['id' => 3, 'amount' => '6.00']], 'x', [], 5] as $envelope) {
            $this->expectCode('akaunting_payment_amount_conflict',
                fn() => $this->converter->convert($with($envelope), self::evidence()));
        }
        // Controls: an omitted embed, a null embed, an empty object and an empty data list still convert.
        $omitted = self::bundle();
        $this->assertSame('complete', $this->converter->convert($omitted, self::evidence())['inspection']['status']);
        $this->assertSame('complete', $this->converter->convert($with(null), self::evidence())['inspection']['status']);
        $this->assertSame('complete', $this->converter->convert($with(new \stdClass()), self::evidence())['inspection']['status']);
        // Control: through convertJson() an empty data list is a real [] and is preserved as a list on the wire.
        $json = json_encode($with('MARK'), JSON_THROW_ON_ERROR);
        $converted = $this->converter->convertJson(str_replace('"MARK"', '{"data":[]}', $json), self::evidence());
        $this->assertSame('complete', $converted['inspection']['status']);
        $this->assertStringContainsString('"data":[]', implode('', $converted['chunks']));
        // Control: a list-only data field given as {} is rejected.
        $this->expectCode('akaunting_payment_amount_conflict', fn() => $this->converter->convertJson(
            str_replace('"MARK"', '{"data":{}}', $json), self::evidence()));
    }

    public function testEmbeddedPaymentContactAndCategoryMustMatchTheStandaloneTransaction(): void {
        $base = self::bundle();
        $standalone = null;
        foreach ($base['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'] as $row) {
            if ($row['id'] === 3) {
                $standalone = $row;
            }
        }
        $this->assertNotNull($standalone);
        $with = static function (array $embed) use ($base): array {
            $bundle = $base;
            $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['transactions']
                = ['data' => [['id' => 3] + $embed]];
            return $bundle;
        };
        // Controls: matching IDs (integer and string forms) and omitted fields convert.
        foreach ([[], ['contact_id' => $standalone['contact_id'], 'category_id' => $standalone['category_id']],
            ['contact_id' => (string)$standalone['contact_id'], 'category_id' => (string)$standalone['category_id']]] as $embed) {
            $this->assertSame('complete', $this->converter->convert($with($embed), self::evidence())['inspection']['status']);
        }
        // A different existing contact or category, or an explicit null against a known reference, is rejected.
        foreach ([['contact_id' => $standalone['contact_id'] + 1], ['category_id' => $standalone['category_id'] + 1],
            ['contact_id' => null], ['category_id' => null]] as $embed) {
            $this->expectCode('akaunting_payment_amount_conflict',
                fn() => $this->converter->convert($with($embed), self::evidence()));
        }
    }

    public function testRecordBudgetCountsSeparatorsExactlyForNestedObjects(): void {
        // 16 nested objects of 63 short members: separators are counted once per member, so a record that
        // fits the chunk is decided by partition(), while one whose real encoding exceeds it is still rejected.
        $make = static function (int $members): array {
            $bundle = self::bundle();
            $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
            for ($o = 0; $o < 16; ++$o) {
                $inner = [];
                for ($m = 0; $m < $members; ++$m) {
                    $inner['m' . $m] = str_repeat('b', 60);
                }
                $row['x_o' . $o] = $inner;
            }
            unset($row);
            return $bundle;
        };
        // About 16 x 63 x 70 bytes of exact encoding is far below the chunk limit and converts.
        $this->assertSame('complete', $this->converter->convert($make(63), self::evidence())['inspection']['status']);

        // Boundary: size one record so its exact wire encoding plus the reserved chunk envelope equals the
        // 1 MiB chunk limit. Separators counted twice would overshoot it and reject a record that fits.
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;
        $build = static function (int $strLen, int $pad): array {
            $bundle = self::bundle();
            $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
            for ($o = 0; $o < 16; ++$o) {
                $inner = [];
                for ($m = 0; $m < 63; ++$m) {
                    $inner['m' . $m] = str_repeat('b', $strLen);
                }
                $row['x_o' . $o] = $inner;
            }
            $row['x_pad'] = str_repeat('p', $pad);
            unset($row);
            return $bundle;
        };
        $measure = function (int $strLen, int $pad) use ($build, $flags): int {
            $converted = $this->converter->convert($build($strLen, $pad), self::evidence());
            foreach ($converted['chunks'] as $chunk) {
                $decoded = json_decode($chunk, false, 512, JSON_THROW_ON_ERROR);
                if ($decoded->workspaceId === self::ALPHA && $decoded->resource === 'contacts') {
                    foreach ($decoded->records as $record) {
                        if ($record->id === '1') {
                            return strlen(json_encode($record, $flags));
                        }
                    }
                }
            }
            $this->fail('synthetic contact 1 not found in converted chunks');
        };
        $envelope = strlen(json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => 'repacked-256',
            'workspaceId' => self::ALPHA, 'resource' => 'contacts', 'records' => []], $flags));
        $target = 1048576 - $envelope;
        $base = $measure(0, 1);
        // The record grows by exactly 16 x 63 bytes per character of member value and by one per pad character.
        $this->assertSame($base + 1008, $measure(1, 1));
        $strLen = intdiv($target - $base, 1008);
        $pad = 1 + ($target - $base) - 1008 * $strLen;
        $this->assertLessThanOrEqual(4096, $strLen);
        $this->assertLessThanOrEqual(4096, $pad);
        $this->assertSame($target, $measure($strLen, $pad));
        // Exactly at the limit converts; one byte more is rejected by the exact check.
        $this->assertSame('complete', $this->converter->convert($build($strLen, $pad), self::evidence())['inspection']['status']);
        $this->expectCode('akaunting_record_too_large',
            fn() => $this->converter->convert($build($strLen, $pad + 1), self::evidence()));
    }

    public function testConvertedContentMatchesFixtureDerivedExpectationsAndDetectsSwappedContent(): void {
        $check = function (array $bundle): int {
            $converted = $this->converter->convert($bundle, self::evidence());
            $wrong = 0;
            $expectedKeys = [];
            foreach (self::fixture() as $label => $f) {
                foreach (['contacts', 'accounts', 'categories', 'items'] as $resource) {
                    $byId = array_column(self::records($converted, $label, $resource), null, 'id');
                    foreach ($f[$resource] as $row) {
                        $expectedKeys[] = $label . '/' . $resource . '/' . $row['id'];
                        $observed = $byId[(string)$row['id']]['fields']['observed'] ?? [];
                        foreach (['name', 'type'] as $field) {
                            if (isset($row[$field]) && ($observed[$field] ?? null) !== $row[$field]) {
                                ++$wrong;
                            }
                        }
                    }
                }
                $settlements = array_column(self::records($converted, $label, 'settlements'), null, 'id');
                foreach ($f['transactions'] as $row) {
                    $expectedKeys[] = $label . '/settlements/' . $row['id'];
                    $minor = (string)self::cents($row['amount']);
                    if (($settlements[(string)$row['id']]['money'][0]['minor'] ?? null) !== $minor) {
                        ++$wrong;
                    }
                }
                $bills = array_column(self::records($converted, $label, 'bills'), null, 'id');
                foreach ($f['bills'] as $row) {
                    $expectedKeys[] = $label . '/bills/' . $row['id'];
                    if (($bills[(string)$row['id']]['money'][0]['minor'] ?? null) !== (string)self::cents($row['amount'])) {
                        ++$wrong;
                    }
                    foreach ($row['lines'] as $line) {
                        $expectedKeys[] = $label . '/bill_lines/' . $line['id'];
                    }
                }
            }
            $actual = array_keys($converted['inspection']['recordIndex']);
            sort($actual);
            sort($expectedKeys);
            return $wrong + ($actual === $expectedKeys ? 0 : 1);
        };
        $this->assertSame(0, $check(self::bundle()));
        // Negative control: Beta contact 1 carrying Alpha's name is wrong content the index alone cannot show.
        $bundle = self::bundle();
        $bundle['instances'][self::BETA]['collections']['contacts']['pages'][0]['data'][0]['name']
            = self::fixture()[self::ALPHA]['contacts'][0]['name'];
        $this->assertGreaterThan(0, $check($bundle));
    }

    public function testPrecisionNumericAndCurrencyEvidenceAreEnforced(): void {
        $cases = [
            'akaunting_money_excess_precision' => '12.345',
            'akaunting_money_not_numeric' => '1e3',
            'akaunting_money_inexact' => 12.5,
        ];
        foreach ($cases as $code => $value) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['amount'] = $value;
            $this->expectCode($code, fn() => $this->converter->convert($bundle, self::evidence()), '12.345');
        }
        foreach (['abc', '1,5', '', '+5.00', '5.', '.5'] as $value) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['amount'] = $value;
            $this->expectCode('akaunting_money_not_numeric', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['currency_code'] = 'EUR';
        $this->expectCode('akaunting_currency_mismatch', fn() => $this->converter->convert($bundle, self::evidence()));

        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['transactions']['currency'] = 'EUR';
        $this->expectCode('akaunting_currency_mismatch', fn() => $this->converter->convert(self::bundle(), $evidence));
        $evidence = self::evidence();
        unset($evidence['money'][self::ALPHA]['transactions']);
        $this->expectCode('akaunting_money_evidence_missing', fn() => $this->converter->convert(self::bundle(), $evidence));
        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['transactions']['scale'] = 1;
        $this->expectCode('akaunting_money_excess_precision', fn() => $this->converter->convert(self::bundle(), $evidence));
        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['transactions']['scale'] = 12;
        $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(), $evidence));
        // A larger verified scale stays exact: 123.45 at scale 3 is 123450.
        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['transactions']['scale'] = 3;
        $converted = $this->converter->convert(self::bundle(), $evidence);
        $this->assertSame('123450', self::records($converted, self::ALPHA, 'settlements')[0]['money'][0]['minor']);
    }

    public function testEvidenceMustMatchTheBundleAndBeUsed(): void {
        foreach ([['snapshotId', 'other'], ['cutoff', '2026-12-02T23:23:02Z']] as [$key, $value]) {
            $this->expectCode('akaunting_invalid_evidence',
                fn() => $this->converter->convert(self::bundle(), self::evidence([$key => $value])));
        }
        $this->expectCode('akaunting_invalid_evidence',
            fn() => $this->converter->convert(self::bundle(), ['snapshotId' => self::SNAPSHOT, 'cutoff' => self::CUTOFF]));
        $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['versions' => [self::ALPHA => ['transactions' => ['99' => 'v-1']]]])));
        $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['money' => ['other:1' => ['transactions' => ['currency' => 'USD', 'scale' => 2]]]])));
    }

    public function testEmptyOnlyResourcesRejectRowsAndUnavailableIsNeverEmpty(): void {
        foreach (['invoices', 'taxes', 'transfers', 'reconciliations'] as $resource) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections'][$resource] = self::single([['id' => 1]]);
            $this->expectCode('akaunting_collection_unsupported', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        unset($bundle['instances'][self::ALPHA]['collections']['invoices']);
        $converted = $this->converter->convert($bundle, self::evidence());
        $this->assertSame('unavailable', $converted['unavailable'][self::ALPHA]['invoices']);
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $alpha = array_column(array_column($manifest['workspaces'], 'resources', 'id')[self::ALPHA], 'status', 'resource');
        $this->assertArrayNotHasKey('invoices', $alpha);
        $beta = array_column(array_column($manifest['workspaces'], 'resources', 'id')[self::BETA], 'status', 'resource');
        $this->assertSame('empty', $beta['invoices']);

        foreach (['contacts' => 'akaunting_collection_unavailable'] as $resource => $code) {
            $bundle = self::bundle();
            unset($bundle['instances'][self::ALPHA]['collections'][$resource]);
            $this->expectCode($code, fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'][0]['next'] = 'missing';
        $this->expectCode('akaunting_collection_truncated', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testBareAndCrossInstanceIdentitiesAreRejected(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['contact_id'] = 'synthetic-beta:1:contacts:1';
        $this->expectCode('akaunting_collection_invalid_response', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['company_id'] = 2;
        $this->expectCode('akaunting_collection_invalid_response', fn() => $this->converter->convert($bundle, self::evidence()));

        $artifact = ['workspaceId' => self::ALPHA, 'record' => '1', 'role' => 'evidence',
            'mediaType' => 'text/plain', 'bytes' => 'synthetic'];
        $this->expectCode('akaunting_artifact_reference_invalid', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => ['bare' => $artifact]])));
        $this->expectCode('akaunting_artifact_scope_mismatch', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => ['cross' => ['record' => 'synthetic-beta:1:bills:1'] + $artifact]])));
        $this->expectCode('akaunting_artifact_scope_mismatch', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => ['foreign' => ['record' => 'synthetic-gamma:1:bills:1'] + $artifact]])));
    }

    public function testUnsupportedProfilesAndFormatsAreRejected(): void {
        foreach ([['profile', 'akaunting-3.3.2-manual-csv'], ['profile', 'akaunting-3.3.2-manual-xlsx'],
            ['profile', 'unknown'], ['sourceVersion', '3.4.0'], ['sourceVersion', '3.3.1']] as [$key, $value]) {
            $bundle = self::bundle();
            $bundle[$key] = $value;
            $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        $bundle['format'] = 'csv';
        $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances']['1'] = $bundle['instances'][self::ALPHA];
        $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testSecretAndUnrepresentableFieldsAreRejectedWithoutEchoingValues(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['api_key'] = 'synthetic-secret-value';
        $this->expectCode('akaunting_secret_like_field', fn() => $this->converter->convert($bundle, self::evidence()),
            'synthetic-secret-value');
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_nested'] = ['password' => 'x'];
        $this->expectCode('akaunting_secret_like_field', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_ratio'] = 1.5;
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['Bad-Key'] = 'x';
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        for ($i = 0; $i < 65; ++$i) {
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_extra_' . $i] = 'v';
        }
        $this->expectCode('invalid_interchange_fields', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_long'] = str_repeat('a', 4097);
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testAuthorizedArtifactBytesArePreservedAndVerified(): void {
        $bytes = "Synthetic evidence\n\x00\x01\xff";
        $entry = ['workspaceId' => self::ALPHA, 'record' => 'synthetic-alpha:1:transactions:3', 'role' => 'receipt',
            'mediaType' => 'application/octet-stream', 'bytes' => $bytes, 'sha256' => hash('sha256', $bytes)];
        $converted = $this->converter->convert(self::bundle(), self::evidence(['artifacts' => ['receipt-1' => $entry]]));
        $this->assertSame(['receipt-1' => $bytes], $converted['artifacts']);
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame([['id' => 'receipt-1', 'workspaceId' => self::ALPHA, 'bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes), 'mediaType' => 'application/octet-stream']], $manifest['artifacts']);
        $this->assertSame([['id' => 'receipt-1', 'role' => 'receipt']],
            self::records($converted, self::ALPHA, 'settlements')[2]['artifacts']);
        $this->assertSame([], self::records($converted, self::BETA, 'settlements')[2]['artifacts']);
        $repacked = $this->converter->repartition($converted, 2);
        $this->assertSame($converted['artifacts'], $repacked['artifacts']);
        // The hash declaration is optional; the digest is always computed from the original bytes.
        unset($entry['sha256']);
        $noDeclared = $this->converter->convert(self::bundle(), self::evidence(['artifacts' => ['receipt-1' => $entry]]));
        $this->assertSame($converted['manifest'], $noDeclared['manifest']);
        // Attachment-only change is a content conflict for the same record.
        $changed = ['bytes' => 'other'] + $entry;
        $other = $this->converter->convert(self::bundle(), self::evidence(['artifacts' => ['receipt-1' => $changed]]));
        $replay = (new BundleValidator())->inspect($other['manifest'], $other['chunks'], $other['artifacts'], null,
            $converted['inspection']);
        $this->assertSame(1, $replay['conflicts']);
    }

    public function testNumericArtifactIdsStayStringsOnTheWire(): void {
        $bytes = 'synthetic numeric id evidence';
        $entry = ['workspaceId' => self::ALPHA, 'record' => 'synthetic-alpha:1:transactions:3', 'role' => 'receipt',
            'mediaType' => 'text/plain', 'bytes' => $bytes];
        $converted = $this->converter->convert(self::bundle(), self::evidence(['artifacts' => ['123' => $entry]]));
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame('123', $manifest['artifacts'][0]['id']);
        $this->assertSame([['id' => '123', 'role' => 'receipt']],
            self::records($converted, self::ALPHA, 'settlements')[2]['artifacts']);
        $this->assertSame('complete', $converted['inspection']['status']);
        $this->assertSame($bytes, $converted['artifacts']['123']);
        $repacked = $this->converter->repartition($converted, 1);
        $this->assertSame($bytes, $repacked['artifacts']['123']);
    }

    public function testEmptyUnknownFieldShapeIsRejectedAndNonEmptyShapesArePreserved(): void {
        foreach ([[], ['a' => []], ['nested' => ['k' => []]]] as $value) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_meta'] = $value;
            $this->expectCode('akaunting_field_shape_ambiguous', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        // Control: non-empty list and object keep their distinct wire shapes.
        $bundle = self::bundle();
        $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
        $row['x_list'] = ['a', 'b'];
        $row['x_obj'] = ['k' => 'v'];
        unset($row);
        $converted = $this->converter->convert($bundle, self::evidence());
        $contact = self::records($converted, self::ALPHA, 'contacts')[0];
        $this->assertSame(['a', 'b'], $contact['fields']['unmapped']['fields']['x_list']);
        $this->assertSame(['k' => 'v'], $contact['fields']['unmapped']['fields']['x_obj']);
    }

    public function testConvertJsonRejectsRepeatedMemberNamesAndAcceptsFormattedUniqueMembers(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_dup'] = 'MARK';
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['amount'] = 'MARK';
        $json = json_encode($bundle, JSON_THROW_ON_ERROR);
        // Control: the same text with unique members, pretty-printed, converts.
        $unique = str_replace(['"x_dup":"MARK"', '"amount":"MARK"'], ['"x_dup":"a"', '"amount":"1.00"'], $json);
        $this->assertSame('complete', $this->converter->convertJson(
            json_encode(json_decode($unique, true, 32, JSON_THROW_ON_ERROR), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
            self::evidence())['inspection']['status']);
        $withDupName = str_replace('"x_dup":"MARK"', '"x_dup":"a"', $json);
        $withAmount = str_replace('"amount":"MARK"', '"amount":"1.00"', $json);
        $conflicts = [
            str_replace('"amount":"MARK"', '"amount":"123.45","amount":"1.00"', $withDupName),
            str_replace('"x_dup":"MARK"', '"x_dup":"a","x_dup":"b"', $withAmount),
            // The repeated member is spelled with a JSON unicode escape; both names decode to x_dup.
            str_replace('"x_dup":"MARK"', '"x_dup":"a","' . chr(92) . 'u0078_dup":"b"', $withAmount),
        ];
        foreach ($conflicts as $text) {
            $this->assertNotSame($unique, $text);
            $this->expectCode('akaunting_duplicate_member', fn() => $this->converter->convertJson($text,
                self::evidence()), '123.45');
        }
    }

    public function testConvertJsonPreservesEmptyObjectAndListShapes(): void {
        $bundle = self::bundle();
        $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
        $row['x_meta'] = 'MARK1';
        $row['x_list'] = 'MARK2';
        $row['x_nested'] = 'MARK3';
        unset($row);
        $json = str_replace(['"MARK1"', '"MARK2"', '"MARK3"'], ['{}', '[]', '{"a":{},"b":[]}'],
            json_encode($bundle, JSON_THROW_ON_ERROR));
        $converted = $this->converter->convertJson($json, self::evidence());
        $this->assertSame('complete', $converted['inspection']['status']);
        $raw = implode('', $converted['chunks']);
        $this->assertStringContainsString('"x_meta":{}', $raw);
        $this->assertStringContainsString('"x_list":[]', $raw);
        $this->assertStringContainsString('"x_nested":{"a":{},"b":[]}', $raw);
        // A bare array cannot tell {} from [] and is still rejected.
        $bare = self::bundle();
        $bare['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_meta'] = [];
        $this->expectCode('akaunting_field_shape_ambiguous', fn() => $this->converter->convert($bare, self::evidence()));
    }

    public function testConvertJsonKeepsBigIntegerMoneyDigitsAndRejectsInexactTokens(): void {
        $bundle = self::bundle();
        $row = &$bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0];
        $row['amount'] = 'MARK';
        $id = (string)$row['id'];
        unset($row);
        $json = json_encode($bundle, JSON_THROW_ON_ERROR);
        $minor = function (string $token) use ($json, $id): string {
            $converted = $this->converter->convertJson(str_replace('"MARK"', $token, $json), self::evidence());
            foreach (self::records($converted, self::ALPHA, 'settlements') as $record) {
                if ($record['id'] === $id) {
                    return $record['money'][0]['minor'];
                }
            }
            $this->fail('settlement not found');
        };
        $this->assertSame('922337203685477580800', $minor('9223372036854775808'));
        $this->assertSame('-922337203685477580900', $minor('-9223372036854775809'));
        $this->assertSame('500', $minor('5')); // Control: native-range integers are unchanged.
        foreach (['9223372036854775808.5', '1e2', '1.5'] as $token) {
            $this->expectCode('akaunting_money_inexact', fn() => $this->converter->convertJson(
                str_replace('"MARK"', $token, $json), self::evidence()));
        }
        // Big integers in unrelated preserved fields are rejected, never turned into strings.
        $other = self::bundle();
        $other['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_big'] = 'MARK';
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson(
            str_replace('"MARK"', '9223372036854775808', json_encode($other, JSON_THROW_ON_ERROR)), self::evidence()));
    }

    public function testDeletionMarkersExplicitNullEvidenceMapsAndNestedBigIntegersAreChecked(): void {
        foreach (['not-a-date', '2026-13-45 00:00:00', '2026-01-12', ''] as $marker) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['deleted_at'] = $marker;
            $this->expectCode('akaunting_invalid_state', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        foreach (['2026-01-12 10:00:00', '2026-01-12T10:00:00', '2026-01-12T10:00:00-03:00'] as $marker) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['deleted_at'] = $marker;
            $this->assertSame('deleted', self::records($this->converter->convert($bundle, self::evidence()),
                self::ALPHA, 'contacts')[0]['state']);
        }
        foreach (['versions', 'artifacts'] as $key) {
            $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(),
                self::evidence([$key => null])));
            // Control: an omitted or empty map stays valid.
            $this->assertSame('complete', $this->converter->convert(self::bundle(),
                self::evidence([$key => []]))['inspection']['status']);
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['amount'] = 'MARK';
        $json = json_encode($bundle, JSON_THROW_ON_ERROR);
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson(
            str_replace('"MARK"', '{"raw":9223372036854775808}', $json), self::evidence()));
    }

    public function testConvertJsonErrorPrecedenceAndNulBytesInDeletionMarkers(): void {
        $json = json_encode(self::bundle(), JSON_THROW_ON_ERROR);
        $profile = '"profile":"akaunting-3.3.2-public-rest-json"';
        $this->assertStringContainsString($profile, $json);
        // Repeated members win over the decoded profile check; control: a single unsupported profile is still a rejection.
        $this->expectCode('akaunting_duplicate_member', fn() => $this->converter->convertJson(
            str_replace($profile, $profile . ',"profile":"unsupported"', $json), self::evidence()));
        $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convertJson(
            str_replace($profile, '"profile":"unsupported"', $json), self::evidence()));
        $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convertJson('{', self::evidence()));
        // A scalar row reports the collection status, the same as convert().
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0] = 7;
        $this->expectCode('akaunting_collection_invalid_response', fn() => $this->converter->convert($bundle,
            self::evidence()));
        $this->expectCode('akaunting_collection_invalid_response', fn() => $this->converter->convertJson(
            json_encode($bundle, JSON_THROW_ON_ERROR), self::evidence()));
        // A NUL byte in a deletion marker is a DomainException, never a ValueError.
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['deleted_at']
            = "2026-01-12 10:00:00\0";
        $this->expectCode('akaunting_invalid_state', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testOffsetFreeDeletionMarkersIgnoreTheDefaultTimeZone(): void {
        $zone = date_default_timezone_get();
        try {
            foreach (['UTC', 'America/New_York'] as $name) {
                date_default_timezone_set($name);
                $bundle = self::bundle();
                $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['deleted_at']
                    = '2026-03-08 02:30:00'; // Does not exist in America/New_York (DST gap).
                $this->assertSame('deleted', self::records($this->converter->convert($bundle, self::evidence()),
                    self::ALPHA, 'contacts')[0]['state']);
            }
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testConvertJsonBillLineMembersKeepShapesAndBigMoneyDigits(): void {
        $bundle = self::bundle();
        $bill = &$bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0];
        $bill['items']['data'][0]['price'] = 'MARK1';
        $bill['items']['data'][0]['x_meta'] = 'MARK2';
        unset($bill);
        $json = json_encode($bundle, JSON_THROW_ON_ERROR);
        $converted = $this->converter->convertJson(
            str_replace(['"MARK1"', '"MARK2"'], ['9223372036854775808', '{}'], $json), self::evidence());
        $this->assertStringContainsString('"x_meta":{}', implode('', $converted['chunks']));
        $this->assertStringContainsString('"minor":"922337203685477580800"', implode('', $converted['chunks']));
        // Control: the same oversized integer in a non-money line member is rejected.
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson(
            str_replace(['"MARK1"', '"MARK2"'], ['5', '9223372036854775808'], $json), self::evidence()));
    }

    public function testEmptyObjectLimitIsPerContainerAndFractionalTimestampsRespectTheCutoff(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_lists'] = 'MARK';
        $json = json_encode($bundle, JSON_THROW_ON_ERROR);
        $list = static fn(int $n): string => '[' . implode(',', array_fill(0, $n, '{}')) . ']';
        // Two lists of 33 empty objects are each within the 64-entry limit.
        $this->assertSame('complete', $this->converter->convertJson(
            str_replace('"MARK"', '{"a":' . $list(33) . ',"b":' . $list(33) . '}', $json), self::evidence())['inspection']['status']);
        // Control: one list of 65 entries is still rejected.
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson(
            str_replace('"MARK"', '{"a":' . $list(65) . '}', $json), self::evidence()));

        // A fractional timestamp is never rounded, but it must not postdate the cutoff.
        $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
        unset($row['x_lists']);
        $row['updated_at'] = '2026-12-02T10:00:00.125Z';
        unset($row);
        $record = self::records($this->converter->convert($bundle, self::evidence()), self::ALPHA, 'contacts')[0];
        $this->assertNull($record['updatedAt']);
        $this->assertSame('2026-12-02T10:00:00.125Z', $record['fields']['observed']['updated_at']);
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['updated_at']
            = '2026-12-03T00:00:00.125Z';
        $this->expectCode('akaunting_timestamp_after_cutoff', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testDeletionMarkersAndTimestampOrderRespectCutoffAndFractions(): void {
        $convert = function (array $fields): array {
            $bundle = self::bundle();
            $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
            unset($row['updated_at'], $row['created_at'], $row['deleted_at']);
            $row = array_merge($row, $fields);
            unset($row);
            return $this->converter->convert($bundle, self::evidence());
        };
        $contact = fn(array $fields): array => self::records($convert($fields), self::ALPHA, 'contacts')[0];
        // A valid fractional deletion marker converts to deleted and stays verbatim.
        $record = $contact(['deleted_at' => '2026-01-12T10:00:00.125Z']);
        $this->assertSame('deleted', $record['state']);
        $this->assertSame('2026-01-12T10:00:00.125Z', $record['fields']['observed']['deleted_at']);
        // Controls: malformed fractional markers and the offset-free form.
        foreach (['2026-13-45T10:00:00.1Z', '2026-01-12T10:00:00.1+24:00', '2026-01-12T10:00:00.1234567890Z'] as $bad) {
            $this->expectCode('akaunting_invalid_state', fn() => $convert(['deleted_at' => $bad]));
        }
        $this->assertSame('deleted', $contact(['deleted_at' => '2026-01-12 10:00:00'])['state']);
        // Offset-qualified markers must not postdate the cutoff (2026-12-02T23:23:01Z).
        foreach (['2026-12-02T23:23:02Z', '2026-12-02T23:23:01.5Z', '2026-12-03T00:00:00+00:00'] as $late) {
            $this->expectCode('akaunting_timestamp_after_cutoff', fn() => $convert(['deleted_at' => $late]));
        }
        foreach (['2026-12-02T23:23:01Z', '2026-12-02T23:23:00Z', '2026-12-03T01:00:00+02:00'] as $ok) {
            $this->assertSame('deleted', $contact(['deleted_at' => $ok])['state']);
        }
        // An update before its creation is rejected when a fraction hides it from the validator.
        $this->expectCode('akaunting_timestamp_order', fn() => $convert(
            ['created_at' => '2026-01-12T10:00:01Z', 'updated_at' => '2026-01-12T10:00:00.125Z']));
        $this->expectCode('akaunting_timestamp_order', fn() => $convert(
            ['created_at' => '2026-01-12T10:00:00.5Z', 'updated_at' => '2026-01-12T10:00:00.25Z']));
        $this->assertNull($contact(['created_at' => '2026-01-12T10:00:01Z',
            'updated_at' => '2026-01-12T10:00:01.125Z'])['updatedAt']);
        $this->assertNull($contact(['created_at' => '2026-01-12T10:00:00.25Z',
            'updated_at' => '2026-01-12T10:00:00.5Z'])['updatedAt']);
        $this->assertSame('2026-01-12T10:00:00Z', $contact(['created_at' => '2026-01-12T10:00:00Z',
            'updated_at' => '2026-01-12T10:00:01Z'])['createdAt']);
        $this->assertNull($contact(['created_at' => '2026-01-12T10:00:00.25Z',
            'updated_at' => '2026-01-12T10:00:01Z'])['createdAt']);
    }

    public function testUtcYearTenThousandIsOrderedAfterTheCutoff(): void {
        $bundle = self::bundle();
        $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
        unset($row['updated_at'], $row['created_at']);
        $row['deleted_at'] = '9999-12-31T23:30:00.125-01:00'; // UTC year 10000
        unset($row);
        $this->expectCode('akaunting_timestamp_after_cutoff', fn() => $this->converter->convert($bundle, self::evidence()));
        // Control: the same marker one year before the cutoff year is accepted.
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['deleted_at']
            = '2025-12-31T23:30:00.125-01:00';
        $this->assertSame('deleted', self::records($this->converter->convert($bundle, self::evidence()),
            self::ALPHA, 'contacts')[0]['state']);
    }

    public function testRowLevelEmptyObjectsAreNotCountedAsOneContainerAndTotalPathsAreBounded(): void {
        $bundle = self::bundle();
        $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
        $row['reference'] = 'MARK';
        for ($i = 0; $i < 63; ++$i) {
            $row['x_f' . $i] = 'MARK';
        }
        unset($row);
        // 64 row members holding {} are separate output keys, not one 64+ entry container.
        $json = str_replace('"MARK"', '{}', json_encode($bundle, JSON_THROW_ON_ERROR));
        $this->assertSame('complete', $this->converter->convertJson($json, self::evidence())['inspection']['status']);
        // Control: a single container with more than 64 empty objects is still rejected.
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_big'] = 'MARK';
        $list = '[' . implode(',', array_fill(0, 65, '{}')) . ']';
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson(
            str_replace('"MARK"', '{"a":' . $list . '}', json_encode($bundle, JSON_THROW_ON_ERROR)), self::evidence()));
        // Aggregate bound: otherwise valid rows (every list within 64 entries, every row within the record limits)
        // are spread over paginated contact rows; exactly 20,000 empty-object paths pass and one more is rejected.
        $build = function (int $extra): string {
            $bundle = self::bundle();
            $data = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'];
            $replace = [];
            for ($row = 0; $row < 20; ++$row) {
                $entry = ['id' => 1000 + $row, 'name' => 'Synthetic bulk ' . $row, 'type' => 'vendor'];
                // 15 lists of 64 empty objects and one list of 40 hold exactly 1,000 paths per row.
                for ($key = 0; $key < 16; ++$key) {
                    $entry['x_' . $key] = 'MARK_' . $row . '_' . $key;
                    $replace['"MARK_' . $row . '_' . $key . '"'] = '['
                        . implode(',', array_fill(0, $key < 15 ? 64 : 40, '{}')) . ']';
                }
                if ($row === 19 && $extra > 0) {
                    $entry['x_extra'] = 'MARK_EXTRA';
                    $replace['"MARK_EXTRA"'] = '[' . implode(',', array_fill(0, $extra, '{}')) . ']';
                }
                $data[] = $entry;
            }
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['total'] = count($data);
            unset($data);
            return strtr(json_encode($bundle, JSON_THROW_ON_ERROR), $replace);
        };
        $this->assertSame('complete', $this->converter->convertJson($build(0), self::evidence())['inspection']['status']);
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson(
            $build(1), self::evidence()));
    }

    public function testRecordByteBudgetStopsNestedExpansionBeforeAnyCopyIsBuilt(): void {
        $string = str_repeat('a', 4096);
        $level = array_fill(0, 64, $string);
        $bundle = self::bundle();
        // 64 x 64 x 64 shared 4096-byte strings would expand to about 1 GiB of JSON.
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_big']
            = array_fill(0, 64, array_fill(0, 64, $level));
        $this->expectCode('akaunting_record_too_large', fn() => $this->converter->convert($bundle, self::evidence()));
        // Control: a small preserved list, with escaping and separators counted, still converts.
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_big']
            = array_fill(0, 10, str_repeat('/', 100));
        $this->assertSame('complete', $this->converter->convert($bundle, self::evidence())['inspection']['status']);
        // The existing per-string limit is unchanged.
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_big']
            = str_repeat('a', 4097);
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testMalformedOffsetTimestampsAreRejectedAndNegativeZeroOffsetIsUtc(): void {
        $set = function (array $fields): array {
            $bundle = self::bundle();
            $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
            unset($row['created_at'], $row['updated_at']);
            $row = array_merge($row, $fields);
            unset($row);
            return $this->converter->convert($bundle, self::evidence());
        };
        foreach (['2026-02-30T10:00:00.125Z', '2026-02-30T10:00:00Z', '2026-01-12T10:00:00+24:00'] as $bad) {
            $this->expectCode('akaunting_invalid_timestamp', fn() => $set(['updated_at' => $bad]));
        }
        // Controls: zone-free layouts and absent values stay unknown.
        $record = self::records($set(['updated_at' => '2026-02-30 10:00:00']), self::ALPHA, 'contacts')[0];
        $this->assertNull($record['updatedAt']);
        // `-00:00` is UTC for parsing and the cutoff (2026-12-02T23:23:01Z).
        $this->expectCode('akaunting_timestamp_after_cutoff', fn() => $set(['updated_at' => '2026-12-02T23:23:02.5-00:00']));
        $record = self::records($set(['updated_at' => '2026-01-12T10:00:00-00:00']), self::ALPHA, 'contacts')[0];
        $this->assertSame('2026-01-12T10:00:00Z', $record['updatedAt']);
    }

    public function testOverPreciseZonedTimestampsAreRejectedAndArtifactAggregateIsCheckedBeforeHashing(): void {
        $bundle = self::bundle();
        $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
        unset($row['created_at']);
        // Ten fraction digits are neither rounded nor treated as unknown (the instant is after the cutoff).
        $row['updated_at'] = '2026-12-02T23:23:01.0000000001Z';
        $this->expectCode('akaunting_invalid_timestamp', fn() => $this->converter->convert($bundle, self::evidence()));
        // Control: nine digits at the cutoff second are still compared exactly.
        $row['updated_at'] = '2026-12-02T23:23:01.000000001Z';
        $this->expectCode('akaunting_timestamp_after_cutoff', fn() => $this->converter->convert($bundle, self::evidence()));
        // Control: a zone-free value keeps the null fallback.
        $row['updated_at'] = '2026-12-02 23:23:01.0000000001';
        $this->assertNull(self::records($this->converter->convert($bundle, self::evidence()),
            self::ALPHA, 'contacts')[0]['updatedAt']);
        unset($row);

        // Five 4 MiB artifacts pass the per-entry limit but exceed 16 MiB; the declared hash is deliberately
        // wrong on the first one, so the aggregate code proves every budget is checked before any hashing.
        $artifacts = [];
        for ($i = 1; $i <= 5; ++$i) {
            $artifacts['agg-' . $i] = ['workspaceId' => self::ALPHA, 'record' => 'synthetic-alpha:1:transactions:1',
                'role' => 'receipt', 'mediaType' => 'application/octet-stream', 'bytes' => str_repeat('a', 4194304)];
        }
        $artifacts['agg-1']['sha256'] = str_repeat('0', 64);
        $this->expectCode('akaunting_artifact_too_large', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => $artifacts])));
        // Control: the same wrong hash alone is a hash mismatch.
        $this->expectCode('akaunting_artifact_hash_mismatch', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => ['agg-1' => $artifacts['agg-1']]])));
    }

    public function testArtifactCountLimitsAreCheckedBeforeBuildingThePlan(): void {
        $make = static fn(string $id, string $record): array => [$id => ['workspaceId' => self::ALPHA,
            'record' => $record, 'role' => 'receipt', 'mediaType' => 'application/octet-stream', 'bytes' => 'x']];
        // Aggregate limit independent of the per-record limit: 17 contacts, never more than 16 artifacts each.
        $wide = self::bundle();
        $data = &$wide['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'];
        for ($c = 0; $c < 16; ++$c) {
            $data[] = ['id' => 3000 + $c, 'name' => 'Synthetic wide ' . $c, 'type' => 'vendor'];
        }
        $wide['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['total'] = count($data);
        unset($data);
        $targets = ['synthetic-alpha:1:contacts:1'];
        for ($c = 0; $c < 16; ++$c) {
            $targets[] = 'synthetic-alpha:1:contacts:' . (3000 + $c);
        }
        $artifacts = [];
        for ($i = 0; $i < 256; ++$i) {
            $artifacts += $make('a-' . $i, $targets[intdiv($i, 16)]);
        }
        // Control: exactly 256 artifacts (16 per record) convert.
        $this->assertSame('complete', $this->converter->convert($wide,
            self::evidence(['artifacts' => $artifacts]))['inspection']['status']);
        // The 257th, on a different record with only one artifact, exceeds the 256-artifact limit.
        $artifacts += $make('a-256', $targets[16]);
        $this->expectCode('akaunting_artifact_too_large', fn() => $this->converter->convert($wide,
            self::evidence(['artifacts' => $artifacts])));
        $artifacts = [];
        // 17 artifacts on one record exceed the per-record limit of 16.
        $artifacts = [];
        for ($i = 1; $i <= 17; ++$i) {
            $artifacts += $make('r-' . $i, 'synthetic-alpha:1:contacts:1');
        }
        $this->expectCode('akaunting_artifact_too_large', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => $artifacts])));
        // Control: 16 artifacts on one record are still converted.
        $artifacts = array_slice($artifacts, 0, 16, true);
        $this->assertSame('complete', $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => $artifacts]))['inspection']['status']);
    }

    public function testPreservedUtf8StringsAreMeasuredAtTheirWireSize(): void {
        $bundle = self::bundle();
        $text = str_repeat('é', 2048);
        $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
        $row['x_one'] = array_fill(0, 48, $text);
        $row['x_two'] = array_fill(0, 48, $text);
        unset($row);
        $this->assertSame('complete', $this->converter->convert($bundle, self::evidence())['inspection']['status']);
    }

    public function testListLikeObjectsAreClassifiedIndependentlyOfOrderAndOverflowSkipsDecoding(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_obj'] = 'MARK';
        $json = json_encode($bundle, JSON_THROW_ON_ERROR);
        foreach (['{"0":"a","1":"b"}', '{"1":"b","0":"a"}', '{"2":"c","0":"a","1":"b"}'] as $object) {
            $this->expectCode('akaunting_field_shape_ambiguous', fn() => $this->converter->convertJson(
                str_replace('"MARK"', $object, $json), self::evidence()));
        }
        // Controls: a named object and a numeric-key set that is not 0..n-1 stay on the key-name path.
        $this->assertSame('complete', $this->converter->convertJson(
            str_replace('"MARK"', '{"a":"a","b":"b"}', $json), self::evidence())['inspection']['status']);
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson(
            str_replace('"MARK"', '{"1":"b","2":"c"}', $json), self::evidence()));

        // Overflow is rejected from the scan before the export is decoded into objects: even an export
        // with an unsupported profile reports the overflow code, never the profile rejection.
        $list = '[' . implode(',', array_fill(0, 65, '{}')) . ']';
        $overflow = str_replace('"MARK"', '{"a":' . $list . '}', $json);
        $profile = '"profile":"akaunting-3.3.2-public-rest-json"';
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson(
            str_replace($profile, '"profile":"unsupported"', $overflow), self::evidence()));
        // Control: the same unsupported profile without overflow is still a rejection.
        $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convertJson(
            str_replace($profile, '"profile":"unsupported"', $json), self::evidence()));
    }

    public function testDuplicateMemberStillWinsAfterEmptyObjectOverflow(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_lists'] = 'MARK';
        $json = json_encode($bundle, JSON_THROW_ON_ERROR);
        $list = static fn(int $n): string => '[' . implode(',', array_fill(0, $n, '{}')) . ']';
        $profile = '"profile":"akaunting-3.3.2-public-rest-json"';
        // The repeated member comes after the overflowing field, so scanning must continue past the overflow.
        $dup = fn(string $text): string => preg_replace('/\}$/D', ',"snapshotId":"x"}', $text);
        $this->assertStringContainsString($profile, $json);
        $this->assertStringContainsString('"snapshotId"', $json);
        $overflow = str_replace('"MARK"', '{"a":' . $list(65) . '}', $json);
        $this->expectCode('akaunting_duplicate_member', fn() => $this->converter->convertJson($dup($overflow), self::evidence()));
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson($overflow, self::evidence()));
        $edge = str_replace('"MARK"', '{"a":' . $list(64) . '}', $json);
        $this->expectCode('akaunting_duplicate_member', fn() => $this->converter->convertJson($dup($edge), self::evidence()));
        $this->assertSame('complete', $this->converter->convertJson($edge, self::evidence())['inspection']['status']);
    }

    public function testDeclaredUnavailableNameCannotCollideWithEmittedResource(): void {
        $bundle = self::bundle();
        $bundle['unavailable'] = ['settlements'];
        $this->expectCode('akaunting_unavailable_name_ambiguous', fn() => $this->converter->convert($bundle, self::evidence()));
        // Control: an unambiguous declaration is still reported as missing_capability.
        $converted = $this->converter->convert(self::bundle(), self::evidence());
        $this->assertSame('missing_capability', $converted['unavailable'][self::ALPHA]['extension.example']);
        $this->assertArrayNotHasKey('settlements', $converted['unavailable'][self::ALPHA]);
    }

    /** Builds four authorized artifacts whose bytes plus the converted chunks total exactly MAX_BYTES - $headroom. */
    private function aggregateEvidence(int $chunkBytes, int $headroom): array {
        $full = 4194304;
        $big = str_repeat('a', $full);
        $last = str_repeat('b', $full - $chunkBytes - $headroom);
        $targets = ['agg-1' => [self::ALPHA, 'synthetic-alpha:1:transactions:1', $big],
            'agg-2' => [self::ALPHA, 'synthetic-alpha:1:transactions:2', $big],
            'agg-3' => [self::ALPHA, 'synthetic-alpha:1:transactions:3', $big],
            'agg-4' => [self::BETA, 'synthetic-beta:1:transactions:1', $last]];
        $artifacts = [];
        foreach ($targets as $id => [$workspace, $record, $bytes]) {
            $artifacts[$id] = ['workspaceId' => $workspace, 'record' => $record, 'role' => 'receipt',
                'mediaType' => 'application/octet-stream', 'bytes' => $bytes];
        }
        return self::evidence(['artifacts' => $artifacts]);
    }

    public function testRepartitioningCanOverflowTheAggregateByteLimitEvenWithUnchangedChunkCount(): void {
        // Pass 1 only measures the chunk bytes; artifact bytes never change chunk content.
        $probe = $this->converter->convert(self::bundle(), $this->aggregateEvidence(0, 4194303));
        $chunkBytes = array_sum(array_map('strlen', $probe['chunks']));
        $chunkCount = count($probe['chunks']);
        // The validator also counts the manifest; measure it with a 7-digit artifact size as in the final bundles.
        $sized = $this->converter->convert(self::bundle(), $this->aggregateEvidence($chunkBytes, 262144));
        $chunkBytes += strlen($sized['manifest']);
        unset($probe, $sized);
        $this->assertLessThan(256, $chunkCount);

        // Exactly at the 16 MiB aggregate limit the converted bundle is still complete ...
        $atLimit = $this->converter->convert(self::bundle(), $this->aggregateEvidence($chunkBytes, 0));
        $this->assertSame('complete', $atLimit['inspection']['status']);
        $this->assertSame(16777216, $chunkBytes + array_sum(array_map('strlen', $atLimit['artifacts'])));
        $this->assertSame(16777216, strlen($atLimit['manifest']) + array_sum(array_map('strlen', $atLimit['chunks']))
            + array_sum(array_map('strlen', $atLimit['artifacts'])));
        // ... but longer repacked IDs push the same 250-record layout over it, below 256 chunks.
        $this->expectCode('interchange_bundle_limit', fn() => $this->converter->repartition($atLimit, 250));
        unset($atLimit);

        // Control: with headroom for the longer IDs the identical layout repartitions losslessly.
        $headroom = $this->converter->convert(self::bundle(), $this->aggregateEvidence($chunkBytes, 4096));
        $repacked = $this->converter->repartition($headroom, 250);
        $this->assertSame($chunkCount, count($repacked['chunks']));
        $after = (new BundleValidator())->inspect($repacked['manifest'], $repacked['chunks'], $repacked['artifacts'],
            null, $headroom['inspection']);
        $this->assertSame($headroom['inspection']['recordIndex'], $after['recordIndex']);
        $this->assertSame(0, $after['conflicts']);
    }

    public function testMissingCorruptAndUnreferencedArtifactsAreRejected(): void {
        $bytes = 'synthetic';
        $entry = ['workspaceId' => self::ALPHA, 'record' => 'synthetic-alpha:1:transactions:3', 'role' => 'receipt',
            'mediaType' => 'text/plain', 'bytes' => $bytes];
        $cases = [
            'akaunting_artifact_missing_content' => [['bytes' => null] + $entry, ['bytes' => ''] + $entry],
            'akaunting_artifact_hash_mismatch' => [['sha256' => hash('sha256', 'tampered')] + $entry],
            'akaunting_artifact_hash_invalid' => [['sha256' => 'ABC'] + $entry],
            'akaunting_artifact_unreferenced' => [['record' => 'synthetic-alpha:1:transactions:99'] + $entry,
                ['record' => 'synthetic-alpha:1:bills:2'] + $entry],
            'akaunting_artifact_media_type_invalid' => [['mediaType' => 'Not A Type'] + $entry],
            'akaunting_artifact_reference_invalid' => [['role' => 'Bad Role'] + $entry,
                array_diff_key($entry, ['bytes' => 1]), ['extra' => 'x'] + $entry],
        ];
        foreach ($cases as $code => $variants) {
            foreach ($variants as $variant) {
                $this->expectCode($code, fn() => $this->converter->convert(self::bundle(),
                    self::evidence(['artifacts' => ['receipt-1' => $variant]])), 'tampered');
            }
        }
        $this->expectCode('akaunting_artifact_reference_invalid', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => ['bad id!' => $entry]])));
    }

    public function testExportWideRowTotalIsBoundedFromTheTextBeforeDecoding(): void {
        $bundle = self::bundle();
        $page = ['data' => array_map(static fn(int $i): array => ['id' => $i], range(1, 250))];
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'] = array_fill(0, 81, $page);
        // An unsupported profile marker is only seen by the adapter, so the two codes tell the scan from it.
        $bundle['profile'] = 'unsupported-profile';
        // 81 pages of 250 rows exceed the export-wide budget of 20000: the scan rejects before any decode.
        $this->expectCode('akaunting_collection_invalid_response', fn() => $this->converter->convertJson(
            json_encode($bundle, JSON_THROW_ON_ERROR), self::evidence()));
        // Control: the same marker within the row budget reaches the adapter and is rejected there.
        $within = self::bundle();
        $within['profile'] = 'unsupported-profile';
        $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convertJson(
            json_encode($within, JSON_THROW_ON_ERROR), self::evidence()));
    }

    public function testScanFlagsDecideShapeAndBigIntegerRejectionsWithControls(): void {
        $text = static function (string $field, string $replacement): string {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0][$field] = 'MARK';
            return str_replace('"MARK"', $replacement, json_encode($bundle, JSON_THROW_ON_ERROR));
        };
        $this->expectCode('akaunting_field_shape_ambiguous', fn() => $this->converter->convertJson(
            $text('x_obj', '{"0":"a","1":"b"}'), self::evidence()));
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson(
            $text('x_big', '123456789012345678901234567890'), self::evidence()));
        // Controls: a small integer and a non-list object convert; a scalar root stays a shape error;
        // a repeated member still wins over both flags.
        $this->assertSame('complete', $this->converter->convertJson(
            $text('x_ok', '{"a":"b","c":12}'), self::evidence())['inspection']['status']);
        $this->expectCode('akaunting_field_shape_ambiguous', fn() => $this->converter->convertJson(
            '123456789012345678901234567890', self::evidence()));
        $this->expectCode('akaunting_duplicate_member', fn() => $this->converter->convertJson(
            $text('x_obj', '{"0":"a","0":"b"}'), self::evidence()));
    }

    public function testPreservedObjectMemberCountIsBoundedFromTheTextBeforeDecoding(): void {
        $withMembers = static function (int $count): string {
            $bundle = self::bundle();
            $object = [];
            for ($i = 0; $i < $count; ++$i) {
                $object['k' . $i] = 'v';
            }
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_obj'] = $object;
            return json_encode($bundle, JSON_THROW_ON_ERROR);
        };
        // Control: exactly 64 members convert.
        $this->assertSame('complete', $this->converter->convertJson($withMembers(64),
            self::evidence())['inspection']['status']);
        // A repeated retained name in a 65-member object is still a duplicate; without it the size error stands.
        $distinct = $withMembers(65);
        $repeated = str_replace('"k64":"v"}', '"k64":"v","k0":"v"}', $distinct);
        $this->assertNotSame($distinct, $repeated);
        $this->expectCode('akaunting_duplicate_member', fn() => $this->converter->convertJson($repeated,
            self::evidence()));
        // A repeat of a name beyond the 65th is still a duplicate (bounded retention covers it).
        $wide = $withMembers(66);
        $repeatedLate = str_replace('"k65":"v"}', '"k65":"v","k65":"v"}', $wide);
        $this->assertNotSame($wide, $repeatedLate);
        $this->expectCode('akaunting_duplicate_member', fn() => $this->converter->convertJson($repeatedLate,
            self::evidence()));
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson($wide,
            self::evidence()));
        // 65 members are rejected from the scan, before the object tree is built.
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convertJson($withMembers(65),
            self::evidence()));
    }

    public function testDecodedPreservedContainerWidthIsBoundedBeforeCopying(): void {
        $with = static function (mixed $value): array {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_field'] = $value;
            return $bundle;
        };
        $list = static fn(int $n): array => array_fill(0, $n, 'v');
        $object = static function (int $n): array {
            $o = [];
            for ($i = 0; $i < $n; ++$i) {
                $o['k' . $i] = 'v';
            }
            return $o;
        };
        // Controls: exactly 64 entries or members are accepted by the decoded-array entry point.
        $this->assertSame('complete', $this->converter->convert($with($list(64)), self::evidence())['inspection']['status']);
        $this->assertSame('complete', $this->converter->convert($with($object(64)), self::evidence())['inspection']['status']);
        $this->expectCode('akaunting_field_not_representable',
            fn() => $this->converter->convert($with($list(65)), self::evidence()));
        $this->expectCode('akaunting_field_not_representable',
            fn() => $this->converter->convert($with($object(65)), self::evidence()));
        $this->expectCode('akaunting_field_not_representable',
            fn() => $this->converter->convert($with((object)$object(65)), self::evidence()));
    }
}
