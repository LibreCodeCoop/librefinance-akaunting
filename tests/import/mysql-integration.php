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
    $check('unsupported tables are reported unavailable, never empty', in_array('taxes', $result['report']['unavailable'], true)
        && !str_contains($result['manifest'], '"resource":"taxes"'));

    $again = $convert($extract($reader, [1]));
    $check('stable origins and repeatable preview', $again['chunks'] === $result['chunks']
        && $again['inspection']['recordIndex'] === $result['inspection']['recordIndex']);
    $other = $convert($extract($reader, [2]));
    $check('company 2 extracts only its own records', count($records($other, 'accounts', 'akaunting-test:2')) === 1
        && $records($other, 'accounts', 'akaunting-test:2')[0]['id'] === '5'
        && !str_contains(implode('', $other['chunks']), 'Synthetic Cash'));
    $check('unknown company is refused', $throws(fn() => $extract($reader, [999]), 'database_company_not_found'));
    $check('source unchanged by extraction', $fingerprint() === $before);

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
        ['POST', '/connection/companies'], ['POST', '/connection/preview'], ['POST', '/connection/export']];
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
echo "ALL CHECKS PASSED: $passed\n";
