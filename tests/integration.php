<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Standalone installed-Nextcloud check. Location: <nextcloud>/custom_apps/librefinance_akaunting/tests.
 * Usage: php integration.php [enabled|disabled]
 * It never changes app enablement: the coordinator runs the "disabled" phase
 * after it has disabled the app on a disposable instance.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$phase = $argv[1] ?? 'enabled';
if (!in_array($phase, ['enabled', 'disabled'], true)) {
    fwrite(STDERR, "Unknown phase\n");
    exit(2);
}
$base = dirname(__DIR__, 3) . '/lib/base.php';
if (!is_file($base)) {
    fwrite(STDERR, "BLOCKED: lib/base.php not found; run from custom_apps/librefinance_akaunting/tests\n");
    exit(2);
}
require_once $base;

use OCA\LibreFinance\Import\Source\DiscoverySource;
use OCA\LibreFinance\PublicAPI\ImportSourceInterface;
use OCA\LibreFinance\PublicAPI\ImportSourceRegistry;
use OCA\LibreFinance\PublicAPI\RegisterImportSourcesEvent;
use OCA\LibreFinanceAkaunting\Import\Source\AkauntingRestExportSource;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Server;

$passed = 0;
$failed = [];
$check = static function (string $name, bool $ok) use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
    } else {
        $failed[] = $name;
    }
};

$bundle = static fn(): array => [
    'profile' => AkauntingRestExportSource::PROFILE,
    'sourceVersion' => AkauntingRestExportSource::VERSION,
    'cutoff' => '2026-01-01T00:00:00Z',
    'snapshotId' => 'synthetic-snapshot-1',
    'instances' => ['synthetic-alpha:1' => ['collections' => ['accounts' => ['pages' => [
        ['cursor' => null, 'next' => null, 'total' => 1, 'data' => [['id' => 1, 'company_id' => 1]]],
    ]]]]],
];

try {
    $events = Server::get(IEventDispatcher::class);
    $apps = Server::get(IAppManager::class);

    $event = new RegisterImportSourcesEvent();
    $events->dispatchTyped($event);
    $ours = array_values(array_filter($event->sources(),
        static fn($s): bool => $s instanceof AkauntingRestExportSource));

    if ($phase === 'enabled') {
        $check('app enabled', $apps->isEnabledForUser('librefinance_akaunting') === true);
        $check('listener registered exactly one provider through real dispatch', count($ours) === 1);
        $check('not overflowed', $event->overflowed() === false);
        $p = $ours[0] ?? null;
        $check('provider is ImportSourceInterface', $p instanceof ImportSourceInterface);
        if ($p !== null) {
            $check('source id', $p->sourceId() === 'akaunting');
            $check('contract version', $p->contractVersion() === 1);
            $check('app id', $p->appId() === 'librefinance_akaunting');
            $check('formats', $p->formats() === [AkauntingRestExportSource::PROFILE]);
            $check('capabilities', $p->capabilities() === ['librefinance_import']);
            $src = $p->createSource(AkauntingRestExportSource::PROFILE, json_encode($bundle(), JSON_THROW_ON_ERROR));
            $check('createSource returns DiscoverySource', $src instanceof DiscoverySource);
            $check('describe keeps source identity', $src->describe()['sourceSystem'] === 'akaunting');
            $threw = false;
            try {
                $p->createSource('other-format', '{}');
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            $check('unknown format rejected', $threw);
            $threw = false;
            try {
                $p->createSource(AkauntingRestExportSource::PROFILE, '{"profile":"x"}');
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            $check('invalid bundle rejected', $threw);
        }

        $modules = [['id' => ImportSourceRegistry::CORE_MODULE, 'enabled' => true]];
        $registry = Server::get(ImportSourceRegistry::class);
        $akaunting = array_values(array_filter($registry->providers($modules),
            static fn(array $r): bool => $r['entry']['id'] === 'akaunting'));
        if (class_exists(\OCA\LibreFinance\Import\Source\AkauntingRestExportSource::class)) {
            // Legacy core adapter present: both claim 'akaunting' and must be refused.
            $check('legacy and extension both listed', count($akaunting) === 2);
            $check('duplicate claimants all refused', count($akaunting) === 2
                && array_reduce($akaunting, static fn(bool $c, array $r): bool =>
                    $c && $r['entry']['status'] === 'duplicate' && $r['entry']['selectable'] === false
                    && $r['source'] === null, true));

            // Equivalence against the original class while both are installed.
            $legacy = \OCA\LibreFinance\Import\Source\AkauntingRestExportSource::class;
            $a = $legacy::fromJson(json_encode($bundle(), JSON_THROW_ON_ERROR));
            $b = AkauntingRestExportSource::fromJson(json_encode($bundle(), JSON_THROW_ON_ERROR));
            // The only intended describe() difference: the extension qualifies the sales invoice layout
            // (derived `invoice_lines` resource and the invoice_layout_verified feature). Everything else is identical.
            $legacyView = static function (array $d): array {
                unset($d['resources']['invoice_lines']);
                $d['features']['invoice_layout_verified'] = false;
                return $d;
            };
            $check('equivalent describe() apart from the qualified invoice layout',
                $a->describe() === $legacyView($b->describe()));
            $check('extension qualifies invoice layout', $b->describe()['features']['invoice_layout_verified'] === true
                && ($b->describe()['resources']['invoice_lines'] ?? null) === 'supported'
                && $a->describe()['features']['invoice_layout_verified'] === false);
            $ws = static fn(DiscoverySource $s) => $s->workspaces($s->describe()['snapshotId'], null, 10);
            $check('equivalent workspaces()', $ws($a) == $ws($b));
            $rec = static function (DiscoverySource $s) use ($ws, $legacyView): array {
                $id = $ws($s)->records[0]['id'];
                $out = [];
                foreach (array_keys($legacyView($s->describe())['resources']) as $r) {
                    $out[$r] = $s->records($s->describe()['snapshotId'], $id, $r, null, 10);
                }
                return $out;
            };
            $check('equivalent records() incl. unavailable collections', $rec($a) == $rec($b));
            // Synthetic mutations: invalid/orphan/looping pages, total mismatch, duplicate IDs,
            // unknown and unsupported collections, undeclared nonempty unverified rows, exact money strings.
            $mutations = [
                'orphan first page' => static function (array $x): array {
                    $x['instances']['synthetic-alpha:1']['collections']['accounts']['pages'][0]['cursor'] = 'c1';
                    return $x;
                },
                'looping page' => static function (array $x): array {
                    $x['instances']['synthetic-alpha:1']['collections']['accounts']['pages'][0]['next'] = 'c1';
                    $x['instances']['synthetic-alpha:1']['collections']['accounts']['pages'][] =
                        ['cursor' => 'c1', 'next' => 'c1', 'data' => []];
                    return $x;
                },
                'total mismatch' => static function (array $x): array {
                    $x['instances']['synthetic-alpha:1']['collections']['accounts']['pages'][0]['total'] = 2;
                    return $x;
                },
                'duplicate ids' => static function (array $x): array {
                    $x['instances']['synthetic-alpha:1']['collections']['accounts']['pages'][0]['data'][] = ['id' => 1, 'company_id' => 1];
                    $x['instances']['synthetic-alpha:1']['collections']['accounts']['pages'][0]['total'] = 2;
                    return $x;
                },
                'unknown collection' => static function (array $x): array {
                    $x['instances']['synthetic-alpha:1']['collections']['mystery'] = ['pages' => []];
                    return $x;
                },
                'nonempty unverified invoices' => static function (array $x): array {
                    $x['instances']['synthetic-alpha:1']['collections']['invoices'] = ['pages' => [
                        ['cursor' => null, 'next' => null, 'total' => 1, 'data' => [['id' => 1, 'amount' => '10.10']]]]];
                    return $x;
                },
                'declared unavailable' => static function (array $x): array {
                    $x['unavailable'] = ['reports'];
                    return $x;
                },
                'unsupported declaration' => static function (array $x): array {
                    $x['unavailable'] = ['accounts'];
                    return $x;
                },
                'exact money string row' => static function (array $x): array {
                    $x['instances']['synthetic-alpha:1']['collections']['accounts']['pages'][0]['data'][0]['opening_balance'] = '0.10';
                    return $x;
                },
            ];
            $outcome = static function (string $class, array $input) use ($legacyView): string {
                try {
                    $s = $class::fromJson(json_encode($input, JSON_THROW_ON_ERROR));
                    $snap = $s->describe()['snapshotId'];
                    $out = ['d' => $legacyView($s->describe()), 'w' => $s->workspaces($snap, null, 10)];
                    foreach ($out['w']->records as $w) {
                        foreach (array_keys($out['d']['resources']) as $r) {
                            $out['r'][$w['id']][$r] = $s->records($snap, $w['id'], $r, null, 10);
                        }
                    }
                    return serialize($out);
                } catch (InvalidArgumentException | DomainException $e) {
                    return get_class($e) . ':' . $e->getMessage();
                }
            };
            foreach ($mutations as $label => $mutate) {
                $m = $mutate($bundle());
                $check('equivalent outcome: ' . $label,
                    $outcome($legacy, $m) === $outcome(AkauntingRestExportSource::class, $m));
            }
            foreach (['{', '[]', '{"profile":"x"}'] as $bad) {
                $x = $y = null;
                try { $legacy::fromJson($bad); } catch (InvalidArgumentException $e) { $x = $e->getMessage(); }
                try { AkauntingRestExportSource::fromJson($bad); } catch (InvalidArgumentException $e) { $y = $e->getMessage(); }
                $check('equivalent rejection ' . $bad, $x !== null && $x === $y);
            }
            // Intentional difference: the legacy adapter keeps the last of a repeated member, the extension rejects.
            $plain = json_encode($bundle(), JSON_THROW_ON_ERROR);
            $ambiguous = preg_replace('/"next":null,/', '"next":null,"next":null,', $plain, 1, $replaced);
            $check('ambiguous fixture prepared', $replaced === 1 && is_string($ambiguous));
            $legacyAccepts = $extensionRejects = false;
            try { $legacy::fromJson($ambiguous); $legacyAccepts = true; } catch (InvalidArgumentException) {}
            try { AkauntingRestExportSource::fromJson($ambiguous); } catch (InvalidArgumentException) { $extensionRejects = true; }
            $check('expected difference: legacy accepts repeated member, extension rejects', $legacyAccepts && $extensionRejects);
            $check('control: unique members accepted by extension', AkauntingRestExportSource::fromJson($plain) instanceof AkauntingRestExportSource);
        } else {
            $check('single extension provider available', count($akaunting) === 1
                && $akaunting[0]['entry']['status'] === 'available');
            $check('external descriptor preserves source and is selectable', count($akaunting) === 1
                && $akaunting[0]['entry']['formats'] === [['id' => AkauntingRestExportSource::PROFILE]]
                && $akaunting[0]['entry']['legacy'] === false && $akaunting[0]['entry']['selectable'] === true
                && $akaunting[0]['source'] instanceof ImportSourceInterface);
            // A second real registration must fail closed even without the built-in adapter.
            $duplicate = static function (RegisterImportSourcesEvent $e): void {
                $e->register(AkauntingRestExportSource::provider());
            };
            $events->addListener(RegisterImportSourcesEvent::class, $duplicate);
            try {
                $claims = array_values(array_filter($registry->providers($modules),
                    static fn(array $r): bool => $r['entry']['id'] === 'akaunting'));
                $check('two external claims are both refused', count($claims) === 2
                    && array_reduce($claims, static fn(bool $ok, array $r): bool =>
                        $ok && $r['entry']['status'] === 'duplicate' && !$r['entry']['selectable']
                        && $r['source'] === null, true));
            } finally {
                $events->removeListener(RegisterImportSourcesEvent::class, $duplicate);
            }
            $restored = array_values(array_filter($registry->providers($modules),
                static fn(array $r): bool => $r['entry']['id'] === 'akaunting'));
            $check('single valid registration restored after duplicate fixture', count($restored) === 1
                && $restored[0]['entry']['status'] === 'available');
            $denied = array_values(array_filter($registry->providers([]),
                static fn(array $r): bool => $r['entry']['id'] === 'akaunting'));
            $check('unauthorized capability cannot select optional adapter', count($denied) === 1
                && $denied[0]['entry']['status'] === 'unauthorized' && $denied[0]['source'] === null);
        }
        // Qualified sales invoice layout (synthetic; Akaunting 3.3.2 Document resource field names).
        $sales = static function (): array {
            $x = ['profile' => AkauntingRestExportSource::PROFILE, 'sourceVersion' => AkauntingRestExportSource::VERSION,
                'cutoff' => '2026-01-01T00:00:00Z', 'snapshotId' => 'synthetic-sales-1', 'instances' => []];
            $page = static fn(array $rows, ?string $cursor = null, ?string $next = null): array =>
                ['cursor' => $cursor, 'next' => $next, 'total' => 2, 'data' => $rows];
            $invoice = static fn(int $id, int $lineId): array => ['id' => $id, 'company_id' => 1, 'type' => 'invoice',
                'category_id' => 1, 'contact_id' => 1, 'amount' => '10.10', 'currency_code' => 'USD',
                'items' => ['data' => [['id' => $lineId, 'company_id' => 1, 'document_id' => $id, 'item_id' => null,
                    'price' => '10.10', 'total' => '10.10']]]];
            $x['instances']['synthetic-alpha:1'] = ['collections' => [
                'invoices' => ['pages' => [$page([$invoice(1, 11)], null, 'p2'), $page([$invoice(2, 12)], 'p2', null)]],
            ]];
            return $x;
        };
        $s = AkauntingRestExportSource::fromJson(json_encode($sales(), JSON_THROW_ON_ERROR));
        $snap = $s->describe()['snapshotId'];
        $collect = static function (DiscoverySource $s, string $resource) use ($snap): array {
            $ids = [];
            $cursor = null;
            do {
                $p = $s->records($snap, 'synthetic-alpha:1', $resource, $cursor, 1);
                if ($p->status !== 'ok') {
                    return [$p->status];
                }
                foreach ($p->records as $r) {
                    $ids[] = $r['id'];
                }
                $cursor = $p->nextCursor;
            } while ($cursor !== null);
            return $ids;
        };
        $check('paginated invoices complete', $collect($s, 'invoices')
            === ['synthetic-alpha:1:invoices:1', 'synthetic-alpha:1:invoices:2']);
        $check('invoice lines derived with stable identity', $collect($s, 'invoice_lines')
            === ['synthetic-alpha:1:invoice_lines:11', 'synthetic-alpha:1:invoice_lines:12']);
        $check('unsupplied bills stay unavailable, not empty', $collect($s, 'bills') === ['unavailable']);
        $partial = $sales();
        $partial['instances']['synthetic-alpha:1']['collections']['invoices']['pages'][1]['cursor'] = 'orphan';
        $check('orphan page makes invoices and lines truncated, never empty',
            $collect(AkauntingRestExportSource::fromJson(json_encode($partial, JSON_THROW_ON_ERROR)), 'invoices') === ['truncated']
            && $collect(AkauntingRestExportSource::fromJson(json_encode($partial, JSON_THROW_ON_ERROR)), 'invoice_lines') === ['truncated']);
        $dup = $sales();
        $dup['instances']['synthetic-alpha:1']['collections']['invoices']['pages'][1]['data'][0]['id'] = 1;
        $check('duplicate invoice ids are invalid',
            $collect(AkauntingRestExportSource::fromJson(json_encode($dup, JSON_THROW_ON_ERROR)), 'invoices') === ['invalid_response']);
        $wrong = $sales();
        $wrong['instances']['synthetic-alpha:1']['collections']['invoices']['pages'][0]['data'][0]['type'] = 'bill';
        $check('non-invoice type in invoices stays unsupported',
            $collect(AkauntingRestExportSource::fromJson(json_encode($wrong, JSON_THROW_ON_ERROR)), 'invoices') === ['unsupported']);
        $foreign = $sales();
        $foreign['instances']['synthetic-alpha:1']['collections']['invoices']['pages'][0]['data'][0]['items']['data'][0]['document_id'] = 2;
        $check('line pointing at another document is invalid',
            $collect(AkauntingRestExportSource::fromJson(json_encode($foreign, JSON_THROW_ON_ERROR)), 'invoices') === ['invalid_response']);
        $threw = false;
        $direct = $sales();
        $direct['instances']['synthetic-alpha:1']['collections']['invoice_lines'] = ['pages' => []];
        try {
            AkauntingRestExportSource::fromJson(json_encode($direct, JSON_THROW_ON_ERROR));
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        $check('invoice_lines cannot be supplied as an independent collection', $threw);

        // Complementary SQLite snapshot extractor (distinct from the REST profile): real extractor and CLI
        // over an independently populated, disposable synthetic snapshot.
        foreach (['SnapshotSchema', 'SnapshotManifest', 'SnapshotReader', 'AkauntingSnapshotExtractor'] as $part) {
            require_once dirname(__DIR__) . '/lib/Import/Snapshot/' . $part . '.php';
        }
        $fx = require __DIR__ . '/import/fixtures/akaunting-snapshot-v1.php';
        $work = sys_get_temp_dir() . '/akaunting-snapshot-it-' . bin2hex(random_bytes(6));
        mkdir($work, 0700);
        $snapPath = $work . '/snapshot.sqlite';
        try {
            $extractor = new \OCA\LibreFinanceAkaunting\Import\Snapshot\AkauntingSnapshotExtractor();
            ($fx['build'])($snapPath);
            $hashBefore = hash_file('sha256', $snapPath);
            $filesBefore = scandir($work);
            $run = static fn(): array => json_decode(
                $extractor::toJson($extractor->extract($snapPath, $fx['allowlist'], $fx['cutoff'], '3.3.2')), true, 512, JSON_THROW_ON_ERROR);
            $snapA = $run();
            $snapB = $run();
            $idsOk = true;
            foreach ($fx['expected']['ids'] as $company => $collections) {
                foreach ($collections as $collection => $ids) {
                    $idsOk = $idsOk && array_column($snapA['data']['companies'][$company][$collection], 'id') === $ids
                        && $snapA['manifest']['companies'][$company][$collection]['emitted'] === count($ids);
                }
            }
            $check('snapshot ids and counts match hand-listed expectations', $idsOk);
            $check('snapshot output and content hash repeat', $snapA === $snapB
                && $snapA['manifest']['contentSha256'] === $snapB['manifest']['contentSha256']);
            $check('snapshot source unchanged and nothing created', hash_file('sha256', $snapPath) === $hashBefore
                && $snapA['source']['sha256'] === $hashBefore && scandir($work) === $filesBefore);
            $encoded = json_encode($snapA, JSON_THROW_ON_ERROR);
            $leak = false;
            foreach ($fx['privateMarkers'] as $marker) {
                $leak = $leak || str_contains($encoded, $marker);
            }
            $check('snapshot has no foreign tenant or sensitive column values', !$leak);
            $amount = $snapA['data']['companies']['1']['documents'][1]['amount'];
            $check('snapshot keeps float storage representation as unverified', $amount['class'] === 'real'
                && $amount['repr'] === '0.30000000000000004' && $amount['status'] === 'unverified');
            $text = $snapA['data']['companies']['1']['documents'][2]['amount'];
            $check('snapshot reports non-numeric money text as ambiguous', $text['class'] === 'text' && $text['repr'] === 'n/a'
                && $text['status'] === 'unverified');
            $check('snapshot keeps deleted row and conflicting references as evidence',
                $snapA['data']['companies']['1']['documents'][2]['deleted_at'] === '2025-06-01 00:00:00'
                && $snapA['data']['companies']['1']['lines'][4]['id'] === 5
                && $snapA['data']['companies']['1']['lines'][4]['anomalies'] === ['document_not_extracted']);
            $schemaRejected = false;
            $badPath = $work . '/bad.sqlite';
            ($fx['build'])($badPath, ['skipColumn' => ['document_items', 'quantity']]);
            try {
                $extractor->extract($badPath, [1], $fx['cutoff'], '3.3.2');
            } catch (RuntimeException $e) {
                $schemaRejected = str_starts_with($e->getMessage(), 'unsupported_schema:');
            }
            $check('snapshot with a missing column is rejected', $schemaRejected);
            $emptyRejected = false;
            try {
                $extractor->extract($snapPath, [], $fx['cutoff'], '3.3.2');
            } catch (InvalidArgumentException) {
                $emptyRejected = true;
            }
            $check('empty company allowlist is rejected', $emptyRejected);
            if (function_exists('proc_open')) {
                $proc = proc_open([PHP_BINARY, dirname(__DIR__) . '/tools/extract-snapshot.php', '--snapshot=' . $snapPath,
                    '--companies=2,1,1,9', '--cutoff=' . $fx['cutoff'], '--source-version=3.3.2'],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $cliOut = is_resource($proc) ? stream_get_contents($pipes[1]) : '';
                $cliCode = is_resource($proc) ? proc_close($proc) : -1;
                $check('CLI output equals the extractor output', $cliCode === 0
                    && json_decode((string)$cliOut, true) === $snapA);
            } else {
                $check('CLI executable (proc_open unavailable)', false);
            }
        } finally {
            foreach (glob($work . '/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($work);
        }

        // Run the original vendor-specific discovery and interchange regressions
        // in the optional app, against the actual core's neutral contracts.
        foreach (['discovery-inventory', 'interchange-bundle', 'interchange-roundtrip'] as $suite) {
            $count = (static fn(string $file) => require $file)(__DIR__ . '/import/' . $suite . '.php');
            $check('migrated ' . $suite . ' assertions completed', is_int($count) && $count > 0);
            echo 'AKAUNTING_CONFORMANCE ', $suite, ' ', $count, PHP_EOL;
        }
    } else {
        $check('app disabled', $apps->isEnabledForUser('librefinance_akaunting') === false);
        $check('disabled app registers no provider', $ours === []);
        $registry = Server::get(ImportSourceRegistry::class);
        $mine = array_filter($registry->providers([['id' => ImportSourceRegistry::CORE_MODULE, 'enabled' => true]]),
            static fn(array $r): bool => $r['entry']['appId'] === 'librefinance_akaunting');
        $check('registry lists no entry for disabled app', $mine === []);
        if (!class_exists(\OCA\LibreFinance\Import\Source\AkauntingRestExportSource::class)) {
            $remaining = array_filter($registry->providers([['id' => ImportSourceRegistry::CORE_MODULE, 'enabled' => true]]),
                static fn(array $r): bool => $r['entry']['id'] === 'akaunting');
            $check('no built-in fallback while the optional adapter is disabled', $remaining === []);
        }
    }
} catch (\Throwable $e) {
    $failed[] = 'exception ' . get_class($e) . ': ' . $e->getMessage();
}

if ($failed !== []) {
    fwrite(STDERR, 'FAILED: ' . implode('; ', $failed) . "\n");
    exit(1);
}
echo "ALL CHECKS PASSED: $passed\n";
