<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Snapshot;

use InvalidArgumentException;
use OCA\LibreFinanceAkaunting\Import\Snapshot\AkauntingSnapshotExtractor;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AkauntingSnapshotExtractorTest extends TestCase {
    /** @var array<string,mixed> */
    private array $fx;
    private string $dir;

    protected function setUp(): void {
        $this->fx = require dirname(__DIR__, 4) . '/import/fixtures/akaunting-snapshot-v1.php';
        $this->dir = sys_get_temp_dir() . '/akaunting-snapshot-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    private function build(array $options = []): string {
        $path = $this->dir . '/snapshot.sqlite';
        if (is_file($path)) {
            unlink($path);
        }
        ($this->fx['build'])($path, $options);
        return $path;
    }

    private function extract(string $path, ?array $companies = null, int $max = AkauntingSnapshotExtractor::DEFAULT_MAX_ROWS): array {
        $doc = (new AkauntingSnapshotExtractor())->extract($path, $companies ?? $this->fx['allowlist'], $this->fx['cutoff'], '3.3.2', $max);
        return json_decode(AkauntingSnapshotExtractor::toJson($doc), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testCountsIdsRelationshipsAndAnomaliesMatchHandListedExpectations(): void {
        $out = $this->extract($this->build());
        $this->assertSame([1, 2, 9], $out['companyAllowlist']);
        $this->assertSame(['1', '2', '9'], array_map('strval', array_keys($out['data']['companies'])));
        $e = $this->fx['expected'];
        foreach ($e['ids'] as $company => $collections) {
            foreach ($collections as $collection => $ids) {
                $rows = $out['data']['companies'][$company][$collection];
                $this->assertSame($ids, array_column($rows, 'id'), "$company/$collection");
                $m = $out['manifest']['companies'][$company][$collection];
                $this->assertSame(count($ids), $m['emitted']);
                $this->assertSame($e['excludedAfterCutoff'][$company][$collection] ?? 0, $m['excludedAfterCutoff']);
                $this->assertSame($e['excludedUnsupportedType'][$company][$collection] ?? 0, $m['excludedUnsupportedType']);
                $this->assertSame($e['deleted'][$company][$collection] ?? 0, $m['deletedRowsEmitted']);
                $this->assertSame(hash('sha256', implode(',', $ids)), $m['idsSha256']);
            }
        }
        foreach ($e['anomalies'] as $collection => $byId) {
            foreach ($out['data']['companies'] as $company) {
                foreach ($company[$collection] as $row) {
                    $this->assertSame($byId[$row['id']] ?? [], $row['anomalies'], "$collection #{$row['id']}");
                }
            }
        }
        // deleted evidence is kept, with its timestamp
        $this->assertSame('2025-06-01 00:00:00', $out['data']['companies']['1']['documents'][2]['deleted_at']);
        $this->assertSame('cancelled', $out['data']['companies']['1']['documents'][2]['status']);
    }

    public function testNumericRepresentationIsPreservedAndAlwaysUnverified(): void {
        $c1 = $this->extract($this->build())['data']['companies']['1'];
        $a1 = $c1['documents'][0]['amount'];
        $this->assertSame(['real', '10.1', 1, 'unverified'], [$a1['class'], $a1['repr'], $a1['decimalPlaces'], $a1['status']]);
        $this->assertSame(bin2hex(pack('E', 10.1)), $a1['ieee754']);
        $a2 = $c1['documents'][1]['amount'];
        $this->assertSame('0.30000000000000004', $a2['repr']);
        $this->assertSame(bin2hex(pack('E', 0.1 + 0.2)), $a2['ieee754']);
        $a3 = $c1['documents'][2]['amount'];
        $this->assertSame(['text', 'n/a', 'unverified', 'non_numeric_text_in_numeric_column'], [$a3['class'], $a3['repr'], $a3['status'], $a3['reason']]);
        $this->assertNull($a3['ieee754']);
        $this->assertSame('1.5', $c1['lines'][0]['quantity']['repr']);
        $this->assertSame('0.333', $c1['lines'][1]['quantity']['repr']);
        $this->assertSame('3.3633', $c1['lines'][1]['total']['repr']);
        $this->assertSame('0.0', $c1['lines'][0]['tax']['repr']);
        $this->assertSame('percentage', $c1['lines'][0]['discount_type']);
        $this->assertSame('10.0', $c1['lines'][0]['discount_rate']['repr']);
        $this->assertSame('0.33633', $c1['itemTaxes'][1]['amount']['repr']);
        $this->assertSame('5.0', $c1['itemTaxes'][1]['rate']['repr']);
        $this->assertNull($c1['totals'][4]['code']);
        $this->assertSame('1.01', $c1['totals'][4]['amount']['repr']);
        $this->assertSame('unverified', $c1['documents'][0]['currency_rate']['status']);
        $this->assertSame('USD', $c1['documents'][0]['currency_code']);
    }

    public function testHashesRepeatSourceIsUnchangedAndNoFilesAreCreated(): void {
        $path = $this->build();
        $before = [hash_file('sha256', $path), filemtime($path), scandir($this->dir)];
        $a = $this->extract($path);
        $b = $this->extract($path);
        $this->assertSame($a, $b);
        $this->assertSame($a['manifest']['contentSha256'], $b['manifest']['contentSha256']);
        $this->assertSame($before[0], $a['source']['sha256']);
        $this->assertSame($before, [hash_file('sha256', $path), filemtime($path), scandir($this->dir)]);
        // a different (still allowed) allowlist order/duplication yields the same content
        $this->assertSame($a['manifest']['contentSha256'], $this->extract($path, [9, 1, 2])['manifest']['contentSha256']);
        $this->assertNotSame($a['manifest']['contentSha256'], $this->extract($path, [1])['manifest']['contentSha256']);
    }

    public function testTenantIsolationAndSensitiveColumnsNeverAppear(): void {
        $path = $this->build();
        $json = AkauntingSnapshotExtractor::toJson((new AkauntingSnapshotExtractor())->extract($path, [1, 2], $this->fx['cutoff'], '3.3.2'));
        foreach ($this->fx['privateMarkers'] as $marker) {
            $this->assertStringNotContainsString($marker, $json, $marker);
        }
        $only3 = $this->extract($path, [3]);
        $this->assertSame([10], array_column($only3['data']['companies']['3']['documents'], 'id'));
        $only2 = $this->extract($path, [2]);
        $this->assertSame([], array_diff(array_column($only2['data']['companies']['2']['lines'], 'company_id'), [2]));
        $this->assertSame(['2'], array_map('strval', array_keys($only2['data']['companies'])));
    }

    public function testUnsupportedSchemasAreRejectedNotGuessed(): void {
        foreach ([['skipTable' => 'document_totals'], ['skipColumn' => ['document_items', 'quantity']],
            ['retype' => ['documents', 'amount', 'varchar']]] as $options) {
            try {
                $this->extract($this->build($options));
                $this->fail('accepted ' . json_encode($options));
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('unsupported_schema:', $e->getMessage());
            }
        }
    }

    public function testCompositePrimaryKeyWithExtraColumnIsRejectedNotPartiallyExported(): void {
        $path = $this->build(['skipTable' => 'documents']);
        $db = new \SQLite3($path);
        $db->enableExceptions(true);
        $defs = array_map(static fn(string $d): string => $d === 'id INTEGER NOT NULL PRIMARY KEY' ? 'id INTEGER NOT NULL' : $d,
            $this->fx['ddl']['documents']);
        $db->exec('CREATE TABLE documents (' . implode(', ', $defs) . ', extra INTEGER NOT NULL, PRIMARY KEY (id, extra))');
        for ($i = 1; $i <= 250; $i++) {
            $db->exec("INSERT INTO documents (id, company_id, type, document_number, status, issued_at, due_at, amount,
                currency_code, currency_rate, category_id, contact_id, contact_name, parent_id, extra, created_at)
                VALUES (1, 1, 'invoice', 'DUP$i', 'sent', '2025-01-01 00:00:00', '2025-01-02 00:00:00', 1.5, 'USD', 1.0,
                0, 0, '', 0, $i, '2025-01-01 00:00:00')");
        }
        $db->close();
        try {
            $this->extract($path, [1]);
            $this->fail('accepted a composite primary key');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('unsupported_schema:', $e->getMessage());
            $this->assertStringContainsString('documents.extra', $e->getMessage());
        }
    }

    public function testGeneratedExtraColumnsAreReportedButNeverExtracted(): void {
        $path = $this->build();
        $db = new \SQLite3($path);
        $db->enableExceptions(true);
        $db->exec('ALTER TABLE documents ADD COLUMN x_plain INTEGER');
        $db->exec('ALTER TABLE documents ADD COLUMN x_virtual INTEGER GENERATED ALWAYS AS (company_id + 1) VIRTUAL');
        $db->close();
        $extra = $this->extract($path, [1])['source']['extraColumnsNotExtracted']['documents'];
        $this->assertContains('x_plain', $extra);
        $this->assertContains('x_virtual', $extra);
        $row = array_values($this->extract($path, [1])['data']['companies']['1']['documents'])[0];
        $this->assertArrayNotHasKey('x_virtual', $row);
    }

    public function testGeneratedRequiredColumnIsRejectedAsNotPhysical(): void {
        foreach (['VIRTUAL', 'STORED'] as $kind) {
            $path = $this->build(['skipTable' => 'document_totals']);
            $db = new \SQLite3($path);
            $db->enableExceptions(true);
            $defs = array_map(static fn(string $d): string => str_starts_with($d, 'amount ')
                ? "amount float GENERATED ALWAYS AS (1.5) $kind" : $d, $this->fx['ddl']['document_totals']);
            $db->exec('CREATE TABLE document_totals (' . implode(', ', $defs) . ')');
            $db->close();
            try {
                $this->extract($path, [1]);
                $this->fail("accepted a $kind generated required column");
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('unsupported_schema:', $e->getMessage());
                $this->assertStringContainsString('document_totals.amount', $e->getMessage());
            }
        }
    }

    public function testStoredGeneratedExtraColumnIsReportedButNeverExtracted(): void {
        $path = $this->build(['skipTable' => 'document_totals']);
        $db = new \SQLite3($path);
        $db->enableExceptions(true);
        $db->exec('CREATE TABLE document_totals (' . implode(', ', $this->fx['ddl']['document_totals'])
            . ', x_stored INTEGER GENERATED ALWAYS AS (company_id + 1) STORED)');
        $db->close();
        $out = $this->extract($path, [1]);
        $this->assertContains('x_stored', $out['source']['extraColumnsNotExtracted']['document_totals']);
    }

    public function testCompanyIdsMustBeExactlyRepresentableOnThisPlatform(): void {
        $path = $this->build();
        $x = new AkauntingSnapshotExtractor();
        // Largest accepted decimal (documented 18 digits, or the 32-bit maximum) and the first value above it.
        $max = PHP_INT_SIZE >= 8 ? '999999999999999999' : '2147483647';
        $over = PHP_INT_SIZE >= 8 ? '1000000000000000000' : '2147483648';
        $ok = $x->extract($path, ['1', $max], $this->fx['cutoff'], '3.3.2');
        $this->assertSame([1, (int)$max], $ok['companyAllowlist']);
        $this->assertSame([], $ok['data']['companies'][$max]['documents']);
        foreach ([$over, '9223372036854775808', '99999999999999999999', '01', '+1', ' 1', '1 ', '1.0', '', '-1', '0x1'] as $bad) {
            try {
                $x->extract($path, ['1', $bad], $this->fx['cutoff'], '3.3.2');
                $this->fail('accepted company id ' . var_export($bad, true));
            } catch (InvalidArgumentException $e) {
                $this->assertStringStartsWith('invalid_company_allowlist', $e->getMessage());
            }
        }
    }

    public function testRejectsBadParametersAndMutableOrLiveInputs(): void {
        $path = $this->build();
        $x = new AkauntingSnapshotExtractor();
        foreach ([[[], '2026-01-01T00:00:00Z', '3.3.2'], [['a'], '2026-01-01T00:00:00Z', '3.3.2'], [[0], '2026-01-01T00:00:00Z', '3.3.2'],
            [[1], '2026-01-01', '3.3.2'], [[1], '2026-01-01T00:00:00Z', '3.3.1']] as [$companies, $cutoff, $version]) {
            try {
                $x->extract($path, $companies, $cutoff, $version);
                $this->fail('accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['', ':memory:', 'file:' . $path . '?mode=rw', 'http://example.invalid/x', $this->dir . '/missing.sqlite'] as $bad) {
            try {
                $x->extract($bad, [1], '2026-01-01T00:00:00Z', '3.3.2');
                $this->fail('accepted ' . $bad);
            } catch (InvalidArgumentException | RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        file_put_contents($path . '-wal', 'x');
        try {
            $x->extract($path, [1], '2026-01-01T00:00:00Z', '3.3.2');
            $this->fail('accepted live input');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('mutable_source:', $e->getMessage());
        }
        unlink($path . '-wal');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('row_limit_exceeded');
        $x->extract($path, [1], '2026-01-01T00:00:00Z', '3.3.2', 3);
    }

    public function testNullNumericCellStaysUnverifiedWithReason(): void {
        $d = $this->extract($this->build())['data']['companies']['1']['documents'][1]['discount_rate'];
        $this->assertSame(['null', null, 'unverified', 'null_in_numeric_column'], [$d['class'], $d['repr'], $d['status'], $d['reason']]);
    }

    public function testNonpositiveKeysAreTraversedAndTextBytesAreKeptVerbatim(): void {
        $path = $this->build();
        $db = new \SQLite3($path);
        $db->enableExceptions(true);
        $nul = "n/a\0suffix";
        foreach ([[0, 'ZERO', 'plain'], [-5, 'NEG', $nul]] as [$id, $number, $amount]) {
            $s = $db->prepare("INSERT INTO documents (id, company_id, type, document_number, status, issued_at, due_at, amount,
                currency_code, currency_rate, category_id, contact_id, contact_name, parent_id, created_at)
                VALUES (:id, 1, 'invoice', :n, 'sent', '2025-01-01 00:00:00', '2025-01-02 00:00:00', :a, 'USD', 1.0, 0, 0, '', 0, :c)");
            $s->bindValue(':id', $id, SQLITE3_INTEGER);
            $s->bindValue(':n', $number, SQLITE3_TEXT);
            $s->bindValue(':a', $amount, SQLITE3_TEXT);
            $s->bindValue(':c', "2025-01-01\0 00:00:00", SQLITE3_TEXT);
            $s->execute();
        }
        $db->close();
        $out = $this->extract($path);
        $docs = $out['data']['companies']['1']['documents'];
        $this->assertSame([-5, 0, 1, 2, 3, 6, 7], array_column($docs, 'id'));
        $this->assertSame(7, $out['manifest']['companies']['1']['documents']['emitted']);
        $this->assertSame($nul, $docs[0]['amount']['repr']);
        $this->assertSame('text', $docs[0]['amount']['class']);
        $this->assertSame(['created_at_unparseable'], $docs[0]['anomalies']);
    }

    public function testNegativeParentReferencesAreCheckedLikePositiveOnes(): void {
        $path = $this->build();
        $db = new \SQLite3($path);
        $db->enableExceptions(true);
        foreach ([[-5, -5], [-6, -7]] as [$id, $parent]) {
            $db->exec("INSERT INTO documents (id, company_id, type, document_number, status, issued_at, due_at, amount,
                currency_code, currency_rate, category_id, contact_id, contact_name, parent_id, created_at)
                VALUES ($id, 1, 'invoice', 'NEG$id', 'sent', '2025-01-01 00:00:00', '2025-01-02 00:00:00', 1.5, 'USD', 1.0,
                0, 0, '', $parent, '2025-01-01 00:00:00')");
        }
        $db->close();
        $out = $this->extract($path);
        $docs = $out['data']['companies']['1']['documents'];
        $this->assertSame([-6, -5], array_column(array_slice($docs, 0, 2), 'id'));
        $this->assertSame(['parent_not_extracted'], $docs[0]['anomalies']);
        $this->assertSame(['parent_self_reference'], $docs[1]['anomalies']);
        $counts = $out['manifest']['companies']['1']['documents']['anomalyCounts'];
        $this->assertSame(1, $counts['parent_self_reference']);
        $this->assertSame(2, $counts['parent_not_extracted']); // -6 and the fixture's document 6 (parent 99)
    }

    public function testCutoffMustBeACalendarValidWholeSecondTimestamp(): void {
        $path = $this->build();
        $x = new AkauntingSnapshotExtractor();
        foreach (['2026-02-30T00:00:00Z', '2026-13-01T00:00:00Z', '2026-01-01T24:00:00Z', '2026-01-01T00:60:00Z',
            '2026-01-01T00:00:00.5Z', '2026-01-01T00:00:00+24:00', '2026-01-01T00:00:00+01:60'] as $bad) {
            try {
                $x->extract($path, [1], $bad, '3.3.2');
                $this->fail('accepted ' . $bad);
            } catch (InvalidArgumentException $e) {
                $this->assertStringStartsWith('invalid_cutoff', $e->getMessage());
            }
        }
        $leap = $x->extract($path, [1], '2024-02-29T00:00:00Z', '3.3.2');
        $this->assertSame('2024-02-29T00:00:00Z', $leap['cutoff']);
        $offset = $x->extract($path, [1], '2026-01-01T02:00:00+02:00', '3.3.2');
        $this->assertSame('2026-01-01T00:00:00Z', $offset['cutoff']);
    }

    public function testEngineRefusesWritesThroughTheReader(): void {
        $path = $this->build();
        $ro = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $ro->enableExceptions(true);
        $this->expectException(\Exception::class);
        try {
            $ro->exec('DELETE FROM documents');
        } finally {
            $ro->close();
        }
    }

    public function testCliProducesTheSameDocumentAndRejectsWithExitCodes(): void {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open unavailable');
        }
        $path = $this->build();
        $tool = dirname(__DIR__, 5) . '/tools/extract-snapshot.php';
        $run = static function (array $args) use ($tool): array {
            $p = proc_open([PHP_BINARY, $tool, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            return [proc_close($p), $out, $err];
        };
        [$code, $out] = $run(['--snapshot=' . $path, '--companies=2,1,1,9', '--cutoff=' . $this->fx['cutoff'], '--source-version=3.3.2']);
        $this->assertSame(0, $code);
        $this->assertSame($this->extract($path), json_decode($out, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(2, $run(['--snapshot=' . $path, '--companies=', '--cutoff=' . $this->fx['cutoff'], '--source-version=3.3.2'])[0]);
        $this->assertSame(2, $run(['--snapshot=' . $path, '--companies=1', '--cutoff=2026-02-30T00:00:00Z', '--source-version=3.3.2'])[0]);
        $this->assertSame(2, $run(['--snapshot=' . $path, '--companies=1', '--cutoff=2026-01-01T00:00:00.5Z', '--source-version=3.3.2'])[0]);
        if (is_writable('/dev/full')) {
            $p = proc_open('exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' --snapshot=' . escapeshellarg($path)
                . ' --companies=1,2 --cutoff=' . escapeshellarg($this->fx['cutoff']) . ' --source-version=3.3.2 >/dev/full',
                [2 => ['pipe', 'w']], $pipes);
            stream_get_contents($pipes[2]);
            $this->assertSame(3, proc_close($p));
        }
        $this->assertSame(3, $run(['--snapshot=' . $this->dir . '/missing', '--companies=1', '--cutoff=' . $this->fx['cutoff'], '--source-version=3.3.2'])[0]);
    }
}
