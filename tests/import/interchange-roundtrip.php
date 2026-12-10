<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Import\Roundtrip;

use DomainException;
use RuntimeException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\BundleRepacker;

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
$repacker = new BundleRepacker($validator);

function wire(mixed $v): string {
    return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
}
function check(string $message, bool $value): void {
    global $checks;
    if (!$value) throw new RuntimeException('FAILED: '.$message);
    ++$checks;
    echo 'PASS: ', $message, PHP_EOL;
}
function reject(string $message, string $code, callable $operation): void {
    try { $operation(); } catch (DomainException $e) {
        check($message,$e->getMessage()===$code);
        return;
    }
    throw new RuntimeException('Unexpected acceptance: '.$message);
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
$akConverter = new \OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingRestBundleConverter($validator, $repacker);
$akConverted = $akConverter->convert($akBundle, $akEvidence);
$akInspect = $validator->inspect($akConverted['manifest'], $akConverted['chunks'], $akConverted['artifacts']);
check('converted two-company REST export is complete, namespaced and never authorized to apply',
    $akInspect['status'] === 'complete' && $akInspect['recordIndex'] === $akConverted['inspection']['recordIndex']
    && $akInspect['workspaceCount'] === 2 && $akInspect['observedRecords'] === 30
    && !$akInspect['applyAuthorized'] && !$akInspect['sourceAttested'] && $akInspect['mappingRequired']
    && isset($akInspect['recordIndex']['synthetic-alpha:1/settlements/3'], $akInspect['recordIndex']['synthetic-beta:1/settlements/3'])
    && !isset($akInspect['recordIndex']['synthetic-alpha:1/payments/3']));
// Fixture-derived expectations: nothing below reads the converter's own index to decide what is right.
// Returns true when the record's money rows differ from the expected role map (order-independent, row count included).
$akMoneyMap = static function (array $record, array $expectedMap): bool {
    $rows = $record['money'] ?? [];
    $actualMap = [];
    foreach ($rows as $row) {
        $actualMap[$row['role']] = [$row['minor'], $row['currency'], $row['scale']];
    }
    ksort($actualMap);
    ksort($expectedMap);
    return $actualMap !== $expectedMap || count($rows) !== count($expectedMap);
};
$akContentWrong = static function (array $converted) use ($akFixture, $akMoneyMap): int {
    $wrong = 0;
    $expected = [];
    $byKey = [];
    foreach ($converted['chunks'] as $akBytes) {
        $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
        foreach ($akChunk['records'] as $akRecord) {
            $byKey[$akChunk['workspaceId'] . '/' . $akChunk['resource'] . '/' . $akRecord['id']] = $akRecord;
        }
    }
    foreach ($akFixture as $akLabel => $akCompany) {
        foreach (['contacts', 'accounts', 'categories', 'items'] as $akResource) {
            foreach ($akCompany[$akResource] as $akRow) {
                $expected[] = $akLabel . '/' . $akResource . '/' . $akRow['id'];
                $akObserved = $byKey[end($expected)]['fields']['observed'] ?? [];
                foreach (['name', 'type'] as $akField) {
                    if (isset($akRow[$akField]) && ($akObserved[$akField] ?? null) !== $akRow[$akField]) {
                        ++$wrong;
                    }
                }
                if ($akResource === 'items') {
                    // The item's category reference (target, role, type) comes from the fixture.
                    $akItemRefs = [];
                    foreach ($byKey[end($expected)]['references'] ?? [] as $akRef) {
                        $akItemRefs[] = $akRef['resource'] . '|' . $akRef['id'] . '|' . $akRef['role'] . '|' . $akRef['type'];
                    }
                    if ($akItemRefs !== ['categories|' . $akRow['category'] . '|category|reference']) {
                        ++$wrong;
                    }
                    // Sale and purchase prices are compared by role with minor, currency and scale.
                    $akPrices = [];
                    $akPriceRows = $byKey[end($expected)]['money'] ?? [];
                    foreach ($akPriceRows as $akMoneyRow) {
                        $akPrices[$akMoneyRow['role']] = [$akMoneyRow['minor'], $akMoneyRow['currency'], $akMoneyRow['scale']];
                    }
                    $akExpectedPrices = [];
                    foreach (['sale_price' => 'salePrice', 'purchase_price' => 'purchasePrice'] as $akRole => $akKey) {
                        [$akWhole, $akFraction] = explode('.', $akRow[$akKey]);
                        $akExpectedPrices[$akRole] = [(string)((int)$akWhole * 100 + (int)$akFraction), 'USD', 2];
                    }
                    // The whole role map must equal the expectation: no extra role and no duplicate role.
                    ksort($akPrices);
                    ksort($akExpectedPrices);
                    if ($akPrices !== $akExpectedPrices || count($akPriceRows) !== count($akExpectedPrices)) {
                        ++$wrong;
                    }
                } elseif ($akMoneyMap($byKey[end($expected)] ?? [], [])) {
                    // The fixture supplies no amount for other master data, so no money row may appear.
                    ++$wrong;
                }
            }
        }
        foreach ($akCompany['transactions'] as $akRow) {
            $expected[] = $akLabel . '/settlements/' . $akRow['id'];
            [$akWhole, $akFraction] = explode('.', $akRow['amount']);
            // The complete role map and row count must equal the fixture: no extra, missing or duplicate role.
            if ($akMoneyMap($byKey[end($expected)] ?? [], ['amount' => [(string)((int)$akWhole * 100 + (int)$akFraction), 'USD', 2]])) {
                ++$wrong;
            }
            // Relationship roles and types are derived from the fixture, independently of the converter's
            // target-identity cross-check: a target kept under a different role is a difference.
            $akExpectedRefs = [
                'accounts|' . $akRow['account'] . '|account|reference',
                'categories|' . $akRow['category'] . '|category|reference',
            ];
            if ($akRow['contact'] !== null) {
                $akExpectedRefs[] = 'contacts|' . $akRow['contact'] . '|contact|reference';
            }
            if ($akRow['document'] !== null) {
                $akExpectedRefs[] = 'bills|' . $akRow['document'] . '|bill|parent';
            }
            $akActualRefs = [];
            foreach ($byKey[end($expected)]['references'] ?? [] as $akRef) {
                $akActualRefs[] = $akRef['resource'] . '|' . $akRef['id'] . '|' . $akRef['role'] . '|' . $akRef['type'];
            }
            sort($akExpectedRefs);
            sort($akActualRefs);
            if ($akExpectedRefs !== $akActualRefs) {
                ++$wrong;
            }
        }
        foreach ($akCompany['bills'] as $akRow) {
            $expected[] = $akLabel . '/bills/' . $akRow['id'];
            [$akWhole, $akFraction] = explode('.', $akRow['amount']);
            // The bill's amount role must match minor units, currency and scale of the verified evidence.
            if ($akMoneyMap($byKey[end($expected)] ?? [], ['amount' => [(string)((int)$akWhole * 100 + (int)$akFraction), 'USD', 2]])) {
                ++$wrong;
            }
            // The source lifecycle status is preserved verbatim in fields.observed and must equal the fixture.
            if (($byKey[end($expected)]['fields']['observed']['status'] ?? null) !== $akRow['status']) {
                ++$wrong;
            }
            // A bill's category and contact references, with roles and types, come from the fixture.
            $akBillExpectedRefs = ['categories|' . $akRow['category'] . '|category|reference',
                'contacts|' . $akRow['contact'] . '|contact|reference'];
            $akBillActualRefs = [];
            foreach ($byKey[end($expected)]['references'] ?? [] as $akRef) {
                $akBillActualRefs[] = $akRef['resource'] . '|' . $akRef['id'] . '|' . $akRef['role'] . '|' . $akRef['type'];
            }
            sort($akBillExpectedRefs);
            sort($akBillActualRefs);
            if ($akBillExpectedRefs !== $akBillActualRefs) {
                ++$wrong;
            }
            foreach ($akRow['lines'] as $akLine) {
                $expected[] = $akLabel . '/bill_lines/' . $akLine['id'];
                // Each line's price and total must equal the fixture-derived minor units.
                $akLineExpected = [];
                foreach (['price', 'total'] as $akLineField) {
                    [$akWhole, $akFraction] = explode('.', $akLine[$akLineField]);
                    // minor, currency and scale must all match the verified evidence (USD, scale 2).
                    $akLineExpected[$akLineField] = [(string)((int)$akWhole * 100 + (int)$akFraction), 'USD', 2];
                }
                if ($akMoneyMap($byKey[end($expected)] ?? [], $akLineExpected)) {
                    ++$wrong;
                }
                // A line's relationships come from the fixture: parent bill and referenced item, with roles.
                $akLineExpectedRefs = ['bills|' . $akRow['id'] . '|bill|parent', 'items|' . $akLine['item'] . '|item|reference'];
                $akLineActualRefs = [];
                foreach ($byKey[end($expected)]['references'] ?? [] as $akRef) {
                    $akLineActualRefs[] = $akRef['resource'] . '|' . $akRef['id'] . '|' . $akRef['role'] . '|' . $akRef['type'];
                }
                sort($akLineExpectedRefs);
                sort($akLineActualRefs);
                if ($akLineExpectedRefs !== $akLineActualRefs) {
                    ++$wrong;
                }
            }
        }
    }
    $actual = array_keys($byKey);
    sort($actual);
    sort($expected);
    return $wrong + ($actual === $expected ? 0 : 1);
};
$akSwapped = $akBundle;
$akSwapped['instances']['synthetic-beta:1']['collections']['contacts']['pages'][0]['data'][0]['name']
    = $akFixture['synthetic-alpha:1']['contacts'][0]['name'];
$akSwappedConverted = $akConverter->convert($akSwapped, $akEvidence);
check('converted content equals fixture-derived expectations and a swapped contact name is detected',
    $akContentWrong($akConverted) === 0 && $akContentWrong($akSwappedConverted) > 0);
// Negative control: only a reference role changes (beta settlement 3 category -> contact); target, money and
// every other field stay identical, yet the fixture-derived role check detects it.
$akRoleChanged = $akConverted;
$akRoleTouched = 0;
foreach ($akRoleChanged['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-beta:1' || $akChunk['resource'] !== 'settlements') {
        continue;
    }
    foreach ($akChunk['records'] as $akIndex => $akRecord) {
        if ((string)$akRecord['id'] !== '3') {
            continue;
        }
        foreach ($akRecord['references'] as $akRefIndex => $akRef) {
            if ($akRef['role'] === 'category') {
                $akChunk['records'][$akIndex]['references'][$akRefIndex]['role'] = 'contact';
                ++$akRoleTouched;
            }
        }
    }
    $akRoleChanged['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('a role-only change of a settlement reference is detected against fixture-derived roles',
    $akRoleTouched === 1 && $akContentWrong($akConverted) === 0 && $akContentWrong($akRoleChanged) > 0);
// Negative control: only the category role of an alpha item changes (category -> item); target stays.
$akItemRole = $akConverted;
$akItemRoleTouched = 0;
foreach ($akItemRole['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-alpha:1' || $akChunk['resource'] !== 'items') {
        continue;
    }
    foreach ($akChunk['records'] as $akIndex => $akRecord) {
        foreach ($akRecord['references'] as $akRefIndex => $akRef) {
            if ($akRef['role'] === 'category' && $akItemRoleTouched === 0) {
                $akChunk['records'][$akIndex]['references'][$akRefIndex]['role'] = 'item';
                ++$akItemRoleTouched;
            }
        }
    }
    $akItemRole['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('a role-only change of an item category reference is detected against fixture-derived roles',
    $akItemRoleTouched === 1 && $akContentWrong($akConverted) === 0 && $akContentWrong($akItemRole) > 0);
// Negative control: only the contact role of a beta bill changes (contact -> category); targets stay.
$akBillRole = $akConverted;
$akBillRoleTouched = 0;
foreach ($akBillRole['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-beta:1' || $akChunk['resource'] !== 'bills') {
        continue;
    }
    foreach ($akChunk['records'] as $akIndex => $akRecord) {
        foreach ($akRecord['references'] as $akRefIndex => $akRef) {
            if ($akRef['role'] === 'contact' && $akBillRoleTouched === 0) {
                $akChunk['records'][$akIndex]['references'][$akRefIndex]['role'] = 'category';
                ++$akBillRoleTouched;
            }
        }
    }
    $akBillRole['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('a role-only change of a bill contact reference is detected against fixture-derived roles',
    $akBillRoleTouched === 1 && $akContentWrong($akConverted) === 0 && $akContentWrong($akBillRole) > 0);
// Negative control: only one bill's status changes; amount, references and keys stay identical.
$akBillStatus = $akConverted;
$akBillStatusTouched = 0;
foreach ($akBillStatus['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-beta:1' || $akChunk['resource'] !== 'bills') {
        continue;
    }
    foreach ($akChunk['records'] as $akIndex => $akRecord) {
        if ($akBillStatusTouched === 0 && isset($akRecord['fields']['observed']['status'])) {
            $akChunk['records'][$akIndex]['fields']['observed']['status'] = 'paid';
            ++$akBillStatusTouched;
        }
    }
    $akBillStatus['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('a status-only change of one bill is detected against the fixture status',
    $akBillStatusTouched === 1 && $akContentWrong($akConverted) === 0 && $akContentWrong($akBillStatus) > 0);
// Negative control: only the parent role of beta bill line 1 changes (bill -> item); targets and money stay.
$akLineRole = $akConverted;
$akLineRoleTouched = 0;
foreach ($akLineRole['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-beta:1' || $akChunk['resource'] !== 'bill_lines') {
        continue;
    }
    foreach ($akChunk['records'] as $akIndex => $akRecord) {
        if ((string)$akRecord['id'] !== '1') {
            continue;
        }
        foreach ($akRecord['references'] as $akRefIndex => $akRef) {
            if ($akRef['role'] === 'bill') {
                $akChunk['records'][$akIndex]['references'][$akRefIndex]['role'] = 'item';
                ++$akLineRoleTouched;
            }
        }
    }
    $akLineRole['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('a role-only change of a bill-line parent reference is detected against fixture-derived roles',
    $akLineRoleTouched === 1 && $akContentWrong($akConverted) === 0 && $akContentWrong($akLineRole) > 0);
// Negative control: one changed bill-line amount (beta price 450 -> 451 minor units) is detected.
$akLineChanged = $akConverted;
foreach ($akLineChanged['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-beta:1' || $akChunk['resource'] !== 'bill_lines') {
        continue;
    }
    foreach ($akChunk['records'] as $akIndex => $akRecord) {
        foreach ($akRecord['money'] as $akMoneyIndex => $akMoneyRow) {
            if ($akMoneyRow['role'] === 'price') {
                $akChunk['records'][$akIndex]['money'][$akMoneyIndex]['minor'] = '451';
            }
        }
    }
    $akLineChanged['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('a changed bill-line amount is detected against the fixture-derived minor units',
    $akContentWrong($akConverted) === 0 && $akContentWrong($akLineChanged) > 0);
// Negative control: changing only the scale of a bill amount (2 -> 3, same minor) is detected.
$akBillScale = $akConverted;
foreach ($akBillScale['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-beta:1' || $akChunk['resource'] !== 'bills') {
        continue;
    }
    foreach ($akChunk['records'] as $akIndex => $akRecord) {
        foreach ($akRecord['money'] as $akMoneyIndex => $akMoneyRow) {
            if ($akMoneyRow['role'] === 'amount') {
                $akChunk['records'][$akIndex]['money'][$akMoneyIndex]['scale'] = 3;
            }
        }
    }
    $akBillScale['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('a scale-only change of a bill amount is detected against the verified evidence',
    $akContentWrong($akConverted) === 0 && $akContentWrong($akBillScale) > 0);
// Negative control: an unexpected extra money role on bills, bill lines and settlements is detected.
foreach (['bills', 'bill_lines', 'settlements'] as $akExtraResource) {
    $akExtraRole = $akConverted;
    foreach ($akExtraRole['chunks'] as $akName => $akBytes) {
        $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
        if ($akChunk['workspaceId'] !== 'synthetic-beta:1' || $akChunk['resource'] !== $akExtraResource) {
            continue;
        }
        foreach ($akChunk['records'] as $akIndex => $akRecord) {
            $akChunk['records'][$akIndex]['money'][] = ['role' => 'fee', 'minor' => '1', 'currency' => 'USD', 'scale' => 2];
        }
        $akExtraRole['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
    }
    check('an unexpected extra money role on ' . $akExtraResource . ' is detected without changing expected rows',
        $akContentWrong($akConverted) === 0 && $akContentWrong($akExtraRole) > 0);
}
// Negative control: an invented opening balance on an alpha account (no other field changed) is detected.
$akBalance = $akConverted;
foreach ($akBalance['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-alpha:1' || $akChunk['resource'] !== 'accounts') {
        continue;
    }
    $akChunk['records'][0]['money'][] = ['role' => 'opening_balance', 'minor' => '100', 'currency' => 'USD', 'scale' => 2];
    $akBalance['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('an unexpected money row on a master-data record without fixture amounts is detected',
    $akContentWrong($akConverted) === 0 && $akContentWrong($akBalance) > 0);
// Negative control: swapping an item's sale and purchase prices (same keys) is detected.
$akPriceSwapped = $akConverted;
foreach ($akPriceSwapped['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-alpha:1' || $akChunk['resource'] !== 'items') {
        continue;
    }
    foreach ($akChunk['records'] as $akIndex => $akRecord) {
        foreach ($akRecord['money'] as $akMoneyIndex => $akMoneyRow) {
            $akChunk['records'][$akIndex]['money'][$akMoneyIndex]['role']
                = $akMoneyRow['role'] === 'sale_price' ? 'purchase_price' : 'sale_price';
        }
    }
    $akPriceSwapped['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
$akExtraRow = $akConverted;
foreach ($akExtraRow['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-alpha:1' || $akChunk['resource'] !== 'items') {
        continue;
    }
    $akChunk['records'][0]['money'][] = ['role' => 'amount', 'minor' => '100', 'currency' => 'USD', 'scale' => 2];
    $akExtraRow['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('an unexpected extra item money row is detected against the fixture',
    $akContentWrong($akConverted) === 0 && $akContentWrong($akExtraRow) > 0);
check('swapped item sale and purchase prices are detected against the fixture',
    $akContentWrong($akConverted) === 0 && $akContentWrong($akPriceSwapped) > 0);
// Negative control: changing only the scale of a bill-line amount (2 -> 3, same minor) is detected.
$akScaleChanged = $akConverted;
foreach ($akScaleChanged['chunks'] as $akName => $akBytes) {
    $akChunk = json_decode($akBytes, true, 32, JSON_THROW_ON_ERROR);
    if ($akChunk['workspaceId'] !== 'synthetic-beta:1' || $akChunk['resource'] !== 'bill_lines') {
        continue;
    }
    foreach ($akChunk['records'] as $akIndex => $akRecord) {
        foreach ($akRecord['money'] as $akMoneyIndex => $akMoneyRow) {
            if ($akMoneyRow['role'] === 'price') {
                $akChunk['records'][$akIndex]['money'][$akMoneyIndex]['scale'] = 3;
            }
        }
    }
    $akScaleChanged['chunks'][$akName] = json_encode($akChunk, JSON_THROW_ON_ERROR);
}
check('a scale-only change of a bill-line amount is detected against the verified evidence',
    $akContentWrong($akConverted) === 0 && $akContentWrong($akScaleChanged) > 0);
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
