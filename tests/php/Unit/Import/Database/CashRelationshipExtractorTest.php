<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Database;

use OCA\LibreFinanceAkaunting\Import\Database\CashRelationshipExtractor;
use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;
use OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter;
use PHPUnit\Framework\TestCase;

final class CashRelationshipExtractorTest extends TestCase {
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

    private static function tx(string $id, string $type, string $account, string $currency, string $amount, array $more = []): array {
        $defaults = ['id' => $id, 'type' => $type, 'account_id' => $account,
            'currency_code' => $currency, 'amount' => $amount, 'parent_id' => '0', 'reconciled' => '0'];
        return self::row('transactions', $more + $defaults);
    }

    private static function tables(array $tables): array {
        $full = [];
        foreach (DatabaseSchema::order() as $table) {
            $full[$table] = $tables[$table] ?? [];
        }
        return $full;
    }

    private static function base(): array {
        return ['accounts' => [
            self::row('accounts', ['id' => '1', 'currency_code' => 'USD']),
            self::row('accounts', ['id' => '2', 'currency_code' => 'EUR']),
        ]];
    }

    public function testTransferWithDistinctCurrenciesIsVerifiedWithoutConversion(): void {
        $t = self::base() + ['transactions' => [
            self::tx('10', 'expense-transfer', '1', 'USD', '10'), self::tx('11', 'income-transfer', '2', 'EUR', '9')],
            'transfers' => [self::row('transfers', ['id' => '1', 'expense_transaction_id' => '10',
                'income_transaction_id' => '11'])]];
        $transfer = CashRelationshipExtractor::analyze(self::tables($t))['transfers']['1'];
        $this->assertSame('verified', $transfer['status']);
        $this->assertSame([], $transfer['reasons']);
        $this->assertTrue($transfer['distinct_currencies']);
    }

    public function testTransferContradictionsAreUnverified(): void {
        $cases = [
            'amount_mismatch' => [self::tx('10', 'expense-transfer', '1', 'USD', '10'), self::tx('11', 'income-transfer', '2', 'USD', '9')],
            'same_account' => [self::tx('10', 'expense-transfer', '1', 'USD', '10'), self::tx('11', 'income-transfer', '1', 'USD', '10')],
            'income_leg_unresolved' => [self::tx('10', 'expense-transfer', '1', 'USD', '10')],
            'expense_leg_type_mismatch' => [self::tx('10', 'income', '1', 'USD', '10'), self::tx('11', 'income-transfer', '2', 'EUR', '10')],
            'expense_leg_document_linked' => [self::tx('10', 'expense', '1', 'USD', '10', ['document_id' => '7']), self::tx('11', 'income', '2', 'EUR', '10')],
            'income_leg_shape_unsupported' => [self::tx('10', 'expense', '1', 'USD', '10'), self::tx('11', 'income', '2', 'EUR', '10', ['split_id' => '5'])],
            'income_leg_deleted' => [self::tx('10', 'expense-transfer', '1', 'USD', '10'),
                self::tx('11', 'income-transfer', '2', 'EUR', '10', ['deleted_at' => '2026-02-01 00:00:00'])],
            'income_currency_account_mismatch' => [self::tx('10', 'expense-transfer', '1', 'USD', '10'), self::tx('11', 'income-transfer', '2', 'USD', '10')],
            'expense_amount_ambiguous' => [self::tx('10', 'expense-transfer', '1', 'USD', '0.30000000000000004'), self::tx('11', 'income-transfer', '2', 'EUR', '1')],
        ];
        foreach ($cases as $reason => $transactions) {
            $t = self::base() + ['transactions' => $transactions, 'transfers' => [self::row('transfers',
                ['id' => '1', 'expense_transaction_id' => '10', 'income_transaction_id' => '11'])]];
            $transfer = CashRelationshipExtractor::analyze(self::tables($t))['transfers']['1'];
            $this->assertSame('unverified', $transfer['status'], $reason);
            $this->assertContains($reason, $transfer['reasons'], $reason);
        }
    }

    public function testLegacyPlainLegsAreVerifiedAndExcludedFromOrdinaryTotalsAndPayments(): void {
        foreach ([['expense', 'income'], ['expense-transfer', 'income'], ['expense', 'income-transfer']] as [$a, $b]) {
            $t = self::base() + ['transactions' => [
                self::tx('10', $a, '1', 'USD', '10'), self::tx('11', $b, '2', 'USD', '10'),
                self::tx('12', 'income', '1', 'USD', '3')]];
            // Both accounts carry the same currency here so the exact amounts are comparable.
            $t['accounts'][1]['currency_code'] = 'USD';
            $t['transfers'] = [self::row('transfers', ['id' => '1', 'expense_transaction_id' => '10',
                'income_transaction_id' => '11'])];
            $r = CashRelationshipExtractor::analyze(self::tables($t));
            $this->assertSame('verified', $r['transfers']['1']['status'], $a . '/' . $b);
            $this->assertEqualsCanonicalizing(['10', '11'], $r['transferLegs']);
            // Only the independent ordinary row (3.0000) counts; each leg appears exactly once, never as a payment.
            $this->assertSame('30000', $r['accounts']['1']['income']);
            $this->assertSame('0', $r['accounts']['1']['expense']);
            $this->assertSame('0', $r['accounts']['2']['income']);
            $this->assertSame(1, $r['payments']['standalone']);
        }
    }

    public function testAmountAloneNeverPairsLegacyLegsAndSharedOrDeletedLegsStayUnresolved(): void {
        $t = self::base() + ['transactions' => [
            self::tx('10', 'expense', '1', 'USD', '10'), self::tx('11', 'income', '2', 'USD', '10')]];
        $t['accounts'][1]['currency_code'] = 'USD';
        $r = CashRelationshipExtractor::analyze(self::tables($t));
        $this->assertSame([], $r['transferLegs']);
        $this->assertSame(2, $r['payments']['standalone']);
        $t['transfers'] = [self::row('transfers', ['id' => '1', 'expense_transaction_id' => '10',
            'income_transaction_id' => '11']), self::row('transfers', ['id' => '2', 'expense_transaction_id' => '10',
            'income_transaction_id' => '11'])];
        $r = CashRelationshipExtractor::analyze(self::tables($t));
        $this->assertSame([], $r['transferLegs']);
        // Legs named by unverified transfer rows are quarantined, not counted as ordinary standalone payments.
        $this->assertSame(0, $r['payments']['standalone']);
        $this->assertSame(2, $r['payments']['quarantinedTransferEvidence']);
        $this->assertEqualsCanonicalizing(['10', '11'], $r['quarantinedLegs']);
        $this->assertContains('leg_shared', $r['transfers']['1']['reasons']);
    }

    public function testLegOfUnverifiedTransferNeverEntersOrdinaryTotals(): void {
        $t = self::base() + ['transactions' => [
            self::tx('10', 'expense', '1', 'USD', '10'), self::tx('12', 'income', '1', 'USD', '3')]];
        $t['accounts'][1]['currency_code'] = 'USD';
        $t['transfers'] = [self::row('transfers', ['id' => '1', 'expense_transaction_id' => '10',
            'income_transaction_id' => '99'])];
        $r = CashRelationshipExtractor::analyze(self::tables($t));
        $this->assertSame('unverified', $r['transfers']['1']['status']);
        $this->assertContains('income_leg_unresolved', $r['transfers']['1']['reasons']);
        $this->assertSame([], $r['transferLegs']);
        $this->assertSame(['10', '99'], $r['quarantinedLegs']);
        $this->assertSame(1, $r['payments']['standalone']);
        $this->assertSame('0', $r['accounts']['1']['expense']);
        $this->assertSame('30000', $r['accounts']['1']['income']);
        $this->assertFalse($r['accounts']['1']['complete']);
        $this->assertSame(1, $r['accounts']['1']['excluded']);
        // Positive control: once the pair is proven it is excluded as a verified transfer, not quarantined.
        $t['transactions'][] = self::tx('99', 'income-transfer', '2', 'EUR', '10');
        $t['accounts'][1]['currency_code'] = 'EUR';
        $r = CashRelationshipExtractor::analyze(self::tables($t));
        $this->assertSame('verified', $r['transfers']['1']['status']);
        $this->assertEqualsCanonicalizing(['10', '99'], $r['transferLegs']);
        $this->assertSame([], $r['quarantinedLegs']);
    }

    public function testSourceSelectionObjectMembership(): void {
        $period = ['started_at' => '2026-01-01 00:00:00', 'ended_at' => '2026-01-31 00:00:00', 'account_id' => '1'];
        $t = self::base() + ['transactions' => [
            self::tx('10', 'income', '1', 'USD', '5', ['reconciled' => '1']),
            self::tx('11', 'expense', '1', 'USD', '2', ['reconciled' => '1']),
            self::tx('12', 'income', '1', 'USD', '1')],
            'reconciliations' => [
                self::row('reconciliations', $period + ['id' => '1', 'reconciled' => '1',
                    'transactions' => '{"income_10":"on","expense_11":"1","income_12":"false","expense_99":""}']),
                self::row('reconciliations', $period + ['id' => '2', 'reconciled' => '0',
                    'transactions' => '{"expense_12":"1"}']),
                self::row('reconciliations', $period + ['id' => '3', 'reconciled' => '0',
                    'transactions' => '{"income_12":"false"}']),
                self::row('reconciliations', $period + ['id' => '4', 'reconciled' => '0',
                    'transactions' => '{"income_12":"1","expense_12":"1"}']),
                self::row('reconciliations', $period + ['id' => '5', 'reconciled' => '0',
                    'transactions' => '{"income_12":7}']),
                self::row('reconciliations', $period + ['id' => '6', 'reconciled' => '0',
                    'transactions' => '{"income_12":"1","income_12":"1"}']),
                self::row('reconciliations', $period + ['id' => '7', 'reconciled' => '0',
                    'transactions' => '{"income_x":"1"}']),
                self::row('reconciliations', $period + ['id' => '8', 'reconciled' => '0',
                    'transactions' => '{"income_404":"1"}']),
            ]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertSame('verified', $r['1']['status']);
        $this->assertSame(['10', '11'], $r['1']['members']);
        $this->assertSame(2, $r['1']['member_count']);
        $this->assertContains('member_direction_mismatch', $r['2']['reasons']);
        $this->assertContains('membership_none_selected', $r['3']['reasons']);
        $this->assertContains('membership_contradictory_direction', $r['4']['reasons']);
        $this->assertContains('membership_format_unrecognized', $r['5']['reasons']);
        $this->assertContains('membership_duplicate_key', $r['6']['reasons']);
        $this->assertContains('membership_format_unrecognized', $r['7']['reasons']);
        $this->assertContains('member_unresolved', $r['8']['reasons']);
        foreach (['2', '3', '4', '5', '6', '7', '8'] as $id) {
            $this->assertSame('unverified', $r[$id]['status'], $id);
        }
    }

    public function testLargeSelectionObjectIsVerifiedButNeverTruncatedIntoReferences(): void {
        $keys = [];
        $transactions = [];
        for ($i = 1; $i <= 40; ++$i) {
            $keys[] = '"income_' . $i . '":"1"';
            $transactions[] = self::tx((string)$i, 'income', '1', 'USD', '1');
        }
        $t = self::base() + ['transactions' => $transactions, 'reconciliations' => [self::row('reconciliations', [
            'id' => '1', 'account_id' => '1', 'started_at' => '2026-01-01 00:00:00', 'ended_at' => '2026-01-31 00:00:00',
            'reconciled' => '0', 'transactions' => '{' . implode(',', $keys) . '}'])]];
        $extraction = ['cutoff' => '2026-12-02T23:23:01Z', 'companies' => [1 => self::tables($t)], 'storage' => [],
            'unavailable' => DatabaseSchema::UNAVAILABLE];
        $result = (new AkauntingDatabaseBundleConverter())->convert($extraction, 'synthetic-alpha');
        $recon = null;
        foreach (json_decode($result['manifest'], true)['chunks'] as $d) {
            if ($d['resource'] === 'reconciliations') {
                $recon = json_decode($result['chunks'][$d['id']], true)['records'][0];
            }
        }
        $this->assertSame('unverified', $recon['fields']['relationship']['status']);
        $this->assertContains('membership_references_over_limit', $recon['fields']['relationship']['reasons']);
        $this->assertSame('neutral_reference_limit', $recon['fields']['relationship']['unresolved_dependency']);
        $this->assertSame(40, $recon['fields']['relationship']['member_count']);
        $this->assertSame([], $recon['fields']['relationship']['members']);
        $this->assertSame(1, count($recon['references']));
    }

    public function testPreviewCountsReconciliationStatusAfterReferenceLimit(): void {
        foreach ([31 => 'verified', 32 => 'unverified'] as $count => $expected) {
            $keys = [];
            $transactions = [];
            for ($i = 1; $i <= $count; ++$i) {
                $keys[] = '"income_' . $i . '":"1"';
                $transactions[] = self::tx((string)$i, 'income', '1', 'USD', '1');
            }
            $t = self::base() + ['transactions' => $transactions, 'reconciliations' => [self::row('reconciliations', [
                'id' => '1', 'account_id' => '1', 'started_at' => '2026-01-01 00:00:00',
                'ended_at' => '2026-01-31 00:00:00', 'reconciled' => '0', 'transactions' => '{' . implode(',', $keys) . '}'])]];
            $extraction = ['cutoff' => '2026-12-02T23:23:01Z', 'companies' => [1 => self::tables($t)], 'storage' => [],
                'unavailable' => DatabaseSchema::UNAVAILABLE];
            $result = (new AkauntingDatabaseBundleConverter())->convert($extraction, 'synthetic-alpha');
            $this->assertSame([$expected => 1], $result['report']['cashRelationships']['synthetic-alpha:1']['reconciliations'], (string)$count);
        }
    }

    public function testSharedLegBetweenTwoTransferRowsVerifiesNeither(): void {
        $t = self::base() + ['transactions' => [
            self::tx('10', 'expense-transfer', '1', 'USD', '10'), self::tx('11', 'income-transfer', '2', 'EUR', '9'),
            self::tx('12', 'income-transfer', '2', 'EUR', '9')],
            'transfers' => [
                self::row('transfers', ['id' => '1', 'expense_transaction_id' => '10', 'income_transaction_id' => '11']),
                self::row('transfers', ['id' => '2', 'expense_transaction_id' => '10', 'income_transaction_id' => '12'])]];
        $result = CashRelationshipExtractor::analyze(self::tables($t))['transfers'];
        $this->assertSame('unverified', $result['1']['status']);
        $this->assertContains('leg_shared', $result['2']['reasons']);
    }

    public function testReconciliationMembershipIsExplicitOrReportedNeverGuessed(): void {
        $t = self::base() + ['transactions' => [
            self::tx('10', 'income', '1', 'USD', '5', ['reconciled' => '1']), self::tx('11', 'income', '2', 'EUR', '5')],
            'reconciliations' => [
                self::row('reconciliations', ['id' => '1', 'account_id' => '1', 'started_at' => '2026-01-01 00:00:00',
                    'ended_at' => '2026-01-31 00:00:00', 'transactions' => '[10]', 'reconciled' => '1']),
                self::row('reconciliations', ['id' => '2', 'account_id' => '1', 'started_at' => '2026-01-01 00:00:00',
                    'ended_at' => '2026-01-31 00:00:00', 'transactions' => '{"10":"on"}', 'reconciled' => '1']),
                self::row('reconciliations', ['id' => '3', 'account_id' => '1', 'started_at' => '2026-01-01 00:00:00',
                    'ended_at' => '2026-01-31 00:00:00', 'transactions' => '[11]', 'reconciled' => '0']),
                self::row('reconciliations', ['id' => '4', 'account_id' => '1', 'started_at' => '2026-02-01 00:00:00',
                    'ended_at' => '2026-01-01 00:00:00', 'transactions' => '[999]', 'reconciled' => '0']),
                self::row('reconciliations', ['id' => '5', 'account_id' => '1', 'started_at' => '2026-01-01 00:00:00',
                    'ended_at' => '2026-01-31 00:00:00', 'transactions' => null, 'reconciled' => '0']),
                self::row('reconciliations', ['id' => '6', 'account_id' => '2', 'started_at' => '2026-01-01 00:00:00',
                    'ended_at' => '2026-01-31 00:00:00',
                    'transactions' => DatabaseSchema::OMITTED_MARKER . '9000:' . str_repeat('a', 64), 'reconciled' => '0'])]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertSame('verified', $r['1']['status']);
        $this->assertSame(['10'], $r['1']['members']);
        $this->assertContains('membership_format_unrecognized', $r['2']['reasons']);
        $this->assertSame([], $r['2']['members']);
        $this->assertContains('member_account_mismatch', $r['3']['reasons']);
        $this->assertContains('period_invalid', $r['4']['reasons']);
        $this->assertContains('member_unresolved', $r['4']['reasons']);
        $this->assertContains('membership_not_evidenced', $r['5']['reasons']);
        $this->assertContains('membership_omitted', $r['6']['reasons']);
    }

    public function testMemberClaimedByTwoLiveReconciliationsIsContradictory(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5')],
            'reconciliations' => [
                self::row('reconciliations', ['id' => '1', 'account_id' => '1', 'started_at' => '2026-01-01 00:00:00',
                    'ended_at' => '2026-01-31 00:00:00', 'transactions' => '[10]', 'reconciled' => '0']),
                self::row('reconciliations', ['id' => '2', 'account_id' => '1', 'started_at' => '2026-01-01 00:00:00',
                    'ended_at' => '2026-02-28 00:00:00', 'transactions' => '[10]', 'reconciled' => '0'])]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        foreach (['1', '2'] as $id) {
            $this->assertSame('unverified', $r[$id]['status']);
            $this->assertContains('member_in_multiple_reconciliations', $r[$id]['reasons']);
        }
    }

    public function testPaymentShapesAndIndependentAccountTotals(): void {
        $t = self::base() + [
            'documents' => [self::row('documents', ['id' => '7', 'type' => 'invoice'])],
            'transactions' => [
                self::tx('1', 'income', '1', 'USD', '10.5'),
                self::tx('2', 'income', '1', 'USD', '4.25', ['document_id' => '7']),
                self::tx('3', 'income', '1', 'USD', '1.25', ['document_id' => '7']),
                self::tx('4', 'expense', '1', 'USD', '2', ['document_id' => '99']),
                self::tx('5', 'expense', '1', 'USD', '100', ['deleted_at' => '2026-02-01 00:00:00']),
            ]];
        $r = CashRelationshipExtractor::analyze(self::tables($t));
        $this->assertSame(1, $r['payments']['standalone']);
        $this->assertSame(2, $r['payments']['documentLinked']);
        $this->assertSame(1, $r['payments']['danglingDocument']);
        $this->assertSame(['7'], $r['payments']['documentsWithMultiplePayments']);
        // 10.5 + 4.25 + 1.25 = 16 and 2 expense, in scale-4 minor units; the deleted row is not counted.
        $this->assertSame('160000', $r['accounts']['1']['income']);
        $this->assertSame('20000', $r['accounts']['1']['expense']);
        $this->assertTrue($r['accounts']['1']['complete']);
        $this->assertSame(4, $r['accounts']['1']['included']);
    }

    public function testAmbiguousAmountMakesAccountTotalIncomplete(): void {
        $t = self::base() + ['transactions' => [self::tx('1', 'income', '1', 'USD', '0.30000000000000004'),
            self::tx('2', 'income', '1', 'USD', '1')]];
        $account = CashRelationshipExtractor::analyze(self::tables($t))['accounts']['1'];
        $this->assertFalse($account['complete']);
        $this->assertSame(1, $account['excluded']);
        $this->assertSame('10000', $account['income']);
    }

    public function testConverterEmitsSourceOnlyRelationshipEvidenceWithStableReplay(): void {
        $t = self::base() + ['transactions' => [
            self::tx('10', 'expense-transfer', '1', 'USD', '10'), self::tx('11', 'income-transfer', '2', 'EUR', '9')],
            'transfers' => [self::row('transfers', ['id' => '1', 'expense_transaction_id' => '10',
                'income_transaction_id' => '11']),
                self::row('transfers', ['id' => '2', 'expense_transaction_id' => '404', 'income_transaction_id' => '405'])],
            'reconciliations' => [self::row('reconciliations', ['id' => '1', 'account_id' => '1',
                'started_at' => '2026-01-01 00:00:00', 'ended_at' => '2026-01-31 00:00:00', 'closing_balance' => '1',
                'transactions' => '[10]', 'reconciled' => '0'])]];
        $extraction = ['cutoff' => '2026-12-02T23:23:01Z', 'companies' => [1 => self::tables($t)], 'storage' => [],
            'unavailable' => DatabaseSchema::UNAVAILABLE];
        $converter = new AkauntingDatabaseBundleConverter();
        $a = $converter->convert($extraction, 'synthetic-alpha');
        $b = $converter->convert($extraction, 'synthetic-alpha');
        $this->assertSame($a['chunks'], $b['chunks']);
        $this->assertSame('complete', $a['inspection']['status']);
        $this->assertFalse($a['inspection']['applyAuthorized']);
        $declared = [];
        foreach (json_decode($a['manifest'], true)['workspaces'][0]['resources'] as $r) {
            $declared[$r['resource']] = [$r['status'], $r['count']];
        }
        $this->assertSame(['complete', 2], $declared['transfers']);
        $this->assertSame(['complete', 1], $declared['reconciliations']);
        $records = static function (string $resource) use ($a): array {
            $out = [];
            foreach (json_decode($a['manifest'], true)['chunks'] as $d) {
                if ($d['resource'] === $resource) {
                    $out = array_merge($out, json_decode($a['chunks'][$d['id']], true)['records']);
                }
            }
            return array_column($out, null, 'id');
        };
        $transfers = $records('transfers');
        $this->assertSame('verified', $transfers['1']['fields']['relationship']['status']);
        $this->assertSame('source_only', $transfers['1']['kind']);
        $this->assertSame([], $transfers['1']['money']);
        $this->assertSame('unverified', $transfers['2']['fields']['relationship']['status']);
        $this->assertSame('unresolved_reference', $transfers['2']['fields']['absent']['income_transaction_id']);
        $this->assertSame('unresolved', $transfers['2']['fields']['relationship']['destination_reference']);
        $recon = $records('reconciliations')['1'];
        $this->assertSame('verified', $recon['fields']['relationship']['status']);
        $this->assertContains(['workspaceId' => 'synthetic-alpha:1', 'resource' => 'settlements', 'id' => '10',
            'role' => 'member', 'type' => 'reference'], $recon['references']);
        $this->assertSame([], $recon['money']);
        $this->assertSame('1', $recon['fields']['observed']['closing_balance']);
        $this->assertFalse($recon['fields']['relationship']['authoritative']);
        $this->assertSame(['verified' => 1, 'unverified' => 1], $a['report']['cashRelationships']['synthetic-alpha:1']['transfers']);
    }

    private static function reconRow(string $id, string $transactions, string $account = '1'): array {
        return self::row('reconciliations', ['id' => $id, 'account_id' => $account,
            'started_at' => '2026-01-01 00:00:00', 'ended_at' => '2026-01-31 00:00:00',
            'transactions' => $transactions, 'reconciled' => '0']);
    }

    public function testEscapedDuplicateSelectionKeyIsRejectedButSingleKeyStaysValid(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5'),
            self::tx('20', 'income', '2', 'EUR', '5', ['account_id' => '2'])], 'reconciliations' => [
            // The first key is the escaped spelling of income_10 (a JSON unicode escape for "o").
            self::reconRow('1', '{"inc\\u006fme_10":false,"income_10":"1"}'),
            // A competitor on the same account contests the duplicate-key claim; both stay unverified.
            self::reconRow('2', '{"income_10":"1"}'),
            // Isolated positive control on another account.
            self::reconRow('3', '{"income_20":"1"}', '2')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertContains('membership_duplicate_key', $r['1']['reasons']);
        $this->assertSame('unverified', $r['1']['status']);
        $this->assertSame('unverified', $r['2']['status']);
        $this->assertContains('member_in_multiple_reconciliations', $r['2']['reasons']);
        $this->assertSame('verified', $r['3']['status']);
    }

    public function testRejectedSelectionObjectsStillClaimTheirIdentifiableKeys(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5'),
            self::tx('11', 'income', '1', 'USD', '5'),
            self::tx('20', 'income', '2', 'EUR', '5', ['account_id' => '2'])]];
        $cases = [
            'ambiguous number' => '{"income_10":"1","income_11":7}',
            'string zero' => '{"income_10":"0"}',
            'numeric zero' => '{"income_10":0}',
            'contradictory direction' => '{"income_10":"1","expense_10":"1"}',
            'duplicate final false' => '{"income_10":"1","income_10":false}',
            'ambiguous same key' => '{"income_10":"1","income_10":7}',
        ];
        foreach ($cases as $label => $json) {
            $t['reconciliations'] = [self::reconRow('1', $json), self::reconRow('2', '[10]'),
                self::reconRow('3', '{"income_20":"1"}', '2')];
            $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
            $this->assertSame('unverified', $r['1']['status'], $label);
            $this->assertSame('unverified', $r['2']['status'], $label);
            $this->assertContains('member_in_multiple_reconciliations', $r['2']['reasons'], $label);
            $this->assertSame('verified', $r['3']['status'], $label);
        }
    }

    public function testUnselectedNonDuplicateKeysStayExcludedAndDisjointAccountsVerify(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5'),
            self::tx('11', 'income', '1', 'USD', '5')], 'reconciliations' => [
            self::reconRow('1', '{"income_10":"1","income_11":false}'), self::reconRow('2', '[11]')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertSame(['10'], $r['1']['members']);
        $this->assertSame('verified', $r['1']['status']);
        $this->assertSame('verified', $r['2']['status']);
    }

    public function testNestedValuesDoNotCountAsTopLevelDuplicateKeys(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5'),
            self::tx('11', 'income', '1', 'USD', '5')], 'reconciliations' => [
            self::reconRow('1', '{"income_10":false,"income_11":{"x":1}}'), self::reconRow('2', '[10]')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertSame('unverified', $r['1']['status']);
        $this->assertSame('verified', $r['2']['status']);
        $this->assertNotContains('member_in_multiple_reconciliations', $r['2']['reasons']);
    }

    public function testDuplicateIdListStillClaimsItsMembersAgainstCompetitors(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5')], 'reconciliations' => [
            self::reconRow('1', '[10,10]'), self::reconRow('2', '[10]')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertContains('membership_format_unrecognized', $r['1']['reasons']);
        $this->assertSame('unverified', $r['1']['status']);
        $this->assertContains('member_in_multiple_reconciliations', $r['1']['reasons']);
        $this->assertSame('unverified', $r['2']['status']);
        $this->assertContains('member_in_multiple_reconciliations', $r['2']['reasons']);
    }

    public function testListWithUnusableElementKeepsValidIdsAsClaims(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5')], 'reconciliations' => [
            self::reconRow('1', '[10,"x"]'), self::reconRow('2', '[10]')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertSame('unverified', $r['1']['status']);
        $this->assertSame('unverified', $r['2']['status']);
        $this->assertContains('member_in_multiple_reconciliations', $r['2']['reasons']);
    }

    public function testOmittedMembershipMakesCompetingReconciliationOnSameAccountUnverified(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5'),
            self::tx('20', 'income', '2', 'EUR', '5', ['account_id' => '2'])], 'reconciliations' => [
            self::reconRow('1', DatabaseSchema::OMITTED_MARKER), self::reconRow('2', '[10]'),
            self::reconRow('3', '[20]', '2')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertContains('membership_omitted', $r['1']['reasons']);
        $this->assertSame('unverified', $r['2']['status']);
        $this->assertContains('competing_membership_unavailable', $r['2']['reasons']);
        $this->assertSame('verified', $r['3']['status']);
    }

    public function testHiddenOpenMembershipContestsClosedReconciliationOnlyOnSameAccount(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5', ['reconciled' => '1'])],
            'reconciliations' => [
                self::reconRow('1', '[10]') ,
                self::reconRow('2', DatabaseSchema::OMITTED_MARKER . '9000:' . str_repeat('a', 64)),
                self::reconRow('3', DatabaseSchema::OMITTED_MARKER . '9000:' . str_repeat('b', 64), '2')]];
        $t['reconciliations'][0]['reconciled'] = '1';
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertSame('unverified', $r['1']['status']);
        $this->assertContains('competing_membership_unavailable', $r['1']['reasons']);
        // Without a same-account hidden claim the closed reconciliation verifies.
        unset($t['reconciliations'][1]);
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertSame('verified', $r['1']['status']);
    }

    public function testWideBigintIdsAreExactMembersAndStillClaimed(): void {
        $t = self::base() + ['transactions' => [self::tx('10000000000', 'income', '1', 'USD', '5'),
            self::tx('11', 'income', '1', 'USD', '5')], 'reconciliations' => [
            self::reconRow('1', '[10000000000,11]'), self::reconRow('2', '[11]'),
            self::reconRow('3', '{"income_10000000000":"1"}')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertEqualsCanonicalizing(['10000000000', '11'], $r['1']['members']);
        $this->assertSame(['10000000000'], $r['3']['members']);
        $this->assertContains('member_in_multiple_reconciliations', $r['1']['reasons']);
        $this->assertContains('member_in_multiple_reconciliations', $r['2']['reasons']);
        $this->assertContains('member_in_multiple_reconciliations', $r['3']['reasons']);
    }

    public function testImpossibleCalendarPeriodIsRejected(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5')]];
        foreach (['0000-00-00 00:00:00', '2026-13-01 00:00:00', '0000-00-00 00:00:00.123456',
            '2026-02-30 00:00:00.5'] as $start) {
            $row = self::reconRow('1', '[10]');
            $row['started_at'] = $start;
            $row['ended_at'] = '2027-01-31 00:00:00';
            $t['reconciliations'] = [$row];
            $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations']['1'];
            $this->assertSame('unverified', $r['status'], $start);
            $this->assertContains('period_invalid', $r['reasons'], $start);
        }
    }

    public function testEscapedQuoteHeavyMembershipIsScannedInLinearTime(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5')]];
        $t['reconciliations'] = [self::reconRow('1', '{"income_10":"' . str_repeat('\\"', 1990) . '"}')];
        $started = microtime(true);
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations']['1'];
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertNotContains('membership_duplicate_key', $r['reasons']);
    }

    public function testOversizedListStillClaimsMembersAndNeverVerifies(): void {
        $ids = range(1, 33);
        $transactions = [];
        foreach ($ids as $i) {
            $transactions[] = self::tx((string)$i, 'income', '1', 'USD', '1');
        }
        $t = self::base() + ['transactions' => $transactions, 'reconciliations' => [
            self::reconRow('1', json_encode($ids)), self::reconRow('2', '[10]')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertContains('membership_too_large', $r['1']['reasons']);
        $this->assertSame('unverified', $r['1']['status']);
        $this->assertContains('member_in_multiple_reconciliations', $r['2']['reasons']);
        $this->assertSame('unverified', $r['2']['status']);
    }

    public function testDepthExceededMembershipHidesClaimsAndContestsCompetitors(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5'), self::tx('11', 'income', '1', 'USD', '5')],
            'reconciliations' => [
                self::reconRow('1', '{"income_10":"1","income_11":[[[[[[[[[1]]]]]]]]]}'),
                self::reconRow('2', '[10]')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertSame('unverified', $r['1']['status']);
        $this->assertContains('membership_format_unrecognized', $r['1']['reasons']);
        $this->assertSame('unverified', $r['2']['status']);
        $this->assertContains('competing_membership_unavailable', $r['2']['reasons']);
    }

    public function testTruncatedOrScalarMembershipHidesClaimsAndContestsCompetitors(): void {
        foreach (['{"income_10":"1"', '5', '"x"', 'null'] as $text) {
            $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5')],
                'reconciliations' => [self::reconRow('1', $text), self::reconRow('2', '[10]')]];
            $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
            $this->assertSame('unverified', $r['1']['status'], $text);
            $this->assertContains('membership_undecodable', $r['1']['reasons'], $text);
            $this->assertSame('unverified', $r['2']['status'], $text);
            $this->assertContains('competing_membership_unavailable', $r['2']['reasons'], $text);
        }
    }

    public function testValidDecodableCompetitorStaysVerifiedPositiveControl(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5'),
            self::tx('11', 'income', '1', 'USD', '5')],
            'reconciliations' => [self::reconRow('1', '{"income_11":"1"}'), self::reconRow('2', '[10]')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertSame('verified', $r['1']['status']);
        $this->assertSame('verified', $r['2']['status']);
        $this->assertNotContains('competing_membership_unavailable', $r['2']['reasons']);
    }

    public function testNumericKeyObjectIsNotAnIdList(): void {
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5')], 'reconciliations' => [
            self::reconRow('1', '{"0":10}'), self::reconRow('2', '[10]')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertContains('membership_format_unrecognized', $r['1']['reasons']);
        $this->assertSame([], $r['1']['members']);
        $this->assertSame('verified', $r['2']['status']);
    }

    public function testMissingCurrencyEvidenceIsExcludedFromAccountTotals(): void {
        $t = ['accounts' => [self::row('accounts', ['id' => '1', 'currency_code' => null]),
            self::row('accounts', ['id' => '2', 'currency_code' => 'USD'])],
            'transactions' => [self::tx('1', 'income', '1', 'USD', '10', ['currency_code' => null]), self::tx('2', 'income', '2', 'USD', '10')]];
        $a = CashRelationshipExtractor::analyze(self::tables($t))['accounts'];
        $this->assertFalse($a['1']['complete']);
        $this->assertSame('0', $a['1']['income']);
        $this->assertSame(1, $a['1']['excluded']);
        $this->assertTrue($a['2']['complete']);
        $this->assertSame('100000', $a['2']['income']);
    }

    public function testSplitAndChildRowsAreNotOrdinaryPayments(): void {
        $t = self::base() + ['transactions' => [
            self::tx('1', 'income', '1', 'USD', '1'),
            self::tx('2', 'income', '1', 'USD', '1', ['parent_id' => '7']),
            self::tx('3', 'expense', '1', 'USD', '1', ['split_id' => '5'])]];
        $r = CashRelationshipExtractor::analyze(self::tables($t));
        $this->assertSame(1, $r['payments']['standalone']);
        $this->assertSame(2, $r['payments']['splitOrChild']);
        $this->assertFalse($r['accounts']['1']['complete']);
    }

    public function testFractionalSecondPeriodsAreValidAndOrdered(): void {
        $row = static fn(string $id, string $from, string $to): array => self::row('reconciliations', [
            'id' => $id, 'account_id' => '1', 'started_at' => $from, 'ended_at' => $to,
            'transactions' => '[10]', 'reconciled' => '0']);
        $t = self::base() + ['transactions' => [self::tx('10', 'income', '1', 'USD', '5')], 'reconciliations' => [
            $row('1', '2026-01-01 00:00:00.100000', '2026-01-01 00:00:00.200000'),
            $row('2', '2026-01-01 00:00:00', '2026-01-31 00:00:00'),
            $row('3', '2026-01-01 00:00:00.200000', '2026-01-01 00:00:00.100000'),
            $row('4', '2026-01-01 00:00:00.5', '2026-01-01 00:00:00.25')]];
        $r = CashRelationshipExtractor::analyze(self::tables($t))['reconciliations'];
        $this->assertNotContains('period_invalid', $r['1']['reasons']);
        $this->assertNotContains('period_invalid', $r['2']['reasons']);
        $this->assertContains('period_invalid', $r['3']['reasons']);
        $this->assertContains('period_invalid', $r['4']['reasons']);
    }

    public function testStatusCountsAgreeWithTheReferenceLimit(): void {
        $count = static function (int $members): array {
            $transactions = [];
            $keys = [];
            for ($i = 1; $i <= $members; ++$i) {
                $transactions[] = self::tx((string)$i, 'income', '1', 'USD', '1');
                $keys[] = $i;
            }
            $t = self::base() + ['transactions' => $transactions,
                'reconciliations' => [self::reconRow('1', json_encode($keys))]];
            $extraction = ['cutoff' => '2026-12-02T23:23:01Z', 'companies' => [1 => self::tables($t)],
                'storage' => [], 'unavailable' => DatabaseSchema::UNAVAILABLE];
            $result = (new AkauntingDatabaseBundleConverter())->convert($extraction, 'synthetic-alpha');
            return $result['report']['cashRelationships']['synthetic-alpha:1']['reconciliations'];
        };
        // 31 members + the account reference fit the 32 references of the neutral record; 32 do not.
        $this->assertSame(['verified' => 1], $count(31));
        $this->assertSame(['unverified' => 1], $count(32));
    }

    public function testDocumentationListsEveryReadTableAndGrant(): void {
        $docs = (string)file_get_contents(__DIR__ . '/../../../../../docs/DATABASE-IMPORT.md');
        $this->assertNotSame('', $docs);
        foreach (array_keys(DatabaseSchema::tables()) as $table) {
            $this->assertStringContainsString('`' . $table . '`', $docs, $table);
        }
        $this->assertStringContainsString('`companies`', $docs);
    }
}
