<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Interchange;

use DomainException;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayoutValidator;
use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;
use OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter;
use PHPUnit\Framework\Attributes\DataProvider;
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
        // A contact soft-deleted at the source is archived history, never live and never dropped.
        $this->assertSame('archived', self::records($result, 'contacts')[0]['state']);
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

    public function testDocumentNotesAreCarriedOverSeveralLinesWithLineFeeds(): void {
        $x = self::positive();
        $x['companies'][1]['documents'][0]['notes'] = "Cooperado: Teste, CPF: 00000000191, Valor: R$ 10,00\r\n"
            . "\tCooperado: Outro, CPF: 00000000272; Valor: 5,00\rfim ";
        $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()), 'bills')[0];
        $this->assertSame("Cooperado: Teste, CPF: 00000000191, Valor: R$ 10,00\n"
            . "\tCooperado: Outro, CPF: 00000000272; Valor: 5,00\nfim ", $bill['fields']['notes']);
        $plain = self::positive();
        $plain['companies'][1]['documents'][0]['notes'] = null;
        $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($plain, 'synthetic-alpha', self::evidence()), 'bills')[0];
        $this->assertArrayNotHasKey('notes', $bill['fields'], 'a document without notes keeps its previous shape');
        foreach (["   \r\n ", "a\x07b"] as $unusable) {
            $plain['companies'][1]['documents'][0]['notes'] = $unusable;
            $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($plain, 'synthetic-alpha', self::evidence()), 'bills')[0];
            $this->assertArrayNotHasKey('notes', $bill['fields']);
        }
    }

    public function testLongDocumentNotesAreCarriedWholeWhileEvidenceKeepsTheirDigest(): void {
        $x = self::positive();
        $long = str_repeat('Cooperado: Teste, CPF: 00000000191, Valor: R$ 10,00' . "\n", 90);
        $x['companies'][1]['documents'][0]['notes'] = $long;
        $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()), 'bills')[0];
        $this->assertSame($long, $bill['fields']['notes'], 'notes over 4096 bytes and up to 10000 characters are carried whole');
        $this->assertArrayNotHasKey('notes', $bill['fields']['observed']);
        $this->assertSame('omitted_length_' . strlen($long) . '_sha256_' . hash('sha256', $long), $bill['fields']['absent']['notes']);
        foreach ([str_repeat('a', 10001), "\0lfa-omitted:50000:" . str_repeat('0', 64)] as $withheld) {
            $x['companies'][1]['documents'][0]['notes'] = $withheld;
            $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()), 'bills')[0];
            $this->assertArrayNotHasKey('notes', $bill['fields'], 'over-long or withheld notes are never carried');
        }
    }

    /** @return array<string,mixed> the converted contact of a positive bill whose contact has these columns */
    private static function contactWith(array $columns, ?array $evidence = []): array {
        $x = self::positive();
        $x['companies'][1]['contacts'][0] = array_replace($x['companies'][1]['contacts'][0], $columns);
        $converter = new AkauntingDatabaseBundleConverter();
        $result = $evidence === null ? $converter->convert($x, 'synthetic-alpha')
            : $converter->convert($x, 'synthetic-alpha', self::evidence($evidence));
        return self::records($result, 'contacts')[0];
    }

    public function testContactAddressIsCarriedAsTheNeutralBillingAddress(): void {
        $contact = self::contactWith(['address' => "Rua Sintética, 100\r\n  Sala 2 \n\n Bloco\tB ",
            'city' => ' Cidade Exemplo ', 'state' => 'SP', 'zip_code' => '00000-000', 'country' => 'br']);
        $this->assertSame('librefinance.neutral.contact.v1', $contact['fields']['layout']);
        $this->assertSame('Rua Sintética, 100, Sala 2, Bloco B', $contact['fields']['billing_line1']);
        $this->assertArrayNotHasKey('billing_line2', $contact['fields']);
        $this->assertSame('Cidade Exemplo', $contact['fields']['billing_city']);
        $this->assertSame('SP', $contact['fields']['billing_region']);
        $this->assertSame('00000-000', $contact['fields']['billing_postal_code']);
        $this->assertSame('BR', $contact['fields']['billing_country']);
        // The raw columns stay verbatim evidence.
        $this->assertSame("Rua Sintética, 100\r\n  Sala 2 \n\n Bloco\tB ", $contact['fields']['observed']['address']);
        // The neutral contact layout of the core accepts every carried part.
        $entries = ['synthetic-alpha:1/contacts/1' => ['workspaceId' => 'synthetic-alpha:1', 'resource' => 'contacts',
            'id' => '1', 'version' => $contact['version'], 'sha256' => hash('sha256', json_encode($contact)),
            'state' => $contact['state'], 'record' => $contact]];
        $qualified = (new NeutralRecordLayoutValidator())->qualify($entries,
            ['synthetic-alpha:1/contacts' => 'complete'], []);
        $this->assertTrue($qualified['items'][0]['qualified'], implode(',', $qualified['items'][0]['reasons']));
        $this->assertSame('Rua Sintética, 100, Sala 2, Bloco B', $qualified['items'][0]['values']['billing_line1']);
    }

    public function testContactAddressPartsAreOmittedNotInventedAndNeverWithholdTheContact(): void {
        $plain = self::contactWith([]);
        $this->assertSame('librefinance.neutral.contact.v1', $plain['fields']['layout']);
        foreach (['billing_line1', 'billing_line2', 'billing_city', 'billing_region', 'billing_postal_code',
            'billing_country'] as $field) {
            $this->assertArrayNotHasKey($field, $plain['fields'], 'a contact without an address keeps its shape');
        }
        // Blank and unusable parts are left out; the country is not invented without another part.
        $blank = self::contactWith(['address' => " \r\n ", 'city' => '', 'state' => "S\x07P",
            'zip_code' => str_repeat('9', 33), 'country' => 'ZZ']);
        $this->assertSame('librefinance.neutral.contact.v1', $blank['fields']['layout']);
        $this->assertSame([], array_values(array_filter(array_keys($blank['fields']),
            static fn(string $k): bool => str_starts_with($k, 'billing_'))));
        // An empty or invalid country with another part present is the declared company country, else BR.
        $this->assertSame('PT', self::contactWith(['city' => 'Lisboa'], ['country' => 'PT'])['fields']['billing_country']);
        $this->assertSame('PT', self::contactWith(['city' => 'Lisboa', 'country' => 'Portugal'], ['country' => 'PT'])
            ['fields']['billing_country']);
        foreach (['', 'Brasil'] as $country) {
            $undeclared = self::contactWith(['city' => 'Cidade Exemplo', 'country' => $country], null);
            $this->assertSame('librefinance.neutral.contact.v1', $undeclared['fields']['layout']);
            $this->assertSame('BR', $undeclared['fields']['billing_country'], 'no declared company country');
        }
        // Unicode whitespace runs collapse to one space and are trimmed at the ends.
        $spaced = self::contactWith(['city' => "\u{00A0}A\u{00A0}\u{00A0}B\u{2003}", 'address' => "Rua\u{00A0}\u{00A0}X\u{2028}Sala 1"]);
        $this->assertSame('A B', $spaced['fields']['billing_city']);
        $this->assertSame('Rua X, Sala 1', $spaced['fields']['billing_line1']);
        // A Unicode (C1) control character leaves the part out; the raw value stays observed.
        $c1 = self::contactWith(['city' => "A\u{009B}B", 'state' => 'SP']);
        $this->assertSame('librefinance.neutral.contact.v1', $c1['fields']['layout']);
        $this->assertArrayNotHasKey('billing_city', $c1['fields']);
        $this->assertSame('SP', $c1['fields']['billing_region']);
        $this->assertSame("A\u{009B}B", $c1['fields']['observed']['city']);
        $this->assertSame('US', self::contactWith(['zip_code' => '00000', 'country' => 'us'], ['country' => 'PT'])
            ['fields']['billing_country']);
    }

    public function testLongContactAddressIsSplitIntoTwoLinesOrNotCarried(): void {
        $first = str_repeat('a', 200) . ' ' . str_repeat('b', 60);
        $contact = self::contactWith(['address' => $first . "\n" . str_repeat('c', 100)]);
        $this->assertSame(str_repeat('a', 200), $contact['fields']['billing_line1']);
        $this->assertSame(str_repeat('b', 60) . ', ' . str_repeat('c', 100), $contact['fields']['billing_line2']);
        // No separator: a hard cut at 255 characters.
        $contact = self::contactWith(['address' => str_repeat('x', 300)]);
        $this->assertSame(str_repeat('x', 255), $contact['fields']['billing_line1']);
        $this->assertSame(str_repeat('x', 45), $contact['fields']['billing_line2']);
        // Longer than two lines: neither line is carried, the contact still qualifies, the rest stays.
        $contact = self::contactWith(['address' => str_repeat('word ', 120), 'city' => 'Cidade Exemplo']);
        $this->assertSame('librefinance.neutral.contact.v1', $contact['fields']['layout']);
        $this->assertArrayNotHasKey('billing_line1', $contact['fields']);
        $this->assertArrayNotHasKey('billing_line2', $contact['fields']);
        $this->assertSame('Cidade Exemplo', $contact['fields']['billing_city']);
        $this->assertSame(str_repeat('word ', 120), $contact['fields']['observed']['address']);
    }

    public function testContactAddressDoesNotChangeTheSameNameMerge(): void {
        // An employee named like exactly one live vendor is the same person: it aliases into that vendor,
        // with or without an address on either contact.
        $convert = static function (array $vendor, array $employee): array {
            $x = self::positive();
            $x['companies'][1]['contacts'][0] = array_replace($x['companies'][1]['contacts'][0], $vendor);
            $x['companies'][1]['contacts'][] = self::row('contacts', ['id' => '2', 'name' => 'Acme', 'type' => 'employee']
                + $employee);
            return array_map(static fn(array $c): array => [$c['id'], $c['fields']['layout'] ?? null,
                $c['fields']['contact_kind'] ?? null], self::records((new AkauntingDatabaseBundleConverter())
                    ->convert($x, 'synthetic-alpha', self::evidence()), 'contacts'));
        };
        $without = $convert([], []);
        $this->assertSame([null], array_values(array_map(static fn(array $c): ?string => $c[1],
            array_filter($without, static fn(array $c): bool => $c[0] === '2'))), 'the employee is aliased');
        $address = ['address' => 'Rua Sintética, 1', 'city' => 'Cidade Exemplo'];
        $this->assertSame($without, $convert([], $address));
        $this->assertSame($without, $convert($address, []));
        $this->assertSame($without, $convert($address, ['address' => 'Outra Rua, 2', 'city' => 'Outra Cidade']));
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
        foreach (['item_taxes', 'transfers', 'reconciliations', 'currencies', 'media'] as $resource) {
            $this->assertSame('empty', $declared[$resource]);
            $this->assertNotContains($resource, $result['report']['unavailable']);
        }
        foreach (['settings', 'media_content', 'media_relationships'] as $resource) {
            $this->assertContains($resource, $result['report']['unavailable']);
            $this->assertArrayNotHasKey($resource, $declared);
        }
        $this->assertSame('empty', $declared['taxes']);
        $this->assertSame('empty', $declared['document_totals']);
        $this->assertSame('empty', $declared['document_item_taxes']);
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

    public function testCategoryAndContactWithRequiredEvidenceCarryCanonicalLayoutAndRawEvidence(): void {
        $x = self::sample();
        $x['companies'][1]['categories'] = [
            self::row('categories', ['id' => '1', 'code' => 'EXP', 'name' => 'Expenses', 'type' => 'expense',
                'color' => '#6da252']),
            self::row('categories', ['id' => '2', 'code' => 'exp', 'name' => 'Lower', 'type' => 'expense',
                'color' => 'not-a-color']),
            self::row('categories', ['id' => '3', 'code' => 'ITM', 'name' => 'Item', 'type' => 'item']),
            self::row('categories', ['id' => '4', 'code' => 'SUB', 'name' => 'Child', 'type' => 'expense', 'parent_id' => '1',
                'color' => 'green-500']),
            self::row('categories', ['id' => '5', 'code' => 'ORP', 'name' => 'Orphan', 'type' => 'expense', 'parent_id' => '99']),
        ];
        $x['companies'][1]['contacts'] = [
            self::row('contacts', ['id' => '1', 'name' => 'Acme', 'type' => 'vendor', 'email' => 'a@example.test',
                'tax_number' => '12.345/0001-00']),
            self::row('contacts', ['id' => '2', 'name' => 'Emp', 'type' => 'employee']),
            self::row('contacts', ['id' => '3', 'name' => 'Bad', 'type' => 'customer', 'email' => 'not-an-email']),
        ];
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha');
        $this->assertSame('complete', $result['inspection']['status']);
        $cat = array_column(self::records($result, 'categories'), null, 'id');
        $this->assertSame('librefinance.neutral.category.v1', $cat['1']['fields']['layout']);
        $this->assertSame(['EXP', 'Expenses', 'expense'],
            [$cat['1']['fields']['code'], $cat['1']['fields']['name'], $cat['1']['fields']['category_kind']]);
        $this->assertSame('EXP', $cat['1']['fields']['observed']['code']);
        // Colors: #RRGGBB kept (upper case), Tailwind class names mapped, any other shape left out.
        $this->assertSame('#6DA252', $cat['1']['fields']['color']);
        $this->assertSame('#22C55E', $cat['4']['fields']['color']);
        $this->assertArrayNotHasKey('color', $cat['2']['fields']);
        $this->assertSame('#AABBCC', AkauntingDatabaseBundleConverter::categoryColor('#abc'));
        $this->assertNull(AkauntingDatabaseBundleConverter::categoryColor(null));
        $this->assertSame('1', $cat['4']['references'][0]['id']);
        $this->assertArrayHasKey('layout', $cat['4']['fields']);
        // A present but incompatible income/expense code now gets a separate derived native key; the raw
        // value stays verbatim in fields.observed.
        $this->assertSame('librefinance.neutral.category.v1', $cat['2']['fields']['layout']);
        $this->assertSame(self::derived('categories', 'synthetic-alpha:1', '2'), $cat['2']['fields']['code']);
        $this->assertSame('exp', $cat['2']['fields']['observed']['code']);
        // Unsupported kind and unresolved parent stay withheld.
        foreach (['3', '5'] as $id) {
            $this->assertArrayNotHasKey('layout', $cat[$id]['fields'], $id);
            $this->assertNull($cat[$id]['fields']['qualification']['layout']);
        }
        $contact = array_column(self::records($result, 'contacts'), null, 'id');
        $this->assertSame('vendor', $contact['1']['fields']['contact_kind']);
        $this->assertSame('12.345/0001-00', $contact['1']['fields']['tax_id']);
        // An employee is now the purchase-only neutral payee kind (converter maps employee => payee).
        $this->assertSame($contact['1']['fields']['layout'], $contact['2']['fields']['layout']);
        $this->assertSame('payee', $contact['2']['fields']['contact_kind']);
        $this->assertArrayNotHasKey('layout', $contact['3']['fields']);
        $this->assertSame(3, $result['report']['qualified']['categories']);
    }

    public function testAccountsItemsAndBillsStayWithheldWithoutManufacturedEvidence(): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::sample(), 'synthetic-alpha');
        foreach (['accounts', 'bills', 'bill_lines'] as $resource) {
            $record = self::records($result, $resource)[0];
            $this->assertArrayNotHasKey('layout', $record['fields'], $resource);
            $this->assertNotEmpty($record['fields']['qualification']['withheld'], $resource);
        }
        $this->assertSame(0, $result['report']['qualified']['accounts']);
    }

    public function testBillReasonsUseExactAuxiliaryEvidenceAndStayWithheldWithoutCountryOrPaid(): void {
        $x = self::sample();
        $x['companies'][1]['contacts'] = [self::row('contacts', ['id' => '1', 'name' => 'Acme', 'type' => 'vendor'])];
        $x['companies'][1]['document_totals'] = [
            self::row('document_totals', ['id' => '1', 'type' => 'bill', 'document_id' => '1', 'code' => 'sub_total', 'amount' => '10.1']),
            self::row('document_totals', ['id' => '2', 'type' => 'bill', 'document_id' => '1', 'code' => 'tax', 'amount' => '0.30000000000000004']),
        ];
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha');
        $bill = self::records($result, 'bills')[0];
        $withheld = $bill['fields']['qualification']['withheld'];
        $this->assertNotContains('subtotal_not_in_source', $withheld);
        $this->assertNotContains('subtotal_ambiguous', $withheld);
        $this->assertContains('tax_ambiguous', $withheld);
        $this->assertNotContains('supplier_unproven', $withheld);
        $this->assertContains('country_not_in_source', $withheld);
        $this->assertContains('paid_not_proven', $withheld);
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertSame('0.30000000000000004', self::records($result, 'document_totals')[1]['fields']['observed']['amount']);
    }

    public function testLineTaxOfAnotherDocumentIsNotLinkedToTheLine(): void {
        $x = self::sample();
        $x['companies'][1]['documents'][] = self::row('documents', ['id' => '2', 'type' => 'bill',
            'document_number' => 'B-2', 'currency_code' => 'USD', 'contact_id' => '1', 'category_id' => '1']);
        $x['companies'][1]['taxes'] = [self::row('taxes', ['id' => '1', 'name' => 'T', 'rate' => '5', 'type' => 'normal'])];
        $x['companies'][1]['document_item_taxes'] = [
            self::row('document_item_taxes', ['id' => '1', 'type' => 'bill', 'document_id' => '1', 'document_item_id' => '1',
                'tax_id' => '1', 'name' => 'T', 'rate' => '5', 'amount' => '0.5']),
            self::row('document_item_taxes', ['id' => '2', 'type' => 'bill', 'document_id' => '2', 'document_item_id' => '1',
                'tax_id' => '1', 'name' => 'T', 'rate' => '5', 'amount' => '0.5']),
        ];
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha');
        $byId = array_column(self::records($result, 'document_item_taxes'), null, 'id');
        $this->assertContains('document_item', array_column($byId['1']['references'], 'role'));
        $this->assertNotContains('document_item', array_column($byId['2']['references'], 'role'));
        $this->assertNotContains('document', array_column($byId['2']['references'], 'role'));
        $this->assertSame('document_mismatch', $byId['2']['fields']['absent']['document_item_id']);
        $this->assertSame('2', $byId['2']['fields']['observed']['document_id']);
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

    /** @return list<array{company:int,country:string,region:string,currency:string,precision:int}> */
    private static function evidence(array $override = []): array {
        return [$override + ['company' => 1, 'country' => 'BR', 'region' => '', 'currency' => 'USD', 'precision' => 2]];
    }

    /** A simple partly paid bill with every row-level proof the positive path needs (synthetic values). */
    private static function positive(string $kind = 'bill'): array {
        $x = self::sample();
        $partner = $kind === 'bill' ? 'vendor' : 'customer';
        $flow = $kind === 'bill' ? 'expense' : 'income';
        $x['companies'][1]['contacts'] = [self::row('contacts', ['id' => '1', 'name' => 'Acme', 'type' => $partner])];
        $x['companies'][1]['documents'] = [self::row('documents', ['id' => '1', 'type' => $kind,
            'document_number' => 'DOC-1', 'status' => 'partial', 'issued_at' => '2026-03-01 00:00:00',
            'due_at' => '2026-03-31 00:00:00', 'amount' => '30.0000', 'currency_code' => 'USD',
            'contact_id' => '1', 'category_id' => '1'])];
        $line = ['type' => $kind . '-item', 'document_id' => '1', 'quantity' => '1', 'tax' => '0.0000',
            'discount_rate' => '0.0000', 'discount_type' => 'normal'];
        $x['companies'][1]['document_items'] = [
            self::row('document_items', ['id' => '1', 'name' => 'Line 1', 'price' => '10.0000', 'total' => '10.0000'] + $line),
            self::row('document_items', ['id' => '2', 'name' => 'Line 2', 'price' => '20.0000', 'total' => '20.0000'] + $line),
        ];
        $x['companies'][1]['document_totals'] = [
            self::row('document_totals', ['id' => '1', 'type' => $kind, 'document_id' => '1', 'code' => 'sub_total', 'amount' => '30.0000']),
            self::row('document_totals', ['id' => '2', 'type' => $kind, 'document_id' => '1', 'code' => 'tax', 'amount' => '0.0000']),
            self::row('document_totals', ['id' => '3', 'type' => $kind, 'document_id' => '1', 'code' => 'total', 'amount' => '30.0000']),
        ];
        $x['companies'][1]['transactions'] = [
            self::row('transactions', ['id' => '1', 'type' => $flow, 'amount' => '12.5000', 'currency_code' => 'USD',
                'account_id' => '1', 'document_id' => '1', 'paid_at' => '2026-03-05 00:00:00', 'parent_id' => '0']),
            // A deleted payment in another currency is not part of the proven paid amount.
            self::row('transactions', ['id' => '2', 'type' => $flow, 'amount' => '99.0000', 'currency_code' => 'EUR',
                'account_id' => '1', 'document_id' => '1', 'paid_at' => '2026-03-06 00:00:00', 'parent_id' => '0',
                'deleted_at' => '2026-03-07 00:00:00']),
        ];
        return $x;
    }

    private static function withheldInvoice(): array {
        $x = self::positive('invoice');
        $x['companies'][1]['documents'][0]['amount'] = '28.5000';
        $x['companies'][1]['document_items'][0]['tax'] = '1.5000';
        $x['companies'][1]['document_totals'][1]['amount'] = '1.5000';
        $x['companies'][1]['document_totals'][2]['amount'] = '28.5000';
        $x['companies'][1]['taxes'] = [
            self::row('taxes', ['id' => '11', 'name' => 'Synthetic A', 'type' => 'withholding', 'rate' => '20']),
            self::row('taxes', ['id' => '12', 'name' => 'Synthetic B', 'type' => 'withholding', 'rate' => '5']),
        ];
        // The amounts and rates on the historic line, not the current tax
        // catalog rates, are the commercial evidence.
        $x['companies'][1]['document_item_taxes'] = [
            self::row('document_item_taxes', ['id' => '1', 'type' => 'invoice', 'document_id' => '1',
                'document_item_id' => '1', 'tax_id' => '11', 'name' => 'Recorded A', 'rate' => '10.0000', 'amount' => '1.0000']),
            self::row('document_item_taxes', ['id' => '2', 'type' => 'invoice', 'document_id' => '1',
                'document_item_id' => '1', 'tax_id' => '12', 'name' => 'Recorded B', 'rate' => '5.0000', 'amount' => '0.5000']),
        ];
        return $x;
    }

    public function testRecordedWithholdingPreservesExactHistoricalAmounts(): void {
        $x = self::withheldInvoice();
        $converter = new AkauntingDatabaseBundleConverter();
        $result = $converter->convert($x, 'synthetic-alpha', self::evidence());
        $doc = self::records($result, 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null);
        self::assertSame(['total' => '2850', 'subtotal' => '3000', 'tax' => '0', 'paid' => '1250', 'withheld' => '150'],
            array_column($doc['money'], 'minor', 'role'));
        $line = self::records($result, 'invoice_lines')[0];
        self::assertSame('recorded_withholding', $line['fields']['tax_evidence']);
        self::assertSame([100, 50], array_column($line['fields']['recorded_withholdings'], 'amount_minor'));
        self::assertSame([1000, 500], array_column($line['fields']['recorded_withholdings'], 'rate_bps'));
        self::assertSame(['1', '2'], array_column($line['fields']['recorded_withholdings'], 'source_id'));
        // Broken evidence must withhold the entire document, not infer a new tax.
        $bad = [
            ['document_item_taxes', 0, 'amount', '1.0100'],
            ['document_item_taxes', 0, 'tax_id', '999'],
            ['document_item_taxes', 0, 'document_id', '999'],
            ['document_item_taxes', 0, 'document_item_id', '999'],
            ['document_item_taxes', 0, 'rate', '10.1234'],
            ['taxes', 0, 'type', 'normal'],
            ['taxes', 0, 'type', 'compound'],
            ['document_totals', 1, 'amount', '1.4800'],
            ['document_totals', 1, 'amount', '1.5200'],
            ['document_items', 0, 'tax', '1.4800'],
            ['document_items', 0, 'tax', '1.5200'],
        ];
        // The document tax row rounded apart by one unit while the billed total proves the components exactly
        // (owner decision 18/12): the components stand and the row sum stays in evidence.
        $rounded = $x;
        $rounded['companies'][1]['document_totals'][1]['amount'] = '1.4900';
        $doc = self::records($converter->convert($rounded, 'synthetic-alpha', self::evidence()), 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null);
        self::assertSame('150', array_column($doc['money'], 'minor', 'role')['withheld']);
        self::assertSame(149, $doc['fields']['evidence']['document']['source_tax_rows_minor'] ?? null);
        foreach ($bad as [$table, $index, $field, $value]) {
            $invalid = $x;
            $invalid['companies'][1][$table][$index][$field] = $value;
            $doc = self::records($converter->convert($invalid, 'synthetic-alpha', self::evidence()), 'invoices')[0];
            self::assertArrayNotHasKey('layout', $doc['fields'], $table . '.' . $field);
        }
    }

    public function testInclusiveSourceTaxIsImportedAsWithholdingOnlyWhenTheTotalDeductsIt(): void {
        // Owner decision 17/12: the source recorded ISS withheld by the customer as an 'inclusive' tax.
        $converter = new AkauntingDatabaseBundleConverter();
        $x = self::withheldInvoice();
        $x['companies'][1]['taxes'][0]['type'] = 'inclusive';
        $result = $converter->convert($x, 'synthetic-alpha', self::evidence());
        $doc = self::records($result, 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null);
        self::assertSame(['total' => '2850', 'subtotal' => '3000', 'tax' => '0', 'paid' => '1250', 'withheld' => '150'],
            array_column($doc['money'], 'minor', 'role'));
        $lines = self::records($result, 'invoice_lines');
        self::assertSame('recorded_withholding', $lines[0]['fields']['tax_evidence']);
        self::assertSame([100, 50], array_column($lines[0]['fields']['recorded_withholdings'], 'amount_minor'));
        self::assertSame(['inclusive', 'withholding'], $lines[0]['fields']['evidence']['document']['source_tax_types'] ?? null);
        self::assertArrayNotHasKey('source_tax_types', $lines[1]['fields']['evidence']['document'] ?? []);
        // Plain withholding keeps its evidence unchanged.
        $plain = self::records($converter->convert(self::withheldInvoice(), 'synthetic-alpha', self::evidence()), 'invoice_lines')[0];
        self::assertArrayNotHasKey('source_tax_types', $plain['fields']['evidence']['document'] ?? []);
        // A total that does not deduct the inclusive amount (tax added on top or inside the price) stays withheld.
        foreach (['28.6000', '30.0000', '31.5000'] as $amount) {
            $y = $x;
            $y['companies'][1]['documents'][0]['amount'] = $amount;
            $y['companies'][1]['document_totals'][2]['amount'] = $amount;
            $doc = self::records($converter->convert($y, 'synthetic-alpha', self::evidence()), 'invoices')[0];
            self::assertArrayNotHasKey('layout', $doc['fields'], $amount);
            self::assertContains('subtotal_total_mismatch', $doc['fields']['qualification']['withheld'], $amount);
        }
    }

    public function testOneUnitTotalResidueIsCarriedAsAnExplicitAdjustmentLine(): void {
        // Approved 17/12: the source rounded its total apart from its lines by one cent.
        $converter = new AkauntingDatabaseBundleConverter();
        foreach (['28.5100' => 1, '28.4900' => -1] as $amount => $adjust) {
            $x = self::withheldInvoice();
            $x['companies'][1]['documents'][0]['amount'] = $amount;
            $x['companies'][1]['document_totals'][2]['amount'] = $amount;
            $result = $converter->convert($x, 'synthetic-alpha', self::evidence());
            $doc = self::records($result, 'invoices')[0];
            self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null, $amount);
            self::assertSame($adjust, $doc['fields']['rounding_adjustment_minor']);
            self::assertSame('Ajuste de arredondamento (Akaunting)', $doc['fields']['rounding_adjustment_description']);
            self::assertSame(['total' => (string)(2850 + $adjust), 'subtotal' => (string)(3000 + $adjust), 'tax' => '0',
                'paid' => '1250', 'withheld' => '150'], array_column($doc['money'], 'minor', 'role'));
            self::assertSame('3000', $doc['fields']['evidence']['document']['source_subtotal_minor']);
            self::assertSame($adjust, $doc['fields']['evidence']['document']['rounding_adjustment_minor']);
            $pages = self::streamed($x);
            self::assertSame(array_column(self::records($result, 'invoices'), null, 'id'), $pages['invoices'] ?? []);
        }
        // Two units is not a rounding residue: withheld as before.
        $x = self::withheldInvoice();
        $x['companies'][1]['documents'][0]['amount'] = '28.5200';
        $x['companies'][1]['document_totals'][2]['amount'] = '28.5200';
        $doc = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), 'invoices')[0];
        self::assertContains('subtotal_total_mismatch', $doc['fields']['qualification']['withheld']);
    }

    public function testCachedLineTaxRoundedByOneUnitKeepsTheRecordedRows(): void {
        $converter = new AkauntingDatabaseBundleConverter();
        foreach (['1.4900', '-1.4900', '1.5100'] as $cached) {
            $x = self::withheldInvoice();
            $x['companies'][1]['document_items'][0]['tax'] = $cached;
            $result = $converter->convert($x, 'synthetic-alpha', self::evidence());
            $doc = self::records($result, 'invoices')[0];
            self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null, $cached);
            self::assertSame('150', array_column($doc['money'], 'minor', 'role')['withheld'], $cached);
            $line = self::records($result, 'invoice_lines')[0];
            self::assertSame([100, 50], array_column($line['fields']['recorded_withholdings'], 'amount_minor'), $cached);
        }
        // The line total may follow the cached figure, but only within that same unit.
        $x = self::withheldInvoice();
        $x['companies'][1]['document_items'][0]['tax'] = '1.4900';
        $x['companies'][1]['document_items'][0]['total'] = '8.5100';
        $doc = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null);
        $x['companies'][1]['document_items'][0]['total'] = '8.5200';
        $doc = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), 'invoices')[0];
        self::assertArrayNotHasKey('layout', $doc['fields']);
        // No rounding allowance without a positive recorded withholding.
        $x = self::positive('invoice');
        $x['companies'][1]['document_items'][0]['tax'] = '0.0100';
        $doc = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), 'invoices')[0];
        self::assertArrayNotHasKey('layout', $doc['fields']);
    }

    public function testRoundingDiscountOutsideTheDocumentTotalIsProvenByTheLineShortfall(): void {
        $converter = new AkauntingDatabaseBundleConverter();
        $withDiscount = static function (string $discount, string $lineTotal, array $x): array {
            $x['companies'][1]['document_totals'][] = self::row('document_totals', ['id' => '9', 'type' => 'invoice',
                'document_id' => '1', 'code' => 'discount', 'amount' => $discount]);
            $x['companies'][1]['document_items'][0]['total'] = $lineTotal;
            return $x;
        };
        // One cent recorded as discount and missing from the line total, but not from the billed total.
        foreach (['plain' => self::positive('invoice'), 'withholding' => self::withheldInvoice()] as $name => $x) {
            $total = $x['companies'][1]['document_items'][0]['total'];
            $short = number_format((float)$total - 0.01, 4, '.', '');
            $result = $converter->convert($withDiscount('0.0100', $short, $x), 'synthetic-alpha', self::evidence());
            $doc = self::records($result, 'invoices')[0];
            self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null, $name);
            self::assertSame($x['companies'][1]['documents'][0]['amount'] === '28.5000' ? '2850' : '3000',
                array_column($doc['money'], 'minor', 'role')['total'], $name);
            self::assertSame(1, $doc['fields']['evidence']['document']['source_discount_outside_total_minor'] ?? null, $name);
            $line = self::records($result, 'invoice_lines')[0];
            self::assertSame('0', array_column($line['money'], 'minor', 'role')['discount'], $name);
            // Without a discount row nothing changes: the evidence key is absent.
            $plain = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), 'invoices')[0];
            self::assertArrayNotHasKey('source_discount_outside_total_minor', $plain['fields']['evidence']['document'] ?? [], $name);
        }
        $x = self::withheldInvoice();
        $cases = [
            'discount above the rounding bound' => $withDiscount('0.0500', '9.9500', $x),
            'line shortfall without discount row' => (static function (array $x): array {
                $x['companies'][1]['document_items'][0]['total'] = '9.9900';
                return $x;
            })($x),
            'shortfall differs from discount' => $withDiscount('0.0200', '9.9900', $x),
            'discount inside the billed total by two units without the lines' => (static function (array $x): array {
                $x['companies'][1]['documents'][0]['amount'] = '28.4800';
                $x['companies'][1]['document_totals'][2]['amount'] = '28.4800';
                return $x;
            })($withDiscount('0.0200', '10.0000', $x)),
            'billed total above the lines with a discount' => (static function (array $x): array {
                $x['companies'][1]['documents'][0]['amount'] = '28.5100';
                $x['companies'][1]['document_totals'][2]['amount'] = '28.5100';
                return $x;
            })($withDiscount('0.0100', '9.9900', $x)),
            'negative discount' => $withDiscount('-0.0100', '10.0100', $x),
        ];
        foreach ($cases as $name => $case) {
            $doc = self::records($converter->convert($case, 'synthetic-alpha', self::evidence()), 'invoices')[0];
            self::assertArrayNotHasKey('layout', $doc['fields'], $name);
        }
    }

    public function testCentDiscountOnTheLinesAndInTheTotalIsCarriedAsTheLineDiscount(): void {
        // Real source shape (18/12): a discount of a few cents applied on the lines and deducted by the billed
        // total. Owner decision 18/12: the lines carry it as their discount (bound 4 minor units).
        $converter = new AkauntingDatabaseBundleConverter();
        // Real bill (18/12): 4 recorded, 3 applied on the lines and deducted by the total; 1 stays outside it.
        $x = self::withheldInvoice();
        $x['companies'][1]['document_totals'][] = self::row('document_totals', ['id' => '9', 'type' => 'invoice',
            'document_id' => '1', 'code' => 'discount', 'amount' => '0.0400']);
        $x['companies'][1]['document_items'][0]['total'] = '9.9700';
        $x['companies'][1]['documents'][0]['amount'] = '28.4700';
        $x['companies'][1]['document_totals'][2]['amount'] = '28.4700';
        $doc = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null);
        self::assertSame('2847', array_column($doc['money'], 'minor', 'role')['total']);
        self::assertSame(3, $doc['fields']['evidence']['document']['source_discount_in_total_minor'] ?? null);
        self::assertSame(1, $doc['fields']['evidence']['document']['source_discount_outside_total_minor'] ?? null);
        // The same partial shortfall without the total deducting it stays withheld.
        $x['companies'][1]['documents'][0]['amount'] = '28.4800';
        $x['companies'][1]['document_totals'][2]['amount'] = '28.4800';
        $doc = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), 'invoices')[0];
        self::assertArrayNotHasKey('layout', $doc['fields']);
        foreach (['0.0200' => ['9.9800', 2], '0.0400' => ['9.9600', 4]] as $discount => [$lineTotal, $minor]) {
            $x = self::withheldInvoice();
            $x['companies'][1]['document_totals'][] = self::row('document_totals', ['id' => '9', 'type' => 'invoice',
                'document_id' => '1', 'code' => 'discount', 'amount' => $discount]);
            $x['companies'][1]['document_items'][0]['total'] = $lineTotal;
            $billed = number_format(28.5 - $minor / 100, 4, '.', '');
            $x['companies'][1]['documents'][0]['amount'] = $billed;
            $x['companies'][1]['document_totals'][2]['amount'] = $billed;
            $result = $converter->convert($x, 'synthetic-alpha', self::evidence());
            $doc = self::records($result, 'invoices')[0];
            self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null, $discount);
            self::assertSame(['total' => (string)(2850 - $minor), 'subtotal' => (string)(3000 - $minor), 'tax' => '0',
                'paid' => '1250', 'withheld' => '150'], array_column($doc['money'], 'minor', 'role'), $discount);
            $evidence = $doc['fields']['evidence']['document'];
            self::assertTrue($evidence['source_discount_on_lines'] ?? false, $discount);
            self::assertSame($minor, $evidence['source_discount_in_total_minor'] ?? null, $discount);
            self::assertArrayNotHasKey('source_discount_outside_total_minor', $evidence, $discount);
            self::assertArrayNotHasKey('rounding_adjustment_minor', $doc['fields'], $discount);
            $lines = self::records($result, 'invoice_lines');
            self::assertSame((string)$minor, array_column($lines[0]['money'], 'minor', 'role')['discount'], $discount);
            self::assertSame('0', array_column($lines[1]['money'], 'minor', 'role')['discount'], $discount);
        }
    }

    public function testPaidInvoiceReceivedGrossIsImportedWithoutTheWithholding(): void {
        // Owner decision 18/12: the customer paid the full gross, so nothing was withheld; the recorded
        // withholding stays in evidence only.
        $x = self::withheldInvoice();
        $x['companies'][1]['documents'][0]['status'] = 'paid';
        $x['companies'][1]['transactions'][0]['amount'] = '30.0000';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $doc = self::records($result, 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null);
        self::assertSame(['total' => '3000', 'subtotal' => '3000', 'tax' => '0', 'paid' => '3000'],
            array_column($doc['money'], 'minor', 'role'));
        $evidence = $doc['fields']['evidence']['document'];
        self::assertTrue($evidence['withholding_not_withheld'] ?? false);
        self::assertSame(150, $evidence['source_withheld_minor'] ?? null);
        self::assertSame(2850, $evidence['source_total_minor'] ?? null);
        foreach (self::records($result, 'invoice_lines') as $line) {
            self::assertSame('none', $line['fields']['tax_evidence']);
            self::assertArrayNotHasKey('recorded_withholdings', $line['fields']);
        }
        // Marked paid but settled below the net total: the withholding stays and the document is withheld.
        $x['companies'][1]['transactions'][0]['amount'] = '28.0000';
        $doc = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()),
            'invoices')[0];
        self::assertArrayNotHasKey('layout', $doc['fields']);
    }

    public function testInclusiveTaxContradictedByThePaymentTakesTheAmountTheCustomerWithheld(): void {
        // Owner decision 18/12: imported for reference without changing any balance. One line, two withholdings
        // and an 'inclusive' ISS whose recorded amount the payment contradicts: the customer withheld only the
        // rest, which the payment proves; the billed total is what was received.
        $x = self::positive('invoice');
        $c = &$x['companies'][1];
        $c['documents'][0]['status'] = 'paid';
        $c['documents'][0]['amount'] = '202.7000';
        $c['document_items'] = [array_replace($c['document_items'][0], ['price' => '200.0000', 'total' => '200.0000',
            'tax' => '2.7000'])];
        $c['document_totals'][0]['amount'] = '200.0000';
        $c['document_totals'][1]['amount'] = '2.7000';
        $c['document_totals'][2]['amount'] = '202.7000';
        $c['taxes'] = [
            self::row('taxes', ['id' => '21', 'name' => 'Synthetic C', 'type' => 'withholding', 'rate' => '3']),
            self::row('taxes', ['id' => '23', 'name' => 'Synthetic P', 'type' => 'withholding', 'rate' => '0.65']),
            self::row('taxes', ['id' => '24', 'name' => 'Synthetic ISS', 'type' => 'inclusive', 'rate' => '2']),
        ];
        $c['document_item_taxes'] = [
            self::row('document_item_taxes', ['id' => '1', 'type' => 'invoice', 'document_id' => '1',
                'document_item_id' => '1', 'tax_id' => '21', 'name' => 'Recorded C', 'rate' => '3.0000', 'amount' => '6.0000']),
            self::row('document_item_taxes', ['id' => '2', 'type' => 'invoice', 'document_id' => '1',
                'document_item_id' => '1', 'tax_id' => '23', 'name' => 'Recorded P', 'rate' => '0.6500', 'amount' => '1.3000']),
            self::row('document_item_taxes', ['id' => '3', 'type' => 'invoice', 'document_id' => '1',
                'document_item_id' => '1', 'tax_id' => '24', 'name' => 'Recorded ISS', 'rate' => '2.0000', 'amount' => '10.0000']),
        ];
        $c['transactions'][0]['amount'] = '189.7000';
        unset($c);
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $doc = self::records($result, 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null,
            json_encode($doc['fields']['qualification'] ?? null));
        self::assertSame(['total' => '18970', 'subtotal' => '20000', 'tax' => '0', 'paid' => '18970', 'withheld' => '1030'],
            array_column($doc['money'], 'minor', 'role'));
        $evidence = $doc['fields']['evidence']['document'];
        self::assertSame([['tax_row_id' => '3', 'amount_minor' => 300]], $evidence['inclusive_from_payment'] ?? null);
        self::assertSame(1000, $evidence['source_inclusive_tax_minor'] ?? null);
        self::assertSame(20270, $evidence['source_total_minor'] ?? null);
        $line = self::records($result, 'invoice_lines')[0];
        self::assertSame('recorded_withholding', $line['fields']['tax_evidence'] ?? null,
            json_encode($line['fields']['qualification'] ?? null));
        self::assertSame([600, 130, 300], array_column($line['fields']['recorded_withholdings'], 'amount_minor'));
        // Received more than the gross minus the other withholdings, or less than the recorded amount allows:
        // nothing is proven and the document stays withheld.
        foreach (['192.7000' => 'status_contradicts_paid', '179.7000' => 'tax_component_total_mismatch'] as $received => $why) {
            $x['companies'][1]['transactions'][0]['amount'] = $received;
            $doc = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()),
                'invoices')[0];
            self::assertArrayNotHasKey('layout', $doc['fields'], $received);
            self::assertContains($why, $doc['fields']['qualification']['withheld'] ?? [], $received);
        }
        // A consistent document (its rows prove its billed total) paid above that total keeps its own reading: an
        // overpayment, never a reinterpreted ISS.
        $x['companies'][1]['documents'][0]['amount'] = '182.7000';
        $x['companies'][1]['document_items'][0]['tax'] = '17.3000';
        $x['companies'][1]['document_totals'][1]['amount'] = '17.3000';
        $x['companies'][1]['document_totals'][2]['amount'] = '182.7000';
        $x['companies'][1]['transactions'][0]['amount'] = '189.7000';
        $doc = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()),
            'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null,
            json_encode($doc['fields']['qualification'] ?? null));
        self::assertSame(['total' => '18270', 'subtotal' => '20000', 'tax' => '0', 'paid' => '18270', 'withheld' => '1730'],
            array_column($doc['money'], 'minor', 'role'));
        self::assertSame(700, $doc['fields']['evidence']['document']['overpaid_minor'] ?? null);
        self::assertArrayNotHasKey('inclusive_from_payment', $doc['fields']['evidence']['document']);
    }

    public function testPaidDocumentTotalOneUnitFromTheSettledAmountTakesTheSettledAmount(): void {
        $x = self::withheldInvoice();
        $x['companies'][1]['documents'][0]['status'] = 'paid';
        $x['companies'][1]['transactions'][0]['amount'] = '28.5000';
        $x['companies'][1]['documents'][0]['amount'] = '28.5100';
        $x['companies'][1]['document_totals'][2]['amount'] = '28.5100';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $doc = self::records($result, 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null);
        self::assertSame(['total' => '2850', 'subtotal' => '3000', 'tax' => '0', 'paid' => '2850', 'withheld' => '150'],
            array_column($doc['money'], 'minor', 'role'));
        self::assertSame(2851, $doc['fields']['evidence']['document']['source_total_minor'] ?? null);
        // Two units away is not a rounding residue.
        $x['companies'][1]['documents'][0]['amount'] = '28.5200';
        $x['companies'][1]['document_totals'][2]['amount'] = '28.5200';
        $doc = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()),
            'invoices')[0];
        self::assertArrayNotHasKey('layout', $doc['fields']);
    }

    public function testOverpaidDocumentSettlesItsTotalAndKeepsTheExcessAsClearingCash(): void {
        // Owner decision 18/12: payments settle the total in date order; the excess of the payment that crosses
        // it is standalone cash against the clearing account, from the same source transaction.
        foreach (['bill' => ['bills', 'out'], 'invoice' => ['invoices', 'in']] as $kind => [$resource, $direction]) {
            $x = self::historicalFixture($kind);
            $x['companies'][1]['documents'][0]['status'] = 'paid';
            $x['companies'][1]['transactions'][0]['amount'] = '20.0000';
            $x['companies'][1]['transactions'][] = ['id' => '2', 'amount' => '10.5000',
                'paid_at' => '2026-03-06 00:00:00'] + $x['companies'][1]['transactions'][0];
            [$built] = $this->deriveDocuments($x);
            $doc = $built[$resource][0];
            $this->assertNotNull($doc['fields']->layout ?? null, $kind);
            $this->assertSame('3000', array_column($doc['money'], 'minor', 'role')['paid'], $kind);
            $this->assertSame(3050, $doc['fields']->evidence->document->source_paid_minor, $kind);
            $this->assertSame(50, $doc['fields']->evidence->document->overpaid_minor, $kind);
            $this->assertSame(['2000', '1000'], array_map(static fn(array $p): string => $p['money'][0]['minor'],
                $built['historical_payments']), $kind);
            $this->assertCount(1, $built['movements'] ?? [], $kind);
            $movement = $built['movements'][0];
            $this->assertSame('2:excess', $movement['fields']->origin_id, $kind);
            $this->assertSame($direction, $movement['fields']->direction, $kind);
            $this->assertSame(AkauntingDatabaseBundleConverter::OTHER_CATEGORY_ACCOUNT_CODE,
                $movement['fields']->counter_account_code, $kind);
            $this->assertSame('document_overpayment_excess', $movement['fields']->evidence->method, $kind);
            $this->assertSame('1', $movement['fields']->evidence->overpaid_document_id, $kind);
            $this->assertSame('2', $movement['fields']->evidence->settlement_id, $kind);
            $this->assertSame('50', $movement['money'][0]['minor'], $kind);
            [$again] = $this->deriveDocuments($x);
            $this->assertEquals($built['movements'], $again['movements'], 'replay is identical');
            // Not marked paid: an overpayment still withholds the document.
            $x['companies'][1]['documents'][0]['status'] = 'partial';
            [$open] = $this->deriveDocuments($x);
            $this->assertNull($open[$resource][0]['fields']->layout ?? null, $kind);
        }
    }

    public function testRoundingDiscountUnappliedOrDeductedOneUnitFromTheTotalIsProven(): void {
        // Real source shapes (18/12): the discount row is recorded but no line carries it, or the billed total
        // deducts one unit of it. Both enter (owner decision 18/12: qualify the withheld paid documents).
        $converter = new AkauntingDatabaseBundleConverter();
        $withDiscount = static function (string $discount, string $lineTotal, array $x): array {
            $x['companies'][1]['document_totals'][] = self::row('document_totals', ['id' => '9', 'type' => 'invoice',
                'document_id' => '1', 'code' => 'discount', 'amount' => $discount]);
            $x['companies'][1]['document_items'][0]['total'] = $lineTotal;
            return $x;
        };
        $x = self::withheldInvoice();
        // Discount recorded, applied to no line and absent from the billed total.
        $result = $converter->convert($withDiscount('0.0100', '10.0000', $x), 'synthetic-alpha', self::evidence());
        $doc = self::records($result, 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null);
        self::assertSame(['total' => '2850', 'subtotal' => '3000', 'tax' => '0', 'paid' => '1250', 'withheld' => '150'],
            array_column($doc['money'], 'minor', 'role'));
        self::assertSame(1, $doc['fields']['evidence']['document']['source_discount_outside_total_minor'] ?? null);
        self::assertArrayNotHasKey('rounding_adjustment_minor', $doc['fields']);
        // Billed total deducts one unit of the discount, with or without the line carrying it.
        foreach (['0.0100' => '9.9900', '0.0100 unapplied' => '10.0000', '0.0200' => '9.9800'] as $label => $line) {
            $y = $withDiscount(explode(' ', $label)[0], $line, $x);
            $y['companies'][1]['documents'][0]['amount'] = '28.4900';
            $y['companies'][1]['document_totals'][2]['amount'] = '28.4900';
            $result = $converter->convert($y, 'synthetic-alpha', self::evidence());
            $doc = self::records($result, 'invoices')[0];
            self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null, $label);
            self::assertSame(-1, $doc['fields']['rounding_adjustment_minor'], $label);
            self::assertSame('Ajuste de arredondamento (Akaunting)', $doc['fields']['rounding_adjustment_description']);
            self::assertSame(['total' => '2849', 'subtotal' => '2999', 'tax' => '0', 'paid' => '1250', 'withheld' => '150'],
                array_column($doc['money'], 'minor', 'role'), $label);
            $evidence = $doc['fields']['evidence']['document'];
            // One unit deducted from the total; any rest of the recorded discount stays outside it.
            self::assertSame(1, $evidence['source_discount_in_total_minor'] ?? null, $label);
            if ($label === '0.0200') {
                self::assertSame(1, $evidence['source_discount_outside_total_minor'] ?? null, $label);
            } else {
                self::assertArrayNotHasKey('source_discount_outside_total_minor', $evidence, $label);
            }
            self::assertSame('3000', $evidence['source_subtotal_minor'], $label);
        }
    }

    public function testTaxRowsOfRemovedLinesAreStaleButTheDocumentTaxTotalStillBinds(): void {
        $converter = new AkauntingDatabaseBundleConverter();
        $x = self::withheldInvoice();
        // Left behind by a line that no longer exists, and by a soft-deleted line of the same document.
        $x['companies'][1]['document_items'][] = self::row('document_items', ['id' => '3', 'type' => 'invoice',
            'document_id' => '1', 'name' => 'Removed', 'quantity' => '1', 'price' => '9.0000', 'tax' => '9.0000',
            'total' => '9.0000', 'deleted_at' => '2026-03-01 00:00:00']);
        foreach (['77', '3'] as $item) {
            $x['companies'][1]['document_item_taxes'][] = self::row('document_item_taxes', ['id' => '3' . $item,
                'type' => 'invoice', 'document_id' => '1', 'document_item_id' => $item, 'tax_id' => '11',
                'name' => 'Stale', 'rate' => '10.0000', 'amount' => '9.0000']);
        }
        $doc = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), 'invoices')[0];
        self::assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout'] ?? null);
        self::assertSame('150', array_column($doc['money'], 'minor', 'role')['withheld']);
        // If the document tax total had counted the stale rows, the document is withheld.
        $x['companies'][1]['document_totals'][1]['amount'] = '19.5000';
        $doc = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), 'invoices')[0];
        self::assertArrayNotHasKey('layout', $doc['fields']);
    }

    private static function coverageFixture(): array {
        $x = self::sample();
        $rows = &$x['companies'][1];
        $rows['items'] = [self::row('items', ['id' => '1'])];
        $rows['taxes'] = [self::row('taxes', ['id' => '1'])];
        $rows['item_taxes'] = [self::row('item_taxes', ['id' => '1', 'item_id' => '1', 'tax_id' => '1'])];
        $rows['transfers'] = [self::row('transfers', ['id' => '1', 'expense_transaction_id' => '1',
            'income_transaction_id' => '99'])];
        $rows['reconciliations'] = [self::row('reconciliations', ['id' => '1', 'account_id' => '1',
            'closing_balance' => '12.3400', 'transactions' => '[1]', 'reconciled' => '1'])];
        $rows['currencies'] = [self::row('currencies', ['id' => '1', 'code' => 'USD',
            'rate' => '1.12345678', 'precision' => '2', 'enabled' => '0'])];
        $rows['media'] = [self::row('media', ['id' => '1', 'filename' => 'synthetic.pdf', 'size' => '123']),
            self::row('media', ['id' => '2', 'original_media_id' => '1', 'filename' => 'variant.pdf'])];
        return $x;
    }

    public function testAuxiliaryFinancialAndMediaRowsPreserveScopedEvidence(): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::coverageFixture(), 'synthetic-alpha');
        $this->assertSame('complete', $result['inspection']['status']);
        foreach (['item_taxes', 'transfers', 'reconciliations', 'currencies', 'media'] as $resource) {
            foreach (self::records($result, $resource) as $row) {
                $this->assertSame('source_only', $row['kind']);
                $this->assertSame([], $row['money']);
                $this->assertArrayNotHasKey('layout', $row['fields']);
            }
        }
        $transfer = self::records($result, 'transfers')[0];
        $this->assertSame('99', $transfer['fields']['observed']['income_transaction_id']);
        $this->assertSame('unresolved_reference', $transfer['fields']['absent']['income_transaction_id']);
        $this->assertSame([['workspaceId' => 'synthetic-alpha:1', 'resource' => 'settlements', 'id' => '1',
            'role' => 'expense_leg', 'type' => 'reference']], $transfer['references']);
        $this->assertSame('12.3400', self::records($result, 'reconciliations')[0]['fields']['observed']['closing_balance']);
        $this->assertSame('[1]', self::records($result, 'reconciliations')[0]['fields']['observed']['transactions']);
        $this->assertSame('1.12345678', self::records($result, 'currencies')[0]['fields']['observed']['rate']);
        $this->assertSame('archived', self::records($result, 'currencies')[0]['state']);
        $this->assertSame('media', self::records($result, 'media')[1]['references'][0]['resource']);
        $this->assertFalse($result['inspection']['applyAuthorized']);
    }

    public function testIndexedPagesPreserveTheFullConverterRecordContract(): void {
        $multi = self::positive();
        $multi['companies'][1]['transactions'] = [];
        for ($i = 1; $i <= 101; ++$i) {
            $multi['companies'][1]['transactions'][] = self::row('transactions', [
                'id' => (string)$i, 'type' => 'expense', 'amount' => '0.0100',
                'currency_code' => 'USD', 'currency_rate' => '1', 'account_id' => '1',
                'document_id' => '1', 'paid_at' => '2026-03-05 00:00:00', 'parent_id' => '0',
            ]);
        }
        $multiQuantity = self::positive();
        $multiQuantity['companies'][1]['document_items'][0]['quantity'] = '2.0000';
        $multiQuantity['companies'][1]['document_items'][0]['price'] = '5.0000';
        $normalizedNumber = self::positive();
        $normalizedNumber['companies'][1]['documents'][0]['document_number'] = ' Doc-1 ';
        $taxed = self::positive();
        $taxed['companies'][1]['document_item_taxes'][] = self::row('document_item_taxes', [
            'id' => '1', 'document_id' => '2', 'document_item_id' => '1', 'amount' => '0.0000',
        ]);
        $roundedTax = self::withheldInvoice();
        $roundedTax['companies'][1]['document_items'][0]['tax'] = '-1.4900';
        $roundedTax['companies'][1]['document_items'][0]['total'] = '8.5100';
        $staleTax = self::withheldInvoice();
        $staleTax['companies'][1]['document_items'][] = self::row('document_items', ['id' => '3', 'type' => 'invoice',
            'document_id' => '1', 'name' => 'Removed', 'quantity' => '1', 'price' => '9.0000', 'tax' => '9.0000',
            'total' => '9.0000', 'deleted_at' => '2026-03-01 00:00:00']);
        foreach (['77', '3'] as $item) {
            $staleTax['companies'][1]['document_item_taxes'][] = self::row('document_item_taxes', ['id' => '3' . $item,
                'type' => 'invoice', 'document_id' => '1', 'document_item_id' => $item, 'tax_id' => '11',
                'name' => 'Stale', 'rate' => '10.0000', 'amount' => '9.0000']);
        }
        foreach ([
            [self::sample(), []],
            [self::coverageFixture(), []],
            [self::positive(), self::evidence()],
            [self::positive('invoice'), self::evidence()],
            [self::masterData(), self::evidence(['catalogCurrency' => 'EUR', 'catalogPrecision' => 2])],
            [$multi, self::evidence()],
            [$multiQuantity, self::evidence()],
            [$normalizedNumber, self::evidence()],
            [$taxed, self::evidence()],
            [self::withheldInvoice(), self::evidence()],
            [$roundedTax, self::evidence()],
            [$staleTax, self::evidence()],
        ] as $case => [$extraction, $ev]) {
            $converter = new AkauntingDatabaseBundleConverter();
            $whole = $converter->convert($extraction, 'synthetic-alpha', $ev);
            $source = $extraction['companies'][1];
            $lookup = static function (string $table, string $column, array $ids) use ($source): iterable {
                $rows = array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                    in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
                usort($rows, static fn(array $a, array $b): int =>
                    [(int)$a[$column], (int)$a['id']] <=> [(int)$b[$column], (int)$b['id']]);
                yield from $rows;
            };
            $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0,
                'numericStorage' => $extraction['storage']];
            $pages = [];
            $evidence = $ev[0] ?? null;
            if ($evidence !== null) unset($evidence['company']);
            foreach (DatabaseSchema::order() as $table) {
                // Single-record pages force every parent and transaction proof
                // to be resolved from the complete indexed source, not the page.
                foreach (array_chunk($source[$table], 1) as $part) {
                    $mapped = $converter->convertPage(1, $table, $part, $lookup, 'synthetic-alpha:1',
                        self::CUTOFF, $report, $evidence);
                    foreach ($mapped as $resource => $records) {
                        foreach ($records as $record) {
                            $pages[$resource][$record['id']] = json_decode(json_encode($record, JSON_THROW_ON_ERROR),
                                true, 32, JSON_THROW_ON_ERROR);
                        }
                    }
                }
            }
            foreach ($converter->resources() as $resource) {
                $expected = array_column(self::records($whole, $resource), null, 'id');
                $this->assertSame($expected, $pages[$resource] ?? [], 'fixture ' . $case . ', ' . $resource);
            }
        }
    }

    public function testIndexedAccountProofTraversesLongRelationshipWithoutRetainingRows(): void {
        $x = self::masterData();
        $account = $x['companies'][1]['accounts'][0];
        $seen = 0;
        $hash = hash_init('sha256');
        hash_update($hash, '[');
        $lookup = static function (string $table, string $column, array $ids) use (&$seen, $hash): iterable {
            if ($table !== 'transactions' || $column !== 'account_id' || $ids !== ['1']) return;
            for ($i = 1; $i <= 11200; ++$i) {
                hash_update($hash, ($i === 1 ? '' : ',') . json_encode((string)$i, JSON_THROW_ON_ERROR));
                ++$seen;
                yield self::row('transactions', ['id' => (string)$i, 'account_id' => '1',
                    'type' => 'income', 'amount' => '0.01', 'currency_code' => 'USD',
                    'currency_rate' => '1', 'paid_at' => '2026-01-01 00:00:00']);
            }
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0,
            'numericStorage' => $x['storage']];
        $ev = self::evidence()[0];
        unset($ev['company']);
        $record = (new AkauntingDatabaseBundleConverter())->convertPage(1, 'accounts', [$account],
            $lookup, 'synthetic-alpha:1', self::CUTOFF, $report, $ev)['accounts'][0];
        hash_update($hash, ']');
        $this->assertSame(11200, $seen);
        $this->assertSame('21250', array_column($record['money'], 'minor', 'role')['current_balance']);
        $this->assertSame(11200, $record['fields']->evidence->account->transaction_count);
        $this->assertSame(hash_final($hash), $record['fields']->evidence->account->transaction_ids_sha256);
    }

    public function testPageLookupQuarantinesNamedTransferLegsWithoutLeakingTheAnnotation(): void {
        $leg = self::row('transactions', ['id' => '5', 'type' => 'expense', 'amount' => '1.0000',
            'currency_code' => 'USD', 'currency_rate' => '1', 'account_id' => '1', 'parent_id' => '0']);
        // A forged source key must neither mark a plain row as a leg nor survive into the record.
        $plain = self::row('transactions', ['id' => '6', 'type' => 'expense', 'amount' => '1.0000',
            'currency_code' => 'USD', 'currency_rate' => '1', 'account_id' => '1', 'parent_id' => '0'])
            + ["\0lfa-transfer-leg" => true];
        $calls = [];
        $lookup = static function (string $table, string $column, array $ids) use (&$calls): iterable {
            $calls[] = [$table, $column, $ids];
            if ($table === 'transfers' && $column === 'expense_transaction_id') {
                yield ['id' => '9', 'company_id' => '1', 'expense_transaction_id' => '5', 'income_transaction_id' => '77'];
            }
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $built = (new AkauntingDatabaseBundleConverter())->convertPage(1, 'transactions', [$leg, $plain], $lookup,
            'synthetic-alpha:1', self::CUTOFF, $report)['settlements'];
        $this->assertSame([], $built[0]['money']);
        $this->assertSame('unsupported_transfer_leg', $built[0]['fields']->absent->amount);
        $this->assertSame('10000', $built[1]['money'][0]['minor']);
        $this->assertStringNotContainsString('lfa-transfer-leg', json_encode($built, JSON_THROW_ON_ERROR));
        $this->assertContains(['transfers', 'expense_transaction_id', ['5', '6']], $calls);
        $this->assertContains(['transfers', 'income_transaction_id', ['5', '6']], $calls);
    }

    public function testStreamedMovementsAreAdditiveAndOnlyForProvenOrdinaryRows(): void {
        $x = self::masterData();
        $base = ['account_id' => '1', 'currency_code' => 'USD', 'currency_rate' => '1', 'parent_id' => '0',
            'paid_at' => '2026-01-05 00:00:00', 'description' => 'Synthetic note'];
        $tx = static fn(string $id, array $over = []): array => self::row('transactions',
            $over + ['id' => $id, 'type' => 'income', 'amount' => '20.00'] + $base);
        $x['companies'][1]['transactions'] = [
            $tx('1'),
            $tx('2', ['type' => 'expense', 'amount' => '3.25']),
            $tx('3', ['document_id' => '9']),
            $tx('4', ['description' => "\u{2003} "]),
            $tx('5', ['currency_code' => 'EUR']),
            $tx('6', ['deleted_at' => '2026-01-06 00:00:00']),
            $tx('7', ['amount' => '0.0050']),
            $tx('8', ['paid_at' => '2026-12-02 00:00:00']),
            $tx('9'),
        ];
        $x['companies'][1]['transfers'] = [self::row('transfers', ['id' => '1',
            'expense_transaction_id' => '9', 'income_transaction_id' => '77'])];
        $source = $x['companies'][1];
        $lookup = static function (string $table, string $column, array $ids) use ($source): iterable {
            yield from array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
        };
        $ev = self::evidence()[0];
        unset($ev['company']);
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $converter = new AkauntingDatabaseBundleConverter();
        $page = $source['transactions'];
        $plain = $converter->convertPage(1, 'transactions', $page, $lookup, 'synthetic-alpha:1',
            self::CUTOFF, $report, $ev);
        $this->assertArrayNotHasKey('movements', $plain, 'derivation is opt-in');
        $built = $converter->convertPage(1, 'transactions', $page, $lookup, 'synthetic-alpha:1',
            self::CUTOFF, $report, $ev, null, true);
        // Raw settlements are identical with and without the projection.
        $this->assertSame(json_encode($plain['settlements']), json_encode($built['settlements']));
        $this->assertCount(9, $built['settlements']);
        $this->assertSame(['1', '2'], array_column($built['movements'], 'id'));
        [$in, $out] = $built['movements'];
        $this->assertSame(['Synthetic note', 'source'],
            [$in['fields']->description, $in['fields']->evidence->description_source]);
        $texts = [$tx('10', ['description' => null]), $tx('11', ['description' => str_repeat('é', 300)]),
            $tx('12', ['description' => " Line one\r\n\tline\u{00A0}two  "]),
            $tx('14', ['description' => '']), $tx('15', ['description' => str_repeat('é', 255)]),
            $tx('16', ['description' => str_repeat('é', 256)])];
        $textReport = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $textPage = $converter->convertPage(1, 'transactions', $texts, $lookup, 'synthetic-alpha:1',
            self::CUTOFF, $textReport, $ev, null, true);
        $this->assertSame(['10', '11', '12', '14', '15', '16'], array_column($textPage['movements'], 'id'));
        [, , , $empty, $exact, $over] = $textPage['movements'];
        $this->assertSame(['Akaunting transaction AKA-TX-14', 'derived_from_transaction_id'],
            [$empty['fields']->description, $empty['fields']->evidence->description_source]);
        // 255 characters (510 bytes) are copied unchanged; 256 are cut.
        $this->assertSame([str_repeat('é', 255), 'source'],
            [$exact['fields']->description, $exact['fields']->evidence->description_source]);
        $this->assertSame([str_repeat('é', 254) . '…', 'truncated_from_source'],
            [$over['fields']->description, $over['fields']->evidence->description_source]);
        $this->assertArrayNotHasKey('movements', $textReport['derivedWithheld'] ?? []);
        [$absent, $long, $control] = $textPage['movements'];
        // Absent text: deterministic, derived only from the transaction id.
        $this->assertSame(['Akaunting transaction AKA-TX-10', 'derived_from_transaction_id'],
            [$absent['fields']->description, $absent['fields']->evidence->description_source]);
        // Over 255 characters: cut on a character boundary to 254 plus an ellipsis (255 characters).
        $this->assertSame([str_repeat('é', 254) . '…', 'truncated_from_source'],
            [$long['fields']->description, $long['fields']->evidence->description_source]);
        $this->assertSame(255, mb_strlen($long['fields']->description, 'UTF-8'));
        // Control characters and whitespace runs become one space; the ends are trimmed.
        $this->assertSame(['Line one line two', 'normalized_from_source'],
            [$control['fields']->description, $control['fields']->evidence->description_source]);
        // The observed value stays whole in the raw settlement row.
        $raw = array_column($textPage['settlements'], null, 'id');
        $this->assertStringContainsString(str_repeat('é', 300), json_encode($raw['11'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('bank_evidence', $in['kind']);
        $this->assertSame('librefinance.neutral.movement.v1', $in['fields']->layout);
        $this->assertSame($in['id'], $in['fields']->origin_id);
        $this->assertSame($out['id'], $out['fields']->origin_id);
        $this->assertSame('2026-01-05', $in['fields']->date);
        $this->assertSame(['in', 'out'], [$in['fields']->direction, $out['fields']->direction]);
        $this->assertSame([['role' => 'amount', 'minor' => '2000', 'currency' => 'USD', 'scale' => 2]], $in['money']);
        $this->assertSame('325', $out['money'][0]['minor']);
        $this->assertSame([['workspaceId' => 'synthetic-alpha:1', 'resource' => 'accounts', 'id' => '1',
            'role' => 'account', 'type' => 'reference']], $in['references']);
        $withheld = $report['derivedWithheld']['movements'];
        ksort($withheld);
        $this->assertSame(['amount_unqualified' => 1, 'currency_unproven' => 1, 'date_unqualified' => 1,
            'description_unqualified' => 1, 'document_linked' => 1, 'shape_or_transfer_claim' => 1,
            'state_not_active' => 1], $withheld);
        // Without declared company evidence nothing is derived.
        $none = $converter->convertPage(1, 'transactions', $page, $lookup, 'synthetic-alpha:1',
            self::CUTOFF, $report, null, null, true);
        $this->assertArrayNotHasKey('movements', $none);
        $this->assertStringNotContainsString('lfa-transfer-leg', json_encode($built, JSON_THROW_ON_ERROR));
    }

    /** @return array{0:array<string,list<array<string,mixed>>>,1:array<string,mixed>} derived page of all transactions */
    private function deriveTransactions(array $x): array {
        // Give the plain rows a source description so they keep source text; leave legs alone.
        foreach ($x['companies'][1]['transactions'] as &$tx) {
            if (in_array($tx['type'], ['income', 'expense'], true) && ($tx['description'] ?? null) === null) {
                $tx['description'] = 'Synthetic note ' . $tx['id'];
            }
        }
        unset($tx);
        $source = $x['companies'][1];
        $lookup = static function (string $table, string $column, array $ids) use ($source): iterable {
            $rows = array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
            usort($rows, static fn(array $a, array $b): int =>
                [(int)$a[$column], (int)$a['id']] <=> [(int)$b[$column], (int)$b['id']]);
            yield from $rows;
        };
        $ev = self::evidence()[0];
        unset($ev['company']);
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $built = (new AkauntingDatabaseBundleConverter())->convertPage(1, 'transactions', $source['transactions'],
            $lookup, 'synthetic-alpha:1', self::CUTOFF, $report, $ev, null, true);
        return [$built, $report];
    }

    /** @return array{0:array<string,list<array<string,mixed>>>,1:array<string,mixed>} derived page of all documents */
    private function deriveDocuments(array $x): array {
        $source = $x['companies'][1];
        $lookup = static function (string $table, string $column, array $ids) use ($source): iterable {
            $rows = array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
            usort($rows, static fn(array $a, array $b): int =>
                [(int)$a[$column], (int)$a['id']] <=> [(int)$b[$column], (int)$b['id']]);
            yield from $rows;
        };
        $ev = self::evidence()[0];
        unset($ev['company']);
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $built = (new AkauntingDatabaseBundleConverter())->convertPage(1, 'documents', $source['documents'],
            $lookup, 'synthetic-alpha:1', self::CUTOFF, $report, $ev, null, true);
        return [$built, $report];
    }

    public function testLiveLineLookupStaysWithinOneSourcePage(): void {
        // The extractor refuses a live-line bound above one page; 22-line documents must still qualify.
        $x = self::positive('bill');
        $template = $x['companies'][1]['document_items'][0];
        $x['companies'][1]['document_items'] = [];
        for ($i = 1; $i <= 22; $i++) {
            $x['companies'][1]['document_items'][] = ['id' => (string)$i, 'price' => '1.0000', 'total' => '1.0000']
                + $template;
        }
        foreach ($x['companies'][1]['document_totals'] as &$total) {
            if ($total['code'] !== 'tax') $total['amount'] = '22.0000';
        }
        unset($total);
        $x['companies'][1]['documents'][0]['amount'] = '22.0000';
        $source = $x['companies'][1];
        $limits = [];
        $lookup = static function (string $table, string $column, array $ids, ?int $limit = null) use ($source, &$limits): iterable {
            if ($limit !== null) $limits[] = $limit;
            $rows = array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
            usort($rows, static fn(array $a, array $b): int => [(int)$a[$column], (int)$a['id']] <=> [(int)$b[$column], (int)$b['id']]);
            yield from $limit === null ? $rows : array_slice($rows, 0, $limit);
        };
        $ev = self::evidence()[0];
        unset($ev['company']);
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $built = (new AkauntingDatabaseBundleConverter())->convertPage(1, 'documents', $source['documents'],
            $lookup, 'synthetic-alpha:1', self::CUTOFF, $report, $ev, null, true);
        $this->assertNotSame([], $limits);
        foreach ($limits as $limit) {
            $this->assertLessThanOrEqual(\OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema::PAGE, $limit);
        }
        $this->assertNotNull($built['bills'][0]['fields']->layout ?? null);
    }

    private static function historicalFixture(string $kind = 'bill'): array {
        $x = self::positive($kind);
        $x['companies'][1]['accounts'][0]['type'] = 'bank';
        $x['companies'][1]['transactions'] = [
            self::row('transactions', ['id' => '1', 'type' => $kind === 'bill' ? 'expense' : 'income',
                'amount' => '12.5000', 'currency_code' => 'USD', 'currency_rate' => '1', 'account_id' => '1',
                'document_id' => '1', 'paid_at' => '2026-03-05 00:00:00', 'parent_id' => '0']),
        ];
        return $x;
    }

    public function testReconciliationClosingsAreDerivedAsReadOnlyStatementHistory(): void {
        $x = self::masterData();
        $x['companies'][1]['accounts'][0]['type'] = 'bank';
        $rec = static fn(string $id, array $over = []): array => self::row('reconciliations', $over + ['id' => $id,
            'account_id' => '1', 'started_at' => '2026-01-01 00:00:00', 'ended_at' => '2026-01-31 23:59:59',
            'closing_balance' => '-12.3400', 'transactions' => '[]', 'reconciled' => '1']);
        $x['companies'][1]['reconciliations'] = [
            $rec('1'),
            $rec('2', ['reconciled' => '0', 'started_at' => null, 'closing_balance' => '0.0000']),
            $rec('3', ['deleted_at' => '2026-02-01 10:00:00']),
            $rec('4', ['account_id' => '404']),
            $rec('5', ['started_at' => '2026-02-01 00:00:00']),
            $rec('6', ['closing_balance' => '1.00005']),
            $rec('7', ['ended_at' => '2026-12-02 00:00:00']),
            $rec('8', ['reconciled' => '2']),
        ];
        $source = $x['companies'][1];
        $lookup = static function (string $table, string $column, array $ids) use ($source): iterable {
            yield from array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
        };
        $ev = self::evidence()[0];
        unset($ev['company']);
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $converter = new AkauntingDatabaseBundleConverter();
        $page = $source['reconciliations'];
        $plain = $converter->convertPage(1, 'reconciliations', $page, $lookup, 'synthetic-alpha:1',
            self::CUTOFF, $report, $ev);
        $this->assertArrayNotHasKey('statement_closings', $plain, 'derivation is opt-in');
        $built = $converter->convertPage(1, 'reconciliations', $page, $lookup, 'synthetic-alpha:1',
            self::CUTOFF, $report, $ev, null, true);
        // The raw reconciliation rows are identical with and without the projection.
        $this->assertSame(json_encode($plain['reconciliations']), json_encode($built['reconciliations']));
        $this->assertSame(['1', '2', '3'], array_column($built['statement_closings'], 'id'));
        [$one, $two, $three] = $built['statement_closings'];
        $this->assertSame(['librefinance.neutral.statement_closing.v1', '1', '2026-01-01', '2026-01-31', true],
            [$one['fields']->layout, $one['fields']->origin_id, $one['fields']->period_from,
                $one['fields']->period_through, $one['fields']->reconciled]);
        $this->assertSame([['role' => 'closing', 'minor' => '-1234', 'currency' => 'USD', 'scale' => 2]], $one['money']);
        $this->assertSame([['workspaceId' => 'synthetic-alpha:1', 'resource' => 'accounts', 'id' => '1',
            'role' => 'account', 'type' => 'reference']], $one['references']);
        $this->assertSame('active', $one['state']);
        $this->assertFalse(isset($two['fields']->period_from));
        $this->assertSame([false, '0'], [$two['fields']->reconciled, $two['money'][0]['minor']]);
        $this->assertSame(['archived', '2026-02-01T10:00:00Z'], [$three['state'], $three['fields']->source_deleted_at]);
        $this->assertSame(['account_unproven' => 1, 'period_unqualified' => 2, 'amount_unqualified' => 1,
            'reconciled_unqualified' => 1], $report['derivedWithheld']['statement_closings']);
    }

    public function testPaymentsOfAWithheldActiveDocumentEnterAsStandaloneMovements(): void {
        foreach (['bill' => ['out', 'bills'], 'invoice' => ['in', 'invoices']] as $kind => [$direction, $resource]) {
            $x = self::historicalFixture($kind);
            // The document total no longer matches its lines: the document itself is withheld.
            $x['companies'][1]['documents'][0]['amount'] = '99.0000';
            [$built, $report] = $this->deriveDocuments($x);
            $this->assertNull($built[$resource][0]['fields']->layout ?? null);
            $this->assertArrayNotHasKey('historical_payments', $built);
            $this->assertSame(['1'], array_column($built['movements'] ?? [], 'id'));
            $movement = $built['movements'][0];
            $this->assertSame('librefinance.neutral.movement.v1', $movement['fields']->layout);
            $this->assertSame($direction, $movement['fields']->direction);
            $this->assertSame('withheld_document_payment', $movement['fields']->evidence->method);
            $this->assertSame('1', $movement['fields']->evidence->withheld_document_id);
            $this->assertSame([['role' => 'amount', 'minor' => '1250', 'currency' => 'USD', 'scale' => 2]],
                $movement['money']);
            // A qualified document keeps its payments as historical payments only.
            [$qualified] = $this->deriveDocuments(self::historicalFixture($kind));
            $this->assertArrayNotHasKey('movements', $qualified);
            // A draft document emits no cash.
            $draft = $x;
            $draft['companies'][1]['documents'][0]['status'] = 'draft';
            [$none] = $this->deriveDocuments($draft);
            $this->assertArrayNotHasKey('movements', $none);
            // More than 100 related transactions: none is emitted and the group is reported, never partial.
            $big = $x;
            $template = $big['companies'][1]['transactions'][0];
            $big['companies'][1]['transactions'] = [];
            for ($i = 1; $i <= 101; $i++) {
                $big['companies'][1]['transactions'][] = ['id' => (string)$i, 'amount' => '0.0100'] + $template;
            }
            [$capped, $cappedReport] = $this->deriveDocuments($big);
            $this->assertArrayNotHasKey('movements', $capped);
            $this->assertSame(1, $cappedReport['derivedWithheld']['movements']['withheld_document_group_over_limit'] ?? null);
        }
    }

    public function testHistoricalPaymentsProjectTheProvenGroupAndWithholdAnythingUnproven(): void {
        foreach (['bill' => ['out', 'bills', 'bill'], 'invoice' => ['in', 'invoices', 'invoice']] as $kind => [$direction, $resource, $role]) {
            [$built, $report] = $this->deriveDocuments(self::historicalFixture($kind));
            $this->assertNotNull($built[$resource][0]['fields']->layout ?? null);
            $this->assertSame(['1'], array_column($built['historical_payments'], 'id'));
            $payment = $built['historical_payments'][0];
            $this->assertSame('settlement', $payment['kind']);
            $this->assertSame('active', $payment['state']);
            $this->assertSame('librefinance.neutral.historical_payment.v1', $payment['fields']->layout);
            $this->assertSame('1', $payment['fields']->origin_id);
            $this->assertSame('2026-03-05', $payment['fields']->date);
            $this->assertSame($direction, $payment['fields']->direction);
            $this->assertSame([['role' => 'amount', 'minor' => '1250', 'currency' => 'USD', 'scale' => 2]], $payment['money']);
            $this->assertSame([
                ['workspaceId' => 'synthetic-alpha:1', 'resource' => 'accounts', 'id' => '1', 'role' => 'account', 'type' => 'reference'],
                ['workspaceId' => 'synthetic-alpha:1', 'resource' => $resource, 'id' => '1', 'role' => $role, 'type' => 'reference'],
            ], $payment['references']);
            $this->assertArrayNotHasKey('historical_payments', $report['derivedWithheld'] ?? []);
            [$again] = $this->deriveDocuments(self::historicalFixture($kind));
            $this->assertEquals($built['historical_payments'], $again['historical_payments'], 'replay is identical');
        }
        $cases = [
            'account_unproven' => static function (array $x): array {
                $x['companies'][1]['transactions'][0]['account_id'] = '9'; // no such account
                return $x;
            },
            'account_unproven_type' => static function (array $x): array {
                $x['companies'][1]['accounts'][0]['type'] = 'credit_card';
                return $x;
            },
            'currency_unproven' => static function (array $x): array {
                $x['companies'][1]['transactions'][0]['currency_rate'] = '2';
                return $x;
            },
        ];
        foreach ($cases as $reason => $mutate) {
            [$built, $report] = $this->deriveDocuments($mutate(self::historicalFixture()));
            $this->assertArrayNotHasKey('historical_payments', $built, $reason);
            $expected = str_starts_with($reason, 'account_unproven') ? 'account_unproven' : $reason;
            $this->assertSame([$expected => 1], $report['derivedWithheld']['historical_payments'], $reason);
        }
        // A soft-deleted payment is outside the paid proof: it is skipped and the proven payment stays.
        $deleted = self::historicalFixture();
        $deleted['companies'][1]['transactions'][] = self::row('transactions', ['id' => '2', 'type' => 'expense',
            'amount' => '1.0000', 'currency_code' => 'USD', 'currency_rate' => '1', 'account_id' => '1',
            'document_id' => '1', 'paid_at' => '2026-03-06 00:00:00', 'parent_id' => '0',
            'deleted_at' => '2026-03-07 00:00:00']);
        [$built, $report] = $this->deriveDocuments($deleted);
        $this->assertSame(['1'], array_column($built['historical_payments'], 'id'), 'deleted payment skipped');
        $this->assertArrayNotHasKey('historical_payments', $report['derivedWithheld'] ?? []);
        $x = self::historicalFixture();
        [$none] = (function () use ($x): array {
            $source = $x['companies'][1];
            $lookup = static fn(string $t, string $c, array $ids): iterable => array_values(array_filter(
                $source[$t] ?? [], static fn(array $r): bool => in_array((string)$r[$c], $ids, true)));
            $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
            return [(new AkauntingDatabaseBundleConverter())->convertPage(1, 'documents', $source['documents'],
                $lookup, 'synthetic-alpha:1', self::CUTOFF, $report, null, null, true)];
        })();
        $this->assertArrayNotHasKey('historical_payments', $none, 'nothing is derived without declared evidence');
    }

    public function testOnlyRootCategoriesNameTheCashCounterAccountOfTheirKind(): void {
        $x = self::sample();
        $x['companies'][1]['categories'][] = self::row('categories', ['id' => '3', 'code' => 'OUT',
            'name' => 'Costs', 'type' => 'expense']);
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $byId = array_column(self::records($result, 'categories'), null, 'id');
        $this->assertSame('AKA-RECEITAS', $byId['1']['fields']['account_code']);
        $this->assertSame('AKA-DESPESAS', $byId['3']['fields']['account_code']);
        // A child inherits its root's account in the core: it names none of its own.
        $this->assertArrayNotHasKey('account_code', $byId['2']['fields']);
    }

    public function testCashRowsCarryOnlyTheirOwnIncomeOrExpenseCategoryArchivedIncluded(): void {
        $x = self::masterData();
        $x['companies'][1]['categories'] = [
            self::row('categories', ['id' => '1', 'code' => 'INC', 'name' => 'Income', 'type' => 'income']),
            self::row('categories', ['id' => '2', 'code' => 'OLD', 'name' => 'Old', 'type' => 'expense',
                'deleted_at' => '2026-01-01 00:00:00']),
            self::row('categories', ['id' => '3', 'code' => 'TRF', 'name' => 'Transfer', 'type' => 'other']),
            self::row('categories', ['id' => '4', 'code' => 'EXP', 'name' => 'Expense', 'type' => 'expense']),
        ];
        $base = ['account_id' => '1', 'currency_code' => 'USD', 'currency_rate' => '1', 'parent_id' => '0',
            'paid_at' => '2026-01-05 00:00:00', 'description' => 'Synthetic note', 'amount' => '5.00'];
        $x['companies'][1]['transactions'] = [
            self::row('transactions', ['id' => '1', 'type' => 'income', 'category_id' => '1'] + $base),
            // A refund: an outflow on an income category keeps its own category (cash basis follows the row).
            self::row('transactions', ['id' => '2', 'type' => 'expense', 'category_id' => '1'] + $base),
            self::row('transactions', ['id' => '3', 'type' => 'expense', 'category_id' => '2'] + $base),
            self::row('transactions', ['id' => '4', 'type' => 'expense', 'category_id' => '3'] + $base),
            self::row('transactions', ['id' => '5', 'type' => 'expense', 'category_id' => '99'] + $base),
            self::row('transactions', ['id' => '6', 'type' => 'expense'] + $base),
            self::row('transactions', ['id' => '7', 'type' => 'expense', 'category_id' => '4'] + $base),
        ];
        [$built, $report] = $this->deriveTransactions($x);
        // Every row stays emitted: a missing category never withholds bank evidence.
        $this->assertSame(['1', '2', '3', '4', '5', '6', '7'], array_column($built['movements'], 'id'));
        $categoryOf = static fn(array $m): ?string => array_values(array_filter($m['references'],
            static fn(array $r): bool => $r['role'] === 'category'))[0]['id'] ?? null;
        $this->assertSame(['1', '1', '2', null, null, null, '4'], array_map($categoryOf, $built['movements']));
        $this->assertSame(['workspaceId' => 'synthetic-alpha:1', 'resource' => 'categories', 'id' => '4',
            'role' => 'category', 'type' => 'reference'], $built['movements'][6]['references'][1]);
        $uncategorized = $report['derivedUncategorized']['movements'];
        ksort($uncategorized);
        $this->assertSame(['category_missing' => 2, 'category_type_unsupported' => 1],
            $uncategorized);
        $this->assertArrayNotHasKey('movements', $report['derivedWithheld'] ?? []);
        // A category that is neither income nor expense names the one clearing account instead.
        $counterOf = static fn(array $m): ?string => ((array)$m['fields'])['counter_account_code'] ?? null;
        $this->assertSame([null, null, null, 'AKA-COMPENSACAO', null, null, null],
            array_map($counterOf, $built['movements']));
        // The category is part of the row version: re-categorising at the source is a new version.
        $moved = $x;
        $moved['companies'][1]['transactions'][6]['category_id'] = '1';
        [$again] = $this->deriveTransactions($moved);
        $this->assertNotSame($built['movements'][6]['version'], $again['movements'][6]['version']);
        $this->assertSame($built['movements'][0]['version'], $again['movements'][0]['version']);

        // Historical payments: the payment transaction's own category, same rule.
        foreach (['7' => '7', '8' => '8', '9' => null] as $category => $expected) {
            $h = self::historicalFixture();
            $h['companies'][1]['categories'][] = self::row('categories', ['id' => '7', 'code' => 'PAY',
                'name' => 'Pay', 'type' => 'expense']);
            $h['companies'][1]['categories'][] = self::row('categories', ['id' => '8', 'code' => 'GONE',
                'name' => 'Gone', 'type' => 'expense', 'deleted_at' => '2026-01-01 00:00:00']);
            $h['companies'][1]['transactions'][0]['category_id'] = (string)$category;
            [$built, $report] = $this->deriveDocuments($h);
            $this->assertSame(['1'], array_column($built['historical_payments'], 'id'));
            $this->assertSame($expected, $categoryOf($built['historical_payments'][0]));
            $this->assertSame($expected === null ? ['category_missing' => 1] : [],
                $report['derivedUncategorized']['historical_payments'] ?? []);
            $this->assertArrayNotHasKey('historical_payments', $report['derivedWithheld'] ?? []);
        }
    }

    public function testStreamedTransferLegsProjectOnlyACompleteUniquePairAndNeverDoubleCount(): void {
        $x = self::transferData();
        $x['companies'][1]['transactions'][2]['description'] = 'Synthetic transfer out';
        [$built, $report] = $this->deriveTransactions($x);
        $this->assertSame(['3', '4'], array_column($built['transfer_legs'], 'id'), 'same ids as the raw transactions');
        $this->assertSame(['1', '2'], array_column($built['movements'], 'id'), 'no leg is also an ordinary movement');
        $this->assertCount(4, $built['settlements'], 'raw source rows are unchanged by the projection');
        [$out, $in] = $built['transfer_legs'];
        $this->assertSame('librefinance.neutral.transfer_leg.v1', $out['fields']->layout);
        $this->assertSame(['3', '2026-01-03', 'out', 'Synthetic transfer out'],
            [$out['fields']->origin_id, $out['fields']->date, $out['fields']->direction, $out['fields']->description]);
        $this->assertSame(['4', '2026-01-03', 'in'],
            [$in['fields']->origin_id, $in['fields']->date, $in['fields']->direction]);
        // Absent source description: deterministic text from the transfer id, provenance marked.
        $this->assertSame('Transfer AKA-TR-1', $in['fields']->description);
        $this->assertSame('source', $out['fields']->evidence->description_source);
        $this->assertSame('derived_from_transfer_id', $in['fields']->evidence->description_source);
        $this->assertFalse($in['fields']->evidence->source_attested);
        $this->assertSame(['1', '3'], [$in['fields']->evidence->transfer_id, $in['fields']->evidence->counterpart_id]);
        $this->assertSame(['1', '4'], [$out['fields']->evidence->transfer_id, $out['fields']->evidence->counterpart_id]);
        $this->assertSame([['role' => 'amount', 'minor' => '1000', 'currency' => 'USD', 'scale' => 2]], $out['money']);
        $this->assertSame($out['money'], $in['money']);
        $this->assertSame([
            ['workspaceId' => 'synthetic-alpha:1', 'resource' => 'accounts', 'id' => '1', 'role' => 'account', 'type' => 'reference'],
            ['workspaceId' => 'synthetic-alpha:1', 'resource' => 'transfer_legs', 'id' => '4', 'role' => 'counterpart', 'type' => 'reference'],
        ], $out['references']);
        $this->assertSame([
            ['workspaceId' => 'synthetic-alpha:1', 'resource' => 'accounts', 'id' => '2', 'role' => 'account', 'type' => 'reference'],
            ['workspaceId' => 'synthetic-alpha:1', 'resource' => 'transfer_legs', 'id' => '3', 'role' => 'counterpart', 'type' => 'reference'],
        ], $in['references']);
        $this->assertArrayNotHasKey('transfer_legs', $report['derivedWithheld'] ?? []);
        $this->assertStringNotContainsString('lfa-', json_encode($built, JSON_THROW_ON_ERROR));
        // Exact replay: identical versions and bytes.
        [$again] = $this->deriveTransactions($x);
        $this->assertSame(json_encode($built, JSON_THROW_ON_ERROR), json_encode($again, JSON_THROW_ON_ERROR));
    }

    public function testTransferLegDescriptionsAreNormalizedForBothLegsOrWithheldForBoth(): void {
        $x = self::transferData();
        $x['companies'][1]['transactions'][2]['description'] = str_repeat('word ', 60);
        $x['companies'][1]['transactions'][3]['description'] = "Synthetic\ntransfer in";
        [$built, $report] = $this->deriveTransactions($x);
        $this->assertSame(['3', '4'], array_column($built['transfer_legs'], 'id'));
        [$out, $in] = $built['transfer_legs'];
        $this->assertSame([rtrim(substr(str_repeat('word ', 60), 0, 254)) . '…', 'truncated_from_source'],
            [$out['fields']->description, $out['fields']->evidence->description_source]);
        $this->assertSame(['Synthetic transfer in', 'normalized_from_source'],
            [$in['fields']->description, $in['fields']->evidence->description_source]);
        $this->assertArrayNotHasKey('transfer_legs', $report['derivedWithheld'] ?? []);
        // Text left empty by normalization withholds BOTH legs, never only one.
        $x['companies'][1]['transactions'][3]['description'] = "\u{3000}\t";
        [$built, $report] = $this->deriveTransactions($x);
        $this->assertArrayNotHasKey('transfer_legs', $built);
        $withheld = $report['derivedWithheld']['transfer_legs'];
        ksort($withheld);
        $this->assertSame(['counterpart_description_unqualified' => 1, 'description_unqualified' => 1], $withheld);
    }

    public function testPartialOrAmbiguousTransferWithholdsBothLegs(): void {
        $cases = [
            'amount mismatch' => static function (array &$r): void { $r['transactions'][3]['amount'] = '10.01'; },
            'unresolved counterpart' => static function (array &$r): void { $r['transfers'][0]['income_transaction_id'] = '99'; },
            'shared leg' => static function (array &$r): void {
                $r['transfers'][] = self::row('transfers', ['id' => '2', 'expense_transaction_id' => '3',
                    'income_transaction_id' => '4']);
            },
            'competing claim on the counterpart' => static function (array &$r): void {
                $r['transactions'][] = self::row('transactions', ['id' => '5', 'type' => 'expense-transfer',
                    'account_id' => '1', 'currency_code' => 'USD', 'currency_rate' => '1', 'amount' => '10.00',
                    'paid_at' => '2026-01-03 00:00:00']);
                $r['transfers'][] = self::row('transfers', ['id' => '2', 'expense_transaction_id' => '5',
                    'income_transaction_id' => '4']);
            },
            'same account' => static function (array &$r): void { $r['transactions'][3]['account_id'] = '1'; },
            'split leg' => static function (array &$r): void { $r['transactions'][2]['split_id'] = '5'; },
            'deleted transfer' => static function (array &$r): void { $r['transfers'][0]['deleted_at'] = '2026-02-01 00:00:00'; },
            'deleted leg' => static function (array &$r): void { $r['transactions'][3]['deleted_at'] = '2026-02-01 00:00:00'; },
            'non-unit rate' => static function (array &$r): void { $r['transactions'][3]['currency_rate'] = '1.5'; },
            'ambiguous amount' => static function (array &$r): void {
                $r['transactions'][2]['amount'] = '10.00001';
                $r['transactions'][3]['amount'] = '10.00001';
            },
            'zero amount' => static function (array &$r): void {
                $r['transactions'][2]['amount'] = '0.00';
                $r['transactions'][3]['amount'] = '0.00';
            },
            'counterpart on the cutoff day' => static function (array &$r): void {
                $r['transactions'][3]['paid_at'] = '2026-12-02 00:00:00';
            },
            'counterpart date invalid' => static function (array &$r): void { $r['transactions'][3]['paid_at'] = '2026-02-30 00:00:00'; },
            // The destination refuses a pair booked on two different days.
            'counterpart on another day' => static function (array &$r): void { $r['transactions'][3]['paid_at'] = '2026-01-04 00:00:00'; },
            'counterpart account deleted' => static function (array &$r): void {
                $r['accounts'][1]['deleted_at'] = '2026-02-01 00:00:00';
            },
            'counterpart account other currency' => static function (array &$r): void {
                $r['accounts'][1]['currency_code'] = 'EUR';
            },
            // Each leg's own description rule must withhold the pair as a whole, never one side.
            'income description unqualified' => static function (array &$r): void {
                $r['transactions'][3]['description'] = "\u{3000} ";
            },
            'expense description unqualified' => static function (array &$r): void {
                $r['transactions'][2]['description'] = "\t\r\n";
            },
        ];
        foreach ($cases as $name => $mutate) {
            $x = self::transferData();
            $mutate($x['companies'][1]);
            [$built] = $this->deriveTransactions($x);
            $this->assertSame([], array_column($built['transfer_legs'] ?? [], 'id'), $name);
            $this->assertSame(['1', '2'], array_column($built['movements'] ?? [], 'id'), $name . ' (no ordinary movement from a leg)');
        }
        // A fully qualified pair is still emitted in the same harness.
        [$built] = $this->deriveTransactions(self::transferData());
        $this->assertSame(['3', '4'], array_column($built['transfer_legs'], 'id'));
    }

    public function testManyPaymentsKeepExactTotalAndBoundedEvidence(): void {
        $x = self::positive();
        $ids = [];
        $x['companies'][1]['transactions'] = [];
        for ($i = 1; $i <= 101; ++$i) {
            $ids[] = (string)$i;
            $x['companies'][1]['transactions'][] = self::row('transactions', [
                'id' => (string)$i, 'type' => 'expense', 'amount' => '0.0100',
                'currency_code' => 'USD', 'currency_rate' => '1', 'account_id' => '1',
                'document_id' => '1', 'paid_at' => '2026-03-05 00:00:00', 'parent_id' => '0',
            ]);
        }
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $bill = self::records($result, 'bills')[0];
        $this->assertSame('librefinance.neutral.bill.v1', $bill['fields']['layout']);
        $this->assertSame('101', array_column($bill['money'], 'minor', 'role')['paid']);
        $this->assertSame(101, $bill['fields']['evidence']['document']['payment_count']);
        $this->assertSame(hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR)),
            $bill['fields']['evidence']['document']['payment_ids_sha256']);
        $this->assertCount(101, self::records($result, 'settlements'));
        $this->assertArrayNotHasKey('payments', $bill['fields']['evidence']['document']);
    }

    public function testSimpleBillIsQualifiedWithDeclaredEvidenceAndProvenPaidAmount(): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::positive(), 'synthetic-alpha', self::evidence());
        $this->assertSame('complete', $result['inspection']['status']);
        $bill = self::records($result, 'bills')[0];
        $this->assertSame('librefinance.neutral.bill.v1', $bill['fields']['layout']);
        $this->assertSame(['DOC-1', '2026-03-01', '2026-03-31', 'partial', 'BR'],
            [$bill['fields']['number'], $bill['fields']['issue_on'], $bill['fields']['due_on'],
                $bill['fields']['status'], $bill['fields']['country']]);
        $this->assertArrayNotHasKey('region', $bill['fields']);
        $this->assertSame([['role' => 'total', 'minor' => '3000', 'currency' => 'USD', 'scale' => 2],
            ['role' => 'subtotal', 'minor' => '3000', 'currency' => 'USD', 'scale' => 2],
            ['role' => 'tax', 'minor' => '0', 'currency' => 'USD', 'scale' => 2],
            ['role' => 'paid', 'minor' => '1250', 'currency' => 'USD', 'scale' => 2]], $bill['money']);
        $this->assertSame([['workspaceId' => 'synthetic-alpha:1', 'resource' => 'contacts', 'id' => '1',
            'role' => 'supplier', 'type' => 'reference'],
            // The resolved source category classifies the document (the core decides whether it is carried).
            ['workspaceId' => 'synthetic-alpha:1', 'resource' => 'categories', 'id' => '1',
            'role' => 'category', 'type' => 'reference']], $bill['references']);
        $this->assertSame('30.0000', $bill['fields']['observed']['amount']);
        $this->assertSame('administrator_declared', $bill['fields']['evidence']['document']['jurisdiction']);
        $this->assertSame(1, $bill['fields']['evidence']['document']['payment_count']);
        $this->assertSame(hash('sha256', '["1"]'), $bill['fields']['evidence']['document']['payment_ids_sha256']);
        $lines = self::records($result, 'bill_lines');
        $this->assertCount(2, $lines);
        $this->assertSame('librefinance.neutral.bill_line.v1', $lines[0]['fields']['layout']);
        $this->assertSame('1', $lines[0]['fields']['quantity']);
        $this->assertSame('none', $lines[0]['fields']['tax_evidence']);
        $this->assertSame('Line 1', $lines[0]['fields']['description']);
        $this->assertSame([['role' => 'unit_price', 'minor' => '1000', 'currency' => 'USD', 'scale' => 2],
            ['role' => 'discount', 'minor' => '0', 'currency' => 'USD', 'scale' => 2]], $lines[0]['money']);
        $this->assertSame([['workspaceId' => 'synthetic-alpha:1', 'resource' => 'bills', 'id' => '1',
            'role' => 'bill', 'type' => 'parent']], $lines[0]['references']);
        $this->assertSame(1, $result['report']['qualified']['bills']);
        $this->assertSame(2, $result['report']['qualified']['bill_lines']);
        $this->assertFalse($result['inspection']['applyAuthorized']);
        $again = (new AkauntingDatabaseBundleConverter())->convert(self::positive(), 'synthetic-alpha', self::evidence());
        $this->assertSame($result['manifest'], $again['manifest']);
    }

    public function testExactWholeQuantitiesPreserveUnitPricesAndDocumentTotals(): void {
        foreach (['bill', 'invoice'] as $kind) {
            $x = self::positive($kind);
            $x['companies'][1]['document_items'][0]['quantity'] = '2.0000';
            $x['companies'][1]['document_items'][0]['price'] = '5.0000';
            $x['companies'][1]['document_items'][1]['quantity'] = '4';
            $x['companies'][1]['document_items'][1]['price'] = '5.0000';
            $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
            $document = self::records($result, $kind . 's')[0];
            $this->assertSame('librefinance.neutral.' . $kind . '.v1', $document['fields']['layout'] ?? null);
            $this->assertSame('3000', array_column($document['money'], 'minor', 'role')['total']);
            $this->assertSame('1250', array_column($document['money'], 'minor', 'role')['paid']);
            $lines = self::records($result, $kind . '_lines');
            $this->assertSame(['2', '4'], array_column(array_column($lines, 'fields'), 'quantity'));
            foreach ($lines as $line) {
                $this->assertSame('500', array_column($line['money'], 'minor', 'role')['unit_price']);
            }
            $this->assertSame('2.0000', $lines[0]['fields']['observed']['quantity']);
            $this->assertSame('10.0000', $lines[0]['fields']['observed']['total']);
            $this->assertSame('complete', $result['inspection']['status']);
        }
    }

    public function testSignedUntaxedHistoricalAdjustmentKeepsQuantityAndTotals(): void {
        foreach (['bill', 'invoice'] as $kind) {
            $x = self::positive($kind);
            $x['companies'][1]['documents'][0]['amount'] = '25.0000';
            foreach ([0, 2] as $index) $x['companies'][1]['document_totals'][$index]['amount'] = '25.0000';
            $x['companies'][1]['document_items'][] = self::row('document_items', [
                'id' => '3', 'type' => $kind . '-item', 'document_id' => '1',
                'name' => 'Historical adjustment', 'quantity' => '-1.0000',
                'price' => '5.0000', 'tax' => '0.0000', 'discount_rate' => '0.0000',
                'discount_type' => 'normal', 'total' => '-5.0000']);
            $converter = new AkauntingDatabaseBundleConverter();
            $result = $converter->convert($x, 'synthetic-alpha', self::evidence());
            $doc = self::records($result, $kind . 's')[0];
            self::assertSame('librefinance.neutral.' . $kind . '.v1', $doc['fields']['layout'] ?? null);
            self::assertSame('2500', array_column($doc['money'], 'minor', 'role')['total']);
            $line = array_column(self::records($result, $kind . '_lines'), null, 'id')['3'];
            self::assertSame('-1', $line['fields']['quantity']);
            self::assertSame('-1.0000', $line['fields']['observed']['quantity']);
            self::assertSame('-5.0000', $line['fields']['observed']['total']);
            self::assertSame('500', array_column($line['money'], 'minor', 'role')['unit_price']);
            foreach (['total' => '5.0000', 'tax' => '1.0000', 'discount_rate' => '1.0000'] as $field => $bad) {
                $invalid = $x;
                $invalid['companies'][1]['document_items'][2][$field] = $bad;
                $doc = self::records($converter->convert($invalid, 'synthetic-alpha', self::evidence()), $kind . 's')[0];
                self::assertArrayNotHasKey('layout', $doc['fields'], $field);
            }
        }
    }

    public function testNativeNumberNormalizationPreservesObservedSourceIdentity(): void {
        foreach (['bill', 'invoice'] as $kind) {
            $x = self::positive($kind);
            $x['companies'][1]['documents'][0]['document_number'] = ' Doc 2026 / 12 ';
            $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
            $document = self::records($result, $kind . 's')[0];
            $this->assertSame('librefinance.neutral.' . $kind . '.v1', $document['fields']['layout'] ?? null);
            $this->assertSame('DOC 2026 / 12', $document['fields']['number']);
            $this->assertSame(' Doc 2026 / 12 ', $document['fields']['observed']['document_number']);
            $this->assertSame('1', $document['id']);
            $this->assertSame('3000', array_column($document['money'], 'minor', 'role')['total']);
            $this->assertFalse($result['inspection']['applyAuthorized']);
            $this->assertSame(2, $result['report']['qualified'][$kind . '_lines']);
        }
    }

    public function testSimpleInvoiceUsesTheCustomerRoleAndRegion(): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::positive('invoice'), 'synthetic-alpha',
            self::evidence(['region' => 'SP']));
        $invoice = self::records($result, 'invoices')[0];
        $this->assertSame('librefinance.neutral.invoice.v1', $invoice['fields']['layout']);
        $this->assertSame('SP', $invoice['fields']['region']);
        $this->assertSame('customer', $invoice['references'][0]['role']);
        $this->assertSame('invoice', self::records($result, 'invoice_lines')[0]['references'][0]['role']);
    }

    public function testCommercialLayoutsQualifyInTheCoreValidator(): void {
        foreach (['bill', 'invoice'] as $kind) {
            $result = (new AkauntingDatabaseBundleConverter())->convert(self::positive($kind),
                'synthetic-alpha', self::evidence());
            $manifest = json_decode($result['manifest'], true, 512, JSON_THROW_ON_ERROR);
            $resources = [];
            foreach ($manifest['workspaces'] as $workspace) {
                foreach ($workspace['resources'] as $resource) {
                    $resources[$workspace['id'] . '/' . $resource['resource']] = $resource['status'];
                }
            }
            $entries = [];
            foreach ($manifest['chunks'] as $chunk) {
                $scope = $chunk['workspaceId'] . '/' . $chunk['resource'];
                foreach (json_decode($result['chunks'][$chunk['id']], true, 512, JSON_THROW_ON_ERROR)['records'] as $record) {
                    $entries[$scope . '/' . $record['id']] = [
                        'workspaceId' => $chunk['workspaceId'], 'resource' => $chunk['resource'],
                        'id' => $record['id'], 'version' => $record['version'],
                        'sha256' => hash('sha256', json_encode($record, JSON_THROW_ON_ERROR)),
                        'state' => $record['state'], 'record' => $record,
                    ];
                }
            }
            $validator = new \OCA\LibreFinance\Import\Interchange\NeutralRecordLayoutValidator();
            $qualified = $validator->qualify($entries, $resources, []);
            $documents = array_values(array_filter($qualified['items'],
                static fn(array $item): bool => $item['resource'] === $kind . 's'));
            $lines = array_values(array_filter($qualified['items'],
                static fn(array $item): bool => $item['resource'] === $kind . '_lines'));
            $this->assertCount(1, $documents);
            $this->assertCount(2, $lines);
            $this->assertTrue($documents[0]['qualified'], json_encode($documents[0]['reasons'], JSON_THROW_ON_ERROR));
            foreach ($lines as $line) {
                $this->assertTrue($line['qualified'], json_encode($line['reasons'], JSON_THROW_ON_ERROR));
                $this->assertSame('1', $line['values']['quantity']);
            }
            // The versioned contract must reject a JSON integer, not silently coerce it.
            $badKey = $lines[0]['key'];
            $entries[$badKey]['record']['fields']['quantity'] = 1;
            $rejected = array_column($validator->qualify($entries, $resources, [])['items'], null, 'key');
            $this->assertContains('field_invalid:quantity', $rejected[$badKey]['reasons']);
            $this->assertContains('line_unqualified', $rejected[$documents[0]['key']]['reasons']);
        }
    }

    private static function masterData(): array {
        return self::extraction([1 => [
            'accounts' => [self::row('accounts', ['id' => '1', 'type' => 'bank', 'name' => 'Bank',
                'number' => 'A-1', 'currency_code' => 'USD', 'opening_balance' => '100.50'])],
            'items' => [self::row('items', ['id' => '1', 'type' => 'product', 'name' => 'Widget',
                'sku' => 'CAT-1', 'sale_price' => '12.50', 'purchase_price' => '8.20'])],
            'transactions' => [
                self::row('transactions', ['id' => '1', 'type' => 'income', 'account_id' => '1',
                    'currency_code' => 'USD', 'currency_rate' => '1', 'amount' => '20.00',
                    'paid_at' => '2026-01-01 00:00:00']),
                self::row('transactions', ['id' => '2', 'type' => 'expense', 'account_id' => '1',
                    'currency_code' => 'USD', 'currency_rate' => '1', 'amount' => '3.25',
                    'paid_at' => '2026-01-02 00:00:00']),
            ],
        ]]);
    }

    public function testAccountAndCatalogHaveIndependentExactPositiveLayouts(): void {
        $x = self::masterData();
        $ev = self::evidence(['catalogCurrency' => 'EUR', 'catalogPrecision' => 2]);
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', $ev);
        $account = self::records($result, 'accounts')[0];
        $item = self::records($result, 'items')[0];
        $this->assertSame('librefinance.neutral.account.v1', $account['fields']['layout']);
        $this->assertSame('AKA-1', $account['fields']['code']);
        $this->assertSame(substr(self::CUTOFF, 0, 10), $account['fields']['balance_as_of']);
        $this->assertSame(['opening_balance' => '10050', 'current_balance' => '11725'], array_column($account['money'], 'minor', 'role'));
        $this->assertFalse($account['fields']['evidence']['account']['source_attested']);
        $this->assertSame(2, $account['fields']['evidence']['account']['transaction_count']);
        $this->assertSame(hash('sha256', json_encode(['1', '2'], JSON_THROW_ON_ERROR)), $account['fields']['evidence']['account']['transaction_ids_sha256']);
        $this->assertSame('librefinance.neutral.item.v1', $item['fields']['layout']);
        $this->assertSame(['unit_price' => '1250', 'sale_price' => '1250', 'purchase_price' => '820'],
            array_column($item['money'], 'minor', 'role'));
        $this->assertSame(['EUR', 'EUR', 'EUR'], array_column($item['money'], 'currency'));
        $this->assertSame($result['chunks'], (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', $ev)['chunks']);
        $entries = [];
        $resources = [];
        foreach (['accounts' => $account, 'items' => $item] as $resource => $record) {
            $key = 'synthetic-alpha:1/' . $resource;
            $resources[$key] = 'complete';
            $entries[$key . '/1'] = ['workspaceId' => 'synthetic-alpha:1', 'resource' => $resource, 'id' => '1',
                'version' => $record['version'], 'sha256' => hash('sha256', json_encode($record, JSON_THROW_ON_ERROR)),
                'state' => $record['state'], 'record' => $record];
        }
        $v = new \OCA\LibreFinance\Import\Interchange\NeutralRecordLayoutValidator();
        $qualified = $v->qualify($entries, $resources, []);
        foreach ($qualified['items'] as $r) {
            $this->assertTrue($r['qualified'], json_encode($r['reasons'], JSON_THROW_ON_ERROR));
        }
        $this->assertCount(2, $qualified['items']);
        $x['companies'][1]['transactions'][1]['amount'] = '4.25';
        $changed = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', $ev), 'accounts')[0];
        $this->assertSame('11625', array_column($changed['money'], 'minor', 'role')['current_balance']);
        $this->assertNotSame($account['version'], $changed['version']);
    }

    public function testMasterDataWithholdsUnprovenCurrencyDatesTransfersAndPrecision(): void {
        $ev = self::evidence(['catalogCurrency' => 'EUR', 'catalogPrecision' => 2]);
        foreach ([
            ['currency_code' => 'EUR'],
            ['type' => 'income-transfer'],
            ['paid_at' => substr(self::CUTOFF, 0, 10) . ' 00:00:00'],
            ['amount' => '20.001'],
            ['currency_rate' => '1.5'],
            ['split_id' => '5'],
        ] as $override) {
            $x = self::masterData();
            $x['companies'][1]['transactions'][0] = $override + $x['companies'][1]['transactions'][0];
            $r = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', $ev);
            $this->assertArrayNotHasKey('layout', self::records($r, 'accounts')[0]['fields']);
            $this->assertArrayHasKey('layout', self::records($r, 'items')[0]['fields']);
        }
        $x = self::masterData();
        $x['companies'][1]['items'][0]['sale_price'] = '0.30000000000000004';
        $r = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', $ev);
        $this->assertArrayNotHasKey('layout', self::records($r, 'items')[0]['fields']);
        $r = (new AkauntingDatabaseBundleConverter())->convert(self::masterData(), 'synthetic-alpha', self::evidence());
        $this->assertArrayNotHasKey('layout', self::records($r, 'items')[0]['fields']);
        $this->assertArrayHasKey('layout', self::records($r, 'accounts')[0]['fields']);
    }

    /** Synthetic: accounts 1 and 2 (USD) joined by one explicit transfer of 10.00 between legs 3 (out) and 4 (in). */
    private static function transferData(): array {
        $x = self::masterData();
        $rows = &$x['companies'][1];
        $rows['accounts'][] = self::row('accounts', ['id' => '2', 'type' => 'cash', 'name' => 'Till',
            'currency_code' => 'USD', 'opening_balance' => '0']);
        $rows['transactions'][] = self::row('transactions', ['id' => '3', 'type' => 'expense-transfer',
            'account_id' => '1', 'currency_code' => 'USD', 'currency_rate' => '1', 'amount' => '10.00',
            'paid_at' => '2026-01-03 00:00:00']);
        $rows['transactions'][] = self::row('transactions', ['id' => '4', 'type' => 'income-transfer',
            'account_id' => '2', 'currency_code' => 'USD', 'currency_rate' => '1', 'amount' => '10.00',
            'paid_at' => '2026-01-03 00:00:00']);
        $rows['transfers'] = [self::row('transfers', ['id' => '1', 'expense_transaction_id' => '3',
            'income_transaction_id' => '4'])];
        return $x;
    }

    /** @return array<string,array<string,mixed>> accounts keyed by source id, by whole conversion and by pages */
    private function accountsBothWays(array $x): array {
        $ev = self::evidence();
        $converter = new AkauntingDatabaseBundleConverter();
        $whole = [];
        foreach (self::records($converter->convert($x, 'synthetic-alpha', $ev), 'accounts') as $record) {
            $whole[$record['id']] = $record;
        }
        $source = $x['companies'][1];
        $lookup = static function (string $table, string $column, array $ids) use ($source): iterable {
            $rows = array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
            usort($rows, static fn(array $a, array $b): int =>
                [(int)$a[$column], (int)$a['id']] <=> [(int)$b[$column], (int)$b['id']]);
            yield from $rows;
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0,
            'numericStorage' => $x['storage']];
        $evidence = $ev[0];
        unset($evidence['company']);
        $paged = [];
        foreach (array_chunk($source['accounts'], 1) as $part) {
            foreach ($converter->convertPage(1, 'accounts', $part, $lookup, 'synthetic-alpha:1',
                self::CUTOFF, $report, $evidence)['accounts'] ?? [] as $record) {
                $paged[$record['id']] = json_decode(json_encode($record, JSON_THROW_ON_ERROR), true);
            }
        }
        $this->assertSame($whole, $paged, 'direct and streaming account records must be identical');
        return $whole;
    }

    public function testVerifiedTransferLegsAreCountedOncePerAccountWithTheirSign(): void {
        $accounts = $this->accountsBothWays(self::transferData());
        $out = $accounts['1'];
        $in = $accounts['2'];
        $this->assertSame('librefinance.neutral.account.v1', $out['fields']['layout']);
        // 100.50 + 20.00 - 3.25 - 10.00 leg out
        $this->assertSame(['opening_balance' => '10050', 'current_balance' => '10725'],
            array_column($out['money'], 'minor', 'role'));
        $this->assertSame(3, $out['fields']['evidence']['account']['transaction_count']);
        $this->assertSame(1, $out['fields']['evidence']['account']['verified_transfer_leg_count']);
        $this->assertSame(hash('sha256', json_encode(['1', '2', '3'], JSON_THROW_ON_ERROR)),
            $out['fields']['evidence']['account']['transaction_ids_sha256']);
        // The same transfer is an inflow of exactly 10.00 on the other account, never a second outflow.
        $this->assertSame(['opening_balance' => '0', 'current_balance' => '1000'],
            array_column($in['money'], 'minor', 'role'));
        $this->assertSame(1, $in['fields']['evidence']['account']['verified_transfer_leg_count']);
        // Accounts without legs keep the previous evidence shape.
        $plain = $this->accountsBothWays(self::masterData())['1'];
        $this->assertArrayNotHasKey('verified_transfer_leg_count', $plain['fields']['evidence']['account']);
        $this->assertSame('opening_plus_ordinary_income_minus_expense', $plain['fields']['evidence']['account']['method']);
    }

    public function testUnprovenOrContradictoryTransferLegsKeepBothAccountsWithheld(): void {
        $cases = [
            'amount mismatch' => static function (array &$r): void { $r['transactions'][3]['amount'] = '10.01'; },
            'non-unit rate' => static function (array &$r): void { $r['transactions'][2]['currency_rate'] = '1.5'; },
            'unresolved counter leg' => static function (array &$r): void { $r['transfers'][0]['income_transaction_id'] = '99'; },
            'shared leg' => static function (array &$r): void {
                $r['transfers'][] = self::row('transfers', ['id' => '2', 'expense_transaction_id' => '3',
                    'income_transaction_id' => '4']);
            },
            'same account' => static function (array &$r): void { $r['transactions'][3]['account_id'] = '1'; },
            'split leg' => static function (array &$r): void { $r['transactions'][2]['split_id'] = '5'; },
            'deleted transfer' => static function (array &$r): void { $r['transfers'][0]['deleted_at'] = '2026-02-01 00:00:00'; },
            'ambiguous amount' => static function (array &$r): void {
                $r['transactions'][2]['amount'] = '10.00001';
                $r['transactions'][3]['amount'] = '10.00001';
            },
            'distinct currency' => static function (array &$r): void {
                $r['accounts'][1]['currency_code'] = 'EUR';
                $r['transactions'][3]['currency_code'] = 'EUR';
            },
        ];
        foreach ($cases as $name => $mutate) {
            $x = self::transferData();
            $mutate($x['companies'][1]);
            $accounts = $this->accountsBothWays($x);
            $this->assertArrayNotHasKey('layout', $accounts['1']['fields'], $name);
        }
        // A typed transfer leg without any pairing row is never inferred from amount or type.
        $x = self::transferData();
        $x['companies'][1]['transfers'] = [];
        $this->assertArrayNotHasKey('layout', $this->accountsBothWays($x)['1']['fields']);
    }

    public function testManyCompetingClaimantsNamingDifferentCounterpartsNeverQualifyTheLeg(): void {
        // Synthetic negative control: many extra transfers claim leg 3, each naming a different (unresolved)
        // counterpart. The leg stays shared, both accounts stay withheld, and direct/stream results are identical
        // (accountsBothWays asserts the parity).
        $x = self::transferData();
        for ($i = 2; $i <= 60; $i++) {
            $x['companies'][1]['transfers'][] = self::row('transfers', ['id' => (string)$i,
                'expense_transaction_id' => '3', 'income_transaction_id' => (string)(100 + $i)]);
        }
        $accounts = $this->accountsBothWays($x);
        $this->assertArrayNotHasKey('layout', $accounts['1']['fields']);
        $this->assertArrayNotHasKey('layout', $accounts['2']['fields']);
    }

    public function testDocumentsStayWithheldWithoutDeclaredEvidenceForTheirCompany(): void {
        foreach ([[], self::evidence(['company' => 2])] as $evidence) {
            $result = (new AkauntingDatabaseBundleConverter())->convert(self::positive(), 'synthetic-alpha', $evidence);
            $bill = self::records($result, 'bills')[0];
            $this->assertArrayNotHasKey('layout', $bill['fields']);
            $this->assertContains('country_not_in_source', $bill['fields']['qualification']['withheld']);
            $this->assertSame('amount', $bill['money'][0]['role']);
        }
    }

    /** @return iterable<string,array{callable(array):array,string,array}> */
    public static function withheldCases(): iterable {
        yield 'evidence currency differs' => [static fn(array $x): array => $x, 'currency_evidence_mismatch', ['currency' => 'EUR']];
        yield 'precision would lose a digit' => [static function (array $x): array {
            $x['companies'][1]['documents'][0]['amount'] = '30.0050';
            return $x;
        }, 'total_ambiguous', []];
        yield 'float rendering' => [static function (array $x): array {
            $x['companies'][1]['documents'][0]['amount'] = '30.000000000000004';
            return $x;
        }, 'total_ambiguous', []];
        yield 'deleted counterparty' => [static function (array $x): array {
            $x['companies'][1]['contacts'][0]['deleted_at'] = '2026-02-01 00:00:00';
            return $x;
        }, 'supplier_unproven', []];
        yield 'tax is not zero' => [static function (array $x): array {
            $x['companies'][1]['document_totals'][1]['amount'] = '1.0000';
            return $x;
        }, 'tax_not_zero', []];
        yield 'two subtotal rows' => [static function (array $x): array {
            $x['companies'][1]['document_totals'][] = self::row('document_totals', ['id' => '4', 'type' => 'bill',
                'document_id' => '1', 'code' => 'sub_total', 'amount' => '30.0000']);
            return $x;
        }, 'subtotal_ambiguous', []];
        yield 'unknown total code' => [static function (array $x): array {
            $x['companies'][1]['document_totals'][] = self::row('document_totals', ['id' => '4', 'type' => 'bill',
                'document_id' => '1', 'code' => 'shipping', 'amount' => '0.0000']);
            return $x;
        }, 'total_code_unsupported', []];
        yield 'document discount' => [static function (array $x): array {
            $x['companies'][1]['documents'][0]['discount_rate'] = '5.0000';
            return $x;
        }, 'discount_not_zero', []];
        yield 'line quantity two with inconsistent total' => [static function (array $x): array {
            $x['companies'][1]['document_items'][0]['quantity'] = '2';
            return $x;
        }, 'line_total_mismatch', []];
        foreach (['0', '-0', '-100001', '1.5', '-1.5', '100001', '1e3'] as $quantity) {
            yield 'invalid whole quantity ' . $quantity => [static function (array $x) use ($quantity): array {
                $x['companies'][1]['document_items'][0]['quantity'] = $quantity;
                return $x;
            }, 'line_quantity_unqualified', []];
        }
        yield 'negative line with positive total' => [static function (array $x): array {
            $x['companies'][1]['document_items'][0]['quantity'] = '-1';
            return $x;
        }, 'line_total_mismatch', []];
        yield 'line gross exceeds native limit' => [static function (array $x): array {
            $x['companies'][1]['document_items'][0]['quantity'] = '100000';
            $x['companies'][1]['document_items'][0]['price'] = '1000000.0000';
            return $x;
        }, 'line_gross_out_of_range', []];
        yield 'lines do not sum to the subtotal' => [static function (array $x): array {
            $x['companies'][1]['document_items'][1]['price'] = '19.0000';
            $x['companies'][1]['document_items'][1]['total'] = '19.0000';
            return $x;
        }, 'lines_subtotal_mismatch', []];
        yield 'line tax row' => [static function (array $x): array {
            $x['companies'][1]['document_item_taxes'] = [self::row('document_item_taxes', ['id' => '1', 'type' => 'bill',
                'document_id' => '1', 'document_item_id' => '1', 'name' => 'T', 'rate' => '5.0000', 'amount' => '0.5000'])];
            return $x;
        }, 'tax_evidence_present', []];
        yield 'payment in another currency' => [static function (array $x): array {
            $x['companies'][1]['transactions'][0]['currency_code'] = 'EUR';
            return $x;
        }, 'paid_currency_mismatch', []];
        yield 'payment of the wrong flow' => [static function (array $x): array {
            $x['companies'][1]['transactions'][0]['type'] = 'income';
            return $x;
        }, 'paid_ambiguous', []];
        yield 'payment with inexact amount' => [static function (array $x): array {
            $x['companies'][1]['transactions'][0]['amount'] = '12.5000000001';
            return $x;
        }, 'paid_ambiguous', []];
        yield 'split payment' => [static function (array $x): array {
            $x['companies'][1]['transactions'][0]['split_id'] = '7';
            return $x;
        }, 'paid_ambiguous', []];
        yield 'payment after the cutoff' => [static function (array $x): array {
            $x['companies'][1]['transactions'][0]['paid_at'] = '2099-01-01 00:00:00';
            return $x;
        }, 'paid_date_unqualified', []];
        yield 'paid exceeds total' => [static function (array $x): array {
            $x['companies'][1]['transactions'][0]['amount'] = '31.0000';
            return $x;
        }, 'paid_exceeds_total', []];
        yield 'status paid contradicts the payments' => [static function (array $x): array {
            $x['companies'][1]['documents'][0]['status'] = 'paid';
            return $x;
        }, 'status_contradicts_paid', []];
        yield 'status partial without payments' => [static function (array $x): array {
            $x['companies'][1]['transactions'] = [];
            return $x;
        }, 'status_contradicts_paid', []];
        yield 'cancelled with proven payments' => [static function (array $x): array {
            $x['companies'][1]['documents'][0]['status'] = 'cancelled';
            return $x;
        }, 'status_contradicts_paid', []];
        yield 'draft with proven payments' => [static function (array $x): array {
            $x['companies'][1]['documents'][0]['status'] = 'draft';
            return $x;
        }, 'status_contradicts_paid', []];
        yield 'unknown lifecycle state' => [static function (array $x): array {
            $x['companies'][1]['documents'][0]['status'] = 'void';
            return $x;
        }, 'status_not_importable', []];
        yield 'counterparty of the other type' => [static function (array $x): array {
            $x['companies'][1]['contacts'][0]['type'] = 'customer';
            return $x;
        }, 'supplier_unproven', []];
        yield 'unqualified counterparty' => [static function (array $x): array {
            $x['companies'][1]['contacts'][0]['email'] = 'not-an-email';
            return $x;
        }, 'supplier_unproven', []];
        // 'doc@1' and 'a' are present, valid originals: they now receive a derived native number (see
        // testUnsupportedOriginalNumberGetsDerivedNativeNumber). Corrupt, control, blank and over-long stay refused.
        foreach (["doc\t1", "doc-1\n", str_repeat('A', 81), "doc\x001", '   ', str_repeat('é', 41), null] as $number) {
            yield 'document number cannot be normalized ' . json_encode($number) => [static function (array $x) use ($number): array {
                $x['companies'][1]['documents'][0]['document_number'] = $number;
                return $x;
            }, 'number_unqualified', []];
        }
        yield 'issued after the cutoff' => [static function (array $x): array {
            $x['companies'][1]['documents'][0]['issued_at'] = '2099-01-01 00:00:00';
            return $x;
        }, 'issue_after_cutoff', []];
        yield 'no lines' => [static function (array $x): array {
            $x['companies'][1]['document_items'] = [];
            return $x;
        }, 'lines_not_in_source', []];
    }

    #[DataProvider('withheldCases')]
    public function testAnyDoubtWithholdsTheDocumentAndItsLinesAndKeepsRawFields(callable $mutate, string $reason, array $evidence): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert($mutate(self::positive()), 'synthetic-alpha',
            self::evidence($evidence));
        $this->assertSame('complete', $result['inspection']['status']);
        $bill = self::records($result, 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertContains($reason, $bill['fields']['qualification']['withheld']);
        $this->assertArrayHasKey($reason, $result['report']['withheldReasons']['bills']);
        $this->assertArrayHasKey('document_number', (array)$bill['fields']['observed']);
        $this->assertArrayHasKey('amount', (array)$bill['fields']['observed']);
        foreach (self::records($result, 'bill_lines') as $line) {
            $this->assertArrayNotHasKey('layout', $line['fields']);
            $this->assertContains('document_not_qualified', $line['fields']['qualification']['withheld']);
        }
    }

    public function testNativeOpenStatusesAreMappedOnlyWithProvenZeroPayments(): void {
        foreach (['bill' => 'received', 'invoice' => 'sent'] as $kind => $status) {
            $x = self::positive($kind);
            $x['companies'][1]['documents'][0]['status'] = $status;
            $x['companies'][1]['transactions'] = [];
            $converter = new AkauntingDatabaseBundleConverter();
            $resource = $kind === 'bill' ? 'bills' : 'invoices';
            $row = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), $resource)[0];
            self::assertSame('open', $row['fields']['status']);
            self::assertSame($status, $row['fields']['observed']['status']);
            self::assertSame('0', array_column($row['money'], 'minor', 'role')['paid']);
            // An otherwise identical open source with a nonzero proven payment
            // is contradictory, not a new partial status invented by the importer.
            $x['companies'][1]['transactions'] = self::positive($kind)['companies'][1]['transactions'];
            $row = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), $resource)[0];
            self::assertArrayNotHasKey('layout', $row['fields']);
            self::assertContains('status_contradicts_paid', $row['fields']['qualification']['withheld']);
            // Drafts and cancellations keep their own lifecycle, never an open obligation, and only
            // with proven zero payments.
            foreach (['draft', 'cancelled'] as $lifecycle) {
                $x['companies'][1]['documents'][0]['status'] = $lifecycle;
                $x['companies'][1]['transactions'] = [];
                $row = self::records($converter->convert($x, 'synthetic-alpha', self::evidence()), $resource)[0];
                self::assertSame($lifecycle, $row['fields']['status'] ?? null, $kind . ' ' . $lifecycle);
                self::assertSame('0', array_column($row['money'], 'minor', 'role')['paid']);
            }
        }
    }

    public function testPaymentOnTheCutoffDayIsNotProvenAndNeverCountedAsPaid(): void {
        $x = self::positive();
        $x['companies'][1]['transactions'][0]['paid_at'] = '2026-12-02 23:45:00';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $bill = self::records($result, 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertContains('paid_date_unqualified', $bill['fields']['qualification']['withheld']);
        $this->assertSame('amount', $bill['money'][0]['role']);
    }

    public function testManyPaymentsConvertWithCountAndDigestInsteadOfIds(): void {
        $x = self::positive();
        $rows = [];
        for ($i = 1; $i <= 65; $i++) {
            $rows[] = self::row('transactions', ['id' => (string)$i, 'type' => 'expense', 'amount' => '0.0100',
                'currency_code' => 'USD', 'account_id' => '1', 'document_id' => '1',
                'paid_at' => '2026-03-05 00:00:00', 'parent_id' => '0']);
        }
        $x['companies'][1]['transactions'] = $rows;
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $this->assertSame('complete', $result['inspection']['status']);
        $bill = self::records($result, 'bills')[0];
        $this->assertSame('librefinance.neutral.bill.v1', $bill['fields']['layout']);
        $this->assertSame('65', array_column($bill['money'], 'minor', 'role')['paid']);
        $doc = $bill['fields']['evidence']['document'];
        $ids = array_map('strval', range(1, 65));
        $this->assertArrayNotHasKey('payments', $doc);
        $this->assertSame(65, $doc['payment_count']);
        $this->assertSame(hash('sha256', json_encode($ids)), $doc['payment_ids_sha256']);
    }

    public function testInvalidDeclaredEvidenceFailsClosedWithoutValues(): void {
        foreach ([self::evidence(['country' => 'br']), self::evidence(['currency' => 'US']),
            self::evidence(['precision' => 5]), self::evidence(['region' => 'sp'])] as $bad) {
            try {
                (new AkauntingDatabaseBundleConverter())->convert(self::positive(), 'synthetic-alpha', $bad);
                $this->fail('evidence accepted');
            } catch (DomainException $e) {
                $this->assertSame('database_invalid_evidence', $e->getMessage());
            }
        }
    }

    public function testTwentyDigitIdsConvertExactlyAndNonpositiveIdsAreRejected(): void {
        $x = self::sample();
        $x['companies'][1]['accounts'][0]['id'] = '10000000000000000000';
        $x['companies'][1]['transactions'][0]['account_id'] = '10000000000000000000';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha');
        $this->assertSame('10000000000000000000', self::records($result, 'accounts')[0]['id']);
        foreach (['0', '-1', '100000000000000000000'] as $bad) {
            $x['companies'][1]['accounts'][0]['id'] = $bad;
            try {
                (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha');
                $this->fail('identity accepted');
            } catch (DomainException $e) {
                $this->assertSame('database_invalid_identity', $e->getMessage());
            }
        }
    }

    public function testNonCanonicalTextIsWithheldAndKeepsTheObservedValue(): void {
        foreach (['Acme ', ' Acme', "Ac\u{0007}me"] as $name) {
            $x = self::positive();
            $x['companies'][1]['contacts'][0]['name'] = $name;
            $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
            $contact = self::records($result, 'contacts')[0];
            $this->assertArrayNotHasKey('layout', $contact['fields']);
            $this->assertContains('name_unqualified', $contact['fields']['qualification']['withheld']);
            $this->assertSame($name, $contact['fields']['observed']['name']);
            $bill = self::records($result, 'bills')[0];
            $this->assertArrayNotHasKey('layout', $bill['fields']);
            $this->assertContains('supplier_unproven', $bill['fields']['qualification']['withheld']);
        }
        $x = self::positive();
        $x['companies'][1]['document_items'][0]['name'] = 'Line 1 ';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $this->assertArrayNotHasKey('layout', self::records($result, 'bills')[0]['fields']);
        $this->assertSame('Line 1 ', self::records($result, 'bill_lines')[0]['fields']['observed']['name']);
    }

    /**
     * Indexed single-record pages over company 1, the streaming twin of convert().
     *
     * @return array<string,array<string,array<string,mixed>>>
     */
    private static function streamed(array $x): array {
        $converter = new AkauntingDatabaseBundleConverter();
        $source = $x['companies'][1];
        $lookup = static function (string $table, string $column, array $ids) use ($source): iterable {
            $rows = array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
            usort($rows, static fn(array $a, array $b): int => [(int)$a[$column], (int)$a['id']] <=> [(int)$b[$column], (int)$b['id']]);
            yield from $rows;
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => $x['storage']];
        $evidence = self::evidence()[0];
        unset($evidence['company']);
        $pages = [];
        foreach (DatabaseSchema::order() as $table) {
            foreach (array_chunk($source[$table], 1) as $part) {
                foreach ($converter->convertPage(1, $table, $part, $lookup, 'synthetic-alpha:1', self::CUTOFF,
                    $report, $evidence) as $resource => $records) {
                    foreach ($records as $record) {
                        $pages[$resource][$record['id']] = json_decode(json_encode($record, JSON_THROW_ON_ERROR),
                            true, 32, JSON_THROW_ON_ERROR);
                    }
                }
            }
        }
        return $pages;
    }

    /** @return iterable<string,array{0:string,1:array<string,?string>,2:string,3:?string,4:?string}> */
    public static function counterpartyCases(): iterable {
        // [document kind, contact overrides, expected document reason or '' when qualified, contact kind, contact state]
        yield 'active payee purchase' => ['bill', ['type' => 'employee'], '', 'payee', 'active'];
        yield 'archived vendor purchase' => ['bill', ['enabled' => '0'], '', 'vendor', 'archived'];
        yield 'archived payee purchase' => ['bill', ['type' => 'employee', 'enabled' => '0'], '', 'payee', 'archived'];
        yield 'active vendor purchase unchanged' => ['bill', [], '', 'vendor', 'active'];
        // A cooperative member (Akaunting "employee") with an invoice also sells: both roles.
        yield 'member on a sale' => ['invoice', ['type' => 'employee'], '', 'both', 'active'];
        yield 'archived member on a sale' => ['invoice', ['type' => 'employee', 'enabled' => '0'], '', 'both', 'archived'];
        yield 'archived customer on a sale' => ['invoice', ['enabled' => '0'], '', 'customer', 'archived'];
        yield 'vendor on a sale' => ['invoice', ['type' => 'vendor'], 'customer_unproven', 'vendor', 'active'];
        // A contact deleted at the source is imported as an archived contact, but it never proves a live
        // document: only a document that is archived history too may name it.
        yield 'deleted vendor' => ['bill', ['deleted_at' => '2026-02-01 00:00:00'], 'supplier_unproven', 'vendor', 'archived'];
        yield 'deleted payee' => ['bill', ['type' => 'employee', 'deleted_at' => '2026-02-01 00:00:00'], 'supplier_unproven', 'payee', 'archived'];
        yield 'deleted customer' => ['invoice', ['deleted_at' => '2026-02-01 00:00:00'], 'customer_unproven', 'customer', 'archived'];
        yield 'unknown role' => ['bill', ['type' => 'supplier'], 'supplier_unproven', null, 'active'];
    }

    /**
     * @param array<string,?string> $contact
     */
    #[DataProvider('counterpartyCases')]
    public function testCounterpartyRoleAndLifecycleDecideTheDocumentAndDirectAndStreamingAgree(
        string $kind, array $contact, string $reason, ?string $contactKind, string $contactState
    ): void {
        $x = self::positive($kind);
        $x['companies'][1]['contacts'][0] = $contact + $x['companies'][1]['contacts'][0];
        $resource = $kind . 's';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $doc = self::records($result, $resource)[0];
        $row = self::records($result, 'contacts')[0];
        // The original source type and lifecycle are always preserved as raw evidence.
        $this->assertSame($x['companies'][1]['contacts'][0]['type'], $row['fields']['observed']['type']);
        $this->assertSame($contactState, $row['state']);
        if ($contactKind === null) {
            $this->assertArrayNotHasKey('layout', $row['fields']);
            $this->assertContains('contact_kind_unsupported', $row['fields']['qualification']['withheld']);
        } elseif ($contactState === 'deleted') {
            $this->assertArrayNotHasKey('layout', $row['fields']);
        }
        if ($reason === '') {
            $this->assertSame($contactKind, $row['fields']['contact_kind']);
            $this->assertSame('librefinance.neutral.' . $kind . '.v1', $doc['fields']['layout']);
            $this->assertContains(['workspaceId' => 'synthetic-alpha:1', 'resource' => 'contacts', 'id' => '1',
                'role' => $kind === 'bill' ? 'supplier' : 'customer', 'type' => 'reference'], $doc['references']);
            // Amount and tax rules are untouched by the counterparty change.
            $this->assertSame(['total' => '3000', 'subtotal' => '3000', 'tax' => '0', 'paid' => '1250'],
                array_column($doc['money'], 'minor', 'role'));
        } else {
            $this->assertArrayNotHasKey('layout', $doc['fields']);
            $this->assertContains($reason, $doc['fields']['qualification']['withheld']);
        }
        $pages = self::streamed($x);
        foreach (['contacts', 'bills', 'invoices', 'bill_lines', 'invoice_lines'] as $name) {
            $this->assertSame(array_column(self::records($result, $name), null, 'id'), $pages[$name] ?? [], $name);
        }
    }

    public function testMemberIsMergedIntoTheOnlySameNameContactAndDirectAndStreamingAgree(): void {
        // Contact 1 is a vendor "Acme"; contact 2 is the same person registered as an employee (cooperative member)
        // with different case and inner spacing. The member's invoice names the vendor, which takes both roles.
        $x = self::positive('invoice');
        $x['companies'][1]['contacts'] = [
            self::row('contacts', ['id' => '1', 'name' => 'Acme  Coop', 'type' => 'vendor']),
            self::row('contacts', ['id' => '2', 'name' => 'ACME coop', 'type' => 'employee']),
            // A deleted same-name contact is never a merge candidate.
            self::row('contacts', ['id' => '3', 'name' => 'ACME COOP', 'type' => 'customer', 'deleted_at' => '2026-01-01 00:00:00']),
        ];
        $x['companies'][1]['documents'][0]['contact_id'] = '2';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $contacts = array_column(self::records($result, 'contacts'), null, 'id');
        $this->assertSame('both', $contacts['1']['fields']['contact_kind']);
        $this->assertArrayNotHasKey('layout', $contacts['2']['fields']);
        $this->assertSame(['merged_into_same_name_contact'], $contacts['2']['fields']['qualification']['withheld']);
        $doc = self::records($result, 'invoices')[0];
        $this->assertSame('librefinance.neutral.invoice.v1', $doc['fields']['layout']);
        $this->assertContains(['workspaceId' => 'synthetic-alpha:1', 'resource' => 'contacts', 'id' => '1',
            'role' => 'customer', 'type' => 'reference'], $doc['references']);
        $this->assertSame('2', $doc['fields']['evidence']['document']['source_contact_id']);
        $pages = self::streamed($x);
        foreach (['contacts', 'invoices', 'invoice_lines'] as $name) {
            $this->assertSame(array_column(self::records($result, $name), null, 'id'), $pages[$name] ?? [], $name);
        }
        // Two live same-name candidates are ambiguous: no merge; the member with an invoice sells itself.
        $x['companies'][1]['contacts'][2]['deleted_at'] = null;
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $contacts = array_column(self::records($result, 'contacts'), null, 'id');
        $this->assertSame('vendor', $contacts['1']['fields']['contact_kind']);
        $this->assertSame('both', $contacts['2']['fields']['contact_kind']);
        $this->assertContains(['workspaceId' => 'synthetic-alpha:1', 'resource' => 'contacts', 'id' => '2',
            'role' => 'customer', 'type' => 'reference'], self::records($result, 'invoices')[0]['references']);
    }

    public function testSourceDeletedMasterRecordsBecomeArchivedHistoryAndDirectAndStreamingAgree(): void {
        $x = self::positive();
        $x['companies'][1]['contacts'] = [
            self::row('contacts', ['id' => '1', 'name' => 'Acme  Coop', 'type' => 'vendor']),
            // The same vendor registered again and deleted: merged into the only live same-name vendor.
            self::row('contacts', ['id' => '2', 'name' => 'ACME coop', 'type' => 'vendor', 'deleted_at' => '2026-01-01 00:00:00']),
            // A deleted vendor with no live twin is its own archived contact.
            self::row('contacts', ['id' => '3', 'name' => 'Old Supplier', 'type' => 'vendor', 'deleted_at' => '2026-01-02 00:00:00']),
            // A deleted customer is never merged into a vendor of the same name.
            self::row('contacts', ['id' => '4', 'name' => 'Acme Coop', 'type' => 'customer', 'deleted_at' => '2026-01-03 00:00:00']),
        ];
        $x['companies'][1]['categories'][] = self::row('categories',
            ['id' => '9', 'name' => 'Old costs', 'type' => 'expense', 'code' => 'OLD', 'deleted_at' => '2026-01-04 00:00:00']);
        $x['companies'][1]['documents'][0]['contact_id'] = '2';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $contacts = array_column(self::records($result, 'contacts'), null, 'id');
        $this->assertSame('active', $contacts['1']['state']);
        $this->assertSame('vendor', $contacts['1']['fields']['contact_kind']);
        $this->assertArrayNotHasKey('source_lifecycle', (array)$contacts['1']['fields']['evidence']);
        $this->assertSame(['merged_into_same_name_contact'], $contacts['2']['fields']['qualification']['withheld']);
        foreach (['3', '4'] as $id) {
            $this->assertSame('archived', $contacts[$id]['state'], $id);
            $this->assertArrayHasKey('layout', $contacts[$id]['fields'], $id);
            $this->assertSame('deleted', $contacts[$id]['fields']['evidence']['source_lifecycle']['state'], $id);
            $this->assertNotNull($contacts[$id]['fields']['evidence']['source_lifecycle']['deleted_at'], $id);
        }
        $this->assertSame('customer', $contacts['4']['fields']['contact_kind']);
        // A live document never names a contact deleted at the source, merged or not: unchanged live behaviour.
        $bill = self::records($result, 'bills')[0];
        $this->assertSame('active', $bill['state']);
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertContains('supplier_unproven', $bill['fields']['qualification']['withheld']);
        // A live document of a live contact never carries a category deleted at the source.
        $live = $x;
        $live['companies'][1]['documents'][0]['contact_id'] = '1';
        $live['companies'][1]['documents'][0]['category_id'] = '9';
        $liveBill = self::records((new AkauntingDatabaseBundleConverter())->convert($live, 'synthetic-alpha',
            self::evidence()), 'bills')[0];
        $this->assertSame('librefinance.neutral.bill.v1', $liveBill['fields']['layout']);
        $this->assertSame([], array_values(array_filter($liveBill['references'],
            static fn(array $r): bool => $r['role'] === 'category')));
        $this->assertSame('9', $liveBill['fields']['observed']['category_id']);
        // Archived history may name a deleted contact (through its same-name merge) and a deleted category.
        $history = self::deletedBill();
        $history['companies'][1]['contacts'] = $x['companies'][1]['contacts'];
        $history['companies'][1]['categories'] = $x['companies'][1]['categories'];
        $history['companies'][1]['documents'][0]['contact_id'] = '2';
        $history['companies'][1]['documents'][0]['category_id'] = '9';
        $archivedBill = self::records((new AkauntingDatabaseBundleConverter())->convert($history, 'synthetic-alpha',
            self::evidence()), 'bills')[0];
        $this->assertSame('archived', $archivedBill['state']);
        $this->assertSame('librefinance.neutral.bill.v1', $archivedBill['fields']['layout']);
        $this->assertContains(['workspaceId' => 'synthetic-alpha:1', 'resource' => 'contacts', 'id' => '1',
            'role' => 'supplier', 'type' => 'reference'], $archivedBill['references']);
        $this->assertSame('2', $archivedBill['fields']['evidence']['document']['source_contact_id']);
        $this->assertContains(['workspaceId' => 'synthetic-alpha:1', 'resource' => 'categories', 'id' => '9',
            'role' => 'category', 'type' => 'reference'], $archivedBill['references']);
        foreach ([$live, $history] as $variant) {
            $direct = (new AkauntingDatabaseBundleConverter())->convert($variant, 'synthetic-alpha', self::evidence());
            $pages = self::streamed($variant);
            foreach (['contacts', 'bills', 'bill_lines'] as $name) {
                $this->assertSame(array_column(self::records($direct, $name), null, 'id'), $pages[$name] ?? [], $name);
            }
        }
        // A deleted category is archived and never keeps a code a live category could use.
        $category = array_column(self::records($result, 'categories'), null, 'id')['9'];
        $this->assertSame('archived', $category['state']);
        $this->assertMatchesRegularExpression('/^AKC-[0-9A-F]{32}$/D', $category['fields']['code']);
        $this->assertSame('OLD', $category['fields']['observed']['code']);
        $this->assertSame('source_deleted', $category['fields']['evidence']['derived_identity']['source_value']);
        $pages = self::streamed($x);
        foreach (['contacts', 'categories', 'bills', 'bill_lines'] as $name) {
            $this->assertSame(array_column(self::records($result, $name), null, 'id'), $pages[$name] ?? [], $name);
        }
    }

    public function testLiveCategoryUnderADeletedParentStaysWithheldAndLiveDocumentsAreUnchanged(): void {
        $x = self::positive();
        $x['companies'][1]['categories'][] = self::row('categories',
            ['id' => '8', 'name' => 'Old group', 'type' => 'expense', 'code' => 'OLDG', 'deleted_at' => '2026-01-04 00:00:00']);
        $x['companies'][1]['categories'][] = self::row('categories',
            ['id' => '7', 'name' => 'Still used', 'type' => 'expense', 'code' => 'USED', 'parent_id' => '8']);
        $x['companies'][1]['documents'][0]['category_id'] = '7';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $categories = array_column(self::records($result, 'categories'), null, 'id');
        $this->assertSame('archived', $categories['8']['state']);
        $this->assertArrayHasKey('layout', $categories['8']['fields']);
        $this->assertSame('active', $categories['7']['state']);
        $this->assertArrayNotHasKey('layout', $categories['7']['fields']);
        $this->assertContains('parent_category_deleted', $categories['7']['fields']['qualification']['withheld']);
        // The live bill still qualifies; its (withheld) category stays unresolved in the core, as before.
        $bill = self::records($result, 'bills')[0];
        $this->assertSame('librefinance.neutral.bill.v1', $bill['fields']['layout']);
        $pages = self::streamed($x);
        foreach (['categories', 'bills'] as $name) {
            $this->assertSame(array_column(self::records($result, $name), null, 'id'), $pages[$name] ?? [], $name);
        }
    }

    public function testLiveLineUnderADeletedDocumentNeverJoinsItsArchivedHistory(): void {
        $x = self::deletedBill();
        $x['companies'][1]['document_items'][] = self::row('document_items', ['id' => '4', 'name' => 'Stray line',
            'price' => '7.0000', 'total' => '7.0000', 'type' => 'bill-item', 'document_id' => '1', 'quantity' => '1',
            'tax' => '0.0000', 'discount_rate' => '0.0000', 'discount_type' => 'normal']);
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $this->assertSame('archived', self::records($result, 'bills')[0]['state']);
        $this->assertArrayHasKey('layout', self::records($result, 'bills')[0]['fields']);
        $lines = array_column(self::records($result, 'bill_lines'), null, 'id');
        $this->assertSame('active', $lines['4']['state']);
        $this->assertArrayNotHasKey('layout', $lines['4']['fields']);
        $this->assertContains('line_not_part_of_document', $lines['4']['fields']['qualification']['withheld']);
        $this->assertSame($lines, self::streamed($x)['bill_lines'] ?? []);
    }

    /** A bill deleted at the source with the children Akaunting deleted together with it (synthetic values). */
    private static function deletedBill(): array {
        $x = self::positive();
        $with = '2026-03-10 11:59:58';
        $x['companies'][1]['documents'][0]['deleted_at'] = '2026-03-10 12:00:00';
        foreach (['document_items', 'document_totals'] as $table) {
            foreach (array_keys($x['companies'][1][$table]) as $k) {
                $x['companies'][1][$table][$k]['deleted_at'] = $with;
            }
        }
        $x['companies'][1]['transactions'][0]['deleted_at'] = $with;
        // A line removed by an earlier edit is not part of the archived document.
        $x['companies'][1]['document_items'][] = self::row('document_items', ['id' => '3', 'name' => 'Old line',
            'price' => '5.0000', 'total' => '5.0000', 'type' => 'bill-item', 'document_id' => '1', 'quantity' => '1',
            'tax' => '0.0000', 'discount_rate' => '0.0000', 'discount_type' => 'normal',
            'deleted_at' => '2026-03-02 00:00:00']);
        return $x;
    }

    public function testDeletedDocumentIsArchivedHistoryWithTheChildrenDeletedWithItAndDirectAndStreamingAgree(): void {
        $x = self::deletedBill();
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $bill = self::records($result, 'bills')[0];
        $this->assertSame('archived', $bill['state']);
        $this->assertSame('librefinance.neutral.bill.v1', $bill['fields']['layout']);
        $this->assertSame('2026-03-10T12:00:00Z', $bill['fields']['source_deleted_at']);
        $this->assertSame('deleted', $bill['fields']['evidence']['source_lifecycle']['state']);
        // Archived history always takes a derived number; the original stays exact.
        $this->assertMatchesRegularExpression('/^AKD-[0-9A-F]{32}$/D', $bill['fields']['number']);
        $this->assertSame('DOC-1', $bill['fields']['source_number']);
        $this->assertSame('source_deleted', $bill['fields']['evidence']['derived_identity']['source_value']);
        $this->assertSame(['total' => '3000', 'subtotal' => '3000', 'tax' => '0', 'paid' => '1250'],
            array_column($bill['money'], 'minor', 'role'));
        $this->assertSame(1, $bill['fields']['evidence']['document']['payment_count']);
        $lines = array_column(self::records($result, 'bill_lines'), null, 'id');
        foreach (['1', '2'] as $id) {
            $this->assertSame('archived', $lines[$id]['state'], $id);
            $this->assertArrayHasKey('layout', $lines[$id]['fields'], $id);
        }
        $this->assertSame('deleted', $lines['3']['state']);
        $this->assertArrayNotHasKey('layout', $lines['3']['fields']);
        $pages = self::streamed($x);
        foreach (['bills', 'bill_lines', 'contacts'] as $name) {
            $this->assertSame(array_column(self::records($result, $name), null, 'id'), $pages[$name] ?? [], $name);
        }
    }

    public function testDeletedDocumentWhoseChildrenWereNotDeletedWithItIsWithheld(): void {
        // Totals still live: the archived document has no proven totals.
        $x = self::deletedBill();
        foreach (array_keys($x['companies'][1]['document_totals']) as $k) {
            $x['companies'][1]['document_totals'][$k]['deleted_at'] = null;
        }
        $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()), 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertContains('subtotal_not_in_source', $bill['fields']['qualification']['withheld']);
        // The payment deleted long before the document is not paid proof: the partial status contradicts it.
        $x = self::deletedBill();
        $x['companies'][1]['transactions'][0]['deleted_at'] = '2026-03-08 00:00:00';
        $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()), 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertContains('status_contradicts_paid', $bill['fields']['qualification']['withheld']);
        // A child deleted after its document is never part of it.
        $x = self::deletedBill();
        foreach (array_keys($x['companies'][1]['document_items']) as $k) {
            if ($x['companies'][1]['document_items'][$k]['id'] !== '3') {
                $x['companies'][1]['document_items'][$k]['deleted_at'] = '2026-03-10 12:00:01';
            }
        }
        $bill = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()), 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertContains('lines_not_in_source', $bill['fields']['qualification']['withheld']);
    }

    public function testPayeeRecordPassesTheCoreLayoutValidatorOnlyWithTheCombinedCoreCandidate(): void {
        // Version gate: needs the core layout that admits contact_kind=payee (and archived contacts).
        $x = self::positive();
        $x['companies'][1]['contacts'][0]['type'] = 'employee';
        $x['companies'][1]['contacts'][0]['enabled'] = '0';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $entries = [];
        $resources = [];
        foreach (['contacts', 'bills'] as $resource) {
            $record = self::records($result, $resource)[0];
            $key = 'synthetic-alpha:1/' . $resource;
            $resources[$key] = 'complete';
            $entries[$key . '/1'] = ['workspaceId' => 'synthetic-alpha:1', 'resource' => $resource, 'id' => '1',
                'version' => $record['version'], 'sha256' => hash('sha256', json_encode($record, JSON_THROW_ON_ERROR)),
                'state' => $record['state'], 'record' => $record];
        }
        $qualified = (new \OCA\LibreFinance\Import\Interchange\NeutralRecordLayoutValidator())
            ->qualify($entries, $resources, []);
        foreach ($qualified['items'] as $item) {
            if ($item['resource'] === 'contacts') {
                $this->assertTrue($item['qualified'], json_encode($item['reasons'], JSON_THROW_ON_ERROR));
            }
        }
    }

    public function testContactOfAnotherCompanyNeverProvesTheCounterparty(): void {
        $x = self::positive();
        $x['companies'][1]['contacts'] = [];
        $x['companies'][2] = array_fill_keys(DatabaseSchema::order(), []);
        $x['companies'][2]['contacts'] = [self::row('contacts', ['id' => '1', 'company_id' => '2', 'name' => 'Acme', 'type' => 'employee'])];
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $bill = self::records($result, 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertContains('supplier_unproven', $bill['fields']['qualification']['withheld']);
        $pages = self::streamed($x);
        $this->assertSame(array_column(self::records($result, 'bills'), null, 'id'), $pages['bills']);
    }

    public function testAmountAboveTheNativeMoneyBoundIsWithheldNotAborted(): void {
        $x = self::positive();
        $x['companies'][1]['documents'][0]['amount'] = '1000000000.0000';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence(['precision' => 4]));
        $this->assertSame('complete', $result['inspection']['status']);
        $bill = self::records($result, 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertContains('total_ambiguous', $bill['fields']['qualification']['withheld']);
        $this->assertSame('1000000000.0000', $bill['fields']['observed']['amount']);
        $x = self::positive();
        $x['companies'][1]['transactions'][0]['amount'] = '1000000000.0000';
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence(['precision' => 4]));
        $this->assertArrayNotHasKey('layout', self::records($result, 'bills')[0]['fields']);
    }

    public function testTotalRowsOfAnotherDocumentTypeWithholdTheDocument(): void {
        $x = self::positive();
        foreach ($x['companies'][1]['document_totals'] as $i => $t) {
            $x['companies'][1]['document_totals'][$i]['type'] = 'invoice';
        }
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $bill = self::records($result, 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertContains('total_type_conflict', $bill['fields']['qualification']['withheld']);
        $this->assertCount(3, self::records($result, 'document_totals'));
        $this->assertSame('invoice', self::records($result, 'document_totals')[0]['fields']['observed']['type']);
    }

    public function testNegativeSignedLineRequiresExplicitZeroDiscountNotNull(): void {
        $x = self::positive('bill');
        $x['companies'][1]['documents'][0]['amount'] = '25.0000';
        foreach ([0, 2] as $index) $x['companies'][1]['document_totals'][$index]['amount'] = '25.0000';
        $x['companies'][1]['document_items'][] = self::row('document_items', [
            'id' => '3', 'type' => 'bill-item', 'document_id' => '1', 'name' => 'Historical adjustment',
            'quantity' => '-1.0000', 'price' => '5.0000', 'tax' => '0.0000', 'discount_rate' => null,
            'discount_type' => 'normal', 'total' => '-5.0000']);
        $doc = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()), 'bills')[0];
        $this->assertArrayNotHasKey('layout', $doc['fields']);
        $this->assertContains('line_discount_ambiguous', $doc['fields']['qualification']['withheld']);
    }

    public function testDeletedTotalRowsNeverCountTowardTheLiveEvidenceCap(): void {
        $x = self::positive();
        $template = $x['companies'][1]['document_totals'][0];
        for ($i = 0; $i < 300; $i++) {
            $x['companies'][1]['document_totals'][] = ['id' => (string)(1000 + $i), 'deleted_at' => '2020-01-01 00:00:00'] + $template;
        }
        $doc = self::records((new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence()), 'bills')[0];
        $this->assertNotContains('too_many_total_rows', $doc['fields']['qualification']['withheld'] ?? []);
    }

    private static function derived(string $resource, string $label, string $id): string {
        return ($resource === 'items' ? 'AKI-' : 'AKC-') . strtoupper(substr(hash('sha256',
            'librefinance-akaunting-derived-v1|' . $resource . '|' . $label . '|' . $id), 0, 32));
    }

    private static function derivedFixture(): array {
        $one = 'synthetic-alpha:1';
        return self::extraction([
            1 => [
                'categories' => [
                    self::row('categories', ['id' => '1', 'name' => 'Null code', 'type' => 'income']),
                    self::row('categories', ['id' => '2', 'code' => '', 'name' => 'Empty code', 'type' => 'expense']),
                    self::row('categories', ['id' => '3', 'code' => 'bad code', 'name' => 'Malformed', 'type' => 'income']),
                    self::row('categories', ['id' => '4', 'code' => 'REAL-1', 'name' => 'Real', 'type' => 'income']),
                    self::row('categories', ['id' => '5', 'code' => self::derived('categories', $one, '6'),
                        'name' => 'Squatter', 'type' => 'income']),
                    self::row('categories', ['id' => '6', 'name' => 'Collides', 'type' => 'income']),
                ],
                'items' => [
                    self::row('items', ['id' => '1', 'type' => 'product', 'name' => 'Widget', 'sale_price' => '12.50']),
                    self::row('items', ['id' => '2', 'type' => 'service', 'name' => 'Gadget', 'sku' => '', 'sale_price' => '3.00']),
                    self::row('items', ['id' => '3', 'type' => 'product', 'name' => 'Bad', 'sku' => 'bad sku', 'sale_price' => '1.00']),
                    self::row('items', ['id' => '4', 'type' => 'product', 'name' => 'Real', 'sku' => 'REAL-SKU', 'sale_price' => '1.00']),
                    self::row('items', ['id' => '5', 'type' => 'product', 'name' => 'Squatter', 'sale_price' => '1.00',
                        'sku' => self::derived('items', $one, '6')]),
                    self::row('items', ['id' => '6', 'type' => 'product', 'name' => 'Collides', 'sale_price' => '1.00']),
                ],
            ],
            // Another source company holding the very value company 1 would derive must never collide with it.
            2 => ['categories' => [
                self::row('categories', ['id' => '1', 'company_id' => '2', 'code' => self::derived('categories', $one, '1'),
                    'name' => 'Foreign', 'type' => 'income']),
                self::row('categories', ['id' => '2', 'company_id' => '2', 'name' => 'Own two', 'type' => 'income']),
            ]],
        ]);
    }

    public function testMissingCodeAndSkuAreDerivedStablyWithProvenanceAndNeverRewriteRealValues(): void {
        $ev = self::evidence(['catalogCurrency' => 'EUR', 'catalogPrecision' => 2]);
        $x = self::derivedFixture();
        $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', $ev);
        $cat = array_column(self::records($result, 'categories'), null, 'id');
        $first = self::derived('categories', 'synthetic-alpha:1', '1');
        $this->assertMatchesRegularExpression('/^[A-Z0-9_-]{2,40}$/D', $first);
        $this->assertSame($first, $cat['1']['fields']['code']);
        $this->assertNull($cat['1']['fields']['observed']['code']);
        $this->assertSame(['field' => 'code', 'source_value' => 'null', 'method' => 'sha256_workspace_resource_row_id',
            'workspace' => 'synthetic-alpha:1', 'row_id' => '1', 'collision_checked' => true],
            $cat['1']['fields']['evidence']['derived_identity']);
        $this->assertSame(self::derived('categories', 'synthetic-alpha:1', '2'), $cat['2']['fields']['code']);
        $this->assertSame('', $cat['2']['fields']['observed']['code']);
        $this->assertSame('empty', $cat['2']['fields']['evidence']['derived_identity']['source_value']);
        // A present valid value is copied as-is. A present incompatible income/expense code gets a separate
        // derived native key, while the original stays verbatim in the sealed observed fields.
        $this->assertSame('REAL-1', $cat['4']['fields']['code']);
        $this->assertArrayNotHasKey('derived_identity', $cat['4']['fields']['evidence']);
        $this->assertSame(self::derived('categories', 'synthetic-alpha:1', '3'), $cat['3']['fields']['code']);
        $this->assertSame('bad code', $cat['3']['fields']['observed']['code']);
        $this->assertSame('incompatible_native_key', $cat['3']['fields']['evidence']['derived_identity']['source_value']);
        // A valid source code equal to a derived value is a collision: the missing-code row is quarantined.
        $this->assertSame(self::derived('categories', 'synthetic-alpha:1', '6'), $cat['5']['fields']['code']);
        $this->assertArrayNotHasKey('derived_identity', $cat['5']['fields']['evidence']);
        $this->assertArrayNotHasKey('layout', $cat['6']['fields']);
        $this->assertSame(['derived_code_collision'], $cat['6']['fields']['qualification']['withheld']);
        $this->assertNull($cat['6']['fields']['observed']['code']);
        $this->assertEquals(['derivedIdentities' => ['categories' => 4, 'items' => 2],
            'derivedIdentityCollisions' => ['categories' => 1, 'items' => 1]],
            array_intersect_key($result['report'], ['derivedIdentities' => 1, 'derivedIdentityCollisions' => 1]));

        $items = array_column(self::records($result, 'items'), null, 'id');
        $this->assertSame(self::derived('items', 'synthetic-alpha:1', '1'), $items['1']['fields']['sku']);
        $this->assertMatchesRegularExpression('/^[A-Z0-9._-]{1,48}$/D', $items['1']['fields']['sku']);
        $this->assertNull($items['1']['fields']['observed']['sku']);
        $this->assertSame('derived_from_source_identity', $items['1']['fields']['evidence']['catalog']['sku']);
        $this->assertSame('1250', array_column($items['1']['money'], 'minor', 'role')['sale_price']);
        $this->assertSame('empty', $items['2']['fields']['evidence']['derived_identity']['source_value']);
        $this->assertSame('REAL-SKU', $items['4']['fields']['sku']);
        $this->assertSame(['catalog_identity_unqualified'], $items['3']['fields']['qualification']['withheld']);
        $this->assertSame(['derived_sku_collision'], $items['6']['fields']['qualification']['withheld']);
        $this->assertArrayNotHasKey('layout', $items['6']['fields']);

        // Source company isolation: company 2 holds company 1's derived value yet company 1 still derives it.
        $other = array_column(self::records($result, 'categories', 'synthetic-alpha:2'), null, 'id');
        $this->assertSame($first, $other['1']['fields']['code']);
        $this->assertArrayNotHasKey('derived_identity', $other['1']['fields']['evidence']);
        $this->assertSame(self::derived('categories', 'synthetic-alpha:2', '2'), $other['2']['fields']['code']);
        $this->assertNotSame($first, $other['2']['fields']['code']);

        // Replay is byte-identical; another instance derives different values from the same rows.
        $again = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', $ev);
        $this->assertSame($result['chunks'], $again['chunks']);
        $beta = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-beta', $ev);
        $this->assertSame(self::derived('categories', 'synthetic-beta:1', '1'),
            self::records($beta, 'categories', 'synthetic-beta:1')[0]['fields']['code']);
        // Without declared catalog evidence a missing SKU is not derived (and no lookup is needed).
        $plain = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha');
        $this->assertArrayNotHasKey('layout', array_column(self::records($plain, 'items'), null, 'id')['1']['fields']);
    }

    public function testDerivedIdentityDirectAndIndexedPagesAgreeWithBoundedExactLookups(): void {
        $ev = self::evidence(['catalogCurrency' => 'EUR', 'catalogPrecision' => 2]);
        $x = self::derivedFixture();
        $converter = new AkauntingDatabaseBundleConverter();
        $whole = $converter->convert($x, 'synthetic-alpha', $ev);
        $source = $x['companies'][1];
        $calls = [];
        $lookup = static function (string $table, string $column, array $ids) use ($source, &$calls): iterable {
            $calls[] = [$table, $column, count($ids)];
            $rows = array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
            usort($rows, static fn(array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
            yield from $rows;
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => $x['storage']];
        $evidence = $ev[0];
        unset($evidence['company']);
        $pages = [];
        foreach (['categories', 'items'] as $table) {
            foreach (array_chunk($source[$table], 1) as $part) {
                foreach ($converter->convertPage(1, $table, $part, $lookup, 'synthetic-alpha:1', self::CUTOFF,
                    $report, $evidence) as $resource => $records) {
                    foreach ($records as $record) {
                        $pages[$resource][$record['id']] = json_decode(json_encode($record, JSON_THROW_ON_ERROR),
                            true, 32, JSON_THROW_ON_ERROR);
                    }
                }
            }
        }
        foreach (['categories', 'items'] as $resource) {
            $this->assertSame(array_column(self::records($whole, $resource), null, 'id'), $pages[$resource], $resource);
        }
        // One exact, single-value, company-scoped lookup per identity needing derivation (missing items and
        // categories, plus the income/expense category whose present code is not a native key); none for valid values.
        $this->assertCount(7, $calls);
        foreach ($calls as [$table, $column, $count]) {
            $this->assertSame(1, $count);
            $this->assertContains([$table, $column], [['categories', 'code'], ['items', 'sku']]);
        }
    }

    private static function incompatibleFixture(string $parentCode = 'bad code'): array {
        $one = 'synthetic-alpha:1';
        return self::extraction([
            1 => ['categories' => [
                self::row('categories', ['id' => '1', 'code' => 'bad code', 'name' => 'Space', 'type' => 'income']),
                self::row('categories', ['id' => '2', 'code' => 'a.b!', 'name' => 'Punctuation', 'type' => 'expense']),
                self::row('categories', ['id' => '3', 'code' => 'X', 'name' => 'Short', 'type' => 'income']),
                self::row('categories', ['id' => '4', 'code' => 'VALID_4', 'name' => 'Valid', 'type' => 'income']),
                self::row('categories', ['id' => '5', 'code' => 'AKC-NATIVE', 'name' => 'Native', 'type' => 'expense']),
                // Archived (and deleted) rows still count as collision owners.
                self::row('categories', ['id' => '6', 'code' => self::derived('categories', $one, '7'),
                    'name' => 'Archived squatter', 'type' => 'income', 'enabled' => '0']),
                self::row('categories', ['id' => '7', 'code' => 'bad code', 'name' => 'Collides', 'type' => 'income']),
                self::row('categories', ['id' => '8', 'code' => 'bad code', 'name' => 'Other kind', 'type' => 'other']),
                self::row('categories', ['id' => '9', 'code' => $parentCode, 'name' => 'Parent', 'type' => 'income']),
                self::row('categories', ['id' => '10', 'code' => 'CHILD', 'name' => 'Child', 'type' => 'income', 'parent_id' => '9']),
            ]],
            // Another company holding company 1's derived value must not collide with it.
            2 => ['categories' => [
                self::row('categories', ['id' => '1', 'company_id' => '2', 'code' => self::derived('categories', $one, '1'),
                    'name' => 'Foreign', 'type' => 'income']),
                self::row('categories', ['id' => '2', 'company_id' => '2', 'code' => 'bad code', 'name' => 'Own', 'type' => 'income']),
            ]],
        ]);
    }

    public function testIncompatiblePresentCategoryCodeGetsSeparateDerivedKeyAndKeepsSourceValue(): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::incompatibleFixture(), 'synthetic-alpha',
            self::evidence());
        $cat = array_column(self::records($result, 'categories'), null, 'id');
        foreach (['1' => 'bad code', '2' => 'a.b!', '3' => 'X'] as $id => $original) {
            $this->assertSame(self::derived('categories', 'synthetic-alpha:1', (string)$id), $cat[$id]['fields']['code'], (string)$id);
            $this->assertSame($original, $cat[$id]['fields']['observed']['code'], (string)$id);
            $this->assertSame('incompatible_native_key', $cat[$id]['fields']['evidence']['derived_identity']['source_value']);
            $this->assertSame('code', $cat[$id]['fields']['evidence']['derived_identity']['field']);
            $this->assertTrue($cat[$id]['fields']['evidence']['derived_identity']['collision_checked']);
        }
        // Valid and native-looking keys are unchanged and carry no provenance.
        foreach (['4' => 'VALID_4', '5' => 'AKC-NATIVE'] as $id => $code) {
            $this->assertSame($code, $cat[$id]['fields']['code']);
            $this->assertArrayNotHasKey('derived_identity', $cat[$id]['fields']['evidence']);
        }
        // Collision with an archived source row: withheld, original untouched.
        $this->assertArrayNotHasKey('layout', $cat['7']['fields']);
        $this->assertSame(['derived_code_collision'], $cat['7']['fields']['qualification']['withheld']);
        $this->assertSame('bad code', $cat['7']['fields']['observed']['code']);
        // Unknown type is never classified as income/expense: it stays withheld with its code untouched.
        $this->assertArrayNotHasKey('layout', $cat['8']['fields']);
        $this->assertSame(['code_unqualified'], $cat['8']['fields']['qualification']['withheld']);
        $this->assertSame('bad code', $cat['8']['fields']['observed']['code']);
        // Cross-company isolation: company 2 holding company 1's derived value does not collide with company 1.
        $other = array_column(self::records($result, 'categories', 'synthetic-alpha:2'), null, 'id');
        $this->assertSame(self::derived('categories', 'synthetic-alpha:1', '1'), $other['1']['fields']['code']);
        $this->assertSame(self::derived('categories', 'synthetic-alpha:2', '2'), $other['2']['fields']['code']);
    }

    public function testDerivedKeyForIncompatibleParentLeavesParentIdentityAndChildReferenceUnchanged(): void {
        $with = fn(string $parentCode) => array_column(self::records((new AkauntingDatabaseBundleConverter())
            ->convert(self::incompatibleFixture($parentCode), 'synthetic-alpha', self::evidence()), 'categories'), null, 'id');
        $derived = $with('bad code');
        $valid = $with('PARENT-9');
        $this->assertSame('9', $derived['9']['id']);
        $this->assertSame($valid['9']['id'], $derived['9']['id']);
        $this->assertSame($valid['10']['references'], $derived['10']['references']);
        $this->assertSame('9', $derived['10']['fields']['observed']['parent_id']);
        $this->assertSame($valid['10']['fields']['code'], $derived['10']['fields']['code']);
    }

    public function testIncompatibleCategoryCodeDirectAndStreamedPagesAgree(): void {
        $ev = self::evidence();
        $x = self::incompatibleFixture();
        $converter = new AkauntingDatabaseBundleConverter();
        $whole = $converter->convert($x, 'synthetic-alpha', $ev);
        $source = $x['companies'][1];
        $lookup = static function (string $table, string $column, array $ids) use ($source): iterable {
            $rows = array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
            usort($rows, static fn(array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
            yield from $rows;
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => $x['storage']];
        $evidence = $ev[0];
        unset($evidence['company']);
        $pages = [];
        foreach (array_chunk($source['categories'], 3) as $part) {
            foreach ($converter->convertPage(1, 'categories', $part, $lookup, 'synthetic-alpha:1', self::CUTOFF,
                $report, $evidence) as $resource => $records) {
                foreach ($records as $record) {
                    $pages[$resource][$record['id']] = json_decode(json_encode($record, JSON_THROW_ON_ERROR),
                        true, 32, JSON_THROW_ON_ERROR);
                }
            }
        }
        $this->assertSame(array_column(self::records($whole, 'categories'), null, 'id'), $pages['categories']);
    }

    public function testFailingCollisionLookupFailsThePageClosed(): void {
        $x = self::derivedFixture();
        $lookup = static function (string $table, string $column, array $ids): iterable {
            throw new DomainException('database_invalid_related_scope');
            yield [];
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $this->expectException(DomainException::class);
        (new AkauntingDatabaseBundleConverter())->convertPage(1, 'categories', [$x['companies'][1]['categories'][0]],
            $lookup, 'synthetic-alpha:1', self::CUTOFF, $report, null);
    }

    private static function numbered(string $kind, string $number): array {
        $x = self::positive($kind);
        $x['companies'][1]['documents'][0]['document_number'] = $number;
        return $x;
    }

    private static function derivedNumber(string $kind, string $label, string $id): string {
        return 'AKD-' . strtoupper(substr(hash('sha256',
            'librefinance-akaunting-derived-v1|' . $kind . 's|' . $label . '|' . $id), 0, 32));
    }

    public function testUnsupportedOriginalNumberGetsDerivedNativeNumberAndKeepsTheExactOriginal(): void {
        foreach (['bill', 'invoice'] as $kind) {
            foreach (['doc@1', 'a', ' x ', "INV\u{00A0}1", 'Nº 12', 'doc#1/2026'] as $original) {
                $x = self::numbered($kind, $original);
                $result = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
                $document = self::records($result, $kind . 's')[0];
                $derived = self::derivedNumber($kind, 'synthetic-alpha:1', '1');
                $why = $kind . ' ' . json_encode($original);
                $this->assertSame('librefinance.neutral.' . $kind . '.v1', $document['fields']['layout'] ?? null, $why);
                $this->assertSame($derived, $document['fields']['number'], $why);
                $this->assertMatchesRegularExpression('~^[A-Z0-9_./: -]{2,80}$~D', $document['fields']['number']);
                $this->assertSame($original, $document['fields']['source_number'], $why);
                $this->assertSame($original, $document['fields']['observed']['document_number'], $why);
                $this->assertSame(['field' => 'document_number', 'source_value' => 'present_unsupported',
                    'method' => 'sha256_workspace_resource_row_id', 'workspace' => 'synthetic-alpha:1', 'row_id' => '1',
                    'collision_checked' => true, 'native_field' => 'number', 'original_field' => 'source_number'],
                    $document['fields']['evidence']['derived_identity'], $why);
                $this->assertSame(2, $result['report']['qualified'][$kind . '_lines'], $why);
                $this->assertSame(1, $result['report']['derivedIdentities'][$kind . 's'] ?? null, $why);
                $other = $kind === 'bill' ? 'invoices' : 'bills';
                $this->assertArrayNotHasKey($other, $result['report']['derivedIdentities'], $why);
                // Status, paid amount and totals are unchanged by the identifier derivation.
                $this->assertSame('3000', array_column($document['money'], 'minor', 'role')['total']);
                $this->assertSame('1250', array_column($document['money'], 'minor', 'role')['paid']);
                $this->assertSame('partial', $document['fields']['status']);
                // Repeated extraction is byte-identical.
                $again = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
                $this->assertSame($result['chunks'], $again['chunks'], $why);
            }
            // Another instance derives a different, equally stable number from the same row.
            $beta = (new AkauntingDatabaseBundleConverter())->convert(self::numbered($kind, 'doc@1'), 'synthetic-beta',
                self::evidence());
            $this->assertSame(self::derivedNumber($kind, 'synthetic-beta:1', '1'),
                self::records($beta, $kind . 's', 'synthetic-beta:1')[0]['fields']['number']);
        }
    }

    public function testCorruptOriginalNumberIsRefusedWithoutDerivation(): void {
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::numbered('bill', "\xFF\xFEdoc"),
            'synthetic-alpha', self::evidence());
        $bill = self::records($result, 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertSame('number_unqualified', $bill['fields']['qualification']['withheld'][0]);
        $this->assertArrayNotHasKey('document_number', $bill['fields']['observed']);
        $this->assertStringStartsWith('omitted_length_', $bill['fields']['absent']['document_number']);
        $this->assertArrayNotHasKey('bills', $result['report']['derivedIdentities'] ?? []);
    }

    public function testNativeCompatibleNumbersAreNeverRewrittenAndEqualOriginalIsNotRepeated(): void {
        foreach (['bill', 'invoice'] as $kind) {
            $same = self::records((new AkauntingDatabaseBundleConverter())->convert(self::positive($kind),
                'synthetic-alpha', self::evidence()), $kind . 's')[0];
            $this->assertSame('DOC-1', $same['fields']['number']);
            $this->assertArrayNotHasKey('source_number', $same['fields']);
            $this->assertArrayNotHasKey('derived_identity', $same['fields']['evidence']);
            $folded = self::records((new AkauntingDatabaseBundleConverter())->convert(self::numbered($kind, ' doc-1 '),
                'synthetic-alpha', self::evidence()), $kind . 's')[0];
            $this->assertSame('DOC-1', $folded['fields']['number']);
            $this->assertSame(' doc-1 ', $folded['fields']['source_number']);
            $this->assertArrayNotHasKey('derived_identity', $folded['fields']['evidence']);
        }
    }

    public function testNativeCompatibleNumberWhoseExactOriginalExceeds80BytesIsRefusedNotSilentlyDropped(): void {
        foreach (['bill', 'invoice'] as $kind) {
            $original = ' ' . str_repeat('a', 80);
            $result = (new AkauntingDatabaseBundleConverter())->convert(self::numbered($kind, $original),
                'synthetic-alpha', self::evidence());
            $document = self::records($result, $kind . 's')[0];
            $this->assertArrayNotHasKey('layout', $document['fields'], $kind);
            $this->assertContains('number_original_unrepresentable', $document['fields']['qualification']['withheld'], $kind);
            $this->assertSame($original, $document['fields']['observed']['document_number'], $kind);
            // Negative control: the same number within 80 bytes still qualifies and keeps its exact original.
            $ok = self::records((new AkauntingDatabaseBundleConverter())->convert(
                self::numbered($kind, ' ' . str_repeat('a', 79)), 'synthetic-alpha', self::evidence()), $kind . 's')[0];
            $this->assertSame(str_repeat('A', 79), $ok['fields']['number'], $kind);
            $this->assertSame(' ' . str_repeat('a', 79), $ok['fields']['source_number'], $kind);
        }
    }

    public function testDerivedNumberCollidingWithARealNativeNumberWithholdsInsteadOfOverriding(): void {
        $derived = self::derivedNumber('bill', 'synthetic-alpha:1', '1');
        $x = self::numbered('bill', 'doc@1');
        // Any document of the company, any type or state, with outer spaces and lower case, is the same native number.
        $x['companies'][1]['documents'][] = self::row('documents', ['id' => '2', 'type' => 'estimate',
            'document_number' => '  ' . strtolower($derived) . ' ', 'deleted_at' => '2026-01-01 00:00:00']);
        // Another source company holding the very value never collides.
        $x['companies'][2]['documents'] = [self::row('documents', ['id' => '1', 'company_id' => '2',
            'type' => 'bill', 'document_number' => $derived])];
        $result = (new AkauntingDatabaseBundleConverter())->convert(self::extraction($x['companies']) + [], 'synthetic-alpha',
            self::evidence());
        $bill = self::records($result, 'bills')[0];
        $this->assertArrayNotHasKey('layout', $bill['fields']);
        $this->assertSame(['derived_number_collision'], $bill['fields']['qualification']['withheld']);
        $this->assertSame('doc@1', $bill['fields']['observed']['document_number']);
        $this->assertSame(1, $result['report']['derivedIdentityCollisions']['bills']);
        $this->assertArrayNotHasKey('bills', $result['report']['derivedIdentities'] ?? []);
        $this->assertSame('DOC-1', self::records(
            (new AkauntingDatabaseBundleConverter())->convert(self::positive(), 'synthetic-alpha', self::evidence()),
            'bills')[0]['fields']['number']);
    }

    public static function derivedNumberPageCases(): iterable {
        foreach (['bill', 'invoice'] as $kind) {
            foreach (['plain', 'collision', 'omitted', 'other_company'] as $case) {
                yield $kind . ' ' . $case => [$kind, $case];
            }
        }
    }

    #[DataProvider('derivedNumberPageCases')]
    public function testDerivedNumberDirectAndIndexedPagesAgreeWithBoundedNormalizedLookups(string $kind, string $case): void {
        $x = self::numbered($kind, 'doc@1');
        $derived = self::derivedNumber($kind, 'synthetic-alpha:1', '1');
        if ($case === 'collision') {
            $x['companies'][1]['documents'][] = self::row('documents', ['id' => '2', 'type' => 'estimate',
                'document_number' => ' ' . strtolower($derived) . '  ']);
        } elseif ($case === 'omitted') {
            $x['companies'][1]['documents'][] = self::row('documents', ['id' => '2', 'type' => 'estimate',
                'document_number' => "\0lfa-omitted:5000:" . str_repeat('a', 64)]);
        }
        $companies = $x['companies'];
        if ($case === 'other_company') {
            $companies[2]['documents'] = [self::row('documents', ['id' => '1', 'company_id' => '2', 'type' => 'bill',
                'document_number' => $derived])];
        }
        $x = self::extraction($companies) + [];
        $converter = new AkauntingDatabaseBundleConverter();
        $whole = $converter->convert($x, 'synthetic-alpha', self::evidence());
        $source = $x['companies'][1];
        $calls = [];
        $lookup = static function (string $table, string $column, array $ids) use ($source, &$calls): iterable {
            $calls[] = [$table, $column, $ids];
            $rows = array_values(array_filter($source[$table] ?? [], static function (array $r) use ($table, $column, $ids): bool {
                if ($r['company_id'] !== '1') {
                    return false;
                }
                if ($table === 'documents' && $column === 'document_number') {
                    $v = (string)$r[$column];
                    return str_starts_with($v, "\0lfa-omitted:") || in_array(strtoupper(trim($v, ' ')), $ids, true);
                }
                return in_array((string)$r[$column], $ids, true);
            }));
            usort($rows, static fn(array $a, array $b): int =>
                [(int)$a[$column], (int)$a['id']] <=> [(int)$b[$column], (int)$b['id']]);
            yield from $rows;
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0,
            'numericStorage' => $x['storage']];
        $evidence = self::evidence()[0];
        unset($evidence['company']);
        $pages = [];
        foreach (DatabaseSchema::order() as $table) {
            foreach (array_chunk($source[$table], 1) as $part) {
                foreach ($converter->convertPage(1, $table, $part, $lookup, 'synthetic-alpha:1', self::CUTOFF,
                    $report, $evidence) as $resource => $records) {
                    foreach ($records as $record) {
                        $pages[$resource][$record['id']] = json_decode(json_encode($record, JSON_THROW_ON_ERROR),
                            true, 32, JSON_THROW_ON_ERROR);
                    }
                }
            }
        }
        foreach ($converter->resources() as $resource) {
            $this->assertSame(array_column(self::records($whole, $resource), null, 'id'), $pages[$resource] ?? [],
                $resource);
        }
        $bill = self::records($whole, $kind . 's')[0];
        if (in_array($case, ['collision', 'omitted'], true)) {
            $this->assertSame(['derived_number_collision'], $bill['fields']['qualification']['withheld']);
        } else {
            $this->assertSame($derived, $bill['fields']['number']);
            $this->assertSame('doc@1', $bill['fields']['source_number']);
        }
        $seen = array_values(array_filter($calls, static fn(array $c): bool => $c[0] === 'documents'));
        $this->assertNotSame([], $seen);
        $byNumber = 0;
        foreach ($seen as [$table, $column, $ids]) {
            // Both lookup forms are legitimate: the pre-existing primary-key lookup and the derived-number lookup.
            $this->assertContains($column, ['id', 'document_number']);
            $this->assertLessThanOrEqual(DatabaseSchema::PAGE, count($ids));
            foreach ($ids as $id) {
                if ($column === 'document_number') {
                    $this->assertMatchesRegularExpression('/^AKD-[A-F0-9]{32}$/D', $id);
                } else {
                    $this->assertMatchesRegularExpression('/^[1-9][0-9]{0,19}$/D', $id);
                }
            }
            $byNumber += $column === 'document_number' ? 1 : 0;
        }
        // Negative control: the derived-number proof must actually have queried by number.
        $this->assertGreaterThan(0, $byNumber);
    }

    public function testFailingDocumentNumberLookupFailsThePageClosed(): void {
        $x = self::numbered('bill', 'doc@1');
        $lookup = static function (string $table, string $column, array $ids): iterable {
            if ($table === 'documents' && $column === 'document_number') {
                throw new DomainException('database_invalid_related_scope');
            }
            return [];
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0,
            'numericStorage' => $x['storage']];
        $evidence = self::evidence()[0];
        unset($evidence['company']);
        $this->expectException(DomainException::class);
        (new AkauntingDatabaseBundleConverter())->convertPage(1, 'documents', [$x['companies'][1]['documents'][0]],
            $lookup, 'synthetic-alpha:1', self::CUTOFF, $report, $evidence);
    }

    /**
     * Every table converted in single-record pages, as a staged capture does.
     *
     * @return array{0:array<string,array<string,array<string,mixed>>>,1:array<string,mixed>}
     */
    private static function pagesOf(array $x, ?array $evidence, bool $derive): array {
        $source = $x['companies'][1];
        $lookup = static function (string $table, string $column, array $ids) use ($source): iterable {
            $rows = array_values(array_filter($source[$table] ?? [], static fn(array $r): bool =>
                in_array((string)$r[$column], $ids, true) && $r['company_id'] === '1'));
            usort($rows, static fn(array $a, array $b): int =>
                [(int)$a[$column], (int)$a['id']] <=> [(int)$b[$column], (int)$b['id']]);
            yield from $rows;
        };
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0,
            'numericStorage' => $x['storage']];
        $converter = new AkauntingDatabaseBundleConverter();
        $pages = [];
        foreach (DatabaseSchema::order() as $table) {
            foreach (array_chunk($source[$table], 1) as $part) {
                foreach ($converter->convertPage(1, $table, $part, $lookup, 'synthetic-alpha:1', self::CUTOFF,
                    $report, $evidence, null, $derive) as $resource => $records) {
                    foreach ($records as $record) {
                        $pages[$resource][$record['id']] = json_decode(json_encode($record, JSON_THROW_ON_ERROR),
                            true, 32, JSON_THROW_ON_ERROR);
                    }
                }
            }
        }
        ksort($pages, SORT_STRING);
        return [$pages, $report];
    }

    public function testTaxesAreProjectedAsTaxRulesOnlyWhenProven(): void {
        $x = self::masterData();
        $tax = static fn(string $id, array $over = []): array => self::row('taxes', $over + ['id' => $id,
            'name' => 'Synthetic tax ' . $id, 'type' => 'withholding', 'rate' => '3.0000',
            'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-06 10:00:00']);
        $x['companies'][1]['taxes'] = [
            $tax('1'),
            $tax('2', ['type' => 'inclusive', 'rate' => '2.0000']),
            $tax('3', ['type' => 'normal', 'rate' => '0.6500']),
            $tax('4', ['type' => 'normal', 'rate' => '1.5', 'enabled' => '0', 'updated_at' => '2026-03-01 09:00:00']),
            $tax('5', ['deleted_at' => '2026-04-02 08:00:00']),
            $tax('6', ['type' => 'fixed']),
            $tax('7', ['type' => 'compound']),
            $tax('8', ['rate' => '0.6550']),
            $tax('9', ['created_at' => null]),
            $tax('10', ['enabled' => '0', 'updated_at' => null]),
            $tax('11', ['name' => "  Synthetic\tlong " . str_repeat('x', 200)]),
            $tax('12', ['name' => ' ']),
        ];
        $ev = self::evidence()[0];
        unset($ev['company']);
        [$plain] = self::pagesOf($x, $ev, false);
        [$built, $report] = self::pagesOf($x, $ev, true);
        [$none] = self::pagesOf($x, null, true);
        $this->assertArrayNotHasKey('tax_rules', $plain, 'derivation is opt-in');
        $this->assertArrayNotHasKey('tax_rules', $none, 'no rule without declared company evidence');
        // The raw tax rows (and every other source resource) are identical with and without the projections.
        $this->assertSame($plain, array_intersect_key($built, $plain));
        $this->assertSame('source_only', $built['taxes']['1']['kind']);

        $rules = $built['tax_rules'];
        $this->assertSame(['1', '2', '3', '4', '5', '11'], array_map('strval', array_keys($rules)));
        $project = static fn(array $r): array => array_intersect_key($r['fields'], array_flip(['layout', 'code',
            'label', 'country', 'tax_kind', 'rate_bps', 'inclusive', 'valid_from', 'valid_through', 'source_ref']));
        $this->assertSame(['layout' => 'librefinance.neutral.tax_rule.v1', 'code' => 'AKT-1',
            'label' => 'Synthetic tax 1', 'country' => 'BR', 'tax_kind' => 'withholding', 'rate_bps' => 300,
            'inclusive' => false, 'valid_from' => '2026-01-05', 'source_ref' => 'synthetic-alpha:1:taxes:1'],
            $project($rules['1']));
        $this->assertSame(['master_data', 'active', [], []],
            [$rules['1']['kind'], $rules['1']['state'], $rules['1']['money'], $rules['1']['references']]);
        // An Akaunting "inclusive" tax is the ISS withheld by the customer: a withholding, never inclusive.
        $this->assertSame(['withholding', 200, false, 'inclusive'], [$rules['2']['fields']['tax_kind'],
            $rules['2']['fields']['rate_bps'], $rules['2']['fields']['inclusive'],
            $rules['2']['fields']['evidence']['source_type']]);
        $this->assertSame(['sales', 65, false], [$rules['3']['fields']['tax_kind'], $rules['3']['fields']['rate_bps'],
            $rules['3']['fields']['inclusive']]);
        $this->assertSame([150, '2026-03-01', 'updated_at_of_disabled_tax', false], [$rules['4']['fields']['rate_bps'],
            $rules['4']['fields']['valid_through'], $rules['4']['fields']['evidence']['valid_through_source'],
            $rules['4']['fields']['evidence']['source_enabled']]);
        $this->assertSame(['active', '2026-04-02', 'deleted_at'], [$rules['5']['state'],
            $rules['5']['fields']['valid_through'], $rules['5']['fields']['evidence']['valid_through_source']]);
        $this->assertArrayNotHasKey('valid_through', $rules['1']['fields']);
        $this->assertSame('Synthetic long ' . str_repeat('x', 135), $rules['11']['fields']['label']);
        $this->assertSame(['tax_type_unsupported' => 2, 'rate_not_whole_basis_points' => 1,
            'valid_from_unqualified' => 1, 'disabled_end_unknown' => 1, 'label_unqualified' => 1],
            $report['derivedWithheld']['tax_rules']);
        // Every emitted rule qualifies against the core tax rule layout, with no reason.
        $layout = \OCA\LibreFinance\Import\Interchange\NeutralRecordLayout::all()['tax_rules'];
        $entries = [];
        foreach ($rules as $id => $rule) {
            $this->assertSame([], array_diff(array_keys($rule['fields']),
                [...array_keys($layout['fields']), 'layout', 'evidence']));
            $entries['synthetic-alpha:1/tax_rules/' . $id] = ['workspaceId' => 'synthetic-alpha:1',
                'resource' => 'tax_rules', 'id' => (string)$id, 'version' => $rule['version'],
                'sha256' => str_repeat('0', 64), 'state' => $rule['state'], 'record' => $rule];
        }
        $qualified = (new \OCA\LibreFinance\Import\Interchange\NeutralRecordLayoutValidator())->qualify($entries,
            ['synthetic-alpha:1/tax_rules' => 'complete'], []);
        $this->assertSame([count($rules), 0], [$qualified['qualified'], $qualified['unqualified']],
            json_encode(array_column($qualified['items'], 'reasons', 'id')));
        // Stable across runs: same source, same versions.
        [$again] = self::pagesOf($x, $ev, true);
        $this->assertSame($built['tax_rules'], $again['tax_rules']);
    }

    public function testTaxRuleProjectionLeavesDocumentsLinesAndItemsByteIdentical(): void {
        $x = self::withheldInvoice();
        $x['companies'][1]['taxes'][] = self::row('taxes', ['id' => '13', 'name' => 'Synthetic F', 'type' => 'fixed',
            'rate' => '1']);
        foreach ($x['companies'][1]['taxes'] as &$taxRow) {
            $taxRow['created_at'] = '2026-01-02 03:04:05';
        }
        unset($taxRow);
        $ev = self::evidence()[0];
        unset($ev['company']);
        [$built] = self::pagesOf($x, $ev, true);
        $this->assertSame(['11', '12'], array_map('strval', array_keys($built['tax_rules'])));
        unset($built['tax_rules']);
        // Digest of the same staged capture before tax rules were projected: every other resource, including
        // invoices, invoice lines, items, settlements and the raw taxes, is unchanged byte for byte.
        $this->assertSame('bdcbddd415240debaeb4364003789fad561c7c780a46c03bd9c62b9251dcea9b',
            hash('sha256', json_encode($built, JSON_THROW_ON_ERROR)));
        $whole = (new AkauntingDatabaseBundleConverter())->convert($x, 'synthetic-alpha', self::evidence());
        $this->assertSame('4f5602d8b1d0fe3e98083666ba29bca2868f5eb21517dc1b1bf3328993da0164',
            hash('sha256', $whole['manifest'] . json_encode($whole['chunks'])));
    }
}
