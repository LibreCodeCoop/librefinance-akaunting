<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Source;

use InvalidArgumentException;
use OCA\LibreFinanceAkaunting\Import\Source\AkauntingRestExportSource;
use OCA\LibreFinance\Import\Source\DiscoveryInventory;
use PHPUnit\Framework\TestCase;

final class AkauntingRestExportSourceTest extends TestCase {
    private const ALPHA = 'synthetic-alpha:1';
    private const BETA = 'synthetic-beta:1';

    /** @param list<array<string,mixed>> $data */
    private static function single(array $data): array {
        return ['pages' => [['cursor' => null, 'next' => null, 'total' => count($data), 'data' => $data]]];
    }

    private static function instance(): array {
        $empty = self::single([]);
        return ['collections' => [
            'accounts' => self::single([['id' => 1, 'company_id' => 1]]),
            'categories' => self::single([['id' => 1, 'company_id' => 1, 'parent_id' => null],
                ['id' => 2, 'company_id' => 1, 'parent_id' => 1]]),
            'items' => self::single([['id' => 1, 'company_id' => 1, 'category_id' => 2]]),
            'contacts' => self::single([['id' => 1, 'type' => 'customer'], ['id' => 2, 'type' => 'vendor']]),
            'transactions' => self::single([
                ['id' => 1, 'type' => 'income', 'account_id' => 1, 'category_id' => 1, 'contact_id' => null,
                    'document_id' => null, 'parent_id' => null, 'split_id' => null],
                ['id' => 2, 'type' => 'expense', 'account_id' => 1, 'category_id' => 1, 'contact_id' => 2,
                    'document_id' => 1, 'parent_id' => null, 'split_id' => null],
            ]),
            'bills' => self::single([['id' => 1, 'type' => 'bill', 'category_id' => 1, 'contact_id' => 2,
                'items' => ['data' => [['id' => 1, 'document_id' => 1, 'item_id' => 1]]]]]),
            'invoices' => $empty, 'taxes' => $empty, 'transfers' => $empty, 'reconciliations' => $empty,
        ]];
    }

    private static function bundle(): array {
        return ['profile' => 'akaunting-3.3.2-public-rest-json', 'sourceVersion' => '3.3.2',
            'cutoff' => '2026-12-02T23:23:01Z', 'snapshotId' => 'synthetic-snapshot',
            'unavailable' => ['extension.example'],
            'instances' => [self::ALPHA => self::instance(), self::BETA => self::instance()]];
    }

    private static function manifest(array $bundle, int $size = 2): array {
        return (new DiscoveryInventory($size))->collect(new AkauntingRestExportSource($bundle));
    }

    private static function res(array $manifest, string $workspace, string $resource): array {
        return array_column($manifest['inventory'], 'resources', 'workspaceId')[$workspace][$resource];
    }

    public function testNamespacedIdentityAndCompleteCollections(): void {
        $manifest = self::manifest(self::bundle());
        $this->assertSame(2, $manifest['workspaces']['count']);
        $this->assertFalse($manifest['complete']);
        foreach ([self::ALPHA, self::BETA] as $workspace) {
            $this->assertSame(2, self::res($manifest, $workspace, 'transactions')['count']);
            $this->assertSame(1, self::res($manifest, $workspace, 'bill_lines')['count']);
            $this->assertSame('empty', self::res($manifest, $workspace, 'invoices')['status']);
            $this->assertSame(0, self::res($manifest, $workspace, 'transactions')['unresolvedReferences']);
            $this->assertSame(0, self::res($manifest, $workspace, 'bill_lines')['unresolvedReferences']);
        }
        $source = new AkauntingRestExportSource(self::bundle());
        $page = $source->records('synthetic-snapshot', self::ALPHA, 'bill_lines', null, 10);
        $this->assertSame([['id' => self::ALPHA . ':bill_lines:1', 'references' => [
            ['resource' => 'bills', 'id' => self::ALPHA . ':bills:1'],
            ['resource' => 'items', 'id' => self::ALPHA . ':items:1'],
        ]]], $page->records);
        $this->assertNull($page->nextCursor);
    }

    public function testOptionalAndUnverifiedResourcesAreNeverEmpty(): void {
        $source = new AkauntingRestExportSource(self::bundle());
        $meta = $source->describe();
        $this->assertSame('akaunting', $meta['sourceSystem']);
        $this->assertSame('3.3.2', $meta['sourceVersion']);
        foreach (['reports', 'attachments', 'fiscal_artifacts', 'extension.example'] as $resource) {
            $this->assertSame('missing_capability', $meta['resources'][$resource]);
        }
        $this->assertSame('excluded', $meta['resources']['payments']);
        $manifest = self::manifest(self::bundle());
        $this->assertTrue(self::res($manifest, self::ALPHA, 'extension.example')['mappingRequired']);
        $this->assertNull(self::res($manifest, self::ALPHA, 'reports')['count']);
        $this->assertSame('missing_capability',
            $source->records('synthetic-snapshot', self::ALPHA, 'reports', null, 10)->status);
    }

    public function testContinuedPagesAreIndependentOfPageBoundaries(): void {
        $bundle = self::bundle();
        $rows = $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'];
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'] = [
            ['cursor' => null, 'next' => 'p2', 'total' => 2, 'data' => [$rows[0]]],
            ['cursor' => 'p2', 'next' => null, 'total' => 2, 'data' => [$rows[1]]],
        ];
        $split = self::manifest($bundle, 1);
        $this->assertSame(self::manifest(self::bundle(), 250)['inventory'], $split['inventory']);
        $this->assertSame('complete', self::res($split, self::ALPHA, 'transactions')['status']);
    }

    public function testMissingCollectionAndPagesAreNeverVerifiedEmpty(): void {
        $bundle = self::bundle();
        unset($bundle['instances'][self::ALPHA]['collections']['contacts']);
        $result = self::res(self::manifest($bundle), self::ALPHA, 'contacts');
        $this->assertSame('unavailable', $result['status']);
        $this->assertNull($result['count']);
        $this->assertSame('complete', self::res(self::manifest($bundle), self::BETA, 'contacts')['status']);

        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'] = [
            ['cursor' => null, 'next' => 'missing', 'total' => 1, 'data' => [['id' => 1]]]];
        $this->assertSame('truncated', self::res(self::manifest($bundle), self::ALPHA, 'accounts')['status']);

        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'][0]['cursor'] = 'p2';
        $this->assertSame('truncated', self::res(self::manifest($bundle), self::ALPHA, 'accounts')['status']);

        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'] = [
            ['cursor' => null, 'next' => 'a', 'data' => [['id' => 1]]],
            ['cursor' => 'a', 'next' => 'a', 'data' => [['id' => 2]]]];
        $this->assertSame('truncated', self::res(self::manifest($bundle), self::ALPHA, 'accounts')['status']);

        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'][] =
            ['cursor' => 'orphan', 'next' => null, 'data' => [['id' => 9]]];
        $this->assertSame('invalid_response', self::res(self::manifest($bundle), self::ALPHA, 'accounts')['status']);

        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'][0]['total'] = 3;
        $this->assertSame('truncated', self::res(self::manifest($bundle), self::ALPHA, 'accounts')['status']);
    }

    public function testDuplicateAndMalformedRowsAreInvalid(): void {
        $cases = [
            'duplicate' => [['id' => 1], ['id' => '1']],
            'float id' => [['id' => 1.5]],
            'zero id' => [['id' => 0]],
            'non numeric id' => [['id' => 'abc']],
            'missing id' => [['name' => 'x']],
            'foreign company row' => [['id' => 1, 'company_id' => 2]],
            'not an object' => ['text'],
        ];
        foreach ($cases as $name => $rows) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'] =
                [['cursor' => null, 'next' => null, 'data' => $rows]];
            $this->assertSame('invalid_response',
                self::res(self::manifest($bundle), self::ALPHA, 'accounts')['status'], $name);
        }
        $bundle = self::bundle();
        unset($bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['account_id']);
        $this->assertSame('invalid_response',
            self::res(self::manifest($bundle), self::ALPHA, 'transactions')['status']);
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['items']['data'][0]['document_id'] = 2;
        $this->assertSame('invalid_response', self::res(self::manifest($bundle), self::ALPHA, 'bills')['status']);
        $this->assertSame('invalid_response', self::res(self::manifest($bundle), self::ALPHA, 'bill_lines')['status']);
    }

    public function testUnresolvedAndCrossInstanceReferencesAreNotVerified(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::BETA]['collections']['contacts'] = self::single([
            ['id' => 1, 'type' => 'customer'], ['id' => 2, 'type' => 'vendor'], ['id' => 5, 'type' => 'vendor']]);
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['contact_id'] = 5;
        $manifest = self::manifest($bundle);
        $this->assertSame(1, self::res($manifest, self::ALPHA, 'transactions')['unresolvedReferences']);
        $this->assertSame(0, self::res($manifest, self::BETA, 'transactions')['unresolvedReferences']);
        $this->assertFalse($manifest['complete']);

        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['items']['pages'][0]['data'][0]['category_id'] = 99;
        $this->assertSame(1, self::res(self::manifest($bundle), self::ALPHA, 'items')['unresolvedReferences']);
    }

    private static function salesBundle(): array {
        $bundle = self::bundle();
        $invoice = static fn(int $id, int $line): array => ['id' => $id, 'company_id' => 1, 'type' => 'invoice',
            'category_id' => 1, 'contact_id' => 1,
            'items' => ['data' => [['id' => $line, 'document_id' => $id, 'item_id' => 1]]]];
        $bundle['instances'][self::ALPHA]['collections']['invoices'] = ['pages' => [
            ['cursor' => null, 'next' => 'p2', 'total' => 2, 'data' => [$invoice(1, 10)]],
            ['cursor' => 'p2', 'next' => null, 'total' => 2, 'data' => [$invoice(2, 20)]],
        ]];
        return $bundle;
    }

    public function testLegacyInvoiceLinesUnavailableDeclarationIsTolerated(): void {
        // Empty invoices: the lines take the parent's (verified empty) status; the declaration does not change it.
        $bundle = self::bundle();
        $bundle['unavailable'][] = 'invoice_lines';
        $source = new AkauntingRestExportSource($bundle);
        $this->assertSame('supported', $source->describe()['resources']['invoice_lines']);
        $manifest = self::manifest($bundle);
        $this->assertSame('empty', self::res($manifest, self::ALPHA, 'invoice_lines')['status']);

        // Ok parent is not downgraded by the declaration.
        $sales = self::salesBundle();
        $sales['unavailable'][] = 'invoice_lines';
        $this->assertSame(2, self::res(self::manifest($sales), self::ALPHA, 'invoice_lines')['count']);

        // Missing parent: lines stay unavailable, never empty.
        $missing = self::bundle();
        $missing['unavailable'][] = 'invoice_lines';
        unset($missing['instances'][self::ALPHA]['collections']['invoices']);
        $this->assertSame('unavailable', self::res(self::manifest($missing), self::ALPHA, 'invoice_lines')['status']);

        // Non-derived supported names are still rejected.
        $bad = self::bundle();
        $bad['unavailable'] = ['accounts'];
        $this->expectException(InvalidArgumentException::class);
        new AkauntingRestExportSource($bad);
    }

    public function testVerifiedSalesInvoiceLayoutIsPaginatedAndQualified(): void {
        $manifest = self::manifest(self::salesBundle(), 1);
        $this->assertSame('complete', self::res($manifest, self::ALPHA, 'invoices')['status']);
        $this->assertSame(2, self::res($manifest, self::ALPHA, 'invoices')['count']);
        $this->assertSame(2, self::res($manifest, self::ALPHA, 'invoice_lines')['count']);
        $this->assertSame(0, self::res($manifest, self::ALPHA, 'invoice_lines')['unresolvedReferences']);
        // Other workspaces keep the legacy empty result; lines are derived, never defaulted.
        $this->assertSame('empty', self::res($manifest, self::BETA, 'invoices')['status']);
        $source = new AkauntingRestExportSource(self::salesBundle());
        $this->assertTrue($source->describe()['features']['invoice_layout_verified']);
        $page = $source->records('synthetic-snapshot', self::ALPHA, 'invoice_lines', null, 10);
        $this->assertSame(self::ALPHA . ':invoice_lines:10', $page->records[0]['id']);
        $this->assertSame(['resource' => 'invoices', 'id' => self::ALPHA . ':invoices:1'], $page->records[0]['references'][0]);
        $this->assertSame(['resource' => 'contacts', 'id' => self::ALPHA . ':contacts:1'],
            $source->records('synthetic-snapshot', self::ALPHA, 'invoices', null, 10)->records[0]['references'][1]);
    }

    public function testSalesInvoicePartialDuplicateAndConflictingPagesAreNeverEmpty(): void {
        $partial = self::salesBundle();
        $partial['instances'][self::ALPHA]['collections']['invoices']['pages'][1]['cursor'] = 'orphan';
        $manifest = self::manifest($partial);
        $this->assertSame('truncated', self::res($manifest, self::ALPHA, 'invoices')['status']);
        $this->assertSame('truncated', self::res($manifest, self::ALPHA, 'invoice_lines')['status']);

        $duplicate = self::salesBundle();
        $duplicate['instances'][self::ALPHA]['collections']['invoices']['pages'][1]['data'][0]['id'] = 1;
        $this->assertSame('invalid_response', self::res(self::manifest($duplicate), self::ALPHA, 'invoices')['status']);

        $lines = self::salesBundle();
        $lines['instances'][self::ALPHA]['collections']['invoices']['pages'][1]['data'][0]['items']['data'][0]['id'] = 10;
        $this->assertSame('invalid_response', self::res(self::manifest($lines), self::ALPHA, 'invoice_lines')['status']);

        $total = self::salesBundle();
        $total['instances'][self::ALPHA]['collections']['invoices']['pages'][1]['total'] = 3;
        $this->assertSame('invalid_response', self::res(self::manifest($total), self::ALPHA, 'invoices')['status']);

        $missing = self::salesBundle();
        unset($missing['instances'][self::ALPHA]['collections']['invoices']['pages'][0]['data'][0]['contact_id']);
        $this->assertSame('invalid_response', self::res(self::manifest($missing), self::ALPHA, 'invoices')['status']);

        $absent = self::bundle();
        unset($absent['instances'][self::ALPHA]['collections']['invoices']);
        $manifest = self::manifest($absent);
        $this->assertSame('unavailable', self::res($manifest, self::ALPHA, 'invoices')['status']);
        $this->assertSame('unavailable', self::res($manifest, self::ALPHA, 'invoice_lines')['status']);

        $wrongType = self::salesBundle();
        $wrongType['instances'][self::ALPHA]['collections']['invoices']['pages'][0]['data'][0]['type'] = 'bill';
        $this->assertSame('unsupported', self::res(self::manifest($wrongType), self::ALPHA, 'invoices')['status']);

        $direct = self::salesBundle();
        $direct['instances'][self::ALPHA]['collections']['invoice_lines'] = self::single([]);
        $this->expectException(InvalidArgumentException::class);
        new AkauntingRestExportSource($direct);
    }

    public function testUnsupportedFeaturesAreNotInterpreted(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['invoices']['pages'][0]['data'][] = ['id' => 1];
        $this->assertSame('unsupported', self::res(self::manifest($bundle), self::ALPHA, 'invoices')['status']);
        $this->assertSame('empty', self::res(self::manifest($bundle), self::BETA, 'invoices')['status']);

        foreach ([['type', 'income-transfer'], ['parent_id', 1], ['split_id', 1]] as [$field, $value]) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0][$field] = $value;
            $this->assertSame('unsupported',
                self::res(self::manifest($bundle), self::ALPHA, 'transactions')['status'], $field);
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['type'] = 'employee';
        $this->assertSame('unsupported', self::res(self::manifest($bundle), self::ALPHA, 'contacts')['status']);
    }

    public function testBundleAndSnapshotBinding(): void {
        $source = new AkauntingRestExportSource(self::bundle());
        $this->assertSame('synthetic-snapshot', $source->workspaces('other', null, 10)->snapshotId);
        $this->assertSame([], $source->workspaces('other', null, 10)->records);
        $this->assertSame('synthetic-snapshot',
            $source->records('other', self::ALPHA, 'accounts', null, 10)->snapshotId);
        $this->assertSame('unavailable',
            $source->records('synthetic-snapshot', 'unknown:1', 'accounts', null, 10)->status);
        $this->assertSame('invalid_response',
            $source->records('synthetic-snapshot', self::ALPHA, 'accounts', null, 251)->status);
        $this->assertSame('invalid_response',
            $source->records('synthetic-snapshot', self::ALPHA, 'accounts', 'x', 10)->status);
        $first = $source->workspaces('synthetic-snapshot', null, 1);
        $this->assertSame('1', $first->nextCursor);
        $this->assertNull($source->workspaces('synthetic-snapshot', '1', 1)->nextCursor);
    }

    public function testInvalidProfileAndBoundsAreRejected(): void {
        $mutations = [
            'profile' => static fn(array $b): array => ['profile' => 'akaunting-3.3.1-public-rest-json'] + $b,
            'version' => static fn(array $b): array => ['sourceVersion' => '3.3.3'] + $b,
            'cutoff' => static fn(array $b): array => ['cutoff' => '2026-02-30T00:00:00Z'] + $b,
            'snapshot' => static fn(array $b): array => ['snapshotId' => ''] + $b,
            'extra key' => static fn(array $b): array => $b + ['url' => 'https://example.invalid'],
            'no instances' => static fn(array $b): array => ['instances' => []] + $b,
            'bad label' => static fn(array $b): array => ['instances' => ['bare' => self::instance()]] + $b,
            'unknown collection' => static function (array $b): array {
                $b['instances'][self::ALPHA]['collections']['journal'] = self::single([]);
                return $b;
            },
            'derived collection' => static function (array $b): array {
                $b['instances'][self::ALPHA]['collections']['bill_lines'] = self::single([]);
                return $b;
            },
            'catalog resource declared unavailable' => static fn(array $b): array => ['unavailable' => ['invoices']] + $b,
        ];
        foreach ($mutations as $name => $mutate) {
            try {
                new AkauntingRestExportSource($mutate(self::bundle()));
                $this->fail('Accepted: ' . $name);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRowBudgetAndPageRowBounds(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'] = [
            ['cursor' => null, 'next' => null, 'data' => array_map(
                static fn(int $i): array => ['id' => $i], range(1, 251))]];
        $this->assertSame('invalid_response', self::res(self::manifest($bundle), self::ALPHA, 'accounts')['status']);

        $pages = [];
        for ($p = 0; $p < 81; ++$p) {
            $pages[] = ['cursor' => $p === 0 ? null : 'p' . $p, 'next' => $p < 80 ? 'p' . ($p + 1) : null,
                'data' => array_map(static fn(int $i): array => ['id' => $p * 250 + $i],
                    range(1, $p < 80 ? 250 : 1))];
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'] = $pages;
        $this->expectException(InvalidArgumentException::class);
        new AkauntingRestExportSource($bundle);
    }

    public function testJsonInputIsBoundedAndStrict(): void {
        $source = AkauntingRestExportSource::fromJson(json_encode(self::bundle(), JSON_THROW_ON_ERROR));
        $this->assertSame('3.3.2', $source->describe()['sourceVersion']);
        foreach (['', '{', 'null', '[]', '"text"', str_repeat(' ', AkauntingRestExportSource::MAX_JSON_BYTES + 1)] as $json) {
            try {
                AkauntingRestExportSource::fromJson($json);
                $this->fail('Accepted malformed JSON');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $float = json_encode(self::bundle(), JSON_THROW_ON_ERROR);
        $float = str_replace('"accounts":{"pages":[{"cursor":null,"next":null,"total":1,"data":[{"id":1',
            '"accounts":{"pages":[{"cursor":null,"next":null,"total":1,"data":[{"id":1.0', $float);
        $result = self::res((new DiscoveryInventory(2))->collect(AkauntingRestExportSource::fromJson($float)),
            self::ALPHA, 'accounts');
        $this->assertSame('invalid_response', $result['status']);
    }

    public function testJsonObjectCannotStandInForEmptyList(): void {
        $json = json_encode(self::bundle(), JSON_THROW_ON_ERROR);
        $needle = '"accounts":{"pages":[{"cursor":null,"next":null,"total":1,"data":[{"id":1,"company_id":1}]}]}';
        $this->assertStringContainsString($needle, $json);
        $emptyList = str_replace($needle, '"accounts":{"pages":[{"cursor":null,"next":null,"total":0,"data":[]}]}', $json);
        $emptyObject = str_replace($needle, '"accounts":{"pages":[{"cursor":null,"next":null,"total":0,"data":{}}]}', $json);
        $manifest = (new DiscoveryInventory(2))->collect(AkauntingRestExportSource::fromJson($emptyList));
        $this->assertSame('empty', self::res($manifest, self::ALPHA, 'accounts')['status']);
        $this->expectException(InvalidArgumentException::class);
        AkauntingRestExportSource::fromJson($emptyObject);
    }

    public function testUnknownRowMembersNamedLikeListFieldsArePreserved(): void {
        $json = json_encode(self::bundle(), JSON_THROW_ON_ERROR);
        $needle = '"accounts":{"pages":[{"cursor":null,"next":null,"total":1,"data":[{"id":1,"company_id":1}]}]}';
        $this->assertStringContainsString($needle, $json);
        $withMetadata = str_replace($needle, '"accounts":{"pages":[{"cursor":null,"next":null,"total":1,'
            . '"data":[{"id":1,"company_id":1,"metadata":{"data":{"code":"x"},"pages":{},"unavailable":{}}}]}]}', $json);
        $manifest = (new DiscoveryInventory(2))->collect(AkauntingRestExportSource::fromJson($withMetadata));
        $this->assertSame('complete', self::res($manifest, self::ALPHA, 'accounts')['status']);
        // Control: the page-level data object is still rejected.
        $this->expectException(InvalidArgumentException::class);
        AkauntingRestExportSource::fromJson(str_replace($needle,
            '"accounts":{"pages":[{"cursor":null,"next":null,"total":0,"data":{"id":1}}]}', $json));
    }

    public function testRepeatedJsonMembersAreRejectedBeforeDecoding(): void {
        $json = json_encode(self::bundle(), JSON_THROW_ON_ERROR);
        $needle = '"accounts":{"pages":[{"cursor":null,"next":null,"total":1,"data":[{"id":1,"company_id":1}]}]}';
        $this->assertStringContainsString($needle, $json);
        // Control: unique member names are accepted.
        $manifest = (new DiscoveryInventory(2))->collect(AkauntingRestExportSource::fromJson($json));
        $this->assertSame('complete', self::res($manifest, self::ALPHA, 'accounts')['status']);
        $repeated = [
            // Repeated data member in a reachable collection page: PHP would keep only the last.
            '"accounts":{"pages":[{"cursor":null,"next":null,"total":1,"data":[{"id":1,"company_id":1}],"data":[]}]}',
            // Escaped equivalent of the same member name.
            '"accounts":{"pages":[{"cursor":null,"next":null,"total":1,"data":[{"id":1,"company_id":1}],"\\u0064ata":[]}]}',
            // Repeated member inside a row.
            '"accounts":{"pages":[{"cursor":null,"next":null,"total":1,"data":[{"id":1,"id":2,"company_id":1}]}]}',
        ];
        foreach ($repeated as $replacement) {
            try {
                AkauntingRestExportSource::fromJson(str_replace($needle, $replacement, $json));
                $this->fail('Accepted repeated JSON member');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // Same name in different objects is not a repeat.
        $same = str_replace($needle, '"accounts":{"pages":[{"cursor":null,"next":null,"total":1,'
            . '"data":[{"id":1,"company_id":1,"metadata":{"id":1}}]}]}', $json);
        $this->assertSame('complete', self::res(
            (new DiscoveryInventory(2))->collect(AkauntingRestExportSource::fromJson($same)), self::ALPHA, 'accounts')['status']);
    }

    public function testCutoffWithControlByteIsRejectedAsInvalidInput(): void {
        $bundle = self::bundle();
        $bundle['cutoff'] = "2026-12-02T23:23:01\0";
        $this->expectException(InvalidArgumentException::class);
        new AkauntingRestExportSource($bundle);
    }

    public function testTransactionLinkRules(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['document_id'] = 9;
        $this->assertSame('unsupported',
            self::res(self::manifest($bundle), self::ALPHA, 'transactions')['status']);
        // Controls: standalone income and the linked bill payment remain valid.
        $this->assertSame('complete', self::res(self::manifest(self::bundle()), self::ALPHA, 'transactions')['status']);
        foreach (['account_id', 'category_id'] as $field) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0][$field] = null;
            $this->assertSame('invalid_response',
                self::res(self::manifest($bundle), self::ALPHA, 'transactions')['status'], $field);
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][1]['contact_id'] = null;
        $this->assertSame('complete', self::res(self::manifest($bundle), self::ALPHA, 'transactions')['status']);
    }

    public function testNativeDocumentItemsEnvelope(): void {
        $json = json_encode(self::bundle(), JSON_THROW_ON_ERROR);
        $native = '"items":{"data":[{"id":1,"document_id":1,"item_id":1}]}';
        $this->assertStringContainsString($native, $json);
        $manifest = (new DiscoveryInventory(2))->collect(AkauntingRestExportSource::fromJson($json));
        $this->assertSame('complete', self::res($manifest, self::ALPHA, 'bills')['status']);
        $this->assertSame(1, self::res($manifest, self::ALPHA, 'bill_lines')['count']);

        // Flat list (not the native envelope) is not accepted for decoded-array input.
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['items'] =
            [['id' => 1, 'document_id' => 1, 'item_id' => 1]];
        $this->assertSame('invalid_response', self::res(self::manifest($bundle), self::ALPHA, 'bills')['status']);
        $this->assertSame('invalid_response', self::res(self::manifest($bundle), self::ALPHA, 'bill_lines')['status']);

        // Object-valued items.data cannot stand in for a list in JSON input.
        $this->expectException(InvalidArgumentException::class);
        AkauntingRestExportSource::fromJson(str_replace($native, '"items":{"data":{}}', $json));
    }

    public function testDiagnosticsAreStatusCodesOnly(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'][0]['data'][0]['name'] = 'private-name';
        unset($bundle['instances'][self::ALPHA]['collections']['contacts']);
        $source = new AkauntingRestExportSource($bundle);
        $diagnostics = $source->diagnostics();
        $this->assertSame('unavailable', $diagnostics[self::ALPHA]['contacts']);
        $this->assertSame('ok', $diagnostics[self::BETA]['contacts']);
        $this->assertStringNotContainsString('private-name', json_encode($diagnostics, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('private-name',
            json_encode(self::manifest($bundle), JSON_THROW_ON_ERROR));
    }

    public function testLegacyAdapterImplementsTheImportSourceContract(): void {
        $legacy = AkauntingRestExportSource::provider();
        $this->assertInstanceOf(\OCA\LibreFinance\PublicAPI\ImportSourceInterface::class, $legacy);
        $this->assertSame('akaunting', $legacy->sourceId());
        $this->assertSame(1, $legacy->contractVersion());
        $this->assertSame('librefinance_akaunting', $legacy->appId());
        $this->assertSame([AkauntingRestExportSource::PROFILE], $legacy->formats());
        $this->assertSame(['librefinance_import'], $legacy->capabilities());
        $this->assertTrue(\OCA\LibreFinance\Import\Source\SourceSystem::valid($legacy->sourceId()));
        // The historical identity reported by describe() is the same source ID.
        $this->assertSame($legacy->sourceId(), (new AkauntingRestExportSource(self::bundle()))->describe()['sourceSystem']);
        $source = $legacy->createSource(AkauntingRestExportSource::PROFILE,
            json_encode(self::bundle(), JSON_THROW_ON_ERROR));
        $this->assertSame('complete', self::res(
            (new DiscoveryInventory(2))->collect($source), self::ALPHA, 'accounts')['status']);
    }

    public function testLegacyAdapterRejectsUnknownFormat(): void {
        $this->expectException(InvalidArgumentException::class);
        AkauntingRestExportSource::provider()->createSource('other-format',
            json_encode(self::bundle(), JSON_THROW_ON_ERROR));
    }
}
