<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Service;

use DomainException;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Structured, validated connection parameters for the direct MySQL source and the PDO factory.
 * There is no DSN, SQL, socket, file or URL input: every value is checked field by field and the DSN
 * is assembled here from validated parts only. No framework dependency, so it is unit-testable.
 * Error codes are stable strings; no message ever contains a parameter value or the password.
 */
final class DatabaseConnection {
    public const CONNECT_TIMEOUT = 5;
    public const READ_TIMEOUT = 30;
    public const MAX_COMPANIES = 20;

    /**
     * @param array<string,mixed> $input host, port, database, username, prefix, companies, instanceId
     *     (the password is validated separately by validPassword()).
     * @return array{host:string,port:int,database:string,username:string,prefix:string,companies:list<int>,instanceId:string}
     * @throws InvalidArgumentException `invalid_<field>`
     */
    public static function validate(array $input): array {
        $host = $input['host'] ?? null;
        if (!is_string($host) || strtolower($host) === 'localhost'
            || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/D', $host) !== 1) {
            // `localhost` would make the MySQL driver use a local socket: use an explicit address instead.
            throw new InvalidArgumentException('invalid_host');
        }
        $port = $input['port'] ?? null;
        if (is_string($port) && preg_match('/^[1-9][0-9]{0,4}$/D', $port) === 1) {
            $port = (int)$port;
        }
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException('invalid_port');
        }
        $database = $input['database'] ?? null;
        if (!is_string($database) || preg_match('/^[A-Za-z0-9_$]{1,64}$/D', $database) !== 1) {
            throw new InvalidArgumentException('invalid_database');
        }
        $username = $input['username'] ?? null;
        if (!is_string($username) || preg_match('/^[A-Za-z0-9_.-]{1,32}$/D', $username) !== 1) {
            throw new InvalidArgumentException('invalid_username');
        }
        $prefix = $input['prefix'] ?? '';
        if (!is_string($prefix) || preg_match('/^[A-Za-z0-9_]{0,32}$/D', $prefix) !== 1) {
            throw new InvalidArgumentException('invalid_prefix');
        }
        $instance = $input['instanceId'] ?? null;
        if (!is_string($instance) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/D', $instance) !== 1) {
            throw new InvalidArgumentException('invalid_instance_id');
        }
        $companies = $input['companies'] ?? null;
        if (!is_array($companies) || !array_is_list($companies) || $companies === []
            || count($companies) > self::MAX_COMPANIES) {
            throw new InvalidArgumentException('invalid_companies');
        }
        $ids = [];
        foreach ($companies as $company) {
            if (is_string($company) && preg_match('/^[1-9][0-9]{0,9}$/D', $company) === 1) {
                $company = (int)$company;
            }
            if (!is_int($company) || $company < 1 || $company > 4294967295) {
                // Same range as the INT UNSIGNED `companies.id` that the company listing can show.
                throw new InvalidArgumentException('invalid_companies');
            }
            $ids[$company] = $company;
        }
        $ids = array_values($ids);
        sort($ids);
        $result = ['host' => $host, 'port' => $port, 'database' => $database, 'username' => $username,
            'prefix' => $prefix, 'companies' => $ids, 'instanceId' => $instance];
        $evidence = self::evidence($input['evidence'] ?? [], $ids);
        if ($evidence !== []) {
            // Present only when the administrator declared it: nothing is defaulted or inferred.
            $result['evidence'] = $evidence;
        }
        return $result;
    }

    /**
     * Nonsecret, administrator-declared document evidence per authorized company: the legal country (and
     * optional region) of its commercial documents and the currency with its decimal precision. The source
     * tables prove none of these (a contact's country is the counterparty's, not the document's), so they are
     * explicit input, never derived or defaulted.
     *
     * @param list<int> $companies
     * @return list<array{company:int,country:string,region:string,currency:string,precision:int}>
     * @throws InvalidArgumentException invalid_evidence
     */
    public static function evidence(mixed $raw, array $companies): array {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX_COMPANIES) {
            throw new InvalidArgumentException('invalid_evidence');
        }
        $out = [];
        foreach ($raw as $row) {
            if (!is_array($row) || array_diff(array_keys($row), ['company', 'country', 'region', 'currency', 'precision', 'catalogCurrency', 'catalogPrecision']) !== []) {
                throw new InvalidArgumentException('invalid_evidence');
            }
            $company = $row['company'] ?? null;
            if (is_string($company) && preg_match('/^[1-9][0-9]{0,9}$/D', $company) === 1) {
                $company = (int)$company;
            }
            $precision = $row['precision'] ?? null;
            if (is_string($precision) && preg_match('/^[0-4]$/D', $precision) === 1) {
                $precision = (int)$precision;
            }
            $country = $row['country'] ?? null;
            $region = $row['region'] ?? '';
            $currency = $row['currency'] ?? null;
            if (!is_int($company) || !in_array($company, $companies, true) || isset($out[$company])
                || !is_int($precision) || $precision < 0 || $precision > 4
                || !is_string($country) || preg_match('/^[A-Z]{2}$/D', $country) !== 1
                || !is_string($region) || ($region !== '' && preg_match('/^[A-Z0-9-]{1,32}$/D', $region) !== 1)
                || !is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
                throw new InvalidArgumentException('invalid_evidence');
            }
            $out[$company] = ['company' => $company, 'country' => $country, 'region' => $region,
                'currency' => $currency, 'precision' => $precision];
            if (array_key_exists('catalogCurrency', $row) || array_key_exists('catalogPrecision', $row)) {
                $cc = $row['catalogCurrency'] ?? null;
                $cp = $row['catalogPrecision'] ?? null;
                if (is_string($cp) && preg_match('/^[0-4]$/D', $cp) === 1) {
                    $cp = (int)$cp;
                }
                if (!is_string($cc) || preg_match('/^[A-Z]{3}$/D', $cc) !== 1
                    || !is_int($cp) || $cp < 0 || $cp > 4) {
                    throw new InvalidArgumentException('invalid_evidence');
                }
                $out[$company]['catalogCurrency'] = $cc;
                $out[$company]['catalogPrecision'] = $cp;
            }
        }
        ksort($out, SORT_NUMERIC);
        return array_values($out);
    }

    public static function validPassword(mixed $password): bool {
        return is_string($password) && $password !== '' && strlen($password) <= 256 && !str_contains($password, "\0");
    }

    /** @param array{host:string,port:int,database:string} $config */
    public static function dsn(array $config): string {
        return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']);
    }

    /** Removes the secret from any text before it can reach a log or a response. */
    public static function redact(string $text, string $password): string {
        return $password === '' ? $text : str_replace($password, '[redacted]', $text);
    }

    /** Loopback IPv4 only: the endpoint of an externally configured, protected tunnel. */
    public static function isLoopback(string $host): bool {
        return preg_match('/^127(?:\.(?:25[0-5]|2[0-4][0-9]|1?[0-9]{1,2})){3}$/D', $host) === 1;
    }

    /**
     * Transport protection. A network endpoint must use TLS with server certificate verification against
     * an administrator-provided CA bundle file (system configuration, never user input). A loopback
     * endpoint is accepted without TLS only as the local end of an external tunnel; no SSH is automated.
     * Use the driver constants: PHP versions may assign different integer attribute IDs.
     *
     * @param array{host:string} $config
     * @return array<int,mixed>
     * @throws DomainException source_tls_unavailable
     */
    public static function transportOptions(array $config, ?string $caFile): array {
        if (self::isLoopback($config['host'])) {
            return [];
        }
        if ($caFile === null || $caFile === '' || !is_file($caFile) || !is_readable($caFile)) {
            throw new DomainException('source_tls_unavailable');
        }
        if (defined('Pdo\\Mysql::ATTR_SSL_CA') && defined('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')) {
            return [constant('Pdo\\Mysql::ATTR_SSL_CA') => $caFile, constant('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') => true];
        }
        if (defined('PDO::MYSQL_ATTR_SSL_CA') && defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
            return [constant('PDO::MYSQL_ATTR_SSL_CA') => $caFile, constant('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT') => true];
        }
        throw new DomainException('source_driver_unavailable');
    }

    /**
     * Opens a bounded session. The account must be a dedicated SELECT-only user; this method itself
     * issues only session settings, never a statement that changes source data.
     *
     * @param array{host:string,port:int,database:string,username:string} $config
     * @throws DomainException source_driver_unavailable | source_tls_unavailable | source_tls_required
     *     | source_access_denied | source_connection_failed
     */
    public static function open(array $config, string $password, ?string $caFile = null): PDO {
        if (!extension_loaded('pdo_mysql')) {
            throw new DomainException('source_driver_unavailable');
        }
        $transport = self::transportOptions($config, $caFile);
        // The MySQL session variables do not bound how long PHP waits on the socket; mysqlnd's own read
        // deadline does (PDO::ATTR_TIMEOUT covers only connecting).
        @ini_set('mysqlnd.net_read_timeout', (string)self::READ_TIMEOUT);
        try {
            $pdo = new PDO(self::dsn($config), $config['username'], $password, $transport + [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_PERSISTENT => false,
            ]);
            if ($transport !== []) {
                $cipher = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);
                if (!is_array($cipher) || (string)($cipher[1] ?? '') === '') {
                    throw new DomainException('source_tls_required');
                }
            }
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec("SET SESSION time_zone = '+00:00'");
            $pdo->exec('SET SESSION net_read_timeout = 30');
            $pdo->exec('SET SESSION max_execution_time = 30000');
        } catch (PDOException $e) {
            // Neither the driver message (host, user) nor the password is propagated.
            $code = (int)($e->errorInfo[1] ?? $e->getCode());
            throw new DomainException(in_array($code, [1044, 1045, 1142, 1143, 1227], true)
                ? 'source_access_denied' : 'source_connection_failed');
        }
        return $pdo;
    }
}
