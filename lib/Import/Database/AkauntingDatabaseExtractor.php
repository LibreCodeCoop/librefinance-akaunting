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
 * - Stops with `database_bundle_limit` instead of silently truncating at the core bundle limit.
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
                    . ' AS `src` WHERE `src`.`id` > ? ORDER BY `src`.`id` ASC LIMIT ' . DatabaseSchema::PAGE, [$last]);
                foreach ($page as $row) {
                    $rows[] = ['id' => (int)$row['id'], 'enabled' => $row['enabled'] === '1',
                        'deleted' => $row['deleted_at'] !== null];
                    $last = $row['id'];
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
        if ($companyIds === [] || array_filter($companyIds, static fn($c): bool => !is_int($c) || $c < 1) !== []) {
            throw new DomainException('database_company_scope_invalid');
        }
        $this->begin();
        try {
            $qualified = $this->assertQualified();
            $cutoff = (string)$this->run("SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%dT%H:%i:%sZ') AS `c`", [])[0]['c'];
            $total = 0;
            $bytes = 0;
            $out = [];
            foreach ($companyIds as $company) {
                $found = $this->run('SELECT CAST(`id` AS CHAR) AS `id` FROM ' . $this->table('companies')
                    . ' WHERE `id` = ?', [$company]);
                if ($found === []) {
                    throw new DomainException('database_company_not_found');
                }
                foreach (DatabaseSchema::order() as $table) {
                    $out[$company][$table] = [];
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
                    $sql = 'SELECT ' . $select . ' FROM ' . $this->table($table)
                        . ' AS `src` WHERE `src`.`company_id` = ? AND `src`.`id` > ? ORDER BY `src`.`id` ASC LIMIT ' . DatabaseSchema::PAGE;
                    $last = '0';
                    do {
                        $page = $this->run($sql, [$company, $last]);
                        foreach ($page as $row) {
                            if (++$total > DatabaseSchema::MAX_ROWS) {
                                // Never hand core a silently truncated bundle.
                                throw new DomainException('database_bundle_limit');
                            }
                            if ((string)$row['company_id'] !== (string)$company) {
                                throw new DomainException('database_scope_violation');
                            }
                            foreach ($row as $value) {
                                $bytes += is_string($value) ? strlen($value) : 0;
                            }
                            if ($bytes > DatabaseSchema::MAX_BYTES) {
                                throw new DomainException('database_bundle_limit');
                            }
                            $out[$company][$table][] = $row;
                            $last = (string)$row['id'];
                        }
                    } while (count($page) === DatabaseSchema::PAGE);
                }
            }
            return ['cutoff' => $cutoff, 'companies' => $out, 'storage' => $qualified['storage'],
                'unavailable' => DatabaseSchema::UNAVAILABLE];
        } finally {
            $this->end();
        }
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
