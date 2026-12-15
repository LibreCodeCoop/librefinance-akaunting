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

        // Direct MySQL source contract (no database needed here): the app owns exactly one `akaunting` provider,
        // the database path adds no second claimant, and a synthetic extraction converts to a core-valid bundle.
        $check('direct MySQL path registers no extra provider', count($ours) === 1);
        $check('admin settings panel is in the LibreFinance section', Server::get(\OCA\LibreFinanceAkaunting\Settings\Admin::class)->getSection() === 'librefinance');
        $urls = Server::get(\OCP\IURLGenerator::class);
        $routesOk = true;
        foreach (['show', 'save', 'remove', 'test', 'companies', 'preview', 'export'] as $route) {
            try {
                $routesOk = $routesOk && str_contains($urls->linkToRoute('librefinance_akaunting.connection.' . $route),
                    '/apps/librefinance_akaunting/connection');
            } catch (\Throwable) {
                $routesOk = false;
            }
        }
        $check('connection routes are registered', $routesOk);
        $row = static function (string $table, array $values): array {
            $out = array_fill_keys(\OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema::columns($table), null);
            if (array_key_exists('enabled', $out)) {
                $out['enabled'] = '1';
            }
            return array_merge($out, ['company_id' => '1'], $values);
        };
        $db = [];
        foreach (\OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema::order() as $table) {
            $db[1][$table] = [];
        }
        $db[1]['accounts'][] = $row('accounts', ['id' => '1', 'name' => 'Synthetic', 'currency_code' => 'USD', 'opening_balance' => '1.5']);
        $converted = (new \OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter())->convert(
            ['cutoff' => '2026-06-01T00:00:00Z', 'companies' => $db, 'storage' => [], 'unavailable' => ['taxes']], 'synthetic-alpha');
        $check('database bundle is complete and non-attesting under the installed core validator',
            $converted['inspection']['status'] === 'complete' && $converted['inspection']['applyAuthorized'] === false
            && $converted['inspection']['sourceAttested'] === false && $converted['inspection']['observedRecords'] === 1);

        // Issue #5: explicit transfer and reconciliation evidence under the installed core validator.
        $cash = $db;
        $cash[1]['accounts'][] = $row('accounts', ['id' => '2', 'name' => 'Synthetic EUR', 'currency_code' => 'EUR', 'opening_balance' => '0']);
        $cash[1]['transactions'][] = $row('transactions', ['id' => '10', 'type' => 'expense-transfer', 'account_id' => '1',
            'currency_code' => 'USD', 'amount' => '10', 'parent_id' => '0', 'reconciled' => '0']);
        $cash[1]['transactions'][] = $row('transactions', ['id' => '11', 'type' => 'income-transfer', 'account_id' => '2',
            'currency_code' => 'EUR', 'amount' => '9', 'parent_id' => '0', 'reconciled' => '0']);
        $cash[1]['transfers'][] = $row('transfers', ['id' => '1', 'expense_transaction_id' => '10', 'income_transaction_id' => '11']);
        $cash[1]['transfers'][] = $row('transfers', ['id' => '2', 'expense_transaction_id' => '10', 'income_transaction_id' => '999']);
        $cash[1]['reconciliations'][] = $row('reconciliations', ['id' => '1', 'account_id' => '1',
            'started_at' => '2026-01-01 00:00:00', 'ended_at' => '2026-01-31 00:00:00', 'transactions' => '{"10":"on"}', 'reconciled' => '0']);
        $cashBundle = (new \OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter())->convert(
            ['cutoff' => '2026-06-01T00:00:00Z', 'companies' => $cash, 'storage' => [], 'unavailable' => ['taxes']], 'synthetic-alpha');
        $check('transfer and reconciliation evidence is complete, non-attesting and never authoritative',
            $cashBundle['inspection']['status'] === 'complete' && $cashBundle['inspection']['applyAuthorized'] === false
            && $cashBundle['inspection']['sourceAttested'] === false
            && $cashBundle['report']['cashRelationships']['synthetic-alpha:1']['transfers'] === ['unverified' => 2]
            && $cashBundle['report']['cashRelationships']['synthetic-alpha:1']['reconciliations'] === ['unverified' => 1]);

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
