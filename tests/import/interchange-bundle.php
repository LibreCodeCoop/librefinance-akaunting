<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Import\Bundle;

use DomainException;
use RuntimeException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;

if (PHP_SAPI !== 'cli') {
    throw new \RuntimeException('CLI synthetic tests only');
}
$core = dirname(__DIR__, 3) . '/librefinance';
$module = dirname(__DIR__, 2);
require_once $core . '/lib/Import/Source/SourceSystem.php';
require_once $core . '/lib/Import/Source/DiscoverySource.php';
require_once $core . '/lib/Import/Source/DiscoveryPage.php';
require_once $core . '/lib/PublicAPI/ImportSourceInterface.php';
require_once $core . '/lib/Import/Interchange/BundleValidator.php';
require_once $core . '/lib/Import/Interchange/BundleRepacker.php';
require_once $core . '/lib/Import/Interchange/ControlTotalComparator.php';
require_once $module . '/lib/Import/Source/AkauntingRestExportSource.php';
require_once $module . '/lib/Import/Interchange/AkauntingRestBundleConverter.php';

global $checks;
$checks = 0;
$validator = new BundleValidator();

function encode(mixed $v): string {
    return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
}
function check(string $message, bool $ok): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
    ++$checks;
    echo 'PASS: ', $message, PHP_EOL;
}
function reject(string $message, string $expected, callable $fn): void {
    try {
        $fn();
    } catch (DomainException $e) {
        check($message, $e->getMessage() === $expected);
        return;
    }
    throw new RuntimeException('FAILED: accepted ' . $message);
}
$akPage = static fn(array $rows): array => ['pages' => [['cursor' => null, 'next' => null, 'total' => count($rows), 'data' => $rows]]];
$akBundle = ['profile' => 'akaunting-3.3.2-public-rest-json', 'sourceVersion' => '3.3.2',
    'cutoff' => '2026-12-02T23:23:01Z', 'snapshotId' => 'synthetic-snapshot', 'instances' => []];
$akEvidence = ['instanceId' => 'synthetic-akaunting', 'snapshotId' => 'synthetic-snapshot', 'cutoff' => '2026-12-02T23:23:01Z', 'money' => []];
$akFixture = (require __DIR__ . '/fixtures/akaunting-profile-v1.php')['observed']['instances'];
foreach ($akFixture as $akLabel => $akCompany) {
    $akBills = [];
    foreach ($akCompany['bills'] as $akBill) {
        $akLines = [];
        foreach ($akBill['lines'] as $akLine) {
            $akLines[] = ['id' => (int)$akLine['id'], 'document_id' => (int)$akBill['id'], 'item_id' => (int)$akLine['item'],
                'price' => $akLine['price'], 'total' => $akLine['total']];
        }
        $akBills[] = ['id' => (int)$akBill['id'], 'type' => 'bill', 'document_number' => $akBill['number'],
            'status' => $akBill['status'], 'issued_at' => $akBill['issuedAt'], 'due_at' => $akBill['dueAt'],
            'amount' => $akBill['amount'], 'currency_code' => $akBill['currency'],
            'category_id' => (int)$akBill['category'], 'contact_id' => (int)$akBill['contact'],
            'items' => ['data' => $akLines]];
    }
    $akBundle['instances'][$akLabel] = ['collections' => [
        'accounts' => $akPage(array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'name' => $r['name'],
            'type' => $r['type'], 'currency_code' => $r['currency']], $akCompany['accounts'])),
        'categories' => $akPage(array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'name' => $r['name'],
            'type' => $r['type'], 'parent_id' => null], $akCompany['categories'])),
        'items' => $akPage(array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'name' => $r['name'],
            'category_id' => (int)$r['category'], 'sale_price' => $r['salePrice'],
            'purchase_price' => $r['purchasePrice']], $akCompany['items'])),
        'contacts' => $akPage(array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'name' => $r['name'],
            'type' => $r['type']], $akCompany['contacts'])),
        'transactions' => $akPage(array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'type' => $r['type'],
            'number' => $r['number'], 'paid_at' => $r['paidAt'], 'amount' => $r['amount'],
            'currency_code' => $r['currency'], 'account_id' => (int)$r['account'], 'category_id' => (int)$r['category'],
            'contact_id' => $r['contact'] === null ? null : (int)$r['contact'],
            'document_id' => $r['document'] === null ? null : (int)$r['document'],
            'parent_id' => null, 'split_id' => null], $akCompany['transactions'])),
        'bills' => $akPage($akBills),
        'invoices' => $akPage([]), 'taxes' => $akPage([]), 'transfers' => $akPage([]), 'reconciliations' => $akPage([]),
    ]];
    $akEvidence['money'][$akLabel] = array_fill_keys(['accounts', 'items', 'transactions', 'bills', 'bill_lines'],
        ['currency' => 'USD', 'scale' => 2]);
}
$akRepacker = new \OCA\LibreFinance\Import\Interchange\BundleRepacker($validator);
$akConverter = new \OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingRestBundleConverter($validator, $akRepacker);
$akConverted = $akConverter->convert($akBundle, $akEvidence);
$akInspect = $validator->inspect($akConverted['manifest'], $akConverted['chunks'], $akConverted['artifacts']);
check('converted two-company REST export is complete, namespaced and never authorized to apply',
    $akInspect['status'] === 'complete' && $akInspect['recordIndex'] === $akConverted['inspection']['recordIndex']
    && $akInspect['workspaceCount'] === 2 && $akInspect['observedRecords'] === 30
    && !$akInspect['applyAuthorized'] && !$akInspect['sourceAttested'] && $akInspect['mappingRequired']
    && isset($akInspect['recordIndex']['synthetic-alpha:1/settlements/3'], $akInspect['recordIndex']['synthetic-beta:1/settlements/3'])
    && !isset($akInspect['recordIndex']['synthetic-alpha:1/payments/3']));
$akRepacked = $akConverter->repartition($akConverted, 1);
$akAfter = $validator->inspect($akRepacked['manifest'], $akRepacked['chunks'], $akRepacked['artifacts'], null, $akInspect);
check('converted bundle repartitions losslessly with an identical identity/content index',
    count($akRepacked['chunks']) > count($akConverted['chunks']) && $akAfter['recordIndex'] === $akInspect['recordIndex']
    && $akAfter['unchanged'] === 30 && $akAfter['conflicts'] === 0);
$akNet = static function (array $converted, string $workspace): string {
    $sum = 0;
    foreach ($converted['chunks'] as $akBytes) {
        $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
        if ($akChunk['workspaceId'] !== $workspace || !in_array($akChunk['resource'], ['settlements', 'payments'], true)) continue;
        foreach ($akChunk['records'] as $akRecord) {
            // Only amounts in the declared scope (role, currency, scale) may feed the control.
            $akMoney = $akRecord['money'][0];
            if ($akMoney['role'] !== 'amount' || $akMoney['currency'] !== 'USD' || $akMoney['scale'] !== 2) {
                throw new RuntimeException('settlement money row outside the declared control scope');
            }
            $akType = $akRecord['fields']['observed']['type'] ?? null;
            if (!in_array($akType, ['income', 'expense'], true)) {
                throw new RuntimeException('settlement direction outside income/expense');
            }
            $sum += ($akType === 'income' ? 1 : -1) * (int)$akMoney['minor'];
        }
    }
    return (string)$sum;
};
$akPlan = [];
$akSource = ['cutoff' => '2026-12-02T23:23:01Z', 'scopes' => []];
$akDestination = $akSource;
foreach ($akFixture as $akLabel => $akCompany) {
    $akPlan[] = ['sourceWorkspaceId' => $akLabel, 'destinationWorkspaceId' => $akLabel, 'currency' => 'USD',
        'scale' => 2, 'requiredControls' => ['settlement_net']];
    $akSource['scopes'][] = ['workspaceId' => $akLabel, 'currency' => 'USD', 'scale' => 2,
        'controls' => [['name' => 'settlement_net', 'minor' => (string)$akCompany['controls']['netMinor']]]];
    $akDestination['scopes'][] = ['workspaceId' => $akLabel, 'currency' => 'USD', 'scale' => 2,
        'controls' => [['name' => 'settlement_net', 'minor' => $akNet($akConverted, $akLabel)]]];
}
$akCompared = (new \OCA\LibreFinance\Import\Interchange\ControlTotalComparator())
    ->compare('2026-12-02T23:23:01Z', $akPlan, $akSource, $akDestination);
check('hand-calculated per-company net settlement controls (9500 and 7231 USD) match only the declared control',
    $akCompared['status'] === 'matched' && $akCompared['diagnostics'] === []
    && $akNet($akConverted, 'synthetic-alpha:1') === '9500' && $akNet($akConverted, 'synthetic-beta:1') === '7231');
$akChanged = $akBundle;
$akChanged['instances']['synthetic-alpha:1']['collections']['transactions']['pages'][0]['data'][0]['amount'] = '123.46';
$akPinned = ['versions' => ['synthetic-alpha:1' => ['transactions' => ['1' => 'pinned']]]] + $akEvidence;
$akOld = $akConverter->convert($akBundle, $akPinned);
$akNew = $akConverter->convert($akChanged, $akPinned);
$akConflict = $validator->inspect($akNew['manifest'], $akNew['chunks'], $akNew['artifacts'], null, $akOld['inspection']);
check('modified source content changes the hash and is a conflict against the previous inventory',
    $akConflict['conflicts'] === 1 && $akConflict['unchanged'] === 29 && !$akConflict['applyAuthorized']);
$akMissing = $akBundle;
$akMissing['instances']['synthetic-alpha:1']['collections']['bills']['pages'][0]['data'] = [];
$akMissing['instances']['synthetic-alpha:1']['collections']['bills']['pages'][0]['total'] = 0;
reject('payment linked to a bill missing from a complete collection is never relinked', 'akaunting_missing_reference',
    fn() => $akConverter->convert($akMissing, $akEvidence));
$akPrecise = $akBundle;
$akPrecise['instances']['synthetic-beta:1']['collections']['transactions']['pages'][0]['data'][0]['amount'] = '87.655';
reject('excess fractional digits are rejected instead of rounded', 'akaunting_money_excess_precision',
    fn() => $akConverter->convert($akPrecise, $akEvidence));
return $checks;
