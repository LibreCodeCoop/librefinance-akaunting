<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Database;

use DomainException;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Reads the qualified Akaunting tables through an already opened PDO session.
 *
 * - Only statements that start with SELECT are ever executed (run() refuses anything else) and all
 *   identifiers come from DatabaseSchema plus a validated prefix; no value is interpolated.
 * - One `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY` brackets the whole extraction; it is
 *   always rolled back, never committed. The source account must additionally hold SELECT only.
 * - Every read is filtered by company_id (companies: by id) and uses keyset paging on the primary key.
 * - Every value is read as text (`CAST(col AS CHAR)`), so FLOAT/DOUBLE columns keep their server
 *   textual rendering instead of a PHP float.
 * - Never reads `settings`, `companies.domain` or any credential-shaped column.
 * - scan() delivers bounded pages to a consumer in a single consistent snapshot. No whole-source
 *   row/byte limit is imposed by the reader. The consumer must publish results only after scan returns.
 * - extract() is the backward-compatible single-envelope collector and retains the core bundle limits.
 */
final class AkauntingDatabaseExtractor {
    /** True after a driver failure (e.g. a read timeout): the session is discarded, not rolled back. */
    private bool $broken = false;

    public function __construct(private PDO $pdo, private string $prefix = '') {
        if (preg_match('/^[A-Za-z0-9_]{0,32}$/D', $prefix) !== 1) {
            throw new InvalidArgumentException('invalid_prefix');
        }
    }

    /**
     * Cheap, read-only connection test: server reachable, schema qualified.
     * @return array{ok:bool,problems:list<string>}
     */
    public function test(): array {
        $this->begin();
        try {
            $q = DatabaseSchema::qualify($this->metadata());
            return ['ok' => $q['ok'], 'problems' => $q['problems']];
        } finally {
            $this->end();
        }
    }

    /** @return list<array{id:int,enabled:bool,deleted:bool}> Company identities only, no names or domains. */
    public function companies(): array {
        $this->begin();
        try {
            $this->assertQualified();
            $rows = [];
            $last = '0';
            do {
                $page = $this->run('SELECT CAST(`id` AS CHAR) AS `id`, CAST(`enabled` AS CHAR) AS `enabled`, '
                    . 'CAST(`deleted_at` AS CHAR) AS `deleted_at` FROM ' . $this->table('companies')
                    . ' AS `src` WHERE `src`.`id` > CAST(? AS DECIMAL(20,0)) ORDER BY `src`.`id` ASC LIMIT ' . DatabaseSchema::PAGE, [$last]);
                foreach ($page as $row) {
                    $last = $row['id'];
                    // Only identities a connection can select (1..4294967295, the DatabaseConnection company
                    // range) are listed; the cursor still advances over any other id.
                    if (preg_match('/^[1-9][0-9]{0,9}$/D', $row['id']) === 1 && (int)$row['id'] <= 4294967295) {
                        $rows[] = ['id' => (int)$row['id'], 'enabled' => $row['enabled'] === '1',
                            'deleted' => $row['deleted_at'] !== null];
                    }
                }
                if (count($rows) > 1000) {
                    throw new DomainException('database_bundle_limit');
                }
            } while (count($page) === DatabaseSchema::PAGE);
            return $rows;
        } finally {
            $this->end();
        }
    }

    /**
     * @param list<int> $companyIds Authorized scope; nothing outside it is read.
     * @return array{cutoff:string,companies:array<int,array<string,list<array<string,?string>>>>,
     *     storage:array<string,string>,unavailable:list<string>}
     * @throws DomainException database_schema_mismatch:<names> | database_company_not_found | database_bundle_limit
     */
    public function extract(array $companyIds): array {
        $rows = 0;
        $bytes = 0;
        $out = [];
        $snapshot = $this->scan($companyIds, static function (int $company, string $table,
            array $page, int $pageBytes) use (&$rows, &$bytes, &$out): void {
            $rows += count($page);
            $bytes += $pageBytes;
            // The v1 envelope is still bounded by the core transport. Do not imply
            // a partial extraction is a complete source collection.
            if ($rows > DatabaseSchema::MAX_ROWS || $bytes > DatabaseSchema::MAX_BYTES) {
                throw new DomainException('database_bundle_limit');
            }
            foreach ($page as $row) {
                $out[$company][$table][] = $row;
            }
        });
        $companies = [];
        foreach ($snapshot['counts'] as $company => $tables) {
            foreach ($tables as $table => $count) {
                $companies[$company][$table] = $out[$company][$table] ?? [];
            }
        }
        return ['cutoff' => $snapshot['cutoff'], 'companies' => $companies, 'storage' => $snapshot['storage'],
            'unavailable' => $snapshot['unavailable']];
    }

    /**
     * Visit each bounded page in primary-key order in one read-only consistent snapshot.
     * The callback must not retain every page in memory or publish a partial scan as complete.
     * If it throws, the read-only source transaction ends and no completion receipt is returned.
     *
     * @param list<int> $companyIds
     * @param callable(int,string,list<array<string,?string>>,int):void $consumePage
     * @return array{cutoff:string,counts:array<int,array<string,int>>,records:int,valueBytes:int,
     *     storage:array<string,string>,unavailable:list<string>}
     */
    public function scan(array $companyIds, callable $consumePage): array {
        if ($companyIds === [] || array_filter($companyIds, static fn($c): bool => !is_int($c) || $c < 1) !== []
            || count(array_unique($companyIds)) !== count($companyIds)) {
            throw new DomainException('database_company_scope_invalid');
        }
        $this->begin();
        try {
            $qualified = $this->assertQualified();
            $cutoff = (string)$this->run("SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%dT%H:%i:%sZ') AS `c`", [])[0]['c'];
            $total = 0;
            $bytes = 0;
            $counts = [];
            foreach ($companyIds as $company) {
                $found = $this->run('SELECT CAST(`id` AS CHAR) AS `id` FROM ' . $this->table('companies')
                    . ' WHERE `id` = ?', [$company]);
                if ($found === []) {
                    throw new DomainException('database_company_not_found');
                }
                foreach (DatabaseSchema::order() as $table) {
                    $counts[$company][$table] = 0;
                    $list = DatabaseSchema::columns($table);
                    // Over-long values are replaced server-side by a length + SHA-256 marker, so a huge
                    // LONGTEXT is never transferred or buffered; the converter reports it as omitted.
                    $select = implode(', ', array_map(static function (string $c): string {
                        $cast = 'CAST(`' . $c . '` AS CHAR CHARACTER SET utf8mb4)';
                        return 'IF(LENGTH(' . $cast . ') > ' . DatabaseSchema::MAX_VALUE_BYTES
                            . ", CONCAT(CHAR(0 USING utf8mb4), 'lfa-omitted:', LENGTH(" . $cast . "), ':', SHA2(" . $cast
                            . ', 256)), IF(LEFT(' . $cast . ', 1) = CHAR(0 USING utf8mb4), CONCAT(CHAR(0 USING utf8mb4), '
                            . "'lfa-literal:', " . $cast . '), ' . $cast . ')) AS `' . $c . '`';
                    }, $list));
                    // Keyset paging starts above zero, so a zero or negative id (signed columns allow it) would be
                    // skipped silently and the resource reported complete. Refuse it explicitly instead.
                    if ($this->run('SELECT 1 AS `x` FROM ' . $this->table($table)
                        . ' AS `src` WHERE `src`.`company_id` = ? AND `src`.`id` <= 0 LIMIT 1', [$company]) !== []) {
                        throw new DomainException('database_invalid_identity');
                    }
                    // The cursor is compared as an exact DECIMAL, never as a float, so 20-digit ids stay exact.
                    $sql = 'SELECT ' . $select . ' FROM ' . $this->table($table)
                        . ' AS `src` WHERE `src`.`company_id` = ? AND `src`.`id` > CAST(? AS DECIMAL(20,0))'
                        . ' ORDER BY `src`.`id` ASC LIMIT ' . DatabaseSchema::PAGE;
                    $last = '0';
                    do {
                        $page = $this->run($sql, [$company, $last]);
                        $pageBytes = 0;
                        foreach ($page as $row) {
                            if ((string)$row['company_id'] !== (string)$company) {
                                throw new DomainException('database_scope_violation');
                            }
                            $id = (string)$row['id'];
                            // Compare positive decimal ids as strings; BIGINT UNSIGNED need not fit PHP int.
                            if (preg_match('/^[1-9][0-9]{0,19}$/D', $id) !== 1
                                || strlen($id) < strlen($last)
                                || (strlen($id) === strlen($last) && strcmp($id, $last) <= 0)) {
                                throw new DomainException('database_invalid_identity');
                            }
                            foreach ($row as $value) {
                                $pageBytes += is_string($value) ? strlen($value) : 0;
                            }
                            $last = $id;
                        }
                        if ($page !== []) {
                            $consumePage($company, $table, $page, $pageBytes);
                            $counts[$company][$table] += count($page);
                            $total += count($page);
                            $bytes += $pageBytes;
                        }
                    } while (count($page) === DatabaseSchema::PAGE);
                }
            }
            return ['cutoff' => $cutoff, 'counts' => $counts, 'records' => $total, 'valueBytes' => $bytes,
                'storage' => $qualified['storage'], 'unavailable' => DatabaseSchema::UNAVAILABLE];
        } finally {
            $this->end();
        }
    }

    /**
     * Complete count/byte inventory without retaining rows. This is source coverage evidence,
     * not a conversion, an import authorization or financial equivalence.
     */
    public function inventory(array $companyIds): array {
        $snapshot = $this->scan($companyIds, static function (int $company, string $table, array $page,
            int $pageBytes): void {});
        return ['format' => 'akaunting.database-inventory.v1'] + $snapshot + [
            'singleBundle' => $snapshot['records'] > DatabaseSchema::MAX_ROWS || $snapshot['valueBytes'] > DatabaseSchema::MAX_BYTES
                ? 'exceeds_input_limits' : 'requires_preview',
            'sourceAttested' => false, 'applyAuthorized' => false,
        ];
    }

    private function assertQualified(): array {
        $q = DatabaseSchema::qualify($this->metadata());
        if (!$q['ok']) {
            throw new DomainException('database_schema_mismatch:' . implode(',', $q['problems']));
        }
        return $q;
    }

    /** @return array{tables:array<string,array<string,mixed>>} Names and types only; no row values. */
    private function metadata(): array {
        $names = array_merge(array_keys(DatabaseSchema::tables()), ['companies']);
        $marks = implode(',', array_fill(0, count($names), '?'));
        $params = array_map(fn(string $n): string => $this->prefix . $n, $names);
        $tables = [];
        $engines = $this->run('SELECT `TABLE_NAME` AS `t`, `ENGINE` AS `e` FROM `information_schema`.`TABLES` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN (' . $marks . ')', $params);
        foreach ($engines as $row) {
            $tables[substr((string)$row['t'], strlen($this->prefix))] = ['engine' => (string)$row['e'], 'columns' => []];
        }
        $columns = $this->run('SELECT `TABLE_NAME` AS `t`, `COLUMN_NAME` AS `COLUMN_NAME`, `COLUMN_TYPE` AS `COLUMN_TYPE`, '
            . '`IS_NULLABLE` AS `IS_NULLABLE`, `COLUMN_KEY` AS `COLUMN_KEY`, `EXTRA` AS `EXTRA` '
            . 'FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN (' . $marks . ') '
            . 'ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`', $params);
        foreach ($columns as $row) {
            $name = substr((string)$row['t'], strlen($this->prefix));
            if (isset($tables[$name])) {
                unset($row['t']);
                $tables[$name]['columns'][] = $row;
            }
        }
        return ['tables' => $tables];
    }

    private function table(string $name): string {
        return '`' . $this->prefix . $name . '`';
    }

    private function begin(): void {
        $this->broken = false;
        $this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    }

    private function end(): void {
        if ($this->broken) {
            // After a failed or timed-out round trip the session is unusable: do not issue another
            // potentially blocking statement. Nothing was written, and the server discards the open
            // read-only transaction when the caller drops the connection.
            return;
        }
        try {
            $this->pdo->exec('ROLLBACK');
        } catch (Throwable) {
            // Nothing was written; the session is discarded by the caller.
        }
    }

    /**
     * @param list<int|string> $params
     * @return list<array<string,?string>>
     */
    private function run(string $sql, array $params): array {
        if (!str_starts_with($sql, 'SELECT ')) {
            throw new DomainException('database_write_refused');
        }
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            $this->broken = true;
            throw $e;
        }
        return is_array($rows) ? $rows : [];
    }
}
