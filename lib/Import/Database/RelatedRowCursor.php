<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Database;

use DomainException;
use Generator;
use Iterator;

/** One-pass grouped access to a bounded-key, ordered relationship scan. */
final class RelatedRowCursor {
    private Iterator $rows;
    private ?string $last = null;

    public function __construct(iterable $rows, private string $column) {
        $this->rows = (static function () use ($rows): Generator { yield from $rows; })();
    }

    /** Consume IDs in numeric ascending order. Earlier unneeded rows are skipped, not retained. */
    public function forId(string $id): iterable {
        if ($this->last !== null && self::compare($id, $this->last) <= 0) {
            throw new DomainException('database_related_order');
        }
        $this->last = $id;
        while ($this->rows->valid()) {
            $row = $this->rows->current();
            $cmp = self::compare((string)$row[$this->column], $id);
            if ($cmp > 0) return;
            $this->rows->next();
            if ($cmp === 0) yield $row;
        }
    }

    private static function compare(string $a, string $b): int {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }
}
