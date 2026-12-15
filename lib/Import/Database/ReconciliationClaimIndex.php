<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Database;

use PDO;

/** Snapshot-local reconciliation evidence. SQLite removes its temporary database on close. */
final class ReconciliationClaimIndex {
    private PDO $db;

    public function __construct(iterable $rows) {
        $this->db = new PDO('sqlite:');
        $this->db->exec('CREATE TABLE members (id TEXT PRIMARY KEY, n INTEGER NOT NULL) WITHOUT ROWID');
        $this->db->exec('CREATE TABLE hidden (account TEXT, id TEXT, PRIMARY KEY (account, id)) WITHOUT ROWID');
        $member = $this->db->prepare('INSERT INTO members VALUES (?, 1)'
            . ' ON CONFLICT(id) DO UPDATE SET n = 2 WHERE n = 1');
        $hidden = $this->db->prepare('INSERT INTO hidden SELECT ?, ?'
            . ' WHERE (SELECT COUNT(*) FROM hidden WHERE account = ?) < 2');
        $this->db->beginTransaction();
        foreach (self::entries($rows) as [$id, $account, $members]) {
            foreach ($members as $transaction) $member->execute([$transaction]);
            if ($account !== null) $hidden->execute([$account, $id, $account]);
        }
        $this->db->commit();
    }

    /** Return saturated member counts and up to two hidden claim identities per requested account. */
    public function evidence(array $wanted, array $accounts): array {
        $counts = [];
        $hidden = [];
        $member = $this->db->prepare('SELECT n FROM members WHERE id = ?');
        foreach ($wanted as $id => $_) {
            $member->execute([(string)$id]);
            $counts[$id] = (int)$member->fetchColumn();
            $member->closeCursor();
        }
        $query = $this->db->prepare('SELECT id FROM hidden WHERE account = ?');
        foreach ($accounts as $account => $_) {
            $query->execute([(string)$account]);
            $hidden[$account] = array_fill_keys($query->fetchAll(PDO::FETCH_COLUMN), true);
        }
        return [$counts, $hidden];
    }

    /** Bounded page-only fallback for installations without PDO SQLite and standalone page callers. */
    public static function forPage(iterable $rows, array $wanted, array $accounts): array {
        $counts = [];
        $hidden = [];
        foreach (self::entries($rows) as [$id, $account, $members]) {
            foreach ($members as $member) {
                if (isset($wanted[$member])) $counts[$member] = min(2, ($counts[$member] ?? 0) + 1);
            }
            if ($account !== null && isset($accounts[$account]) && count($hidden[$account] ?? []) < 2) {
                $hidden[$account][$id] = true;
            }
        }
        return [$counts, $hidden];
    }

    private static function entries(iterable $rows): iterable {
        foreach ($rows as $row) {
            if (($row['deleted_at'] ?? null) !== null) continue;
            [$members, $reasons] = CashRelationshipExtractor::claims($row['transactions'] ?? null);
            yield [(string)$row['id'], CashRelationshipExtractor::hidesMembership($reasons)
                ? (string)($row['account_id'] ?? '') : null, $members];
        }
    }
}
