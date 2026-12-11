<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Snapshot;

use InvalidArgumentException;
use RuntimeException;
use SQLite3;

/**
 * Engine-enforced read-only access to one explicit local SQLite snapshot file.
 * Only fixed, allowlisted SELECTs are ever built; no caller SQL, table or column names.
 */
final class SnapshotReader {
    private const MAX_BYTES = 1073741824;

    private SQLite3 $db;
    private string $path;
    private string $sha256;
    /** @var array{0:int,1:int} */
    private array $stat;
    private int $size;

    private function __construct() {
    }

    public static function open(string $path): self {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://')
            || str_starts_with($path, 'file:') || $path === ':memory:') {
            throw new InvalidArgumentException('invalid_source: an explicit local file path is required');
        }
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('invalid_source: not a regular file');
        }
        $real = realpath($path);
        $size = filesize($path);
        if ($real === false || $size === false || $size < 512 || $size > self::MAX_BYTES) {
            throw new RuntimeException('invalid_source: unreadable or out-of-bounds size');
        }
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($real . $suffix)) {
                throw new RuntimeException('mutable_source: sibling ' . $suffix . ' file present; supply a closed, consistent copy');
            }
        }
        $fh = fopen($real, 'rb');
        $head = $fh === false ? false : fread($fh, 100);
        if ($fh !== false) {
            fclose($fh);
        }
        if (!is_string($head) || strlen($head) < 100 || substr($head, 0, 16) !== "SQLite format 3\0") {
            throw new RuntimeException('invalid_source: not an SQLite 3 database');
        }
        if (ord($head[18]) !== 1 || ord($head[19]) !== 1) {
            throw new RuntimeException('mutable_source: WAL or unknown journal mode in file header');
        }
        $hash = hash_file('sha256', $real);
        $st = stat($real);
        if ($hash === false || $st === false) {
            throw new RuntimeException('invalid_source: cannot fingerprint');
        }

        $self = new self();
        $self->path = $real;
        $self->sha256 = $hash;
        $self->size = $size;
        $self->stat = [$st['size'], $st['mtime']];
        // SQLITE3_OPEN_READONLY: the engine itself refuses every write.
        $self->db = new SQLite3($real, SQLITE3_OPEN_READONLY);
        $self->db->enableExceptions(true);
        $self->db->busyTimeout(100);
        $self->db->exec('PRAGMA query_only = 1');
        if ($self->db->querySingle('PRAGMA encoding') !== 'UTF-8') {
            $self->db->close();
            throw new RuntimeException('invalid_source: only UTF-8 database encoding is qualified');
        }
        if ($self->db->querySingle('PRAGMA quick_check') !== 'ok') {
            $self->db->close();
            throw new RuntimeException('invalid_source: integrity check failed');
        }
        return $self;
    }

    public function sha256(): string {
        return $this->sha256;
    }

    public function size(): int {
        return $this->size;
    }

    public function sqliteVersion(): string {
        return (string)SQLite3::version()['versionString'];
    }

    public function userVersion(): int {
        return (int)$this->db->querySingle('PRAGMA user_version');
    }

    /** @return array<string,array<string,array{type:string,notnull:int,pk:int,hidden:int}>> */
    public function observedSchema(): array {
        $out = [];
        foreach (array_keys(SnapshotSchema::TABLES) as $table) {
            $exists = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n");
            $exists->bindValue(':n', $table, SQLITE3_TEXT);
            $r = $exists->execute()->fetchArray(SQLITE3_NUM);
            if ($r === false) {
                continue;
            }
            $res = $this->db->query('PRAGMA table_xinfo("' . $table . '")');
            while (($c = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
                $out[$table][(string)$c['name']] = ['type' => (string)$c['type'], 'notnull' => (int)$c['notnull'], 'pk' => (int)$c['pk'],
                    // table_xinfo.hidden: 0 = ordinary physical column, 2 = VIRTUAL generated, 3 = STORED generated.
                    'hidden' => (int)($c['hidden'] ?? -1)];
            }
        }
        return $out;
    }

    /**
     * Keyset page, ordered by primary key, scoped to one company.
     * @return list<list<array{0:mixed,1:int}>> rows of [value, SQLite storage class] in EXTRACT column order
     */
    public function page(string $table, int $company, int $afterId, int $limit): array {
        if (!isset(SnapshotSchema::EXTRACT[$table]) || $limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('invalid_request');
        }
        // Each column is followed by the hex of its raw bytes when TEXT/BLOB, so embedded NULs and
        // invalid UTF-8 survive; the PHP binding alone is not relied on for byte fidelity.
        $select = [];
        foreach (SnapshotSchema::EXTRACT[$table] as $col) {
            $select[] = '"' . $col . '"';
            $select[] = 'CASE WHEN typeof("' . $col . '") IN (\'text\',\'blob\') THEN hex("' . $col . '") END';
        }
        $sql = 'SELECT ' . implode(',', $select) . ' FROM "' . $table
            . '" WHERE "company_id" = :c AND "id" > :a ORDER BY "id" ASC LIMIT :l';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':c', $company, SQLITE3_INTEGER);
        $stmt->bindValue(':a', $afterId, SQLITE3_INTEGER);
        $stmt->bindValue(':l', $limit, SQLITE3_INTEGER);
        $res = $stmt->execute();
        $rows = [];
        while (($r = $res->fetchArray(SQLITE3_NUM)) !== false) {
            $row = [];
            for ($i = 0, $n = intdiv(count($r), 2); $i < $n; $i++) {
                $class = $res->columnType($i * 2);
                $v = $r[$i * 2];
                if ($class === SQLITE3_TEXT || $class === SQLITE3_BLOB) {
                    $bytes = is_string($r[$i * 2 + 1]) ? hex2bin($r[$i * 2 + 1]) : false;
                    if ($bytes === false) {
                        throw new RuntimeException('invalid_source: cannot read raw bytes');
                    }
                    $v = $bytes;
                }
                $row[] = [$v, $class];
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Fails if the source changed while it was being read. */
    public function assertUnchanged(): void {
        clearstatcache(true, $this->path);
        $st = stat($this->path);
        if ($st === false || [$st['size'], $st['mtime']] !== $this->stat || hash_file('sha256', $this->path) !== $this->sha256) {
            throw new RuntimeException('source_changed: snapshot file changed during extraction');
        }
    }

    public function close(): void {
        $this->db->close();
    }
}
