<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Installed-lab test for the direct MySQL source. Location: <nextcloud>/custom_apps/librefinance_akaunting/tests/import.
 * Usage: php mysql-integration.php
 *
 * Runs only against the coordinator's disposable synthetic fixture service: host `akaunting-source`, port 3306,
 * database `synthetic_akaunting`. Required environment: LF_AKAUNTING_SOURCE_ROOT_PASSWORD (test-only fixture
 * setup, never used by the extractor), LF_AKAUNTING_SOURCE_READER_PASSWORD (SELECT-only account created here),
 * LF_TEST_ADMIN_PASSWORD and LF_TEST_USER_PASS (synthetic Nextcloud actors; user names default to `synthetictestadmin` and
 * `lfmaintestA`, overridable with LF_TEST_ADMIN_USER / LF_TEST_USER), and LF_AKAUNTING_SOURCE_CA_FILE: path of
 * the CA bundle that verifies the fixture server (the installed instance must have the same file in its system
 * setting `librefinance_akaunting_db_ca_file`; a non-loopback host is refused without verified TLS, so the run
 * exits 2 with BLOCKED when it is missing). The last line is `ALL CHECKS PASSED: N`; any
 * failure exits non-zero and prints check names only, never a secret. No external network is used: HTTP goes to
 * the installed instance itself.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
const FIXTURE_HOST = 'akaunting-source';
const FIXTURE_PORT = 3306;
const FIXTURE_DB = 'synthetic_akaunting';
const FIXTURE_PREFIX = 'lfa_t_';
const READER = 'lf_reader';

$secrets = [];
foreach (['LF_AKAUNTING_SOURCE_ROOT_PASSWORD', 'LF_AKAUNTING_SOURCE_READER_PASSWORD', 'LF_TEST_ADMIN_PASSWORD', 'LF_TEST_USER_PASS'] as $name) {
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        fwrite(STDERR, "BLOCKED: required environment variable $name is not set\n");
        exit(2);
    }
    $secrets[$name] = $value;
}
$caPath = getenv('LF_AKAUNTING_SOURCE_CA_FILE');
if (!is_string($caPath) || $caPath === '' || !is_readable($caPath)) {
    // The fixture host is not loopback, so verified TLS needs this CA bundle (see the header).
    fwrite(STDERR, "BLOCKED: LF_AKAUNTING_SOURCE_CA_FILE must name a readable CA bundle file\n");
    exit(2);
}
$rootPassword = $secrets['LF_AKAUNTING_SOURCE_ROOT_PASSWORD'];
$readerPassword = $secrets['LF_AKAUNTING_SOURCE_READER_PASSWORD'];
$adminUser = getenv('LF_TEST_ADMIN_USER') ?: 'synthetictestadmin';
$plainUser = getenv('LF_TEST_USER') ?: 'lfmaintestA';
$base = dirname(__DIR__, 4) . '/lib/base.php';
if (!is_file($base)) {
    fwrite(STDERR, "BLOCKED: lib/base.php not found; run from custom_apps/librefinance_akaunting/tests/import\n");
    exit(2);
}
require_once $base;

use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinanceAkaunting\Controller\ConnectionController;
use OCA\LibreFinanceAkaunting\Import\Database\AkauntingDatabaseExtractor;
use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;
use OCA\LibreFinanceAkaunting\Import\Database\ReconciliationClaimIndex;
use OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter;
use OCA\LibreFinanceAkaunting\Service\ConnectionSettings;
use OCA\LibreFinanceAkaunting\Service\DatabaseConnection;
use OCA\LibreFinanceAkaunting\Settings\Admin;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Server;

/** PDO that runs a hook once, right before the first keyset data read (after the snapshot was opened). */
final class HookPdo extends PDO {
    public ?Closure $hook = null;

    public function prepare(string $query, array $options = []): PDOStatement|false {
        if ($this->hook !== null && str_contains($query, 'ORDER BY `src`.`id` ASC')) {
            $hook = $this->hook;
            $this->hook = null;
            $hook();
        }
        return parent::prepare($query, $options);
    }
}

$passed = 0;
$failed = [];
$check = static function (string $name, bool $ok) use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
    } else {
        $failed[] = $name;
    }
};
$leaks = static function (string $text) use ($secrets): bool {
    foreach (array_merge($secrets, ['wrong-synthetic-pw']) as $secret) {
        if (str_contains($text, $secret)) {
            return true;
        }
    }
    return false;
};
$throws = static function (callable $fn, string $prefix) use ($leaks): bool {
    try {
        $fn();
    } catch (Throwable $e) {
        return str_starts_with($e->getMessage(), $prefix) && !$leaks($e->getMessage());
    }
    return false;
};

$fixture = require __DIR__ . '/fixtures/akaunting-mysql.php';
$config = ['host' => FIXTURE_HOST, 'port' => FIXTURE_PORT, 'database' => FIXTURE_DB, 'username' => READER,
    'prefix' => FIXTURE_PREFIX, 'companies' => [1], 'instanceId' => 'akaunting-test'];
$root = null;
$settings = null;
$nativeExecuted = false;
$projectionExecuted = false;
$stagedExecuted = false;
$partyExecuted = false;

$records = static function (array $result, string $resource, string $workspace): array {
    $out = [];
    foreach (json_decode($result['manifest'], true)['chunks'] as $d) {
        if ($d['resource'] === $resource && $d['workspaceId'] === $workspace) {
            $out = array_merge($out, json_decode($result['chunks'][$d['id']], true)['records']);
        }
    }
    return $out;
};
$extract = static fn(PDO $pdo, array $companies): array =>
    (new AkauntingDatabaseExtractor($pdo, FIXTURE_PREFIX))->extract($companies);
$convert = static fn(array $extraction): array =>
    (new AkauntingDatabaseBundleConverter())->convert($extraction, 'akaunting-test');

try {
    // ---- Fixture setup (test-only root account) ------------------------------------------------------------
    $root = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', FIXTURE_HOST, FIXTURE_PORT, FIXTURE_DB),
        'root', $rootPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    if ($root->query('SELECT DATABASE()')->fetchColumn() !== FIXTURE_DB) {
        fwrite(STDERR, "BLOCKED: not the synthetic fixture database\n");
        exit(2);
    }
    foreach ($fixture['drop'](FIXTURE_PREFIX) as $sql) {
        $root->exec($sql);
    }
    foreach ($fixture['ddl'](FIXTURE_PREFIX) as $sql) {
        $root->exec($sql);
    }
    foreach ($fixture['seed'](FIXTURE_PREFIX) as [$sql, $params]) {
        $root->prepare($sql)->execute($params);
    }
    $quotedPassword = $root->quote($readerPassword);
    $root->exec("CREATE USER IF NOT EXISTS '" . READER . "'@'%' IDENTIFIED BY $quotedPassword");
    $root->exec("ALTER USER '" . READER . "'@'%' IDENTIFIED BY $quotedPassword");
    $root->exec('GRANT SELECT ON `' . FIXTURE_DB . '`.* TO \'' . READER . "'@'%'");
    $tableNames = array_map(static fn(string $t): string => '`' . FIXTURE_PREFIX . $t . '`',
        array_merge(array_keys(\OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema::tables()), ['companies', 'settings']));
    $fingerprint = static function () use ($root, $tableNames): array {
        $out = [];
        foreach ($root->query('CHECKSUM TABLE ' . implode(',', $tableNames))->fetchAll() as $row) {
            $out[$row['Table']] = (string)$row['Checksum'];
        }
        return $out;
    };
    $before = $fingerprint();
    $grants = array_map(static fn(array $r): string => (string)array_values($r)[0],
        $root->query("SHOW GRANTS FOR '" . READER . "'@'%'")->fetchAll());
    $check('reader holds only SELECT/USAGE', $grants !== [] && array_reduce($grants,
        static fn(bool $ok, string $g): bool => $ok && preg_match('/^GRANT (?:SELECT|USAGE) ON /', $g) === 1, true));

    // ---- Connection: success, denied, redaction ------------------------------------------------------------
    // A network endpoint requires verified TLS; the lab supplies the fixture CA bundle path (no secret).
    $caFile = (string)(getenv('LF_AKAUNTING_SOURCE_CA_FILE') ?: '');
    $ca = $caFile === '' ? null : $caFile;
    $check('network endpoint without a CA bundle is refused (no plaintext fallback)', $throws(
        static fn() => DatabaseConnection::open($config, $readerPassword, null), 'source_tls_unavailable'));
    $reader = DatabaseConnection::open($config, $readerPassword, $ca);
    $check('reader connects', $reader instanceof PDO);
    $check('wrong password is denied with a stable code and no secret', $throws(
        static fn() => DatabaseConnection::open($config, 'wrong-synthetic-pw', $ca), 'source_access_denied'));
    $check('unreachable port fails with a stable code', $throws(
        static fn() => DatabaseConnection::open(['port' => 1] + $config, $readerPassword, $ca), 'source_connection_failed'));

    // ---- Denied source writes ------------------------------------------------------------------------------
    foreach (['INSERT INTO `' . FIXTURE_PREFIX . 'contacts` (`id`,`company_id`) VALUES (900,1)',
        'UPDATE `' . FIXTURE_PREFIX . 'accounts` SET `name`=\'x\'', 'DELETE FROM `' . FIXTURE_PREFIX . 'accounts`',
        'DROP TABLE `' . FIXTURE_PREFIX . 'accounts`', 'ALTER TABLE `' . FIXTURE_PREFIX . 'accounts` ADD COLUMN `zz` int'] as $sql) {
        $denied = false;
        try {
            $reader->exec($sql);
        } catch (PDOException) {
            $denied = true;
        }
        $check('source write refused by the database: ' . strtok($sql, ' '), $denied);
    }
    $refusal = new ReflectionMethod(AkauntingDatabaseExtractor::class, 'run');
    $check('extractor itself refuses a non-SELECT statement', $throws(static fn() => $refusal->invoke(
        new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX), 'DELETE FROM x', []), 'database_write_refused'));
    $roSession = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s', FIXTURE_HOST, FIXTURE_PORT, FIXTURE_DB), 'root',
        $rootPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $roSession->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    $blocked = false;
    try {
        $roSession->exec('INSERT INTO `' . FIXTURE_PREFIX . 'contacts` (`id`,`company_id`) VALUES (901,1)');
    } catch (PDOException) {
        $blocked = true;
    }
    $roSession->exec('ROLLBACK');
    $check('read-only transaction mode blocks writes even for a privileged account', $blocked);

    // ---- Qualified extraction, scope, money, origins -------------------------------------------------------
    $test = (new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX))->test();
    $check('connection test qualifies the synthetic layout', $test['ok'] === true && $test['problems'] === []);
    $companies = (new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX))->companies();
    $check('company identities listed without names or domains', array_column($companies, 'id') === [1, 2]
        && !str_contains(json_encode($companies), 'synthetic.invalid'));

    $extraction = $extract($reader, [1]);
    $result = $convert($extraction);
    $workspace = 'akaunting-test:1';
    $check('bundle is complete relative to the declared scope', $result['inspection']['status'] === 'complete'
        && $result['inspection']['applyAuthorized'] === false && $result['inspection']['sourceAttested'] === false);
    $counts = [];
    foreach ($fixture['expected1'] as $resource => $expected) {
        $counts[$resource] = count($records($result, $resource, $workspace));
    }
    $check('record counts per resource match the fixture', $counts === $fixture['expected1']);
    // Optional Field Studio module: absent above, then present, then partly present; always dropped again.
    (require __DIR__ . '/field-studio-mysql.php')($root, $reader, FIXTURE_PREFIX, $fixture, $check);
    $check('only the authorized company workspace exists',
        array_column(json_decode($result['manifest'], true)['workspaces'], 'id') === [$workspace]);
    $bundleText = $result['manifest'] . implode('', $result['chunks']);
    $check('tenant isolation: no other-company content', !str_contains($bundleText, 'Other Company Account')
        && !str_contains($bundleText, 'OTHER-1') && !str_contains($bundleText, 'Other Customer'));
    $check('no settings secret, company domain or credential in the bundle', !str_contains($bundleText, 'synthetic-secret-value-xyz')
        && !str_contains($bundleText, 'synthetic.invalid/') && !str_contains($bundleText, 'domain-one') && !$leaks($bundleText));
    $bill4 = array_values(array_filter($records($result, 'bills', $workspace), static fn(array $r): bool => $r['id'] === '4'))[0] ?? [];
    $check('cross-company reference stays unresolved', ($bill4['fields']['absent']['contact_id'] ?? null) === 'unresolved_reference'
        && array_filter($bill4['references'] ?? [], static fn(array $r): bool => $r['resource'] === 'contacts') === []
        && $result['report']['unresolvedReferences'] >= 1);
    $bill1 = array_values(array_filter($records($result, 'bills', $workspace), static fn(array $r): bool => $r['id'] === '1'))[0] ?? [];
    $check('exact amount keeps scale-4 minor units and raw text', ($bill1['money'][0]['minor'] ?? null) === '101000'
        && ($bill1['fields']['observed']['amount'] ?? null) === '10.1000'
        && ($bill1['fields']['evidence']['numeric_storage']['amount'] ?? null) === 'double(15,4)');
    $line2 = $records($result, 'invoice_lines', $workspace)[0] ?? [];
    $check('four-decimal line amount is exact', ($line2['money'][0]['minor'] ?? null) === '101250');
    $item = $records($result, 'items', $workspace)[0] ?? [];
    $check('non-exact DOUBLE text is preserved and reported, not emitted as money', ($item['money'] ?? null) === []
        && ($item['fields']['observed']['sale_price'] ?? null) === '0.30000000000000004'
        && ($item['fields']['absent']['sale_price'] ?? null) === 'currency_unavailable'
        && $result['report']['ambiguityCount'] >= 2);
    $check('archived and deleted states preserved', array_column($records($result, 'categories', $workspace), 'state', 'id')
        === [1 => 'active', 2 => 'archived'] && ($records($result, 'contacts', $workspace)[0]['state'] ?? null) === 'deleted');
    $check('settings and attachment contents and relationships are explicitly unavailable',
        $result['report']['unavailable'] === ['media_content', 'media_relationships', 'settings']
        && !str_contains($result['manifest'], '"resource":"settings"'));
    $transfer = $records($result, 'transfers', $workspace)[0] ?? [];
    $reconciliation = $records($result, 'reconciliations', $workspace)[0] ?? [];
    $currency = $records($result, 'currencies', $workspace)[0] ?? [];
    $media = $records($result, 'media', $workspace)[0] ?? [];
    $itemTax = $records($result, 'item_taxes', $workspace)[0] ?? [];
    $check('new auxiliary tables preserve exact raw evidence without applying financial operations',
        count(array_filter([$transfer, $reconciliation, $currency, $media, $itemTax], static fn(array $r): bool =>
            ($r['kind'] ?? null) === 'source_only' && ($r['money'] ?? null) === []
            && !isset($r['fields']['layout']))) === 5
        && ($reconciliation['fields']['observed']['closing_balance'] ?? null) === '90.4000'
        && ($reconciliation['fields']['observed']['transactions'] ?? null) === '[1]'
        && ($currency['fields']['observed']['rate'] ?? null) === '1.12345678'
        && ($media['fields']['observed']['filename'] ?? null) === 'synthetic.pdf');
    $check('transfer and item-tax relationships are scoped and do not invent missing targets',
        ($transfer['references'] ?? []) === [['workspaceId' => $workspace, 'resource' => 'settlements', 'id' => '1',
            'role' => 'expense_leg', 'type' => 'reference']]
        && ($transfer['fields']['absent']['income_transaction_id'] ?? null) === 'unresolved_reference'
        && ($itemTax['fields']['absent']['tax_id'] ?? null) === 'unresolved_reference'
        && count($itemTax['references'] ?? []) === 1);
    $aux = $records($result, 'document_item_taxes', $workspace)[0] ?? [];
    $tax = $records($result, 'taxes', $workspace)[0] ?? [];
    $total = $records($result, 'document_totals', $workspace)[0] ?? [];
    $check('all three auxiliary source tables are extracted in company scope without foreign rows',
        array_column($extraction['companies'][1]['taxes'], 'id') === ['10']
        && array_column($extraction['companies'][1]['document_totals'], 'id') === ['11']
        && array_column($extraction['companies'][1]['document_item_taxes'], 'id') === ['12']
        && !str_contains($bundleText, 'Foreign synthetic'));
    $check('auxiliary raw monetary values and storage survive, without canonical layout or money',
        ($total['fields']['observed']['amount'] ?? null) === '9.5000'
        && ($total['fields']['evidence']['numeric_storage']['amount'] ?? null) === 'double(15,4)'
        && ($aux['fields']['observed']['amount'] ?? null) === '0.6000'
        && ($tax['fields']['observed']['rate'] ?? null) === '7.2500'
        && count(array_filter([$total, $aux, $tax], static fn(array $r): bool =>
            ($r['kind'] ?? null) === 'source_only' && ($r['money'] ?? null) === []
            && !isset($r['fields']['layout']))) === 3);
    $check('auxiliary references use only scoped document, line and tax identities',
        count($aux['references'] ?? []) === 3
        && in_array(['workspaceId' => $workspace, 'resource' => 'bill_lines', 'id' => '1',
            'role' => 'document_item', 'type' => 'reference'], $aux['references'] ?? [], true)
        && in_array(['workspaceId' => $workspace, 'resource' => 'taxes', 'id' => '10',
            'role' => 'tax', 'type' => 'reference'], $aux['references'] ?? [], true));

    $again = $convert($extract($reader, [1]));
    $check('stable origins and repeatable preview', $again['chunks'] === $result['chunks']
        && $again['inspection']['recordIndex'] === $result['inspection']['recordIndex']);
    $other = $convert($extract($reader, [2]));
    $check('company 2 extracts only its own records', count($records($other, 'accounts', 'akaunting-test:2')) === 1
        && $records($other, 'accounts', 'akaunting-test:2')[0]['id'] === '5'
        && !str_contains(implode('', $other['chunks']), 'Synthetic Cash'));
    $check('unknown company is refused', $throws(fn() => $extract($reader, [999]), 'database_company_not_found'));
    $scanEvents = [];
    $scan = new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX);
    $onStart = static function () use (&$scanEvents): void { $scanEvents[] = 'start'; };
    $onPage = static function () use (&$scanEvents): void { $scanEvents[] = 'page'; };
    $check('missing later company is refused before capture starts',
        $throws(fn() => $scan->scan([1, 999], $onPage, $onStart), 'database_company_not_found') && $scanEvents === []);
    $scan->scan([1, 2], $onPage, $onStart);
    $check('valid company selection starts capture before its first page', array_slice($scanEvents, 0, 2) === ['start', 'page']);
    $check('source unchanged by extraction', $fingerprint() === $before);

    // Real MyS`L collation: an empty text is not a leading NUL marker.
    $projectionBefore = $fingerprint();
    try {
        $insertProjection = $root->prepare('INSERT INTO `' . FIXTURE_PREFIX . 'categories` (`id`,`company_id`,`code`,`name`,`type`,`enabled`) VALUES (?,1,?,?,?,1)');
        foreach (['70' => null, '71' => '', '72' => "\0source-code"] as $projectionId => $projectionCode) {
            $insertProjection->execute([$projectionId, $projectionCode, 'Synthetic projection', 'income']);
        }
        $projectionRows = array_column($extract($reader, [1])['companies'][1]['categories'], null, 'id');
        $check('projection distinguishes SQL NULL, empty text and leading NUL',
            array_key_exists('code', $projectionRows['70']) && $projectionRows['70']['code'] === null
            && $projectionRows['71']['code'] === ''
            && $projectionRows['72']['code'] === DatabaseSchema::LITERAL_MARKER . "\0source-code");
        $projectionBundle = array_column($records($convert($extract($reader, [1])), 'categories', $workspace), null, 'id');
        $check('literal NUL and empty code remain distinct observed source values',
            ($projectionBundle['71']['fields']['observed']['code'] ?? null) === ''
            && ($projectionBundle['72']['fields']['observed']['code'] ?? null) === "\0source-code");
    } finally {
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'categories` WHERE `id` IN (70,71,72)');
    }
    $check('source restored after projection fixture', $fingerprint() === $projectionBefore);


    // ---- Cash relationships (#5): same connection, same consistent snapshot, synthetic rows only ---------------
    $cashInsert = static function (string $table, array $row) use ($root): void {
        $columns = array_keys($row);
        $statement = $root->prepare('INSERT INTO `' . FIXTURE_PREFIX . $table . '` (`' . implode('`,`', $columns)
            . '`) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
        $statement->execute(array_values($row));
    };
    $cashStamp = ['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'];
    $cashTx = static fn(string $id, string $company, string $type, string $account, string $currency, string $amount): array => [
        'id' => $id, 'company_id' => $company, 'type' => $type, 'number' => 'CT-' . $id, 'paid_at' => '2026-03-11 00:00:00',
        'amount' => $amount, 'currency_code' => $currency, 'currency_rate' => '1', 'account_id' => $account,
        'category_id' => '1', 'payment_method' => 'offline-payments.cash.1', 'parent_id' => '0', 'reconciled' => '0'] + $cashStamp;
    try {
        $cashInsert('accounts', ['id' => '31', 'company_id' => '1', 'type' => 'bank', 'name' => 'Synthetic Euro Account',
            'number' => 'A-31', 'currency_code' => 'EUR', 'opening_balance' => '0', 'enabled' => '1'] + $cashStamp);
        $cashInsert('transactions', $cashTx('41', '1', 'expense-transfer', '1', 'USD', '10'));
        $cashInsert('transactions', $cashTx('42', '1', 'income-transfer', '31', 'EUR', '9'));
        $cashInsert('transactions', $cashTx('43', '1', 'expense-transfer', '1', 'USD', '5'));
        $cashInsert('transactions', $cashTx('44', '2', 'income-transfer', '5', 'EUR', '5'));
        $cashInsert('transfers', ['id' => '31', 'company_id' => '1', 'expense_transaction_id' => '41',
            'income_transaction_id' => '42'] + $cashStamp);
        // The income leg belongs to ANOTHER company: never a verified pair, never a cross-tenant reference.
        $cashInsert('transfers', ['id' => '32', 'company_id' => '1', 'expense_transaction_id' => '43',
            'income_transaction_id' => '44'] + $cashStamp);
        $cashRecon = static fn(string $id, string $members, string $reconciled): array => ['id' => $id, 'company_id' => '1',
            'account_id' => '1', 'started_at' => '2026-03-01 00:00:00', 'ended_at' => '2026-03-31 00:00:00',
            'closing_balance' => '90.5', 'transactions' => $members, 'reconciled' => $reconciled] + $cashStamp;
        $cashInsert('reconciliations', $cashRecon('31', '[1]', '1'));
        $cashInsert('reconciliations', $cashRecon('32', '[41]', '0'));
        $cashInsert('reconciliations', $cashRecon('33', '{"1":"on"}', '0'));
        $cashExtraction = $extract($reader, [1]);
        $cashResult = $convert($cashExtraction);
        $cashAgain = $convert($extract($reader, [1]));
        $byId = static fn(array $list): array => array_column($list, null, 'id');
        $transferRecords = $byId($records($cashResult, 'transfers', $workspace));
        $reconRecords = $byId($records($cashResult, 'reconciliations', $workspace));
        $cashBundle = $cashResult['manifest'] . implode('', $cashResult['chunks']);
        $check('transfers and reconciliations are read in company scope through the same connection',
            array_column($cashExtraction['companies'][1]['transfers'], 'id') === ['14', '31', '32']
            && array_column($cashExtraction['companies'][1]['reconciliations'], 'id') === ['15', '31', '32', '33']
            && $cashResult['inspection']['status'] === 'complete' && $cashResult['inspection']['applyAuthorized'] === false);
        $check('paired transfer with distinct currencies is verified and links both legs without any money',
            ($transferRecords['31']['fields']['relationship']['status'] ?? null) === 'verified'
            && ($transferRecords['31']['fields']['relationship']['distinct_currencies'] ?? null) === true
            && ($transferRecords['31']['fields']['relationship']['authoritative'] ?? null) === false
            && ($transferRecords['31']['money'] ?? null) === [] && ($transferRecords['31']['kind'] ?? null) === 'source_only'
            && in_array(['workspaceId' => $workspace, 'resource' => 'settlements', 'id' => '41',
                'role' => 'expense_leg', 'type' => 'reference'], $transferRecords['31']['references'] ?? [], true)
            && in_array(['workspaceId' => $workspace, 'resource' => 'settlements', 'id' => '42',
                'role' => 'income_leg', 'type' => 'reference'], $transferRecords['31']['references'] ?? [], true));
        $check('cross-company transfer leg stays unresolved and unverified, with no foreign content',
            ($transferRecords['32']['fields']['relationship']['status'] ?? null) === 'unverified'
            && ($transferRecords['32']['fields']['absent']['income_transaction_id'] ?? null) === 'unresolved_reference'
            && array_filter($transferRecords['32']['references'] ?? [], static fn(array $r): bool => $r['id'] === '44') === []
            && !str_contains($cashBundle, 'CT-44'));
        $check('reconciliation membership is verified only for an explicit recognized list with consistent evidence',
            ($reconRecords['32']['fields']['relationship']['status'] ?? null) === 'verified'
            && in_array(['workspaceId' => $workspace, 'resource' => 'settlements', 'id' => '41',
                'role' => 'member', 'type' => 'reference'], $reconRecords['32']['references'] ?? [], true)
            && ($reconRecords['31']['fields']['relationship']['status'] ?? null) === 'unverified'
            && in_array('member_not_marked_reconciled', $reconRecords['31']['fields']['relationship']['reasons'] ?? [], true)
            && in_array('membership_format_unrecognized', $reconRecords['33']['fields']['relationship']['reasons'] ?? [], true)
            && ($reconRecords['33']['fields']['observed']['transactions'] ?? null) === '{"1":"on"}'
            && ($reconRecords['32']['money'] ?? null) === []
            && ($reconRecords['32']['fields']['observed']['closing_balance'] ?? null) === '90.5000');
        $check('account movement is incomplete whenever transfer legs or ambiguity are excluded',
            ($cashResult['report']['cashRelationships'][$workspace]['accounts']['1']['complete'] ?? null) === false
            && ($cashResult['report']['cashRelationships'][$workspace]['transfers']['verified'] ?? null) === 1);
        $check('relationship preview is repeatable with identical identities and no duplicated movements',
            $cashAgain['chunks'] === $cashResult['chunks']
            && count($records($cashResult, 'settlements', $workspace)) === count(array_unique(array_column(
                $records($cashResult, 'settlements', $workspace), 'id'))));
    } finally {
        foreach (['reconciliations' => '31,32,33', 'transfers' => '31,32', 'transactions' => '41,42,43,44'] as $table => $ids) {
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . $table . '` WHERE `id` IN (' . $ids . ')');
        }
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'accounts` WHERE `id`=31');
    }
    $check('source unchanged by the relationship fixture cleanup', $fingerprint() === $before);

    // Legacy shape: an explicit transfers row pairs a plain expense and a plain income transaction.
    try {
        $cashInsert('accounts', ['id' => '32', 'company_id' => '1', 'type' => 'bank', 'name' => 'Synthetic Second USD',
            'number' => 'A-32', 'currency_code' => 'USD', 'opening_balance' => '0', 'enabled' => '1'] + $cashStamp);
        $cashInsert('transactions', $cashTx('51', '1', 'expense', '1', 'USD', '7'));
        $cashInsert('transactions', $cashTx('52', '1', 'income', '32', 'USD', '7'));
        $cashInsert('transfers', ['id' => '41', 'company_id' => '1', 'expense_transaction_id' => '51',
            'income_transaction_id' => '52'] + $cashStamp);
        $cashInsert('reconciliations', ['id' => '41', 'company_id' => '1', 'account_id' => '1',
            'started_at' => '2026-03-01 00:00:00', 'ended_at' => '2026-03-31 00:00:00', 'closing_balance' => '1',
            'transactions' => '{"expense_51":"1","income_1":"false"}', 'reconciled' => '0'] + $cashStamp);
        $legacy = $convert($extract($reader, [1]));
        $legacyAgain = $convert($extract($reader, [1]));
        $legacyTransfer = array_column($records($legacy, 'transfers', $workspace), null, 'id')['41'] ?? [];
        $legacySettlements = array_column($records($legacy, 'settlements', $workspace), null, 'id');
        $legacyRecon = array_column($records($legacy, 'reconciliations', $workspace), null, 'id')['41'] ?? [];
        $check('legacy plain-leg transfer is verified, never an ordinary payment or account total',
            ($legacyTransfer['fields']['relationship']['status'] ?? null) === 'verified'
            && ($legacyTransfer['fields']['relationship']['plain_legs'] ?? null) === true
            && ($legacySettlements['51']['money'] ?? null) === [] && ($legacySettlements['52']['money'] ?? null) === []
            && ($legacySettlements['51']['fields']['absent']['amount'] ?? null) === 'unsupported_transfer_leg'
            && ($legacy['report']['cashRelationships'][$workspace]['accounts']['32']['income'] ?? null) === '0');
        $check('source selection object yields membership from keys only and replays identically',
            ($legacyRecon['fields']['relationship']['status'] ?? null) === 'verified'
            && ($legacyRecon['fields']['relationship']['members'] ?? null) === ['51']
            && $legacyAgain['chunks'] === $legacy['chunks']
            && count(array_unique(array_column($records($legacy, 'settlements', $workspace), 'id')))
                === count($records($legacy, 'settlements', $workspace)));
    } finally {
        foreach (['reconciliations' => '41', 'transfers' => '41', 'transactions' => '51,52'] as $table => $ids) {
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . $table . '` WHERE `id` IN (' . $ids . ')');
        }
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'accounts` WHERE `id`=32');
    }
    $check('source unchanged after the legacy relationship fixture cleanup', $fingerprint() === $before);

    // ---- Staged (per-page, bounded) relationship proof versus the direct whole-company proof ---------------------
    try {
        $cashInsert('accounts', ['id' => '33', 'company_id' => '1', 'type' => 'bank', 'name' => 'Synthetic Staged EUR',
            'number' => 'A-33', 'currency_code' => 'EUR', 'opening_balance' => '0', 'enabled' => '1'] + $cashStamp);
        foreach ([['61', '1', 'expense-transfer', '1', 'USD', '10'], ['62', '1', 'income-transfer', '33', 'EUR', '9'],
            ['63', '1', 'expense-transfer', '1', 'USD', '5'], ['64', '1', 'income-transfer', '33', 'EUR', '5'],
            ['65', '1', 'income-transfer', '33', 'EUR', '5'], ['66', '1', 'income-transfer', '33', 'EUR', '5'],
            ['67', '2', 'income-transfer', '5', 'EUR', '5'], ['68', '1', 'expense-transfer', '1', 'USD', '5']] as $t) {
            $cashInsert('transactions', $cashTx(...$t));
        }
        // 51 verified; 52/53/54 share leg 63 (three rows exceed the two-row retention cap); 55 has a foreign leg.
        foreach ([['51', '61', '62'], ['52', '63', '64'], ['53', '63', '65'], ['54', '63', '66'], ['55', '68', '67']] as [$tid, $out, $in]) {
            $cashInsert('transfers', ['id' => $tid, 'company_id' => '1', 'expense_transaction_id' => $out,
                'income_transaction_id' => $in] + $cashStamp);
        }
        $cashInsert('reconciliations', $cashRecon('51', '[61]', '0'));
        $cashInsert('reconciliations', ['account_id' => '33'] + $cashRecon('52', '[61]', '0'));
        $cashInsert('reconciliations', ['account_id' => '33'] + $cashRecon('54', '[62]', '0'));
        $cashInsert('reconciliations', $cashRecon('53', '[' . implode(',', range(101, 140)) . ']', '0'));
        $stageConverter = new AkauntingDatabaseBundleConverter();
        $stageReport = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $staged = [];
        $claimIndex = null;
        (new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX))->scan([1], static function (int $company, string $table,
            array $page, int $bytes, callable $lookup) use (&$staged, &$stageReport, $stageConverter, &$claimIndex): void {
            if (!in_array($table, ['transfers', 'reconciliations'], true)) return;
            if ($table === 'reconciliations' && $claimIndex === null && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                $claimIndex = new ReconciliationClaimIndex($lookup('reconciliations', 'company_id', [(string)$company]));
            }
            foreach (array_chunk($page, 1) as $part) {
                foreach ($stageConverter->convertPage($company, $table, $part, $lookup, 'akaunting-test:1',
                    '2026-12-02T23:23:01Z', $stageReport, null, $claimIndex) as $list) {
                    foreach ($list as $r) $staged[$table][$r['id']] = json_decode(json_encode($r), true);
                }
            }
        });
        $directBundle = $convert($extract($reader, [1]));
        $directTransfers = $byId($records($directBundle, 'transfers', $workspace));
        $directRecons = $byId($records($directBundle, 'reconciliations', $workspace));
        $rel = static fn(array $r): array => $r['fields']['relationship'] ?? [];
        $check('staged transfer is verified with the exact direct relationship evidence',
            ($rel($staged['transfers']['51'] ?? [])['status'] ?? null) === 'verified'
            && $rel($staged['transfers']['51']) === $rel($directTransfers['51']));
        $check('staged shared (beyond retention cap), foreign and unresolved legs never verify and match direct',
            array_map(static fn(string $id): ?string => $rel($staged['transfers'][$id] ?? [])['status'] ?? null,
                ['52', '53', '54', '55']) === ['unverified', 'unverified', 'unverified', 'unverified']
            && in_array('leg_shared', $rel($staged['transfers']['54'])['reasons'], true)
            && in_array('income_leg_unresolved', $rel($staged['transfers']['55'])['reasons'], true)
            && array_filter($staged['transfers']['55']['references'], static fn(array $r): bool => $r['id'] === '67') === []
            && $rel($staged['transfers']['52']) === $rel($directTransfers['52'])
            && $rel($staged['transfers']['54']) === $rel($directTransfers['54'])
            && $rel($staged['transfers']['55']) === $rel($directTransfers['55']));
        $check('staged reconciliations: same-account verified, competing claim and over-limit membership unverified',
            ($rel($staged['reconciliations']['54'] ?? [])['status'] ?? null) === 'verified'
            && $rel($staged['reconciliations']['54']) === $rel($directRecons['54'])
            && ($rel($staged['reconciliations']['51'] ?? [])['status'] ?? null) === 'unverified'
            && in_array('member_in_multiple_reconciliations', $rel($staged['reconciliations']['51'])['reasons'], true)
            && $rel($staged['reconciliations']['51']) === $rel($directRecons['51'])
            && $rel($staged['reconciliations']['52']) === $rel($directRecons['52'])
            && ($rel($staged['reconciliations']['53'] ?? [])['status'] ?? null) === 'unverified'
            && in_array('membership_too_large', $rel($staged['reconciliations']['53'])['reasons'], true)
            && ($rel($staged['reconciliations']['53'])['members_sha256'] ?? null) === ($rel($directRecons['53'])['members_sha256'] ?? 'x')
            && ($staged['reconciliations']['54']['money'] ?? null) === []);
        $statusMap = static function (array $records) use ($rel): array {
            $map = array_map(static fn(array $r): ?string => $rel($r)['status'] ?? null, $records);
            ksort($map, SORT_STRING);
            return $map;
        };
        $check('staged status matches direct for every transfer and reconciliation of the company',
            $statusMap($staged['transfers']) === $statusMap($directTransfers)
            && $statusMap($staged['reconciliations']) === $statusMap($directRecons));
    } finally {
        foreach (['reconciliations' => '51,52,53,54', 'transfers' => '51,52,53,54,55', 'transactions' => '61,62,63,64,65,66,67,68'] as $table => $ids) {
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . $table . '` WHERE `id` IN (' . $ids . ')');
        }
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'accounts` WHERE `id`=33');
    }
    $check('source unchanged after the staged relationship fixture cleanup', $fingerprint() === $before);

    // ---- Core layout qualification of the generated bundle (public BundleValidator records option) ----------
    // An explicit upper-case code and type expense must qualify next to the raw evidence; ambiguous or
    // incomplete evidence (accounts, items, bills, lines, deleted contact) must stay unqualified.
    $root->exec('INSERT INTO `' . FIXTURE_PREFIX . "categories` (`id`,`company_id`,`code`,`name`,`type`,`color`,`enabled`) VALUES (10,1,'EXP','Expenses','expense','#000000',1)");
    $withExp = $convert($extract($reader, [1]));
    $expRecord = array_values(array_filter($records($withExp, 'categories', $workspace), static fn(array $r): bool => $r['id'] === '10'))[0] ?? [];
    $check('expense category carries canonical layout fields and raw evidence',
        ($expRecord['fields']['layout'] ?? null) === 'librefinance.neutral.category.v1'
        && ($expRecord['fields']['code'] ?? null) === 'EXP' && ($expRecord['fields']['category_kind'] ?? null) === 'expense'
        && ($expRecord['fields']['observed']['code'] ?? null) === 'EXP');
    try {
        $layoutPage = (new BundleValidator())->inspect($withExp['manifest'], $withExp['chunks'], [], null, null, ['limit' => 100]);
    } catch (Throwable) {
        $layoutPage = [];
    }
    $check('core qualifies the three canonical categories and no ambiguous record',
        ($layoutPage['records']['qualifiedRecords'] ?? null) === 3 && ($layoutPage['records']['unqualifiedRecords'] ?? 0) > 0
        && ($layoutPage['records']['applyAuthorized'] ?? null) === false);
    $deletedContact = $records($withExp, 'contacts', $workspace)[0] ?? [];
    $check('deleted contact and incomplete accounts/bills stay withheld without layout',
        !isset($deletedContact['fields']['layout'])
        && !isset(($records($withExp, 'accounts', $workspace)[0] ?? [])['fields']['layout'])
        && !isset(($records($withExp, 'bills', $workspace)[0] ?? [])['fields']['layout']));
    $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'categories` WHERE `id`=10');
    $check('source unchanged after the layout probe', $fingerprint() === $before);

    // ---- Exact identity boundaries for both whole and staged source conversion --------------------------------
    // The actual source may use BIGINT UNSIGNED even though the default fixture uses INT.
    $categoryTable = '`' . FIXTURE_PREFIX . 'categories`';
    $root->exec("ALTER TABLE $categoryTable MODIFY `id` bigint unsigned NOT NULL");
    $root->exec("ALTER TABLE $categoryTable MODIFY `parent_id` bigint unsigned NULL");
    try {
        $insertLarge = $root->prepare("INSERT INTO $categoryTable (`id`,`company_id`,`name`,`type`,`parent_id`,`enabled`) VALUES (?,1,'Synthetic large identity','expense',?,1)");
        $largeIds = [];
        for ($i = 0; $i < 101; ++$i) {
            $id = '10000000000000000' . str_pad((string)$i, 3, '0', STR_PAD_LEFT);
            $largeIds[] = $id;
            $insertLarge->execute([$id, $i === 0 ? null : $largeIds[0]]);
        }
        $extractor = new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX);
        $largeWhole = $convert($extract($reader, [1]));
        $actualIds = array_column($records($largeWhole, 'categories', $workspace), 'id');
        $check('whole conversion preserves all unsigned 20-digit identities across pages',
            array_values(array_filter($actualIds, static fn(string $id): bool => strlen($id) === 20)) === $largeIds);
        $seenLarge = [];
        $relatedExact = false;
        $largeReport = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'numericStorage' => []];
        $largeConverter = new AkauntingDatabaseBundleConverter();
        $extractor->scan([1], static function (int $company, string $table, array $page, int $bytes, callable $lookup)
            use (&$seenLarge, &$relatedExact, &$largeReport, $largeConverter, $largeIds): void {
            if ($table !== 'categories') return;
            // A single requested ID must never resolve a neighboring integer via float comparison.
            $relatedExact = array_column(iterator_to_array($lookup('categories', 'id', [$largeIds[1]]), false), 'id') === [$largeIds[1]];
            foreach (array_chunk($page, 10) as $part) {
                $mapped = $largeConverter->convertPage($company, $table, $part, $lookup, 'akaunting-test:1',
                    '2026-12-02T23:23:01Z', $largeReport);
                foreach ($mapped['categories'] ?? [] as $row) {
                    if (strlen($row['id']) === 20) $seenLarge[$row['id']] = $row;
                }
            }
        });
        $check('indexed source lookup and staged page conversion preserve adjacent 20-digit IDs',
            $relatedExact && array_keys($seenLarge) === $largeIds
            && ($seenLarge[$largeIds[1]]['references'][0]['id'] ?? null) === $largeIds[0]);
        $root->exec("INSERT INTO $categoryTable (`id`,`company_id`,`name`,`type`,`enabled`) VALUES (0,1,'Invalid zero ID','expense',1)");
        $check('whole extraction refuses zero identity instead of reporting complete',
            $throws(static fn() => $extract($reader, [1]), 'database_invalid_identity'));
        $check('staged scanner refuses zero identity instead of silently skipping it',
            $throws(static fn() => $extractor->scan([1], static function (): void {}), 'database_invalid_identity'));
    } finally {
        $root->exec("DELETE FROM $categoryTable WHERE `company_id`=1 AND (`id`=0 OR `id`>=10000000000000000000)");
        $root->exec("ALTER TABLE $categoryTable MODIFY `parent_id` int unsigned NULL");
        $root->exec("ALTER TABLE $categoryTable MODIFY `id` int unsigned NOT NULL");
    }
    $check('source restored after exact identity boundary fixture', $fingerprint() === $before);
    // ---- End exact identity boundaries -------------------------------------------------------------------

    // ---- Keyset paging and the core bundle limit -----------------------------------------------------------
    $root->exec('SET SESSION cte_max_recursion_depth = 20000');
    $bulk = static fn(int $from, int $to) => $root->exec('INSERT INTO `' . FIXTURE_PREFIX . 'contacts` (`id`,`company_id`,`type`,`name`,`currency_code`,`enabled`) '
        . "WITH RECURSIVE n AS (SELECT $from AS i UNION ALL SELECT i+1 FROM n WHERE i<$to) SELECT i, 2, 'customer', 'bulk', 'EUR', 1 FROM n");
    $bulk(1000, 2199);
    $paged = $convert($extract($reader, [2]));
    $ids = array_column($records($paged, 'contacts', 'akaunting-test:2'), 'id');
    $check('keyset traversal crosses several pages without loss or repeat', $ids === array_merge(['6'], array_map('strval', range(1000, 2199)))
        && count(array_unique($ids)) === 1201);
    $bulk(3000, 13000);
    $check('exceeding the core record limit fails closed instead of truncating', $throws(fn() => $extract($reader, [2]), 'database_bundle_limit'));
    $root->exec('UPDATE `' . FIXTURE_PREFIX . "contacts` SET `address`=REPEAT('a',180),`city`=REPEAT('b',180),"
        . "`zip_code`=REPEAT('c',180),`state`=REPEAT('d',180),`reference`=REPEAT('e',180) WHERE `id`>=1000 AND `company_id`=2");
    $expectedHash = hash_init('sha256');
    foreach ([['6'], range(1000, 2199), range(3000, 13000)] as $expectedIds) {
        foreach ($expectedIds as $expectedId) {
            hash_update($expectedHash, (string)$expectedId . "\n");
        }
    }
    $seenHash = hash_init('sha256');
    $seen = 0;
    $maxPage = 0;
    $scopeOk = true;
    $scanner = new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX);
    $scan = $scanner->scan([2], static function (int $company, string $table, array $page, int $pageBytes)
        use (&$seen, &$maxPage, &$scopeOk, $seenHash): void {
        $maxPage = max($maxPage, count($page));
        $scopeOk = $scopeOk && $company === 2;
        foreach ($page as $row) {
            $scopeOk = $scopeOk && $row['company_id'] === '2';
            if ($table === 'contacts') {
                ++$seen;
                hash_update($seenHash, $row['id'] . "\n");
            }
        }
    });
    $check('streaming source scan crosses both old total limits without missing or repeating an identity',
        $scopeOk && $maxPage <= DatabaseSchema::PAGE && $seen === 11202
        && ($scan['counts'][2]['contacts'] ?? null) === 11202 && $scan['valueBytes'] > DatabaseSchema::MAX_BYTES
        && $scan['records'] > DatabaseSchema::MAX_ROWS && hash_final($seenHash) === hash_final($expectedHash));
    $check('consumer interruption never produces a completion receipt',
        $throws(fn() => $scanner->scan([2], static function (): void {
            throw new DomainException('synthetic_consumer_interrupted');
        }), 'synthetic_consumer_interrupted'));
    $streamCount = 0;
    $streamHash = hash_init('sha256');
    $streamScope = true;
    $streamBegan = false;
    $streamResult = (new AkauntingDatabaseBundleConverter())->stream($scanner, [2], 'akaunting-test', [],
        static function (string $cutoff, array $storage, array $unavailable) use (&$streamBegan): void {
            $streamBegan = $cutoff !== '' && $storage !== [];
        },
        static function (int $company, string $resource, array $page) use (&$streamCount, $streamHash, &$streamScope): void {
            $streamScope = $streamScope && $company === 2 && count($page) <= 10;
            if ($resource !== 'contacts') return;
            foreach ($page as $record) {
                ++$streamCount;
                hash_update($streamHash, $record['id'] . "\n");
            }
        });
    $expectedStreamHash = hash_init('sha256');
    foreach ([['6'], range(1000, 2199), range(3000, 13000)] as $group) {
        foreach ($group as $id) hash_update($expectedStreamHash, (string)$id . "\n");
    }
    $check('actual PDO streaming conversion crosses both old limits without accumulating a bundle',
        $streamBegan && $streamScope && $streamCount === 11202
        && $streamResult['report']['records'] === $streamResult['source']['records']
        && hash_final($streamHash) === hash_final($expectedStreamHash));
    $expiredLookup = null;
    $relatedScope = true;
    $scanner->scan([2], static function (int $company, string $table, array $page, int $bytes, callable $lookup)
        use (&$expiredLookup, &$relatedScope): void {
        if ($expiredLookup !== null) return;
        $expiredLookup = $lookup;
        $related = iterator_to_array($lookup('contacts', 'id', ['6', '1000']), false);
        $relatedScope = $company === 2 && array_column($related, 'id') === ['6', '1000']
            && array_column($related, 'company_id') === ['2', '2'];
    });
    $check('actual PDO related lookup stays in company and expires after snapshot callback',
        $relatedScope && $expiredLookup !== null
        && $throws(fn() => iterator_to_array($expiredLookup('contacts', 'id', ['6'])), 'database_related_snapshot_closed'));
    $largeInventory = $scanner->inventory([2]);
    $check('inventory completes beyond both limits after interrupted scan and includes only metadata',
        $largeInventory['counts'] === $scan['counts'] && $largeInventory['valueBytes'] === $scan['valueBytes']
        && $largeInventory['singleBundle'] === 'exceeds_input_limits' && !isset($largeInventory['companies'])
        && $largeInventory['sourceAttested'] === false && $largeInventory['applyAuthorized'] === false);
    // Actual producer-to-core capture on the installed, disposable Nextcloud.
    // Test users/workspaces are synthetic. The capture must not create
    // contacts or financial postings and must preserve the source checksum.
    require_once dirname(__DIR__, 3) . '/librefinance/tests/integration/TestHarness.php';
    $harness = new \LibreFinance\Tests\Integration\TestHarness();
    $createdSpace = $harness->request('lfmaintestA', 'POST', '/spaces',
        ['name' => 'Synthetic direct large capture', 'kind' => 'organization', 'currency' => 'BRL']);
    if ($createdSpace['code'] !== 201 || !isset($createdSpace['body']['id'])) {
        $failed[] = 'synthetic capture workspace setup HTTP ' . $createdSpace['code'];
        throw new RuntimeException('synthetic_capture_workspace_failed');
    }
    $captureSpace = (int)$createdSpace['body']['id'];
    $session = Server::get(\OCP\IUserSession::class);
    $users = Server::get(\OCP\IUserManager::class);
    $previousUser = $session->getUser();
    $captureBefore = $fingerprint();
    $session->setUser($users->get('lfmaintestA'));
    try {
        $stage = Server::get(\OCA\LibreFinance\Service\StagedSnapshotService::class);
        $producer = Server::get(\OCA\LibreFinanceAkaunting\Service\AkauntingStagedCaptureService::class);
        $captured = $producer->capture($scanner, 'akaunting-test', [2 => $captureSpace], []);
        $run = $captured['captures'][2];
        $captureId = $run['id'];
        $check('direct producer persists the entire large source before allowing verification',
            $run['state'] === 'verifying' && $run['rowCount'] === $scan['records']
            && $run['counts']['contacts'] === 11202 && $run['source']['workspaceId'] === 'akaunting-test:2'
            && $run['unavailable'] !== [] && $run['applyAuthorized'] === false);
        $check('unsealed source cannot be read from staging',
            $throws(fn() => $stage->read($captureSpace, $captureId, 'contacts'), 'capture_state_conflict'));
        $verifySteps = 0;
        while ($run['state'] === 'verifying') {
            $previousCursor = $run['verifiedThrough'];
            $run = $stage->verifyNext($captureSpace, $captureId);
            if (++$verifySteps > $scan['records'] + 1 || $run['verifiedThrough'] <= $previousCursor
                || $run['verifiedThrough'] - $previousCursor > 100) {
                throw new RuntimeException('synthetic_capture_cursor_failed');
            }
        }
        $check('cross-app capture seals only after complete durable verification',
            $run['state'] === 'sealed' && $run['verifiedThrough'] === $scan['records']
            && $run['sourceAttested'] === false && $run['applyAuthorized'] === false);
        $seen = 0;
        $hash = hash_init('sha256');
        $after = 0;
        do {
            $page = $stage->read($captureSpace, $captureId, 'contacts', $after);
            foreach ($page['records'] as $record) {
                ++$seen;
                hash_update($hash, $record['record']->id . "\n");
            }
            if ($page['nextAfter'] !== null && $page['nextAfter'] <= $after) {
                throw new RuntimeException('synthetic_capture_read_cursor_failed');
            }
            $after = $page['nextAfter'];
        } while ($after !== null);
        $expected = hash_init('sha256');
        foreach ([['6'], range(1000, 2199), range(3000, 13000)] as $group) {
            foreach ($group as $id) hash_update($expected, (string)$id . "\n");
        }
        $check('sealed capture has every direct source contact exactly once in source keyset order',
            $seen === 11202 && hash_final($hash) === hash_final($expected));
        $session->setUser($users->get('lfmaintestB'));
        $denied = false;
        try {
            $stage->status($captureSpace, $captureId);
        } catch (Throwable) {
            $denied = true;
        }
        $check('another actor cannot read a direct source capture', $denied);
        $session->setUser($users->get('lfmaintestA'));
        $dest = $harness->request('lfmaintestA', 'GET', '/spaces/' . $captureSpace . '/contacts');
        $journal = $harness->request('lfmaintestA', 'GET', '/spaces/' . $captureSpace . '/journals');
        $check('capture creates no destination contacts or posted journals',
            $dest['code'] === 200 && $dest['body']['contacts'] === []
            && $journal['code'] === 200 && ($journal['body']['journals'] ?? null) === []);
        $check('direct capture leaves the MySQL source unchanged', $fingerprint() === $captureBefore);
        $discarded = $stage->discardNext($captureSpace, $captureId);
        for ($i = 0; $discarded['state'] === 'discarding' && $i <= $scan['records']; ++$i) {
            $discarded = $stage->discardNext($captureSpace, $captureId);
        }
        $check('discard removes only the synthetic captured rows and pages',
            $discarded['state'] === 'discarded'
            && $throws(fn() => $stage->status($captureSpace, $captureId), 'capture_not_found'));
    } finally {
        $session->setUser($previousUser);
    }
    $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'contacts` WHERE `id` >= 1000');

    // ---- Consistent snapshot ---------------------------------------------------------------------------------
    $hooked = new HookPdo(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', FIXTURE_HOST, FIXTURE_PORT, FIXTURE_DB),
        READER, $readerPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $hooked->exec("SET SESSION time_zone = '+00:00'");
    $mutate = static function () use ($root): void {
        $root->exec('UPDATE `' . FIXTURE_PREFIX . "categories` SET `name`='Mutated' WHERE `id`=1");
        $root->exec('INSERT INTO `' . FIXTURE_PREFIX . "categories` (`id`,`company_id`,`name`,`type`,`color`,`enabled`) VALUES (3,1,'Late','income','#000000',1)");
    };
    $hooked->hook = $mutate;
    $snap = $convert($extract($hooked, [1]));
    $cats = $records($snap, 'categories', $workspace);
    $check('concurrent writes after the snapshot are not visible', $hooked->hook === null && count($cats) === 2
        && ($cats[0]['fields']['observed']['name'] ?? null) === 'Sales');
    $root->exec('UPDATE `' . FIXTURE_PREFIX . "categories` SET `name`='Sales' WHERE `id`=1");
    $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'categories` WHERE `id`=3');
    $check('source restored after the snapshot probe', $fingerprint() === $before);

    // ---- Rejected schema -------------------------------------------------------------------------------------
    $accounts = '`' . FIXTURE_PREFIX . 'accounts`';
    $root->exec("ALTER TABLE $accounts RENAME COLUMN `name` TO `name_x`");
    $root->exec('ALTER TABLE `' . FIXTURE_PREFIX . 'items` MODIFY `sale_price` varchar(20) NULL');
    $root->exec('ALTER TABLE `' . FIXTURE_PREFIX . 'contacts` ENGINE=MyISAM');
    $mismatch = (new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX))->test();
    $check('schema mismatch lists names only', $mismatch['ok'] === false
        && in_array('accounts.name:missing_column', $mismatch['problems'], true)
        && in_array('items.sale_price:unexpected_type', $mismatch['problems'], true)
        && in_array('contacts:engine_not_innodb', $mismatch['problems'], true));
    $check('extraction rejects an unsupported layout', $throws(fn() => $extract($reader, [1]), 'database_schema_mismatch'));
    $root->exec("ALTER TABLE $accounts RENAME COLUMN `name_x` TO `name`");
    $root->exec('ALTER TABLE `' . FIXTURE_PREFIX . 'items` MODIFY `sale_price` double NULL');
    $root->exec('ALTER TABLE `' . FIXTURE_PREFIX . 'contacts` ENGINE=InnoDB');
    $check('layout qualified again after restoring', (new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX))->test()['ok'] === true);
    // The DDL round trip may change table checksums; the HTTP phase is compared with this new baseline.
    $beforeHttp = $fingerprint();

    // ---- Installed HTTP: authorization, CSRF, secrets ------------------------------------------------------
    $system = Server::get(IConfig::class);
    // The canonical lab is disposable and HTTP is restricted to its own loopback.
    $origin = 'http://127.0.0.1';
    $http = static function (string $method, string $path, ?array $json, ?array $auth, bool $ocs = true) use ($origin): array {
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($ocs) {
            $headers[] = 'OCS-APIRequest: true';
        }
        $curl = curl_init($origin . '/index.php/apps/librefinance_akaunting' . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($auth !== null) {
            curl_setopt($curl, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($curl, CURLOPT_USERPWD, $auth[0] . ':' . $auth[1]);
        }
        if ($json !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($json, JSON_THROW_ON_ERROR));
        }
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        return [(int)$status, is_string($body) ? $body : ''];
    };
    $admin = [$adminUser, $secrets['LF_TEST_ADMIN_PASSWORD']];
    $user = [$plainUser, $secrets['LF_TEST_USER_PASS']];
    $form = ['host' => FIXTURE_HOST, 'port' => '3306', 'database' => FIXTURE_DB, 'username' => READER,
        'password' => $readerPassword, 'prefix' => FIXTURE_PREFIX, 'companies' => ['1'], 'instanceId' => 'akaunting-test'];
    $routes = [['GET', '/connection'], ['POST', '/connection'], ['POST', '/connection/remove'], ['POST', '/connection/test'],
        ['POST', '/connection/companies'], ['POST', '/connection/inventory'], ['POST', '/connection/preview'], ['POST', '/connection/export']];
    [$status, $body] = $http('GET', '/connection', null, $admin);
    $check('synthetic administrator can access the connection endpoint', $status === 200 && !$leaks($body));
    foreach ($routes as [$method, $path]) {
        [$status, $body] = $http($method, $path, $method === 'POST' ? $form : null, $user);
        $check("ordinary user denied $method $path", $status === 403 && !$leaks($body));
    }
    [$status, $body] = $http('POST', '/connection/test', [], $admin, false);
    $check('request without CSRF proof is refused even for an administrator', $status >= 400 && $status < 500 && !$leaks($body));

    [$status, $body] = $http('POST', '/connection', ['host' => 'a;dbname=x'] + $form, $admin);
    $check('invalid host rejected without echo', $status === 400 && (json_decode($body, true)['error'] ?? null) === 'invalid_host'
        && !str_contains($body, 'dbname') && !$leaks($body));
    [$status, $body] = $http('POST', '/connection', $form, $admin);
    $saved = json_decode($body, true);
    $check('administrator saves the connection; password is never returned', $status === 200
        && ($saved['connection']['hasPassword'] ?? null) === true && !array_key_exists('password', $saved['connection'] ?? [])
        && !$leaks($body));
    [$status, $body] = $http('GET', '/connection', null, $admin);
    $check('stored connection is shown without the password', $status === 200 && !$leaks($body)
        && (json_decode($body, true)['connection']['username'] ?? null) === READER);
    $appConfig = Server::get(IAppConfig::class);
    [$status, $body] = $http('POST', '/connection/test', [], $admin, false);
    $check('with a saved connection, a request without CSRF proof is refused by the middleware (412)', $status === 412
        && !$leaks($body));
    $check('credential stored through the sensitive app-config API', $appConfig->getValueString('librefinance_akaunting', 'db_password', '', true) === $readerPassword
        && $appConfig->isSensitive('librefinance_akaunting', 'db_password', true));
    $form1 = Server::get(Admin::class)->getForm();
    $check('settings form is in the LibreFinance section and carries no password', Server::get(Admin::class)->getSection() === 'librefinance'
        && !$leaks(json_encode($form1->getParams())));

    [$status, $body] = $http('POST', '/connection/test', [], $admin);
    $check('administrator connection test succeeds', $status === 200 && (json_decode($body, true)['ok'] ?? null) === true);
    [$status, $body] = $http('POST', '/connection/companies', [], $admin);
    $check('administrator lists company identities only', $status === 200 && !str_contains($body, 'synthetic.invalid')
        && array_column(json_decode($body, true)['companies'] ?? [], 'id') === [1, 2]);
    [$status, $body] = $http('POST', '/connection/inventory', [], $admin, false);
    $check('inventory refuses an administrator request without CSRF proof', $status === 412 && !$leaks($body));
    [$status, $body] = $http('POST', '/connection/inventory', [], $admin);
    $inventory = json_decode($body, true)['inventory'] ?? [];
    $check('administrator sees only the configured company inventory and no row values',
        $status === 200 && array_keys($inventory['counts'] ?? []) === [1]
        && ($inventory['singleBundle'] ?? null) === 'requires_preview'
        && ($inventory['applyAuthorized'] ?? null) === false && ($inventory['sourceAttested'] ?? null) === false
        && !isset($inventory['companies']) && !str_contains($body, 'Synthetic Cash') && !$leaks($body));
    [$status, $previewA] = $http('POST', '/connection/preview', [], $admin);
    [, $previewB] = $http('POST', '/connection/preview', [], $admin);
    $a = json_decode($previewA, true);
    $check('preview is complete, non-attesting and repeatable', $status === 200 && ($a['inspection']['status'] ?? null) === 'complete'
        && ($a['inspection']['applyAuthorized'] ?? null) === false && ($a['inspection']['mappingRequired'] ?? null) === true
        && json_decode($previewB, true)['report'] === $a['report'] && !$leaks($previewA));
    $revision = (string)($a['revision'] ?? '');
    [$status, $body] = $http('POST', '/connection/export', [], $admin);
    $check('export without the reviewed revision is refused', $status === 409
        && (json_decode($body, true)['error'] ?? null) === 'revision_mismatch' && !$leaks($body));
    [$status, $body] = $http('POST', '/connection/export', ['revision' => str_repeat('0', 16)], $admin);
    $check('export of a different revision is refused', $status === 409 && !$leaks($body));
    [$status, $body] = $http('POST', '/connection', ['host' => '127.0.0.1', 'password' => ''] + $form, $admin);
    $check('blank password is refused when the endpoint changes', $status === 400
        && (json_decode($body, true)['error'] ?? null) === 'invalid_password' && !$leaks($body));
    [$status, $body] = $http('POST', '/connection', ['password' => '', 'companies' => ['1', '2']] + $form, $admin);
    $check('blank password is kept for a same-endpoint company edit', $status === 200
        && (json_decode($body, true)['connection']['hasPassword'] ?? null) === true && !$leaks($body));
    [$status, $body] = $http('POST', '/connection/export', ['revision' => $revision], $admin);
    $check('export of a revision replaced after the preview is refused', $status === 409);
    [$status, $body] = $http('POST', '/connection', ['password' => $readerPassword] + $form, $admin);
    [, $previewC] = $http('POST', '/connection/preview', [], $admin);
    $revision = (string)(json_decode($previewC, true)['revision'] ?? '');
    $check('a new revision is issued by each save', $revision !== '' && $revision !== (string)($a['revision'] ?? ''));
    [$status, $download] = $http('POST', '/connection/export', ['revision' => $revision], $admin);
    $envelope = json_decode($download, true);
    $inspected = is_array($envelope) ? (new BundleValidator())->inspect($envelope['manifest'], (array)$envelope['chunks'], []) : [];
    $check('exported envelope is accepted by the core validator', $status === 200 && ($inspected['status'] ?? null) === 'complete'
        && !$leaks($download) && !str_contains($download, 'synthetic-secret-value-xyz'));

    [$status, $body] = $http('POST', '/connection', ['password' => 'wrong-synthetic-pw'] + $form, $admin);
    [$status, $body] = $http('POST', '/connection/test', [], $admin);
    $check('denied source login yields a stable code and no credential', $status === 422
        && (json_decode($body, true)['error'] ?? null) === 'source_access_denied' && !$leaks($body));
    $logFile = (string)$system->getSystemValueString('logfile', $system->getSystemValueString('datadirectory', '') . '/nextcloud.log');
    $logReadable = is_file($logFile) && is_readable($logFile);
    $log = $logReadable ? (string)file_get_contents($logFile, false, null, max(0, (int)filesize($logFile) - 4000000)) : '';
    $check('the Nextcloud log is readable, so the credential scan really inspected it', $logReadable);
    $check('no credential in the Nextcloud log', $logReadable && !$leaks($log));
    $http('POST', '/connection', $form, $admin);

    [$status, $body] = $http('POST', '/connection/remove', ['scope' => 'password'], $admin);
    // HTTP handled the mutation in another process; refresh the CLI config cache.
    $appConfig->clearCache(true);
    $check('credential removal clears the secret and keeps parameters', $status === 200
        && (json_decode($body, true)['connection']['hasPassword'] ?? null) === false
        && $appConfig->getValueString('librefinance_akaunting', 'db_password', '', true) === '');
    [$status, $body] = $http('POST', '/connection/test', [], $admin);
    $check('operations are refused after credential removal', $status === 409);
    [$status, $body] = $http('POST', '/connection/remove', ['scope' => 'all'], $admin);
    // HTTP handled the mutation in another process; refresh the CLI config cache.
    $appConfig->clearCache(true);
    $check('connection removal clears everything', $status === 200 && array_key_exists('connection', json_decode($body, true) ?? [])
        && json_decode($body, true)['connection'] === null
        && !$appConfig->hasKey('librefinance_akaunting', 'db_host', true));
    $check('source unchanged by the installed HTTP workflow', $fingerprint() === $beforeHttp);

    // ---- Native core review, plan, apply and replay of the adapter-exported envelope ------------------------
    // Public LibreFinance /api/spaces routes only. The envelope is the adapter's own export; nothing is hand-built.
    // Accepting the envelope is not an import: only the explicit, confirmed apply creates destination records.
    $failedBeforeNative = count($failed);
    $core = static function (string $method, string $path, ?array $json, array $auth) use ($origin): array {
        $curl = curl_init($origin . '/index.php/apps/librefinance/api' . $path);
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'OCS-APIRequest: true'],
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120, CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_USERPWD => $auth[0] . ':' . $auth[1]]);
        if ($json !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($json, JSON_THROW_ON_ERROR));
        }
        $body = curl_exec($curl);
        $decoded = is_string($body) ? json_decode($body, true) : null;
        return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), is_array($decoded) ? $decoded : [], is_string($body) ? $body : ''];
    };
    $root->exec('INSERT INTO `' . FIXTURE_PREFIX . "categories` (`id`,`company_id`,`code`,`name`,`type`,`color`,`enabled`) VALUES (10,1,'EXP','Expenses','expense','#000000',1)");
    try {
        // Independently seeded positive contact; the original deleted and foreign contacts remain negative controls.
        $root->exec('INSERT INTO `' . FIXTURE_PREFIX . "contacts` (`id`,`company_id`,`type`,`name`,`email`,`tax_number`,`currency_code`,`enabled`,`created_at`,`updated_at`) VALUES (10,1,'vendor','Active Synthetic Vendor','active@example.invalid','12.345/0001-00','BRL',1,'2026-01-01 00:00:00','2026-01-02 00:00:00')");
        // Independently seeded commercial rows (synthetic): a simple partly paid bill that every row-level proof
        // supports (NB 30) and a bill whose tax row is non-zero (NB-31) that must stay withheld.
        $seed = static function (string $table, array $row) use ($root): void {
            $root->prepare('INSERT INTO `' . FIXTURE_PREFIX . $table . '` (`' . implode('`,`', array_keys($row)) . '`) VALUES ('
                . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        };
        $stamp = ['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'];
        $document = ['company_id' => '1', 'type' => 'bill', 'status' => 'partial', 'issued_at' => '2026-03-01 00:00:00',
            'due_at' => '2026-03-31 00:00:00', 'currency_code' => 'BRL', 'currency_rate' => '1', 'contact_id' => '10',
            'category_id' => '10', 'parent_id' => '0'] + $stamp;
        $seed('documents', ['id' => '30', 'document_number' => ' Nb 30 ', 'amount' => '23.5000'] + $document);
        $seed('documents', ['id' => '31', 'document_number' => 'NB-31', 'amount' => '5.0000', 'status' => 'received'] + $document);
        $seed('documents', ['id' => '34', 'document_number' => ' Nb 30 ', 'amount' => '7.0000',
            'status' => 'received', 'deleted_at' => '2026-04-01 08:30:00'] + $document);
        $line = ['company_id' => '1', 'type' => 'bill', 'quantity' => '1', 'tax' => '0', 'discount_type' => 'normal',
            'discount_rate' => '0'] + $stamp;
        $seed('document_items', ['id' => '30', 'document_id' => '30', 'name' => 'Native line 1', 'quantity' => '2.0000', 'price' => '5.0000', 'total' => '10.0000', 'tax' => '1.5000'] + $line);
        $seed('document_items', ['id' => '31', 'document_id' => '30', 'name' => 'Native line 2', 'price' => '20.0000', 'total' => '20.0000'] + $line);
        $seed('document_items', ['id' => '32', 'document_id' => '31', 'name' => 'Native line 3', 'price' => '5.0000', 'total' => '5.0000'] + $line);
        $seed('document_items', ['id' => '33', 'document_id' => '30', 'name' => 'Native historical adjustment',
            'quantity' => '-1', 'price' => '5.0000', 'total' => '-5.0000'] + $line);
        $seed('document_items', ['id' => '34', 'document_id' => '34', 'name' => 'Deleted synthetic line',
            'price' => '7.0000', 'total' => '7.0000', 'deleted_at' => '2026-04-01 08:30:00'] + $line);
        foreach ([['30', '30', 'sub_total', '25.0000'], ['31', '30', 'tax', '1.5000'], ['32', '30', 'total', '23.5000'],
            ['33', '31', 'sub_total', '5.0000'], ['34', '31', 'tax', '1.0000'], ['35', '31', 'total', '5.0000']] as [$tid, $doc, $code, $amount]) {
            $seed('document_totals', ['id' => $tid, 'company_id' => '1', 'type' => 'bill', 'document_id' => $doc, 'code' => $code,
                'name' => 'Synthetic ' . $code, 'amount' => $amount, 'sort_order' => '1'] + $stamp);
        }
        foreach ([['36', 'sub_total'], ['37', 'total']] as [$tid, $code]) {
            $seed('document_totals', ['id' => $tid, 'company_id' => '1', 'type' => 'bill', 'document_id' => '34',
                'code' => $code, 'name' => 'Deleted synthetic total', 'amount' => '7.0000', 'sort_order' => '1',
                'deleted_at' => '2026-04-01 08:30:00'] + $stamp);
        }
        foreach ([['30', 'Synthetic retention A', '20'], ['31', 'Synthetic retention B', '5']] as [$tid, $label, $rate]) {
            $seed('taxes', ['id' => $tid, 'company_id' => '1', 'name' => $label, 'rate' => $rate,
                'type' => 'withholding', 'enabled' => '1'] + $stamp);
        }
        foreach ([['30', '30', 'Recorded A', '10.0000', '0.9900'], ['31', '31', 'Recorded B', '5.0000', '0.5100']]
            as [$tid, $taxId, $label, $rate, $amount]) {
            $seed('document_item_taxes', ['id' => $tid, 'company_id' => '1', 'type' => 'bill',
                'document_id' => '30', 'document_item_id' => '30', 'tax_id' => $taxId,
                'name' => $label, 'rate' => $rate, 'amount' => $amount] + $stamp);
        }
        $seed('transactions', ['id' => '30', 'company_id' => '1', 'type' => 'expense', 'number' => 'T-30',
            'paid_at' => '2026-03-05 00:00:00', 'amount' => '12.5', 'currency_code' => 'BRL', 'currency_rate' => '1',
            'account_id' => '1', 'document_id' => '30', 'category_id' => '10', 'payment_method' => 'offline-payments.cash.1',
            'parent_id' => '0', 'reconciled' => '0'] + $stamp);
        // Qualified source balance and independently declared catalog prices, with original negative rows retained.
        $seed('accounts', ['id' => '30', 'company_id' => '1', 'type' => 'bank',
            'name' => 'Native Synthetic Bank', 'number' => 'NBANK-30', 'currency_code' => 'BRL',
            'opening_balance' => '100.50', 'enabled' => '1'] + $stamp);
        $seed('items', ['id' => '30', 'company_id' => '1', 'type' => 'product',
            'name' => 'Native Synthetic Item', 'sku' => 'NITEM-30', 'sale_price' => '12.50',
            'purchase_price' => '8.20', 'enabled' => '1'] + $stamp);
        $seed('items', ['id' => '31', 'company_id' => '1', 'type' => 'product',
            'name' => 'Native Ambiguous Item', 'sku' => 'NITEM-31', 'sale_price' => '0.12345',
            'purchase_price' => '0.1', 'enabled' => '1'] + $stamp);
        foreach ([['31', 'income', '20.00'], ['32', 'expense', '3.25']] as [$tid, $type, $amount]) {
            $seed('transactions', ['id' => $tid, 'company_id' => '1', 'type' => $type,
                'number' => 'T-' . $tid, 'paid_at' => '2026-03-01 00:00:00', 'amount' => $amount,
                'currency_code' => 'BRL', 'currency_rate' => '1', 'account_id' => '30',
                'parent_id' => '0', 'reconciled' => '0'] + $stamp);
        }
        $seed('transactions', ['id' => '33', 'company_id' => '1', 'type' => 'expense', 'number' => 'T-33',
            'paid_at' => '2026-03-05 00:00:00', 'amount' => '7', 'currency_code' => 'BRL', 'currency_rate' => '1',
            'account_id' => '30', 'document_id' => '34', 'category_id' => '10', 'parent_id' => '0', 'reconciled' => '0',
            'deleted_at' => '2026-04-01 08:30:00'] + $stamp);
        $evidence = [['company' => 1, 'country' => 'BR', 'region' => '', 'currency' => 'BRL', 'precision' => 2,
            'catalogCurrency' => 'BRL', 'catalogPrecision' => 2]];
        // ---- Plain income/expense legs named by ANY same-company transfer are never ordinary money -------------
        // Streaming (page and related-row) conversion on the real MySQL snapshot. All rows are removed again.
        $legStream = static function () use ($reader, $evidence): array {
            $out = [];
            (new AkauntingDatabaseBundleConverter())->stream(new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX),
                [1], 'akaunting-test', $evidence, static function (): void {},
                static function (int $company, string $resource, array $recs) use (&$out): void {
                    foreach ($recs as $rec) {
                        $out[$resource][$rec['id']] = json_decode(json_encode($rec, JSON_THROW_ON_ERROR), true);
                    }
                });
            return $out;
        };
        $legTx = static fn(string $id, string $type, ?string $doc): array => ['id' => $id, 'company_id' => '1',
            'type' => $type, 'number' => 'LEG-' . $id, 'paid_at' => '2026-03-05 00:00:00', 'amount' => '1',
            'currency_code' => 'BRL', 'currency_rate' => '1', 'account_id' => '30', 'document_id' => $doc,
            'category_id' => '10', 'parent_id' => '0', 'reconciled' => '0'] + $stamp;
        $legTransfer = static fn(string $id, string $company, ?string $deleted = null): array => ['id' => $id,
            'company_id' => $company, 'expense_transaction_id' => '73', 'income_transaction_id' => '74',
            'deleted_at' => $deleted] + $stamp;
        $legMoney = static fn(array $out, string $resource, string $id): array => array_column(
            $out[$resource][$id]['money'] ?? [], 'minor', 'role');
        $legQuarantined = static fn(array $out): bool =>
            ($out['settlements']['73']['money'] ?? null) === [] && ($out['settlements']['74']['money'] ?? null) === []
            && ($out['settlements']['73']['fields']['absent']['amount'] ?? null) === 'unsupported_transfer_leg'
            && ($out['settlements']['74']['fields']['absent']['amount'] ?? null) === 'unsupported_transfer_leg'
            && !isset($out['bills']['30']['fields']['layout'])
            && in_array('paid_ambiguous', $out['bills']['30']['fields']['qualification']['withheld'] ?? [], true)
            && !isset($out['accounts']['30']['fields']['layout'])
            && !str_contains(json_encode($out, JSON_THROW_ON_ERROR), 'lfa-transfer-leg');
        try {
            $seed('transactions', $legTx('73', 'expense', '30'));
            $seed('transactions', $legTx('74', 'income', null));
            // Control: a transfer of ANOTHER company naming these ids does not quarantine this company's rows.
            $seed('transfers', $legTransfer('70', '2'));
            $legFingerprint = $fingerprint();
            $control = $legStream();
            $check('different-company transfer names do not quarantine same-company plain transactions',
                ($control['settlements']['73']['money'][0]['minor'] ?? null) === '10000'
                && ($control['settlements']['74']['money'][0]['minor'] ?? null) === '10000'
                && ($control['bills']['30']['fields']['layout'] ?? null) === 'librefinance.neutral.bill.v1'
                && ($legMoney($control, 'bills', '30')['paid'] ?? null) === '1350'
                && ($legMoney($control, 'accounts', '30')['current_balance'] ?? null) === '11725'
                && $fingerprint() === $legFingerprint);
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transfers` WHERE `id`=70');

            $seed('transfers', $legTransfer('71', '1'));
            $legFingerprint = $fingerprint();
            $same = $legStream();
            $check('same-company transfer legs are excluded from settlement money, document paid and account balance',
                $legQuarantined($same) && $fingerprint() === $legFingerprint);
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transfers` WHERE `id`=71');

            $seed('transfers', $legTransfer('72', '1', '2026-04-01 08:30:00'));
            $legFingerprint = $fingerprint();
            $deletedTransfer = $legStream();
            $check('a deleted transfer still quarantines both named legs',
                $legQuarantined($deletedTransfer) && $fingerprint() === $legFingerprint);
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transfers` WHERE `id`=72');

            // Large related history: many duplicate transfers name the same legs; membership stays bounded.
            for ($i = 100; $i < 400; ++$i) {
                $seed('transfers', $legTransfer((string)$i, '1'));
            }
            $legFingerprint = $fingerprint();
            $many = $legStream();
            $check('many duplicate transfers naming the same legs still quarantine them exactly once',
                $legQuarantined($many) && $fingerprint() === $legFingerprint
                && array_keys($many['settlements'] ?? []) === array_keys($same['settlements'] ?? []));
        } finally {
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transfers` WHERE `id` IN (70,71,72) OR `id` BETWEEN 100 AND 399');
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transactions` WHERE `id` IN (73,74)');
        }
        [$status, $body] = $http('POST', '/connection', $form, $admin);
        $check('administrator saves the native fixture connection without declared evidence', $status === 200 && !$leaks($body));
        [$status, $body] = $http('POST', '/connection/preview', [], $admin);
        $withoutRevision = (string)(json_decode($body, true)['revision'] ?? '');
        $check('administrator previews the native fixture without declared evidence',
            $status === 200 && $withoutRevision !== '' && !$leaks($body));
        [$status, $withoutDownload] = $http('POST', '/connection/export', ['revision' => $withoutRevision], $admin);
        $without = json_decode($withoutDownload, true, 8, JSON_THROW_ON_ERROR);
        $withheld = $status === 200 && !$leaks($withoutDownload);
        foreach (['bills', 'accounts', 'items'] as $resource) {
            $row = array_values(array_filter($records($without, $resource, 'akaunting-test:1'),
                static fn(array $r): bool => $r['id'] === '30'))[0] ?? [];
            $withheld = $withheld && ($row['id'] ?? null) === '30' && !isset($row['fields']['layout']);
        }
        $check('real HTTP export without declared evidence withholds the positive fixture identities', $withheld);

        [$status, $body] = $http('POST', '/connection', ['evidence' => $evidence, 'password' => ''] + $form, $admin);
        $savedConnection = json_decode($body, true)['connection'] ?? [];
        $check('administrator saves document and independent catalog evidence through the real route',
            $status === 200 && ($savedConnection['evidence'] ?? null) === $evidence
            && ($savedConnection['hasPassword'] ?? null) === true && !$leaks($body));
        [$status, $body] = $http('GET', '/connection', null, $admin);
        $stored = json_decode($body, true)['connection'] ?? [];
        $check('administrator reloads the same persisted evidence and revision without the password',
            $status === 200 && ($stored['evidence'] ?? null) === $evidence
            && ($stored['revision'] ?? null) === ($savedConnection['revision'] ?? null) && !$leaks($body));
        [$status, $body] = $http('POST', '/connection/preview', [], $admin);
        $nativePreview = json_decode($body, true);
        $nativeRevision = (string)($nativePreview['revision'] ?? '');
        $check('positive HTTP preview uses the newly stored connection revision and grants no apply authority',
            $status === 200 && $nativeRevision !== '' && $nativeRevision !== $withoutRevision
            && $nativeRevision === ($stored['revision'] ?? null)
            && ($nativePreview['inspection']['status'] ?? null) === 'complete'
            && ($nativePreview['inspection']['applyAuthorized'] ?? null) === false && !$leaks($body));
        [$status, $body] = $http('POST', '/connection/export', ['revision' => $withoutRevision], $admin);
        $check('previous revision cannot export after evidence changes', $status === 409 && !$leaks($body));
        [$status, $bundleJson] = $http('POST', '/connection/export', ['revision' => $nativeRevision], $admin);
        $nativeResult = json_decode($bundleJson, true, 8, JSON_THROW_ON_ERROR);
        $check('positive mapping uses the exact administrator download, not an in-process conversion',
            $status === 200 && is_array($nativeResult) && isset($nativeResult['manifest'], $nativeResult['chunks'])
            && !$leaks($bundleJson));
        $nbBill = array_values(array_filter($records($nativeResult, 'bills', 'akaunting-test:1'),
            static fn(array $r): bool => $r['id'] === '30'))[0] ?? [];
        $check('adapter exports the supported bill as the pinned bill layout with exact money at the declared precision',
            ($nbBill['fields']['layout'] ?? null) === 'librefinance.neutral.bill.v1'
            && ($nbBill['fields']['country'] ?? null) === 'BR'
            && ($nbBill['fields']['number'] ?? null) === 'NB 30'
            && ($nbBill['fields']['observed']['document_number'] ?? null) === ' Nb 30 '
            && array_column($nbBill['money'] ?? [], 'minor', 'role') === ['total' => '2350', 'subtotal' => '2500', 'tax' => '0', 'paid' => '1250', 'withheld' => '150']
            && ($nbBill['fields']['observed']['amount'] ?? null) === '23.5000');
        $nbLine = array_values(array_filter($records($nativeResult, 'bill_lines', 'akaunting-test:1'),
            static fn(array $r): bool => $r['id'] === '30'))[0] ?? [];
        $check('export preserves the exact whole quantity and unit price of the supported bill line',
            ($nbLine['fields']['layout'] ?? null) === 'librefinance.neutral.bill_line.v1'
            && ($nbLine['fields']['quantity'] ?? null) === '2'
            && array_column($nbLine['money'] ?? [], 'minor', 'role') === ['unit_price' => '500', 'discount' => '0']
            && ($nbLine['fields']['observed']['total'] ?? null) === '10.0000'
            && ($nbLine['fields']['tax_evidence'] ?? null) === 'recorded_withholding'
            && array_column($nbLine['fields']['recorded_withholdings'] ?? [], 'amount_minor') === [99, 51]);
        $adjustment = array_values(array_filter($records($nativeResult, 'bill_lines', 'akaunting-test:1'),
            static fn(array $r): bool => $r['id'] === '33'))[0] ?? [];
        $check('export preserves the signed quantity and exact original negative total',
            ($adjustment['fields']['layout'] ?? null) === 'librefinance.neutral.bill_line.v1'
            && ($adjustment['fields']['quantity'] ?? null) === '-1'
            && ($adjustment['fields']['observed']['total'] ?? null) === '-5.0000'
            && array_column($adjustment['money'] ?? [], 'minor', 'role') === ['unit_price' => '500', 'discount' => '0']);
        $nbTax = array_values(array_filter($records($nativeResult, 'bills', 'akaunting-test:1'),
            static fn(array $r): bool => $r['id'] === '31'))[0] ?? [];
        $check('adapter withholds the bill with a non-zero tax row and keeps its raw fields',
            !array_key_exists('layout', $nbTax['fields'] ?? []) && in_array('tax_not_zero', $nbTax['fields']['qualification']['withheld'] ?? [], true)
            && ($nbTax['fields']['observed']['document_number'] ?? null) === 'NB-31');
        $nativeAccount = array_values(array_filter($records($nativeResult, 'accounts', 'akaunting-test:1'),
            static fn(array $r): bool => $r['id'] === '30'))[0] ?? [];
        $nativeItem = array_values(array_filter($records($nativeResult, 'items', 'akaunting-test:1'),
            static fn(array $r): bool => $r['id'] === '30'))[0] ?? [];
        $ambiguousItem = array_values(array_filter($records($nativeResult, 'items', 'akaunting-test:1'),
            static fn(array $r): bool => $r['id'] === '31'))[0] ?? [];
        $check('source account qualifies with exact derived balance and remains unattested',
            ($nativeAccount['fields']['layout'] ?? null) === 'librefinance.neutral.account.v1'
            && array_column($nativeAccount['money'] ?? [], 'minor', 'role') === ['opening_balance' => '10050', 'current_balance' => '11725']
            && ($nativeAccount['fields']['evidence']['account']['source_attested'] ?? null) === false);
        $check('source item qualifies with exact declared catalog prices while overprecision stays withheld',
            ($nativeItem['fields']['layout'] ?? null) === 'librefinance.neutral.item.v1'
            && array_column($nativeItem['money'] ?? [], 'minor', 'role') === ['unit_price' => '1250', 'sale_price' => '1250', 'purchase_price' => '820']
            && !isset($ambiguousItem['fields']['layout'])
            && in_array('catalog_price_ambiguous', $ambiguousItem['fields']['qualification']['withheld'] ?? [], true));
        // Keep the original HTTP download bytes for every native core request.
        $sourceWs = 'akaunting-test:1';
        $digest = hash('sha256', $nativeResult['manifest']);
        [$status, $space] = $core('POST', '/spaces', ['name' => 'Synthetic akaunting native import', 'kind' => 'organization', 'currency' => 'BRL'], $admin);
        $spaceId = (int)($space['id'] ?? 0);
        $check('isolated synthetic destination workspace created', $status === 201 && $spaceId > 0);
        $base = '/spaces/' . $spaceId;
        $req = static fn(array $extra = []): array => ['bundleJson' => $bundleJson, 'sourceWorkspaceId' => $sourceWs] + $extra;
        [, , $journalsBefore] = $core('GET', $base . '/journals', null, $admin);
        [$status] = $core('POST', $base . '/neutral-import/review', $req(), $admin);
        $check('review without a verified source binding is refused', $status === 422);
        [$status] = $core('POST', $base . '/source-bindings', $req(['sourceCompanyId' => $sourceWs,
            'evidenceDigest' => str_repeat('0', 64), 'expectedRevision' => 0]), $admin);
        $check('binding with a wrong manifest digest is refused', $status === 422);
        [$status] = $core('POST', $base . '/neutral-import/review', $req(), $user);
        $check('an outside ordinary user cannot review in a foreign workspace', $status === 404);
        [$status] = $core('POST', $base . '/source-bindings', $req(['sourceCompanyId' => $sourceWs,
            'evidenceDigest' => $digest, 'expectedRevision' => 0]), $admin);
        $check('source binding confirmed with the SHA-256 of the exported manifest text', $status === 200);
        [$status, $review] = $core('POST', $base . '/neutral-import/review', $req(), $admin);
        $recordsReview = $review['records'] ?? [];
        $categoryRow = $recordsReview['categories'] ?? ['verified' => 0, 'mapped' => 0, 'withheld' => 0];
        $check('review is read-only and maps the qualified categories', $status === 200 && ($review['writes'] ?? null) === false
            && ($review['source']['bindingVerified'] ?? null) === true && $categoryRow['mapped'] >= 1
            && $categoryRow['mapped'] + $categoryRow['withheld'] === $categoryRow['verified']);
        $contactRow = $recordsReview['contacts'] ?? [];
        $check('native review maps exactly the active contact and withholds the deleted contact',
            ($contactRow['verified'] ?? null) === 2 && ($contactRow['mapped'] ?? null) === 1
            && ($contactRow['withheld'] ?? null) === 1);
        $unqualified = true;
        foreach (['invoices', 'invoice_lines'] as $resource) {
            $row = $recordsReview[$resource] ?? ['mapped' => 0];
            $unqualified = $unqualified && ($row['mapped'] ?? 0) === 0;
        }
        $check('resources lacking required evidence are withheld, never mapped', $unqualified);
        $accountRow = $recordsReview['accounts'] ?? [];
        $itemRow = $recordsReview['items'] ?? [];
        $check('native review maps exactly one supported account and withholds the mismatched source currency',
            ($accountRow['verified'] ?? null) === 2 && ($accountRow['mapped'] ?? null) === 1
            && ($accountRow['withheld'] ?? null) === 1);
        $check('native review maps supported catalog prices and withholds at least the overprecision row',
            ($itemRow['verified'] ?? null) === 3 && ($itemRow['mapped'] ?? 0) >= 1
            && ($itemRow['withheld'] ?? 0) >= 1
            && $itemRow['mapped'] + $itemRow['withheld'] === 3);
        $billRow = $recordsReview['bills'] ?? [];
        $lineRow = $recordsReview['bill_lines'] ?? [];
        $check('native review maps exactly the one proven bill and its three lines; the USD, foreign-contact and taxed bills stay withheld',
            ($billRow['verified'] ?? null) === 5 && ($billRow['mapped'] ?? null) === 1 && ($billRow['withheld'] ?? null) === 4
            && ($lineRow['verified'] ?? null) === 6 && ($lineRow['mapped'] ?? null) === 3 && ($lineRow['withheld'] ?? null) === 3);
        if (($billRow['mapped'] ?? null) !== 1 || ($lineRow['mapped'] ?? null) !== 3) {
            fwrite(STDOUT, 'SYNTHETIC_BILL_REVIEW ' . json_encode(['bills' => $billRow, 'lines' => $lineRow,
                'diagnostics' => array_values(array_filter($review['diagnostics'] ?? [], static fn(array $d): bool => in_array($d['resource'] ?? '', ['bills', 'bill_lines'], true)))], JSON_THROW_ON_ERROR) . PHP_EOL);
        }
        $mappingHash = (string)($review['mappingHash'] ?? '');
        $batchCount = count($review['batches'] ?? []);
        $check('review offers deterministic batches and a mapping hash', $mappingHash !== '' && $batchCount >= 1);
        $bind = static fn(int $index, array $extra = []): array => $req($extra + ['batchIndex' => $index, 'mappingHash' => $mappingHash]);
        [$status, $plan0] = $core('POST', $base . '/neutral-import/plan', $bind(0), $admin);
        $planHash0 = (string)($plan0['plan']['planHash'] ?? '');
        $check('plan of the first batch is ready and writes nothing', $status === 200 && ($plan0['plan']['ready'] ?? null) === true
            && ($plan0['plan']['writes'] ?? null) === false && $planHash0 !== '');
        [$status] = $core('POST', $base . '/neutral-import/apply', $bind(0, ['planHash' => $planHash0, 'confirmed' => false]), $admin);
        $check('apply without confirmation is refused', $status === 422);
        [$status] = $core('POST', $base . '/neutral-import/apply', $bind(0, ['planHash' => $planHash0, 'confirmed' => true,
            'mappingHash' => str_repeat('0', 64)]), $admin);
        $check('a stale mapping hash is refused', $status === 409);
        [$status] = $core('POST', $base . '/neutral-import/apply', $bind(0, ['planHash' => $planHash0, 'confirmed' => true]), $user);
        $check('an ordinary outside user cannot apply', $status === 404 || $status === 403);
        $applyAll = static function () use ($core, $base, $bind, $batchCount, $admin): array {
            $created = 0;
            $replayed = 0;
            $ok = true;
            for ($index = 0; $index < $batchCount; $index++) {
                [$status, $plan] = $core('POST', $base . '/neutral-import/plan', $bind($index), $admin);
                $hash = (string)($plan['plan']['planHash'] ?? '');
                if ($status !== 200 || ($plan['plan']['ready'] ?? null) !== true || $hash === '') {
                    $ok = false;
                    continue;
                }
                $offset = 0;
                for ($guard = 0; $guard < 1000; $guard++) {
                    [$status, $applied] = $core('POST', $base . '/neutral-import/apply',
                        $bind($index, ['planHash' => $hash, 'confirmed' => true, 'limit' => 100, 'offset' => $offset]), $admin);
                    if ($status !== 200) {
                        $ok = false;
                        break;
                    }
                    $created += (int)($applied['created'] ?? 0);
                    $replayed += (int)($applied['replayed'] ?? 0);
                    if (($applied['complete'] ?? false) === true) {
                        break;
                    }
                    $offset = (int)($applied['nextOffset'] ?? 0);
                }
            }
            return [$ok, $created, $replayed];
        };
        [$ok, $created, ] = $applyAll();
        $mappedTotal = 0;
        foreach ($recordsReview as $resource => $row) {
            // Bill lines are embedded in their bill: the destination creates one record per bill.
            if (!in_array($resource, ['bill_lines', 'invoice_lines'], true)) {
                $mappedTotal += (int)($row['mapped'] ?? 0);
            }
        }
        $check('every dependency-ordered batch applies after explicit confirmation and creates exactly the mapped records',
            $ok && $created >= 1 && $created === $mappedTotal);
        [$ok, $createdAgain, $replayed] = $applyAll();
        $check('replay is idempotent: zero duplicates, every record replayed by source identity', $ok && $createdAgain === 0
            && $replayed === $created);
        [$status, $destinationContacts] = $core('GET', $base . '/contacts', null, $admin);
        $named = array_values(array_filter($destinationContacts['contacts'] ?? [],
            static fn(array $row): bool => ($row['name'] ?? '') === 'Active Synthetic Vendor'));
        $check('the active source contact exists exactly once in the native destination after replay',
            $status === 200 && count($named) === 1 && ($named[0]['kind'] ?? null) === 'vendor'
            && ($named[0]['email'] ?? null) === 'active@example.invalid'
            && !in_array('Acme Synthetic', array_column($destinationContacts['contacts'] ?? [], 'name'), true)
            && !in_array('Other Customer', array_column($destinationContacts['contacts'] ?? [], 'name'), true));
        [$status, $destinationItems] = $core('GET', $base . '/items', null, $admin);
        $namedItems = array_values(array_filter($destinationItems['items'] ?? [],
            static fn(array $row): bool => ($row['sku'] ?? '') === 'NITEM-30'));
        $check('qualified item exists exactly once with exact prices after native replay',
            $status === 200 && count($namedItems) === 1 && ($namedItems[0]['unit_price_minor'] ?? null) === 1250
            && ($namedItems[0]['sale_price_minor'] ?? null) === 1250 && ($namedItems[0]['purchase_price_minor'] ?? null) === 820
            && !in_array('NITEM-31', array_column($destinationItems['items'] ?? [], 'sku'), true));
        [$status, $snapshots] = $core('GET', $base . '/source-accounts?sourceCompanyId=' . rawurlencode($sourceWs)
            . '&sourceSystem=akaunting', null, $admin);
        $check('qualified source account is stored once as an unreconciled snapshot, never a ledger balance',
            $status === 200 && ($snapshots['sourceSystem'] ?? null) === 'akaunting'
            && ($snapshots['sourceCompanyId'] ?? null) === $sourceWs
            && count($snapshots['accounts'] ?? []) === 1
            && ($snapshots['accounts'][0]['sourceId'] ?? null) === '30'
            && ($snapshots['accounts'][0]['openingBalanceMinor'] ?? null) === 10050
            && ($snapshots['accounts'][0]['sourceCurrentBalanceMinor'] ?? null) === 11725
            && ($snapshots['accounts'][0]['ledgerBalanceMinor'] ?? null) === 0
            && ($snapshots['accounts'][0]['balanceReconciled'] ?? null) === false);
        $allMapped = $batchCount >= 1;
        for ($index = 0; $index < $batchCount; $index++) {
            [$status, $replan] = $core('POST', $base . '/neutral-import/plan', $bind($index), $admin);
            $allMapped = $allMapped && $status === 200
                && ($replan['plan']['counts']['mapped'] ?? -1) === ($replan['plan']['total'] ?? -2);
        }
        $check('after apply every batch, including the proven bill, plans as already mapped (zero duplicates)', $allMapped);
        [, , $journalsAfter] = $core('GET', $base . '/journals', null, $admin);
        $check('the native import posted no journal entries', $journalsBefore !== '' && $journalsAfter === $journalsBefore);
        // Use the actual configured-source OCC path, not the small-envelope
        // transport. Keep the source data and destination expectations identical.
        [$status, $stagedSpace] = $core('POST', '/spaces', ['name' => 'Synthetic configured staged import',
            'kind' => 'organization', 'currency' => 'BRL'], $admin);
        if ($status !== 201 || !isset($stagedSpace['id'])) throw new RuntimeException('synthetic_stage_destination_failed');
        $stageSpaceId = (int)$stagedSpace['id'];
        $stageBase = '/spaces/' . $stageSpaceId;
        // A fresh OCC process sees the configuration committed by HTTP and does
        // not reuse AppConfig or access caches from this long-lived fixture.
        $invoke = static function (string $action, array $options = [], ?string $actor = null)
            use ($adminUser, $stageSpaceId): array {
            $args = [PHP_BINARY, dirname(__DIR__, 4) . '/occ', 'librefinance:akaunting:stage',
                $action, $actor ?? $adminUser, (string)$stageSpaceId, '--no-interaction', '--no-ansi'];
            foreach ($options as $key => $value) {
                $args[] = $value === true ? $key : $key . '=' . $value;
            }
            $process = new \Symfony\Component\Process\Process($args, null, [
                'LF_AKAUNTING_SOURCE_ROOT_PASSWORD' => false,
                'LF_AKAUNTING_SOURCE_READER_PASSWORD' => false,
                'LF_TEST_ADMIN_PASSWORD' => false,
                'LF_TEST_USER_PASS' => false,
            ]);
            $process->setTimeout(90);
            $code = $process->run();
            $body = $process->getOutput();
            return [$code, json_decode($body, true, 32, JSON_THROW_ON_ERROR), $body];
        };
        $opts = ['--company' => '1', '--revision' => $nativeRevision];
        [$code, $reply, $raw] = $invoke('capture', ['--revision' => str_repeat('0', 16)] + $opts);
        $check('staged command rejects stale connection revision before reading', $code !== 0
            && ($reply['error'] ?? null) === 'revision_mismatch' && !$leaks($raw));
        [$code, $reply] = $invoke('capture', ['--company' => '2'] + $opts);
        $check('staged command rejects unauthorized source company', $code !== 0
            && ($reply['error'] ?? null) === 'database_company_scope_invalid');
        [$code, $reply] = $invoke('capture', $opts, $plainUser);
        $check('ordinary actor cannot use administrator configured source credential', $code !== 0
            && ($reply['error'] ?? null) === 'permission_denied');
        $sourceBeforeStage = $fingerprint();
        [$code, $reply, $raw] = $invoke('capture', $opts);
        $run = $reply['captures'][1] ?? [];
        if ($code !== 0 || ($run['state'] ?? null) !== 'verifying' || !isset($run['id'])) {
            $failed[] = 'configured stage capture failed: ' . ($reply['error'] ?? 'invalid_state');
            throw new RuntimeException('configured_stage_capture_failed');
        }
        $cap = ['--capture' => $run['id']];
        $check('configured credential feeds the persistent store without a JSON envelope',
            !$leaks($raw) && !array_key_exists('manifest', $reply) && !array_key_exists('chunks', $reply)
            && $run['counts']['bills'] === 5 && $run['counts']['contacts'] === 2
            && $reply['applyAuthorized'] === false);
        try {
            [$code, $reply] = $invoke('review', $cap + ['--resource' => 'contacts']);
            $check('configured capture cannot be mapped before sealing', $code !== 0
                && ($reply['error'] ?? null) === 'capture_state_conflict');
            for ($step = 0; $run['state'] === 'verifying'; ++$step) {
                [$code, $next] = $invoke('verify', $cap);
                if ($code !== 0 || $step > $run['rowCount']
                    || ($next['verifiedThrough'] ?? -1) <= $run['verifiedThrough']) {
                    throw new RuntimeException('configured_stage_verification_failed');
                }
                $run = $next;
            }
            [$code, $ev] = $invoke('evidence', $cap);
            $check('configured capture seals and yields immutable binding evidence',
                $run['state'] === 'sealed' && $code === 0 && $ev['applyAuthorized'] === false);
            [$code, $reply] = $invoke('bind', $cap + ['--evidence' => $ev['evidenceDigest']]);
            $check('configured stage binding requires explicit confirmation',
                $code !== 0 && ($reply['error'] ?? null) === 'import_confirmation_required');
            [$code, $reply] = $invoke('bind', $cap + ['--evidence' => $ev['evidenceDigest'], '--confirmed' => true]);
            if ($code !== 0) throw new RuntimeException('configured_stage_binding_failed');
            [$code, $retained] = $invoke('retain', $cap + ['--chain' => $run['chainSha256'], '--confirmed' => true]);
            if ($code !== 0 || ($retained['state'] ?? null) !== 'retained') {
                throw new RuntimeException('configured_stage_retention_failed');
            }
            $run = $retained;
            $stagedCreated = 0;
            $reviewed = [];
            $replayOk = true;
            $confirmedOnce = false;
            foreach (['accounts', 'contacts', 'categories', 'items', 'bills', 'invoices'] as $resource) {
                $after = 0;
                $reviewed[$resource] = ['verified' => 0, 'mapped' => 0, 'withheld' => 0];
                do {
                    $pageOptions = $cap + ['--resource' => $resource, '--after' => (string)$after];
                    [$code, $page] = $invoke('review', $pageOptions);
                    if ($code !== 0) {
                        $failed[] = 'configured staged review ' . $resource . ': ' . ($page['error'] ?? 'unknown');
                        throw new RuntimeException('configured_stage_review_failed');
                    }
                    foreach (array_keys($reviewed[$resource]) as $key) $reviewed[$resource][$key] += $page[$key];
                    if ($page['mapped'] > 0) {
                        $mapOptions = $pageOptions + ['--mapping' => $page['mappingHash']];
                        [$code, $plan] = $invoke('plan', $mapOptions);
                        if ($code !== 0 || ($plan['plan']['ready'] ?? false) !== true) {
                            $failed[] = 'configured staged plan blocked for ' . $resource;
                            throw new RuntimeException('configured_stage_plan_failed');
                        }
                        $applyOptions = $mapOptions + ['--plan' => $plan['plan']['planHash']];
                        if (!$confirmedOnce) {
                            [$code, $reply] = $invoke('apply', $applyOptions);
                            $check('configured stage apply requires confirmation of native plan',
                                $code !== 0 && ($reply['error'] ?? null) === 'import_confirmation_required');
                            $confirmedOnce = true;
                        }
                        [$code, $result] = $invoke('apply', $applyOptions + ['--confirmed' => true]);
                        if ($code !== 0 || ($result['complete'] ?? false) !== true) {
                            $failed[] = 'configured staged apply ' . $resource . ': ' . ($result['error'] ?? 'incomplete');
                            throw new RuntimeException('configured_stage_apply_failed');
                        }
                        $stagedCreated += $result['created'];
                        [$code, $repeat] = $invoke('apply', $applyOptions + ['--confirmed' => true]);
                        $replayOk = $replayOk && $code === 0 && $repeat['created'] === 0 && $repeat['complete'] === true;
                    }
                    if ($page['nextAfter'] !== null && $page['nextAfter'] <= $after) {
                        throw new RuntimeException('configured_stage_cursor_failed');
                    }
                    $after = $page['nextAfter'];
                } while ($after !== null);
            }
            $check('configured source reaches native pages and every plan can be replayed without duplicate writes',
                $stagedCreated === $created && $stagedCreated >= 5 && $replayOk
                && $reviewed['contacts'] === ['verified' => 2, 'mapped' => 1, 'withheld' => 1]
                && $reviewed['bills'] === ['verified' => 5, 'mapped' => 1, 'withheld' => 4]);
            if (($reviewed['bills']['mapped'] ?? null) !== 1) {
                fwrite(STDOUT, 'SYNTHETIC_STAGED_REVIEW ' . json_encode($reviewed, JSON_THROW_ON_ERROR) . PHP_EOL);
            }
            [$status, $docs] = $core('GET', $stageBase . '/invoices?kind=bill', null, $admin);
            $bills = $docs['invoices'] ?? [];
            $bill = $bills[0] ?? [];
            [$detailCode, $detail] = $core('GET', $stageBase . '/invoices/' . (int)($bill['id'] ?? 0), null, $admin);
            $check('actual MySQL staged bill preserves independently expected total, historical paid and remaining amount',
                $status === 200 && count($bills) === 1 && ($bill['number'] ?? null) === 'NB 30'
                && $detailCode === 200 && ($detail['sourceEvidence']['number'] ?? null) === ' Nb 30 '
                && (int)($detail['invoice']['total_minor'] ?? -1) === 2350
                && (int)($detail['invoice']['subtotal_minor'] ?? -1) === 2500
                && (int)($detail['invoice']['withheld_minor'] ?? -1) === 150
                && (int)($detail['invoice']['historical_paid_minor'] ?? -1) === 1250
                && (int)($detail['invoice']['remaining_minor'] ?? -1) === 1100);
            $recordedLine = array_values(array_filter($detail['lines'] ?? [],
                static fn(array $row): bool => ($row['description'] ?? null) === 'Native line 1'))[0] ?? [];
            $check('staged MySQL import stores historical withholding values without applying the current rates',
                (int)($recordedLine['withheld_minor'] ?? -1) === 150
                && (int)($recordedLine['total_minor'] ?? -1) === 850
                && array_column($recordedLine['tax_snapshot']['recordedWithholdings'] ?? [], 'amount_minor') === [99, 51]);
            $storedAdjustment = array_values(array_filter($detail['lines'] ?? [],
                static fn(array $row): bool => ($row['description'] ?? null) === 'Native historical adjustment'))[0] ?? [];
            $check('native staged application stores the signed historical line and its separate reconciliation marker',
                ($storedAdjustment['quantity'] ?? null) === -1
                && (int)($storedAdjustment['unit_price_minor'] ?? -1) === 500
                && (int)($storedAdjustment['base_minor'] ?? 0) === -500
                && (int)($storedAdjustment['total_minor'] ?? 0) === -500
                && ($storedAdjustment['tax_snapshot']['contractVersion'] ?? null) === 'librefinance.historical-adjustment.v1');
            [$status, $snap] = $core('GET', $stageBase . '/source-accounts?sourceCompanyId=' . rawurlencode($sourceWs)
                . '&sourceSystem=akaunting', null, $admin);
            $check('actual MySQL staged account snapshot preserves exact balance without posting it',
                $status === 200 && count($snap['accounts'] ?? []) === 1
                && ($snap['accounts'][0]['openingBalanceMinor'] ?? null) === 10050
                && ($snap['accounts'][0]['sourceCurrentBalanceMinor'] ?? null) === 11725
                && ($snap['accounts'][0]['ledgerBalanceMinor'] ?? null) === 0);
            [$status, $journal] = $core('GET', $stageBase . '/journals', null, $admin);
            $check('configured staged commercial import creates no journals and does not alter source data',
                $status === 200 && ($journal['journals'] ?? null) === [] && $fingerprint() === $sourceBeforeStage);
            // A fresh core-owned audit command reads the original soft-deleted
            // documents, lines and movements. It requires no source credential.
            $history = static function (string $resource) use ($adminUser, $stageSpaceId, $run): array {
                $args = [PHP_BINARY, dirname(__DIR__, 4) . '/occ', 'librefinance:migration:history', 'read',
                    $adminUser, (string)$stageSpaceId, '--capture=' . $run['id'], '--resource=' . $resource,
                    '--limit=100', '--no-interaction', '--no-ansi'];
                $process = new \Symfony\Component\Process\Process($args, null, [
                    'LF_AKAUNTING_SOURCE_ROOT_PASSWORD' => false, 'LF_AKAUNTING_SOURCE_READER_PASSWORD' => false,
                    'LF_TEST_ADMIN_PASSWORD' => false, 'LF_TEST_USER_PASS' => false]);
                $process->setTimeout(90);
                if ($process->run() !== 0) throw new RuntimeException('core_history_read_failed');
                $page = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
                if ($page['nextAfter'] !== null || $page['applyAuthorized'] !== false) {
                    throw new RuntimeException('invalid_core_history_page');
                }
                return array_column($page['records'], 'record');
            };
            $deletedDoc = array_column($history('bills'), null, 'id')['34'] ?? [];
            $deletedLine = array_column($history('bill_lines'), null, 'id')['34'] ?? [];
            $deletedMovement = array_column($history('settlements'), null, 'id')['33'] ?? [];
            $check('retained MySQL history preserves the deleted bill, line and movement without reactivation',
                ($deletedDoc['state'] ?? null) === 'deleted'
                && ($deletedDoc['fields']['observed']['amount'] ?? null) === '7.0000'
                && ($deletedDoc['fields']['observed']['deleted_at'] ?? null) === '2026-04-01 08:30:00'
                && ($deletedLine['state'] ?? null) === 'deleted'
                && ($deletedLine['fields']['observed']['document_id'] ?? null) === '34'
                && ($deletedMovement['state'] ?? null) === 'deleted'
                && ($deletedMovement['fields']['observed']['document_id'] ?? null) === '34'
                && ($deletedMovement['fields']['observed']['amount'] ?? null) === '7.0000'
                && count($bills) === 1 && ($journal['journals'] ?? null) === []);
            [$code, $discard] = $invoke('discard', $cap + ['--confirmed' => true]);
            $check('configured migration cannot discard retained original evidence',
                $code !== 0 && ($discard['error'] ?? null) === 'capture_retained');
            $stagedExecuted = true;
        } finally {
            if (($run['state'] ?? null) !== 'retained') {
                // Only unfinished synthetic captures may be removed.
                for ($step = 0; $step <= $run['rowCount'] + 10; ++$step) {
                    [$code, $discard] = $invoke('discard', $cap + ['--confirmed' => true]);
                    if ($code !== 0) throw new RuntimeException('configured_stage_cleanup_failed');
                    if (($discard['state'] ?? null) === 'discarded') break;
                }
            }
            // The disposable destination database owns retained test history.
        }
    } finally {
        foreach (['document_item_taxes' => '30,31', 'taxes' => '30,31',
            'transactions' => '30,31,32,33', 'accounts' => '30', 'items' => '30,31', 'document_totals' => '30,31,32,33,34,35,36,37', 'document_items' => '30,31,32,33,34',
            'documents' => '30,31,34'] as $table => $ids) {
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . $table . '` WHERE `id` IN (' . $ids . ') AND `company_id`=1');
        }
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'contacts` WHERE `id`=10 AND `company_id`=1');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'categories` WHERE `id`=10');
    }
    $check('source unchanged by the native mapping workflow', $fingerprint() === $beforeHttp);
    $nativeExecuted = count($failed) === $failedBeforeNative;

    // ---- Derived movements and transfer legs: producer -> core retained capture -> apply -> exact replay ----------
    // Small synthetic company-1 additions (ids 801+) seeded after the earlier native fixtures are gone and removed
    // again. The producer expectations are hard-coded from the seed, not read back from the code under test.
    $failedBeforeProjection = count($failed);
    $projectionExecuted = false;
    $beforeProjection = $fingerprint();
    $projRun = [];
    $projSpaceId = 0;
    $projInvoke = static function (int $space, string $action, array $options = []) use ($adminUser): array {
        $args = [PHP_BINARY, dirname(__DIR__, 4) . '/occ', 'librefinance:akaunting:stage',
            $action, $adminUser, (string)$space, '--no-interaction', '--no-ansi'];
        foreach ($options as $key => $value) {
            $args[] = $value === true ? $key : $key . '=' . $value;
        }
        $process = new \Symfony\Component\Process\Process($args, null, [
            'LF_AKAUNTING_SOURCE_ROOT_PASSWORD' => false, 'LF_AKAUNTING_SOURCE_READER_PASSWORD' => false,
            'LF_TEST_ADMIN_PASSWORD' => false, 'LF_TEST_USER_PASS' => false]);
        $process->setTimeout(90);
        $code = $process->run();
        return [$code, json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR), $process->getOutput()];
    };
    $projHistory = static function (int $space, string $capture, string $resource) use ($adminUser): array {
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, dirname(__DIR__, 4) . '/occ',
            'librefinance:migration:history', 'read', $adminUser, (string)$space, '--capture=' . $capture,
            '--resource=' . $resource, '--limit=100', '--no-interaction', '--no-ansi'], null, [
            'LF_AKAUNTING_SOURCE_ROOT_PASSWORD' => false, 'LF_AKAUNTING_SOURCE_READER_PASSWORD' => false,
            'LF_TEST_ADMIN_PASSWORD' => false, 'LF_TEST_USER_PASS' => false]);
        $process->setTimeout(90);
        if ($process->run() !== 0) throw new RuntimeException('core_history_read_failed');
        $page = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        if ($page['nextAfter'] !== null || $page['applyAuthorized'] !== false) {
            throw new RuntimeException('invalid_core_history_page');
        }
        return array_column(array_column($page['records'], 'record'), null, 'id');
    };
    try {
        $projectionStamp = ['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'];
        foreach ([['801', 'bank', 'Synthetic Projection Bank', '50.00'], ['802', 'cash', 'Synthetic Projection Till', '0'],
            ['803', 'bank', 'Synthetic Partial Bank', '1.00'], ['804', 'cash', 'Synthetic Partial Till', '0']]
            as [$accountId, $kind, $name, $opening]) {
            $seed('accounts', ['id' => $accountId, 'company_id' => '1', 'type' => $kind, 'name' => $name,
                'currency_code' => 'BRL', 'opening_balance' => $opening, 'enabled' => '1'] + $projectionStamp);
        }
        $projectionTx = static fn(string $id, string $type, string $account, string $amount, ?string $text): array => [
            'id' => $id, 'company_id' => '1', 'type' => $type, 'number' => 'PRJ-' . $id,
            'paid_at' => '2026-03-02 00:00:00', 'amount' => $amount, 'currency_code' => 'BRL', 'currency_rate' => '1',
            'account_id' => $account, 'description' => $text, 'parent_id' => '0', 'reconciled' => '0'] + $projectionStamp;
        foreach ([
            // 801: ordinary movement. 802/803: one complete unique transfer of 10.00 (803 has no source description).
            ['801', 'income', '801', '20.00', 'Synthetic ordinary receipt'],
            ['802', 'expense-transfer', '801', '10.00', 'Synthetic transfer out'],
            ['803', 'income-transfer', '802', '10.00', null],
            // 804/805: amounts disagree (partial). 806/807 and 808/807: leg 807 is claimed twice (ambiguous).
            ['804', 'expense-transfer', '803', '5.00', 'Synthetic partial out'],
            ['805', 'income-transfer', '804', '5.01', 'Synthetic partial in'],
            ['806', 'expense-transfer', '803', '3.00', 'Synthetic ambiguous out one'],
            ['807', 'income-transfer', '804', '3.00', 'Synthetic ambiguous in'],
            ['808', 'expense-transfer', '803', '3.00', 'Synthetic ambiguous out two'],
        ] as [$txId, $txType, $txAccount, $txAmount, $txText]) {
            $seed('transactions', $projectionTx($txId, $txType, $txAccount, $txAmount, $txText));
        }
        foreach ([['801', '802', '803'], ['802', '804', '805'], ['803', '806', '807'], ['804', '808', '807']]
            as [$trId, $trOut, $trIn]) {
            $seed('transfers', ['id' => $trId, 'company_id' => '1', 'expense_transaction_id' => $trOut,
                'income_transaction_id' => $trIn] + $projectionStamp);
        }
        $projFingerprint = $fingerprint();
        $produced = $legStream();
        $legs = $produced['transfer_legs'] ?? [];
        $movements = $produced['movements'] ?? [];
        $check('producer projects exactly the complete unique transfer as two legs, and nothing for partial or ambiguous ones',
            isset($legs['802'], $legs['803'])
            && array_intersect(array_keys($legs), ['801', '804', '805', '806', '807', '808']) === []
            && ($legs['802']['fields']['layout'] ?? null) === 'librefinance.neutral.transfer_leg.v1'
            && ($legs['802']['fields']['origin_id'] ?? null) === $legs['802']['id']
            && ($legs['803']['fields']['origin_id'] ?? null) === $legs['803']['id']
            && ($legs['802']['fields']['direction'] ?? null) === 'out' && ($legs['803']['fields']['direction'] ?? null) === 'in'
            && ($legs['802']['fields']['date'] ?? null) === '2026-03-02'
            && ($legs['802']['fields']['description'] ?? null) === 'Synthetic transfer out'
            && ($legs['803']['fields']['description'] ?? null) === 'Transfer AKA-TR-801'
            && ($legs['803']['fields']['evidence']['description_source'] ?? null) === 'derived_from_transfer_id'
            && ($legs['802']['money'][0]['minor'] ?? null) === '1000' && ($legs['803']['money'][0]['minor'] ?? null) === '1000'
            && ($legs['802']['references'][1]['resource'] ?? null) === 'transfer_legs'
            && ($legs['802']['references'][1]['id'] ?? null) === '803'
            && ($legs['803']['references'][1]['id'] ?? null) === '802'
            && ($legs['802']['references'][0]['id'] ?? null) === '801' && ($legs['803']['references'][0]['id'] ?? null) === '802');
        $check('the ordinary movement is separate: no transfer leg is also an ordinary movement',
            isset($movements['801']) && ($movements['801']['fields']['origin_id'] ?? null) === $movements['801']['id']
            && ($movements['801']['fields']['direction'] ?? null) === 'in'
            && array_intersect(array_keys($movements), ['802', '803', '804', '805', '806', '807', '808']) === []
            && count(array_intersect_key($movements, $legs)) === 0);
        [$status, $projSpace] = $core('POST', '/spaces', ['name' => 'Synthetic projection import',
            'kind' => 'organization', 'currency' => 'BRL'], $admin);
        if ($status !== 201 || !isset($projSpace['id'])) throw new RuntimeException('synthetic_projection_destination_failed');
        $projSpaceId = (int)$projSpace['id'];
        $projBase = '/spaces/' . $projSpaceId;
        [$code, $reply, $raw] = $projInvoke($projSpaceId, 'capture', ['--company' => '1', '--revision' => $nativeRevision]);
        $projRun = $reply['captures'][1] ?? [];
        if ($code !== 0 || ($projRun['state'] ?? null) !== 'verifying' || !isset($projRun['id'])) {
            $failed[] = 'projection capture failed: ' . ($reply['error'] ?? 'invalid_state');
            throw new RuntimeException('projection_capture_failed');
        }
        $projCap = ['--capture' => $projRun['id']];
        $rawTransactions = (int)$root->query('SELECT COUNT(*) FROM `' . FIXTURE_PREFIX . 'transactions` WHERE `company_id`=1')->fetchColumn();
        $derivedResources = ['movements', 'transfer_legs', 'historical_payments'];
        // Additive historical document payments of any pre-existing synthetic paid document, distinct from settlements.
        $projHistorical = (int)($projRun['counts']['historical_payments'] ?? 0);
        $stagedRaw = array_sum(array_diff_key($projRun['counts'] ?? [], array_flip($derivedResources)));
        $check('staged counts keep raw source rows and derived rows distinct and reconcile to the row total',
            !$leaks($raw) && ($projRun['counts']['settlements'] ?? null) === $rawTransactions
            && ($projRun['counts']['transfer_legs'] ?? null) === count($legs)
            && ($projRun['counts']['movements'] ?? null) === count($movements)
            && $projRun['rowCount'] === $stagedRaw + count($legs) + count($movements) + $projHistorical
            && $reply['applyAuthorized'] === false);
        for ($step = 0; $projRun['state'] === 'verifying'; ++$step) {
            [$code, $next] = $projInvoke($projSpaceId, 'verify', $projCap);
            if ($code !== 0 || $step > $projRun['rowCount'] || ($next['verifiedThrough'] ?? -1) <= $projRun['verifiedThrough']) {
                throw new RuntimeException('projection_verification_failed');
            }
            $projRun = $next;
        }
        [$code, $projEvidence] = $projInvoke($projSpaceId, 'evidence', $projCap);
        $check('projection capture verifies across pages (including reciprocal leg references) and seals',
            $projRun['state'] === 'sealed' && $code === 0 && $projEvidence['applyAuthorized'] === false);
        [$code, $reply] = $projInvoke($projSpaceId, 'bind', $projCap + ['--evidence' => $projEvidence['evidenceDigest'], '--confirmed' => true]);
        if ($code !== 0) throw new RuntimeException('projection_binding_failed');
        [$code, $retained] = $projInvoke($projSpaceId, 'retain', $projCap + ['--chain' => $projRun['chainSha256'], '--confirmed' => true]);
        if ($code !== 0 || ($retained['state'] ?? null) !== 'retained') throw new RuntimeException('projection_retention_failed');
        $projRun = $retained;
        $retainedLegs = $projHistory($projSpaceId, $projRun['id'], 'transfer_legs');
        $retainedMovements = $projHistory($projSpaceId, $projRun['id'], 'movements');
        $check('retained capture holds both legs with their reciprocal references and the movement, unchanged from the producer',
            array_keys($retainedLegs) === array_keys($legs) && array_keys($retainedMovements) === array_keys($movements)
            && ($retainedLegs['802']['fields']['direction'] ?? null) === 'out'
            && ($retainedLegs['803']['fields']['direction'] ?? null) === 'in'
            && ($retainedLegs['802']['references'][1]['id'] ?? null) === '803'
            && ($retainedLegs['803']['references'][1]['id'] ?? null) === '802'
            && ($retainedLegs['802']['money'][0]['minor'] ?? null) === '1000');
        $projCreated = [];
        $projReplayOk = true;
        $projReviewed = [];
        foreach (['accounts', 'movements', 'transfer_legs'] as $resource) {
            $after = 0;
            $projReviewed[$resource] = ['verified' => 0, 'mapped' => 0, 'withheld' => 0];
            $projCreated[$resource] = 0;
            do {
                if ($resource === 'accounts') {
                    $pageOptions = $projCap + ['--resource' => $resource, '--after' => (string)$after];
                    [$code, $page] = $projInvoke($projSpaceId, 'review', $pageOptions);
                    if ($code !== 0) {
                        $failed[] = 'projection review ' . $resource . ': ' . ($page['error'] ?? 'unknown');
                        throw new RuntimeException('projection_review_failed');
                    }
                    foreach (array_keys($projReviewed[$resource]) as $key) $projReviewed[$resource][$key] += $page[$key];
                    foreach ($page['diagnostics'] ?? [] as $d) {
                        if (isset($d['detail'])) fwrite(STDOUT, 'PROJECTION_DIAGNOSTIC ' . $resource . ' ' . $d['detail'] . PHP_EOL);
                    }
                    if ($page['mapped'] > 0) {
                        $mapOptions = $pageOptions + ['--mapping' => $page['mappingHash']];
                        [$code, $plan] = $projInvoke($projSpaceId, 'plan', $mapOptions);
                        if ($code !== 0 || ($plan['plan']['ready'] ?? false) !== true) {
                            $failed[] = 'projection plan blocked for ' . $resource;
                            throw new RuntimeException('projection_plan_failed');
                        }
                        $applyOptions = $mapOptions + ['--plan' => $plan['plan']['planHash'], '--confirmed' => true];
                        [$code, $result] = $projInvoke($projSpaceId, 'apply', $applyOptions);
                        if ($code !== 0 || ($result['complete'] ?? false) !== true) {
                            $failed[] = 'projection apply ' . $resource . ': ' . ($result['error'] ?? 'incomplete');
                            throw new RuntimeException('projection_apply_failed');
                        }
                        $projCreated[$resource] += $result['created'];
                        [$code, $repeat] = $projInvoke($projSpaceId, 'apply', $applyOptions);
                        $projReplayOk = $projReplayOk && $code === 0 && $repeat['created'] === 0 && $repeat['complete'] === true;
                    }
                } else {
                    $fxBase = $projBase . '/staged-captures/' . rawurlencode($projRun['id']);
                    $query = ['resource' => $resource, 'after' => $after];
                    [$status, $page] = $core('GET', $fxBase . '/effects-review?' . http_build_query($query), null, $admin);
                    if ($status !== 200) {
                        $failed[] = 'projection effects review ' . $resource . ': ' . ($page['error'] ?? 'unknown');
                        throw new RuntimeException('projection_effects_review_failed');
                    }
                    foreach (array_keys($projReviewed[$resource]) as $key) $projReviewed[$resource][$key] += $page[$key];
                    foreach ($page['diagnostics'] ?? [] as $d) {
                        if (isset($d['detail'])) fwrite(STDOUT, 'PROJECTION_DIAGNOSTIC ' . $resource . ' ' . $d['detail'] . PHP_EOL);
                    }
                    if ($page['mapped'] > 0) {
                        $input = $query + ['mappingHash' => $page['mappingHash']];
                        [$status, $plan] = $core('POST', $fxBase . '/effects-plan', $input, $admin);
                        if ($status !== 200 || ($plan['plan']['ready'] ?? false) !== true) {
                            $failed[] = 'projection effects plan ' . $resource . ': ' . ($plan['error'] ?? 'not_ready');
                            throw new RuntimeException('projection_effects_plan_failed');
                        }
                        $confirmed = $input + ['effectsHash' => $plan['plan']['effectsHash'], 'confirmed' => true];
                        [$status, $result] = $core('POST', $fxBase . '/effects-apply', $confirmed, $admin);
                        $kind = $resource === 'movements' ? 'movements' : 'transfers';
                        if ($status !== 200 || ($result['complete'] ?? false) !== true) {
                            $failed[] = 'projection effects apply ' . $resource . ': ' . ($result['error'] ?? 'incomplete');
                            throw new RuntimeException('projection_effects_apply_failed');
                        }
                        $projCreated[$resource] += $result['result'][$kind]['created'];
                        [$status, $repeat] = $core('POST', $fxBase . '/effects-apply', $confirmed, $admin);
                        $projReplayOk = $projReplayOk && $status === 200 && $repeat['result'][$kind]['created'] === 0
                            && $repeat['complete'] === true;
                    }
                }
                if ($page['nextAfter'] !== null && $page['nextAfter'] <= $after) throw new RuntimeException('projection_cursor_failed');
                $after = $page['nextAfter'];
            } while ($after !== null);
        }
        $check('every projected movement and both transfer legs reach the native plan; exact replay writes nothing more; synthetic counters='
            . json_encode(['replayOk' => $projReplayOk, 'reviewed' => $projReviewed,
                'created' => $projCreated, 'expectedMovements' => count($movements), 'expectedLegs' => count($legs)], JSON_THROW_ON_ERROR),
            $projReplayOk
            && $projReviewed['movements']['mapped'] === count($movements) && $projReviewed['movements']['withheld'] === 0
            && $projReviewed['transfer_legs'] === ['verified' => count($legs), 'mapped' => count($legs), 'withheld' => 0]
            && $projCreated['movements'] === count($movements) && $projCreated['transfer_legs'] * 2 === count($legs));
        [$status, $projSnapshots] = $core('GET', $projBase . '/source-accounts?sourceCompanyId=' . rawurlencode($sourceWs)
            . '&sourceSystem=akaunting', null, $admin);
        $projAccounts = array_column($projSnapshots['accounts'] ?? [], null, 'sourceId');
        $check('qualified accounts map once with each verified transfer leg counted once; partial and ambiguous accounts stay withheld',
            $status === 200 && ($projAccounts['801']['openingBalanceMinor'] ?? null) === 5000
            && ($projAccounts['801']['sourceCurrentBalanceMinor'] ?? null) === 6000
            && ($projAccounts['802']['openingBalanceMinor'] ?? null) === 0
            && ($projAccounts['802']['sourceCurrentBalanceMinor'] ?? null) === 1000
            && ($projAccounts['801']['ledgerBalanceMinor'] ?? null) === 0 && ($projAccounts['802']['ledgerBalanceMinor'] ?? null) === 0
            && !isset($projAccounts['803']) && !isset($projAccounts['804']));
        [$status, $projJournals] = $core('GET', $projBase . '/journals', null, $admin);
        $check('projection application creates no duplicate movement through any ledger entry and leaves the source unchanged',
            $status === 200 && ($projJournals['journals'] ?? null) === [] && $fingerprint() === $projFingerprint);
        $projectionExecuted = count($failed) === $failedBeforeProjection;
    } finally {
        if (($projRun['state'] ?? null) !== 'retained' && isset($projRun['id'], $projSpaceId) && $projSpaceId > 0) {
            for ($step = 0; $step <= ($projRun['rowCount'] ?? 0) + 10; ++$step) {
                [$code, $discard] = $projInvoke($projSpaceId, 'discard', ['--capture' => $projRun['id'], '--confirmed' => true]);
                if ($code !== 0 || ($discard['state'] ?? null) === 'discarded') break;
            }
        }
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transfers` WHERE `id` BETWEEN 801 AND 804');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transactions` WHERE `id` BETWEEN 801 AND 808');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'accounts` WHERE `id` BETWEEN 801 AND 804');
    }
    $check('source restored after the projection fixture', $fingerprint() === $beforeProjection);

    // ---- Historical party projection: archived vendor + payee purchases, producer -> core capture/map/apply/replay ----
    // Synthetic company-1 rows (ids 901-905, category 90) seeded and removed again. Expectations are hard-coded from the seed.
    $failedBeforeParty = count($failed);
    $partyExecuted = false;
    $paymentProjectionExecuted = false;
    $beforeParty = $fingerprint();
    $partyRun = [];
    $partySpaceId = 0;
    try {
        $seed('categories', ['id' => '90', 'company_id' => '1', 'code' => 'PARTY-90', 'name' => 'Synthetic party expense',
            'type' => 'expense', 'color' => '#000000', 'enabled' => '1'] + $projectionStamp);
        $seed('categories', ['id' => '91', 'company_id' => '1', 'code' => 'PARTY-91', 'name' => 'Synthetic party income',
            'type' => 'income', 'color' => '#000000', 'enabled' => '1'] + $projectionStamp);
        // Same-company BRL bank account 901 pays every proven group; 902 is a USD account (incompatible with BRL documents).
        foreach ([['901', 'Synthetic Party Bank', 'BRL', '1000.00'], ['902', 'Synthetic Party USD Bank', 'USD', '0']]
            as [$aId, $aName, $aCurrency, $aOpening]) {
            $seed('accounts', ['id' => $aId, 'company_id' => '1', 'type' => 'bank', 'name' => $aName,
                'currency_code' => $aCurrency, 'opening_balance' => $aOpening, 'enabled' => '1'] + $projectionStamp);
        }
        // 901 archived vendor; 902 active employee (payee); 904 unknown role; 905 deleted vendor; 906 real customer.
        foreach ([['901', 'vendor', 'Archived Synthetic Vendor', '0', null], ['902', 'employee', 'Synthetic Payee Employee', '1', null],
            ['904', 'supplier', 'Unknown Role Contact', '1', null],
            ['905', 'vendor', 'Deleted Synthetic Vendor', '1', '2026-02-01 00:00:00'],
            ['906', 'customer', 'Synthetic Real Customer', '1', null]] as [$cId, $cType, $cName, $cEnabled, $cDeleted]) {
            $seed('contacts', ['id' => $cId, 'company_id' => '1', 'type' => $cType, 'name' => $cName, 'currency_code' => 'BRL',
                'enabled' => $cEnabled, 'deleted_at' => $cDeleted] + $projectionStamp);
        }
        // [document id, type, number, contact id, amount, category]; 903 is a SALE to the payee and must be denied;
        // 906 is a sale to a real customer.
        foreach ([['901', 'bill', 'PB-901', '901', '10.00', '90'], ['902', 'bill', 'PB-902', '902', '25.50', '90'],
            ['903', 'invoice', 'PI-903', '902', '7.00', '90'], ['904', 'bill', 'PB-904', '904', '3.00', '90'],
            ['905', 'bill', 'PB-905', '905', '4.00', '90'], ['906', 'invoice', 'PI-906', '906', '9.00', '91']]
            as [$dId, $dType, $dNumber, $dContact, $dAmount, $dCategory]) {
            $seed('documents', ['id' => $dId, 'company_id' => '1', 'type' => $dType, 'document_number' => $dNumber,
                'status' => 'partial', 'issued_at' => '2026-03-01 00:00:00', 'due_at' => '2026-03-31 00:00:00',
                'amount' => $dAmount, 'currency_code' => 'BRL', 'currency_rate' => '1', 'contact_id' => $dContact,
                'category_id' => $dCategory, 'parent_id' => '0'] + $projectionStamp);
            $seed('document_items', ['id' => $dId, 'company_id' => '1', 'type' => $dType, 'document_id' => $dId,
                'name' => 'Party line ' . $dId, 'quantity' => '1.0000', 'price' => $dAmount, 'total' => $dAmount, 'tax' => '0',
                'discount_type' => 'normal', 'discount_rate' => '0'] + $projectionStamp);
            foreach ([['1', 'sub_total'], ['2', 'total']] as [$tSuffix, $tCode]) {
                $seed('document_totals', ['id' => $dId . $tSuffix, 'company_id' => '1', 'type' => $dType, 'document_id' => $dId,
                    'code' => $tCode, 'name' => 'Synthetic ' . $tCode, 'amount' => $dAmount, 'sort_order' => '1'] + $projectionStamp);
            }
        }
        // Proven payment groups on same-company BRL bank account 901: two purchases (400/550 minor) and one sale (300).
        foreach ([['901', 'expense', '4.00', '2026-03-05', '90'], ['902', 'expense', '5.50', '2026-03-06', '90'],
            ['906', 'income', '3.00', '2026-03-07', '91']] as [$pId, $pType, $pAmount, $pDate, $pCategory]) {
            $seed('transactions', ['id' => $pId, 'company_id' => '1', 'type' => $pType, 'number' => 'PT-' . $pId,
                'paid_at' => $pDate . ' 00:00:00', 'amount' => $pAmount, 'currency_code' => 'BRL', 'currency_rate' => '1',
                'account_id' => '901', 'document_id' => $pId, 'category_id' => $pCategory,
                'payment_method' => 'offline-payments.cash.1', 'parent_id' => '0', 'reconciled' => '0'] + $projectionStamp);
        }
        $partyFingerprint = $fingerprint();
        $party = $legStream();
        $partyContacts = $party['contacts'] ?? [];
        $partyBills = $party['bills'] ?? [];
        $partyInvoices = $party['invoices'] ?? [];
        $supplierOf = static function (array $doc, string $contact): bool {
            foreach ($doc['references'] ?? [] as $ref) {
                if (($ref['resource'] ?? null) === 'contacts' && ($ref['id'] ?? null) === $contact
                    && ($ref['role'] ?? null) === 'supplier') {
                    return true;
                }
            }
            return false;
        };
        $partyMoney = static fn(array $doc): array => array_column($doc['money'] ?? [], 'minor', 'role');
        $partyPayments = $party['historical_payments'] ?? [];
        $check('producer emits exactly the three proven historical payments with exact origin, direction, date, amount and references',
            array_map('strval', array_keys($partyPayments)) === ['901', '902', '906']
            && ($partyPayments['901']['fields']['origin_id'] ?? null) === '901' && ($partyPayments['902']['fields']['origin_id'] ?? null) === '902'
            && ($partyPayments['906']['fields']['origin_id'] ?? null) === '906'
            && ($partyPayments['901']['fields']['direction'] ?? null) === 'out' && ($partyPayments['906']['fields']['direction'] ?? null) === 'in'
            && ($partyPayments['902']['money'][0]['minor'] ?? null) === '550' && ($partyPayments['906']['money'][0]['minor'] ?? null) === '300'
            && ($partyPayments['901']['kind'] ?? null) === 'settlement' && ($partyPayments['901']['state'] ?? null) === 'active'
            && ($partyPayments['906']['references'][1]['resource'] ?? null) === 'invoices'
            && ($partyPayments['906']['references'][1]['role'] ?? null) === 'invoice'
            && ($partyPayments['906']['references'][0]['id'] ?? null) === '901'
            && ($partyInvoices['906']['fields']['layout'] ?? null) !== null
            && ($partyMoney($partyInvoices['906'])['paid'] ?? null) === '300' && ($partyMoney($partyInvoices['906'])['total'] ?? null) === '900'
            && ($partyContacts['906']['fields']['contact_kind'] ?? null) === 'customer');
        $check('producer maps the archived vendor and the employee payee as purchase-only contacts with exact source identity',
            ($partyContacts['901']['id'] ?? null) === '901' && ($partyContacts['901']['state'] ?? null) === 'archived'
            && ($partyContacts['901']['fields']['layout'] ?? null) !== null
            && ($partyContacts['901']['fields']['contact_kind'] ?? null) === 'vendor'
            && ($partyContacts['902']['id'] ?? null) === '902' && ($partyContacts['902']['state'] ?? null) === 'active'
            && ($partyContacts['902']['fields']['layout'] ?? null) !== null
            && ($partyContacts['902']['fields']['contact_kind'] ?? null) === 'payee'
            && ($partyContacts['902']['fields']['observed']['type'] ?? null) === 'employee');
        $check('producer withholds the unknown-role and deleted contacts',
            !isset($partyContacts['904']['fields']['layout'])
            && in_array('contact_kind_unsupported', $partyContacts['904']['fields']['qualification']['withheld'] ?? [], true)
            && ($partyContacts['905']['state'] ?? null) === 'deleted' && !isset($partyContacts['905']['fields']['layout']));
        $check('producer qualifies the archived-vendor and payee purchases with exact totals and the supplier reference',
            ($partyBills['901']['fields']['layout'] ?? null) === 'librefinance.neutral.bill.v1' && $supplierOf($partyBills['901'], '901')
            && ($partyMoney($partyBills['901'])['total'] ?? null) === '1000' && ($partyMoney($partyBills['901'])['subtotal'] ?? null) === '1000'
            && ($partyMoney($partyBills['901'])['paid'] ?? null) === '400'
            && ($partyBills['902']['fields']['layout'] ?? null) === 'librefinance.neutral.bill.v1' && $supplierOf($partyBills['902'], '902')
            && ($partyMoney($partyBills['902'])['total'] ?? null) === '2550' && ($partyMoney($partyBills['902'])['subtotal'] ?? null) === '2550'
            && ($partyMoney($partyBills['902'])['paid'] ?? null) === '550');
        $check('producer denies the payee sale and the purchases of an unknown-role or deleted contact',
            !isset($partyInvoices['903']['fields']['layout'])
            && in_array('customer_unproven', $partyInvoices['903']['fields']['qualification']['withheld'] ?? [], true)
            && !isset($partyBills['904']['fields']['layout'])
            && in_array('supplier_unproven', $partyBills['904']['fields']['qualification']['withheld'] ?? [], true)
            && !isset($partyBills['905']['fields']['layout'])
            && in_array('supplier_unproven', $partyBills['905']['fields']['qualification']['withheld'] ?? [], true));

        [$status, $partySpace] = $core('POST', '/spaces', ['name' => 'Synthetic party projection import',
            'kind' => 'organization', 'currency' => 'BRL'], $admin);
        if ($status !== 201 || !isset($partySpace['id'])) throw new RuntimeException('synthetic_party_destination_failed');
        $partySpaceId = (int)$partySpace['id'];
        $partyBase = '/spaces/' . $partySpaceId;
        [$code, $reply, $raw] = $projInvoke($partySpaceId, 'capture', ['--company' => '1', '--revision' => $nativeRevision]);
        $partyRun = $reply['captures'][1] ?? [];
        if ($code !== 0 || ($partyRun['state'] ?? null) !== 'verifying' || !isset($partyRun['id'])) {
            $failed[] = 'party capture failed: ' . ($reply['error'] ?? 'invalid_state');
            throw new RuntimeException('party_capture_failed');
        }
        $partyCap = ['--capture' => $partyRun['id']];
        $partyRawTransactions = (int)$root->query('SELECT COUNT(*) FROM `' . FIXTURE_PREFIX . 'transactions` WHERE `company_id`=1')->fetchColumn();
        $partyStagedRaw = array_sum(array_diff_key($partyRun['counts'] ?? [], array_flip(['movements', 'transfer_legs', 'historical_payments'])));
        $check('party capture counts raw settlements and the three additive historical payments separately',
            ($partyRun['counts']['settlements'] ?? null) === $partyRawTransactions
            && ($partyRun['counts']['historical_payments'] ?? null) === 3 && count($partyPayments) === 3
            && $partyRun['rowCount'] === $partyStagedRaw + 3 + (int)($partyRun['counts']['movements'] ?? 0)
                + (int)($partyRun['counts']['transfer_legs'] ?? 0));
        for ($step = 0; $partyRun['state'] === 'verifying'; ++$step) {
            [$code, $next] = $projInvoke($partySpaceId, 'verify', $partyCap);
            if ($code !== 0 || $step > $partyRun['rowCount'] || ($next['verifiedThrough'] ?? -1) <= $partyRun['verifiedThrough']) {
                throw new RuntimeException('party_verification_failed');
            }
            $partyRun = $next;
        }
        [$code, $partyEvidence] = $projInvoke($partySpaceId, 'evidence', $partyCap);
        $check('party capture verifies and seals without apply authority',
            !$leaks($raw) && $partyRun['state'] === 'sealed' && $code === 0 && $partyEvidence['applyAuthorized'] === false);
        [$code] = $projInvoke($partySpaceId, 'bind', $partyCap + ['--evidence' => $partyEvidence['evidenceDigest'], '--confirmed' => true]);
        if ($code !== 0) throw new RuntimeException('party_binding_failed');
        [$code, $retained] = $projInvoke($partySpaceId, 'retain', $partyCap + ['--chain' => $partyRun['chainSha256'], '--confirmed' => true]);
        if ($code !== 0 || ($retained['state'] ?? null) !== 'retained') throw new RuntimeException('party_retention_failed');
        $partyRun = $retained;
        $retainedContacts = $projHistory($partySpaceId, $partyRun['id'], 'contacts');
        $check('retained capture keeps the archived vendor and the payee unchanged from the producer',
            ($retainedContacts['901']['state'] ?? null) === 'archived' && ($retainedContacts['901']['fields']['contact_kind'] ?? null) === 'vendor'
            && ($retainedContacts['902']['fields']['contact_kind'] ?? null) === 'payee'
            && ($retainedContacts['905']['state'] ?? null) === 'deleted');
        $retainedPayments = $projHistory($partySpaceId, $partyRun['id'], 'historical_payments');
        $retainedRef = static fn(array $rec, string $resource): ?string => array_column(
            array_filter($rec['references'] ?? [], static fn(array $r): bool => ($r['resource'] ?? null) === $resource), 'id')[0] ?? null;
        $check('retained capture holds exactly the three proven historical payments unchanged from the producer: ids, directions, dates, amounts, references',
            array_map('strval', array_keys($retainedPayments)) === ['901', '902', '906']
            && ($retainedPayments['901']['fields']['direction'] ?? null) === 'out' && ($retainedPayments['902']['fields']['direction'] ?? null) === 'out'
            && ($retainedPayments['906']['fields']['direction'] ?? null) === 'in'
            && ($retainedPayments['901']['fields']['date'] ?? null) === '2026-03-05' && ($retainedPayments['902']['fields']['date'] ?? null) === '2026-03-06'
            && ($retainedPayments['906']['fields']['date'] ?? null) === '2026-03-07'
            && array_column(array_map(static fn(array $p): array => $p['money'][0], $retainedPayments), 'minor') === ['400', '550', '300']
            && ($retainedPayments['901']['fields']['layout'] ?? null) === 'librefinance.neutral.historical_payment.v1'
            && $retainedRef($retainedPayments['901'], 'accounts') === '901' && $retainedRef($retainedPayments['901'], 'bills') === '901'
            && $retainedRef($retainedPayments['902'], 'bills') === '902' && $retainedRef($retainedPayments['906'], 'invoices') === '906'
            && $retainedRef($retainedPayments['906'], 'accounts') === '901');

        $partyCreated = [];
        $partyReviewed = [];
        $partyReplayOk = true;
        $historyRecorded = ['bills' => 0, 'invoices' => 0];
        $historyTotals = ['bills' => 0, 'invoices' => 0];
        $historyGroups = ['bills' => 0, 'invoices' => 0];
        $historyReplayOk = true;
        // Historical payments are a retained dependency of each commercial document;
        // StagedImportService::apply records them alongside the confirmed bill/invoice.
        // They are deliberately not an independent review/plan/apply resource.
        foreach (['contacts', 'categories', 'accounts', 'bills', 'invoices'] as $resource) {
            $after = 0;
            $partyReviewed[$resource] = ['verified' => 0, 'mapped' => 0, 'withheld' => 0];
            $partyCreated[$resource] = 0;
            do {
                $pageOptions = $partyCap + ['--resource' => $resource, '--after' => (string)$after];
                [$code, $page] = $projInvoke($partySpaceId, 'review', $pageOptions);
                if ($code !== 0) {
                    $failed[] = 'party review ' . $resource . ': ' . ($page['error'] ?? 'unknown');
                    throw new RuntimeException('party_review_failed');
                }
                foreach (array_keys($partyReviewed[$resource]) as $key) $partyReviewed[$resource][$key] += $page[$key];
                foreach ($page['diagnostics'] ?? [] as $d) {
                    if (isset($d['detail'])) fwrite(STDOUT, 'PARTY_DIAGNOSTIC ' . $resource . ' ' . $d['detail'] . PHP_EOL);
                }
                if ($page['mapped'] > 0) {
                    $mapOptions = $pageOptions + ['--mapping' => $page['mappingHash']];
                    [$code, $plan] = $projInvoke($partySpaceId, 'plan', $mapOptions);
                    if ($code !== 0 || ($plan['plan']['ready'] ?? false) !== true) {
                        $failed[] = 'party plan blocked for ' . $resource;
                        throw new RuntimeException('party_plan_failed');
                    }
                    $applyOptions = $mapOptions + ['--plan' => $plan['plan']['planHash'], '--confirmed' => true];
                    [$code, $result] = $projInvoke($partySpaceId, 'apply', $applyOptions);
                    if ($code !== 0 || ($result['complete'] ?? false) !== true) {
                        $failed[] = 'party apply ' . $resource . ': ' . ($result['error'] ?? 'incomplete');
                        throw new RuntimeException('party_apply_failed');
                    }
                    $partyCreated[$resource] += $result['created'];
                    [$code, $repeat] = $projInvoke($partySpaceId, 'apply', $applyOptions);
                    $partyReplayOk = $partyReplayOk && $code === 0 && $repeat['created'] === 0 && $repeat['complete'] === true;
                    if (isset($result['historicalPayments'])) {
                        $h = $result['historicalPayments'];
                        $rh = $repeat['historicalPayments'] ?? [];
                        $check('confirmed document apply records its historical group exactly once',
                            isset($historyRecorded[$resource]) && ($h['state'] ?? null) === 'recorded'
                            && ($h['recorded'] ?? null) === 1 && ($h['replayed'] ?? null) === false
                            && in_array($h['totalMinor'] ?? null, [400, 550, 300], true));
                        $historyRecorded[$resource] += (int)($h['recorded'] ?? 0);
                        $historyTotals[$resource] += (int)($h['totalMinor'] ?? 0);
                        ++$historyGroups[$resource];
                        $historyReplayOk = $historyReplayOk && ($rh['state'] ?? null) === 'recorded'
                            && ($rh['recorded'] ?? null) === 0 && ($rh['replayed'] ?? null) === true
                            && ($rh['totalMinor'] ?? null) === ($h['totalMinor'] ?? null);
                    } else {
                        $historyReplayOk = $historyReplayOk && !isset($repeat['historicalPayments']);
                    }
                }
                if ($page['nextAfter'] !== null && $page['nextAfter'] <= $after) throw new RuntimeException('party_cursor_failed');
                $after = $page['nextAfter'];
            } while ($after !== null);
        }
        $check('native review maps exactly the archived vendor, the payee and their two purchases; sale, unknown and deleted are withheld; replay writes nothing; counters='
            . json_encode(['replayOk' => $partyReplayOk, 'reviewed' => $partyReviewed, 'created' => $partyCreated], JSON_THROW_ON_ERROR),
            $partyReplayOk
            && $partyReviewed['contacts'] === ['verified' => 6, 'mapped' => 3, 'withheld' => 3]
            && $partyReviewed['bills'] === ['verified' => 6, 'mapped' => 2, 'withheld' => 4]
            && $partyReviewed['invoices'] === ['verified' => 3, 'mapped' => 1, 'withheld' => 2]
            && $partyReviewed['accounts']['mapped'] >= 1 && $partyCreated['accounts'] === $partyReviewed['accounts']['mapped']
            && $partyCreated['contacts'] === 3 && $partyCreated['bills'] === 2 && $partyCreated['invoices'] === 1);
        $check('three retained payment groups are applied with their documents and replayed without additional rows; counters='
            . json_encode(['groups' => $historyGroups, 'recorded' => $historyRecorded, 'totals' => $historyTotals, 'replay' => $historyReplayOk], JSON_THROW_ON_ERROR),
            $historyGroups === ['bills' => 2, 'invoices' => 1]
            && $historyRecorded === ['bills' => 2, 'invoices' => 1]
            && $historyTotals === ['bills' => 950, 'invoices' => 300] && $historyReplayOk);
        [$status, $partyDest] = $core('GET', $partyBase . '/contacts', null, $admin);
        $destContacts = array_column($partyDest['contacts'] ?? [], null, 'name');
        $check('destination holds the archived vendor as inactive and the payee as an active payee, exactly once; denied contacts are absent',
            $status === 200
            && count(array_filter($partyDest['contacts'] ?? [], static fn(array $r): bool => ($r['name'] ?? '') === 'Archived Synthetic Vendor')) === 1
            && count(array_filter($partyDest['contacts'] ?? [], static fn(array $r): bool => ($r['name'] ?? '') === 'Synthetic Payee Employee')) === 1
            && ($destContacts['Archived Synthetic Vendor']['kind'] ?? null) === 'vendor'
            && ($destContacts['Archived Synthetic Vendor']['active'] ?? null) === false
            && ($destContacts['Synthetic Payee Employee']['kind'] ?? null) === 'payee'
            && ($destContacts['Synthetic Payee Employee']['active'] ?? null) === true
            && !isset($destContacts['Unknown Role Contact']) && !isset($destContacts['Deleted Synthetic Vendor']));
        [$status, $partyDocs] = $core('GET', $partyBase . '/invoices?kind=bill', null, $admin);
        $partyBillsByNumber = array_column($partyDocs['invoices'] ?? [], null, 'number');
        $partyDetail = static function (string $number) use ($core, $partyBase, $admin, $partyBillsByNumber): array {
            [$detailStatus, $detail] = $core('GET', $partyBase . '/invoices/' . (int)($partyBillsByNumber[$number]['id'] ?? 0), null, $admin);
            return $detailStatus === 200 ? $detail : [];
        };
        $archivedDetail = $partyDetail('PB-901');
        $payeeDetail = $partyDetail('PB-902');
        $archivedBill = $archivedDetail['invoice'] ?? [];
        $payeeBill = $payeeDetail['invoice'] ?? [];
        $check('destination purchases keep exact totals, historical paid and remaining amounts; no sale, unknown or deleted-party document exists',
            $status === 200 && count($partyDocs['invoices'] ?? []) === 2
            && (int)($archivedBill['total_minor'] ?? -1) === 1000 && (int)($archivedBill['subtotal_minor'] ?? -1) === 1000
            && (int)($archivedBill['historical_paid_minor'] ?? -1) === 400 && (int)($archivedBill['remaining_minor'] ?? -1) === 600
            && (int)($payeeBill['total_minor'] ?? -1) === 2550 && (int)($payeeBill['subtotal_minor'] ?? -1) === 2550
            && (int)($payeeBill['historical_paid_minor'] ?? -1) === 550 && (int)($payeeBill['remaining_minor'] ?? -1) === 2000
            && !isset($partyBillsByNumber['PB-904']) && !isset($partyBillsByNumber['PB-905']) && !isset($partyBillsByNumber['PI-903']));
        [$status, $partySales] = $core('GET', $partyBase . '/invoices?kind=invoice', null, $admin);
        $partySalesByNumber = array_column($partySales['invoices'] ?? [], null, 'number');
        $customerInvoice = [];
        $customerDetail = [];
        if (isset($partySalesByNumber['PI-906']['id'])) {
            [$detailStatus, $customerDetail] = $core('GET', $partyBase . '/invoices/' . (int)$partySalesByNumber['PI-906']['id'], null, $admin);
            $customerInvoice = $detailStatus === 200 ? ($customerDetail['invoice'] ?? []) : [];
        }
        $check('the payee never receives a sale in the destination; the real customer sale keeps its exact total, paid and remaining', $status === 200
            && !str_contains(json_encode($partySales, JSON_THROW_ON_ERROR), 'PI-903')
            && (int)($customerInvoice['total_minor'] ?? -1) === 900 && (int)($customerInvoice['historical_paid_minor'] ?? -1) === 300
            && (int)($customerInvoice['remaining_minor'] ?? -1) === 600);
        [$status, $partyJournals] = $core('GET', $partyBase . '/journals', null, $admin);
        $check('party projection posts no journal entry and leaves the source unchanged',
            $status === 200 && ($partyJournals['journals'] ?? null) === [] && $fingerprint() === $partyFingerprint);
        // GET invoice detail carries a top-level historicalPayments object, not a field of invoice.
        [$accountStatus, $partyAccounts] = $core('GET', $partyBase . '/source-accounts?sourceCompanyId='
            . rawurlencode($sourceWs) . '&sourceSystem=akaunting', null, $admin);
        $mappedAccounts = array_column($partyAccounts['accounts'] ?? [], null, 'sourceId');
        $targetBank = $mappedAccounts['901']['targetAccountId'] ?? null;
        $check('historical payments refer to the proven native BRL account', $accountStatus === 200
            && is_int($targetBank) && $targetBank > 0 && ($mappedAccounts['901']['currency'] ?? null) === 'BRL'
            && !isset($mappedAccounts['902']));
        $details = [$archivedDetail, $payeeDetail, $customerDetail];
        $expected = [
            ['901', '2026-03-05', 'out', 400, 'BRL', 2, $targetBank],
            ['902', '2026-03-06', 'out', 550, 'BRL', 2, $targetBank],
            ['906', '2026-03-07', 'in', 300, 'BRL', 2, $targetBank],
        ];
        $detailPayments = [];
        foreach ($details as $i => $detail) {
            $h = $detail['historicalPayments'] ?? [];
            $rows = array_map(static fn(array $p): array => [$p['sourceId'], $p['bookingDate'],
                $p['direction'], $p['amountMinor'], $p['currency'], $p['scale'], $p['accountId']], $h['payments'] ?? []);
            $detailPayments[] = $h;
            $check('historical payment detail ' . $expected[$i][0] . ' is exact source evidence, not a live payment',
                ($h['source'] ?? null) === 'historical' && ($h['live'] ?? null) === false
                && ($h['totalMinor'] ?? null) === $expected[$i][3] && $rows === [$expected[$i]]
                && ($detail['allocations'] ?? null) === [] && (int)($detail['invoice']['paid_minor'] ?? -1) === 0);
        }
        // Actual apply replay is checked above for every document. Re-reading the payee confirms persisted values.
        [$replayStatus, $replayDetail] = $core('GET', $partyBase . '/invoices/' . (int)($partyBillsByNumber['PB-902']['id'] ?? 0), null, $admin);
        $check('historical payment replay is identical and leaves paid and remaining unchanged',
            $replayStatus === 200 && ($replayDetail['historicalPayments'] ?? null) === $detailPayments[1]
            && (int)($replayDetail['invoice']['historical_paid_minor'] ?? -1) === 550
            && (int)($replayDetail['invoice']['remaining_minor'] ?? -1) === 2000);

        // ---- Unproven groups are withheld, never partial (producer level, same snapshot; seeded after the capture) -------
        $negDocs = [['907', '901'], ['908', '902'], ['909', '901'], ['910', '901']];
        try {
            foreach ($negDocs as [$nId]) {
                $seed('documents', ['id' => $nId, 'company_id' => '1', 'type' => 'bill', 'document_number' => 'PB-' . $nId,
                    'status' => 'partial', 'issued_at' => '2026-03-01 00:00:00', 'due_at' => '2026-03-31 00:00:00',
                    'amount' => '10.00', 'currency_code' => 'BRL', 'currency_rate' => '1', 'contact_id' => '902',
                    'category_id' => '90', 'parent_id' => '0'] + $projectionStamp);
                $seed('document_items', ['id' => $nId, 'company_id' => '1', 'type' => 'bill', 'document_id' => $nId,
                    'name' => 'Party line ' . $nId, 'quantity' => '1.0000', 'price' => '10.00', 'total' => '10.00', 'tax' => '0',
                    'discount_type' => 'normal', 'discount_rate' => '0'] + $projectionStamp);
                foreach ([['1', 'sub_total'], ['2', 'total']] as [$tSuffix, $tCode]) {
                    $seed('document_totals', ['id' => $nId . $tSuffix, 'company_id' => '1', 'type' => 'bill', 'document_id' => $nId,
                        'code' => $tCode, 'name' => 'Synthetic ' . $tCode, 'amount' => '10.00', 'sort_order' => '1'] + $projectionStamp);
                }
            }
            // 907: account does not exist; 908: USD account; 909: split row; 910: claimed by a transfer (income leg 913).
            foreach ([['907', '999', 'expense', ['split_id' => null]], ['908', '902', 'expense', ['split_id' => null]],
                ['909', '901', 'expense', ['split_id' => '1']], ['910', '901', 'expense', ['split_id' => null]],
                ['913', '901', 'income', ['split_id' => null, 'document_id' => null]]]
                as [$nTxId, $nAccount, $nType, $nExtra]) {
                $seed('transactions', $nExtra + ['id' => $nTxId, 'company_id' => '1', 'type' => $nType, 'number' => 'PT-' . $nTxId,
                    'paid_at' => '2026-03-08 00:00:00', 'amount' => '2.00', 'currency_code' => 'BRL', 'currency_rate' => '1',
                    'account_id' => $nAccount, 'document_id' => $nTxId, 'category_id' => '90',
                    'parent_id' => '0', 'reconciled' => '0'] + $projectionStamp);
            }
            $seed('transfers', ['id' => '905', 'company_id' => '1', 'expense_transaction_id' => '910',
                'income_transaction_id' => '913'] + $projectionStamp);
            $negative = $legStream();
            $negPayments = $negative['historical_payments'] ?? [];
            $check('missing or incompatible account, split and transfer-claimed groups emit no historical payment and the proven ones stay exact',
                array_map('strval', array_keys($negPayments)) === ['901', '902', '906']
                && array_intersect(array_map('strval', array_keys($negPayments)), ['907', '908', '909', '910', '913']) === []
                && ($negative['settlements']['907']['id'] ?? null) === '907' && ($negative['settlements']['908']['id'] ?? null) === '908'
                && ($negative['settlements']['909']['id'] ?? null) === '909');
        } finally {
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transfers` WHERE `id`=905');
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transactions` WHERE `id` IN (907,908,909,910,913)');
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'document_totals` WHERE `id` BETWEEN 9071 AND 9102');
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'document_items` WHERE `id` BETWEEN 907 AND 910');
            $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'documents` WHERE `id` BETWEEN 907 AND 910');
        }
        $partyExecuted = count($failed) === $failedBeforeParty;
        // Printed only after the producer, capture, map, apply, detail and replay assertions above ran and passed.
        $paymentProjectionExecuted = $partyExecuted;
    } finally {
        if (($partyRun['state'] ?? null) !== 'retained' && isset($partyRun['id']) && $partySpaceId > 0) {
            for ($step = 0; $step <= ($partyRun['rowCount'] ?? 0) + 10; ++$step) {
                [$code, $discard] = $projInvoke($partySpaceId, 'discard', ['--capture' => $partyRun['id'], '--confirmed' => true]);
                if ($code !== 0 || ($discard['state'] ?? null) === 'discarded') break;
            }
        }
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transfers` WHERE `id`=905');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'transactions` WHERE `id` IN (901,902,906,907,908,909,910,913)');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'document_totals` WHERE `id` BETWEEN 9011 AND 9102');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'document_items` WHERE `id` BETWEEN 901 AND 910');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'documents` WHERE `id` BETWEEN 901 AND 910');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'contacts` WHERE `id` BETWEEN 901 AND 906');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'accounts` WHERE `id` IN (901,902)');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'categories` WHERE `id` IN (90,91)');
    }
    $check('source restored after the historical party fixture', $fingerprint() === $beforeParty);

    // ---- Derived code/SKU: genuinely missing values only, collision-safe, whole/staged parity ---------------------
    $preDerived = $fingerprint();
    $derivedValue = static fn(string $resource, string $label, string $id): string
        => ($resource === 'items' ? 'AKI-' : 'AKC-') . strtoupper(substr(hash('sha256',
            'librefinance-akaunting-derived-v1|' . $resource . '|' . $label . '|' . $id), 0, 32));
    $insertRow = static function (string $table, array $row) use ($root): void {
        $columns = array_keys($row);
        $root->prepare('INSERT INTO `' . FIXTURE_PREFIX . $table . '` (`' . implode('`,`', $columns) . '`) VALUES ('
            . implode(',', array_fill(0, count($columns), '?')) . ')')->execute(array_values($row));
    };
    try {
        foreach ([
            ['70', '1', null, 'Derived null', 'income'], ['71', '1', '', 'Derived empty', 'expense'],
            ['72', '1', 'bad code', 'Derived malformed', 'income'], ['73', '1', 'REAL-70', 'Derived real', 'income'],
            ['74', '1', $derivedValue('categories', 'akaunting-test:1', '75'), 'Derived squatter', 'income'],
            ['75', '1', null, 'Derived collides', 'income'],
            // Another source company holding company 1's derived value for row 70 is not a collision.
            ['76', '2', $derivedValue('categories', 'akaunting-test:1', '70'), 'Foreign squatter', 'income'],
            ['77', '1', "\0source-code", 'Literal NUL', 'income'],
        ] as [$id, $company, $code, $name, $type]) {
            $insertRow('categories', ['id' => $id, 'company_id' => $company, 'code' => $code, 'name' => $name,
                'type' => $type, 'enabled' => '1']);
        }
        foreach ([
            ['70', null, 'Derived item null', 'product'], ['71', '', 'Derived item empty', 'service'],
            ['72', 'bad sku', 'Derived item malformed', 'product'], ['73', 'REAL-ITEM', 'Derived item real', 'product'],
            ['74', $derivedValue('items', 'akaunting-test:1', '75'), 'Derived item squatter', 'product'],
            ['75', null, 'Derived item collides', 'product'],
        ] as [$id, $sku, $name, $type]) {
            $insertRow('items', ['id' => $id, 'company_id' => '1', 'type' => $type, 'name' => $name, 'sku' => $sku,
                'sale_price' => '1.5', 'enabled' => '1']);
        }
        $derivedEvidence = ['company' => 1, 'country' => 'BR', 'region' => '', 'currency' => 'USD', 'precision' => 2,
            'catalogCurrency' => 'EUR', 'catalogPrecision' => 2];
        $derivedConverter = new AkauntingDatabaseBundleConverter();
        $derivedExtraction = $extract($reader, [1]);
        $sourceCats = array_column($derivedExtraction['companies'][1]['categories'], null, 'id');
        $sourceItems = array_column($derivedExtraction['companies'][1]['items'], null, 'id');
        $check('source projection distinguishes SQL NULL, empty text and a literal leading NUL',
            array_key_exists('code', $sourceCats['70']) && $sourceCats['70']['code'] === null
            && $sourceCats['71']['code'] === '' && $sourceItems['71']['sku'] === ''
            && $sourceCats['77']['code'] === DatabaseSchema::LITERAL_MARKER . "\0source-code");
        $derivedWhole = $derivedConverter->convert($derivedExtraction, 'akaunting-test', [$derivedEvidence]);
        $derivedReplay = $derivedConverter->convert($extract($reader, [1]), 'akaunting-test', [$derivedEvidence]);
        $streamed = [];
        $derivedConverter->stream(new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX), [1], 'akaunting-test',
            [$derivedEvidence], static function (): void {},
            static function (int $company, string $resource, array $rows) use (&$streamed): void {
                foreach ($rows as $row) {
                    $streamed[$resource][$row['id']] = json_decode(json_encode($row, JSON_THROW_ON_ERROR), true);
                }
            });
        $pick = static function (array $byId): array {
            $kept = array_filter($byId, static fn($id): bool => (int)$id >= 70, ARRAY_FILTER_USE_KEY);
            ksort($kept, SORT_NUMERIC);
            return $kept;
        };
        $wholeCat = array_column($records($derivedWhole, 'categories', $workspace), null, 'id');
        $wholeItem = array_column($records($derivedWhole, 'items', $workspace), null, 'id');
        $check('derived code: absent values get the stable derived code with provenance, observed absence kept',
            ($wholeCat['70']['fields']['code'] ?? null) === $derivedValue('categories', 'akaunting-test:1', '70')
            && array_key_exists('code', $wholeCat['70']['fields']['observed'] ?? []) && $wholeCat['70']['fields']['observed']['code'] === null
            && ($wholeCat['70']['fields']['evidence']['derived_identity']['source_value'] ?? null) === 'null'
            && ($wholeCat['71']['fields']['code'] ?? null) === $derivedValue('categories', 'akaunting-test:1', '71')
            && ($wholeCat['71']['fields']['observed']['code'] ?? null) === ''
            && ($wholeCat['71']['fields']['evidence']['derived_identity']['source_value'] ?? null) === 'empty');
        $check('derived code: valid native keys stay and incompatible keys get a separate identity without rewriting raw text',
            ($wholeCat['73']['fields']['code'] ?? null) === 'REAL-70' && !isset($wholeCat['73']['fields']['evidence']['derived_identity'])
            && ($wholeCat['72']['fields']['code'] ?? null) === $derivedValue('categories', 'akaunting-test:1', '72')
            && ($wholeCat['72']['fields']['evidence']['derived_identity']['source_value'] ?? null) === 'incompatible_native_key'
            && ($wholeCat['72']['fields']['observed']['code'] ?? null) === 'bad code'
            && ($wholeCat['74']['fields']['code'] ?? null) === $derivedValue('categories', 'akaunting-test:1', '75'));
        $check('derived code: a colliding source code quarantines the missing-code row, another company does not collide',
            !isset($wholeCat['75']['fields']['layout'])
            && ($wholeCat['75']['fields']['qualification']['withheld'] ?? null) === ['derived_code_collision']
            && !str_contains($derivedWhole['manifest'] . implode('', $derivedWhole['chunks']), 'Foreign squatter'));
        $check('derived sku: absent values derive, real/malformed stay, collisions are quarantined',
            ($wholeItem['70']['fields']['sku'] ?? null) === $derivedValue('items', 'akaunting-test:1', '70')
            && ($wholeItem['70']['fields']['evidence']['catalog']['sku'] ?? null) === 'derived_from_source_identity'
            && ($wholeItem['71']['fields']['sku'] ?? null) === $derivedValue('items', 'akaunting-test:1', '71')
            && !isset($wholeItem['72']['fields']['layout']) && ($wholeItem['73']['fields']['sku'] ?? null) === 'REAL-ITEM'
            && ($wholeItem['75']['fields']['qualification']['withheld'] ?? null) === ['derived_sku_collision']);
        $check('derived identity: replay is byte-identical', $derivedWhole['chunks'] === $derivedReplay['chunks']);
        $check('derived identity: streaming equals whole conversion for categories and items',
            $pick($wholeCat) === $pick($streamed['categories'] ?? []) && $pick($wholeItem) === $pick($streamed['items'] ?? [])
            && count($pick($wholeCat)) === 7 && count($pick($wholeItem)) === 6);
        $check('a literal NUL remains exact raw evidence and gets an explicitly incompatible, not absent, native key',
            ($wholeCat['77']['fields']['observed']['code'] ?? null) === "\0source-code"
            && ($wholeCat['77']['fields']['code'] ?? null) === $derivedValue('categories', 'akaunting-test:1', '77')
            && ($wholeCat['77']['fields']['evidence']['derived_identity']['source_value'] ?? null) === 'incompatible_native_key');

        // Derived bill/invoice numbers: the installed documents lookup (relatedNumber) must prove collisions in
        // the real server, with a streamed result byte-equal to the whole conversion.
        $docDerived = static fn(string $kind, string $id): string => 'AKD-' . strtoupper(substr(hash('sha256',
            'librefinance-akaunting-derived-v1|' . $kind . '|akaunting-test:1|' . $id), 0, 32));
        $docStamp = ['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'];
        $docBase = ['company_id' => '1', 'type' => 'bill', 'status' => 'open', 'issued_at' => '2026-03-01 00:00:00',
            'due_at' => '2026-03-31 00:00:00', 'currency_code' => 'USD', 'currency_rate' => '1', 'contact_id' => '1',
            'category_id' => '1', 'parent_id' => '0', 'amount' => '5.00'] + $docStamp;
        // 80: unsupported original, its derived number is squatted by an estimate (padded, lower case) -> collision.
        $insertRow('documents', ['id' => '80', 'document_number' => 'doc@80'] + $docBase);
        $insertRow('documents', ['id' => '81', 'type' => 'estimate',
            'document_number' => ' ' . strtolower($docDerived('bills', '80')) . ' '] + $docBase);
        // 82: unsupported original; another source company holding its derived number is not a collision.
        $insertRow('documents', ['id' => '82', 'type' => 'invoice', 'document_number' => 'inv@82'] + $docBase);
        $insertRow('documents', ['id' => '83', 'company_id' => '2', 'type' => 'invoice',
            'document_number' => $docDerived('invoices', '82')] + $docBase);
        // 84: native-compatible after trimming, but the exact 81-byte original cannot be carried: refused, not dropped.
        $insertRow('documents', ['id' => '84', 'document_number' => ' ' . str_repeat('A', 80)] + $docBase);
        $docExtraction = $extract($reader, [1]);
        $docWhole = $derivedConverter->convert($docExtraction, 'akaunting-test', [$derivedEvidence]);
        $docStreamed = [];
        $derivedConverter->stream(new AkauntingDatabaseExtractor($reader, FIXTURE_PREFIX), [1], 'akaunting-test',
            [$derivedEvidence], static function (): void {},
            static function (int $company, string $resource, array $rows) use (&$docStreamed): void {
                foreach ($rows as $row) {
                    $docStreamed[$resource][$row['id']] = json_decode(json_encode($row, JSON_THROW_ON_ERROR), true);
                }
            });
        $wholeBills = array_column($records($docWhole, 'bills', $workspace), null, 'id');
        $wholeInvoices = array_column($records($docWhole, 'invoices', $workspace), null, 'id');
        $pickDocs = static function (array $byId): array {
            $kept = array_filter($byId, static fn($id): bool => (int)$id >= 80, ARRAY_FILTER_USE_KEY);
            ksort($kept, SORT_NUMERIC);
            return $kept;
        };
        $check('derived number: a native number squatting the derived value withholds the row in the real server',
            in_array('derived_number_collision', $wholeBills['80']['fields']['qualification']['withheld'] ?? [], true)
            && ($wholeBills['80']['fields']['observed']['document_number'] ?? null) === 'doc@80');
        $check('derived number: another company holding the value is not a collision',
            !in_array('derived_number_collision', $wholeInvoices['82']['fields']['qualification']['withheld'] ?? [], true));
        $check('derived number: an unrepresentable >80-byte original is refused with an explicit reason',
            in_array('number_original_unrepresentable', $wholeBills['84']['fields']['qualification']['withheld'] ?? [], true));
        $check('derived number: streaming equals whole conversion for bills and invoices',
            $pickDocs($wholeBills) === $pickDocs($docStreamed['bills'] ?? [])
            && $pickDocs($wholeInvoices) === $pickDocs($docStreamed['invoices'] ?? [])
            && count($pickDocs($wholeBills)) === 2 && count($pickDocs($wholeInvoices)) === 1);
    } finally {
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'documents` WHERE `id` BETWEEN 80 AND 84');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'categories` WHERE `id` BETWEEN 70 AND 77');
        $root->exec('DELETE FROM `' . FIXTURE_PREFIX . 'items` WHERE `id` BETWEEN 70 AND 75');
    }
    $check('source restored after the derived identity fixture', $fingerprint() === $preDerived);
} catch (Throwable $e) {
    // Class and location only: a driver message could carry connection details.
    $failed[] = 'exception ' . get_class($e) . ' at line ' . $e->getLine();
} finally {
    try {
        if ($root instanceof PDO) {
            foreach ($fixture['drop'](FIXTURE_PREFIX) as $sql) {
                $root->exec($sql);
            }
            $root->exec("DROP USER IF EXISTS '" . READER . "'@'%'");
        }
        Server::get(ConnectionSettings::class)->clear();
    } catch (Throwable) {
        $failed[] = 'cleanup';
    }
}

if ($failed !== []) {
    fwrite(STDERR, 'FAILED: ' . implode('; ', $failed) . "\n");
    exit(1);
}
if ($stagedExecuted) {
    echo "LF_AKAUNTING_STAGED_NATIVE_MAPPING_PASS\n";
}
if ($nativeExecuted) {
    // Printed only after the installed review, plan, apply and replay assertions above all passed.
    echo "LF_AKAUNTING_NATIVE_MAPPING_PASS\n";
}
if ($projectionExecuted) {
    // Printed only after the producer-to-core retained capture, apply and exact replay assertions all passed.
    echo "LF_AKAUNTING_TRANSFER_PROJECTION_PASS\n";
}
if ($partyExecuted) {
    // Printed only after the archived-vendor and payee purchase producer, capture, apply and replay assertions all passed.
    echo "LF_AKAUNTING_HISTORICAL_PARTY_PROJECTION_PASS\n";
}
if ($paymentProjectionExecuted) {
    // Printed only after the producer -> capture -> map -> apply -> detail -> replay assertions all passed.
    echo "LF_AKAUNTING_HISTORICAL_PAYMENT_PROJECTION_PASS\n";
}
echo "ALL CHECKS PASSED: $passed\n";
