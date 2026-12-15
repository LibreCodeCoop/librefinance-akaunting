<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Database;

use DomainException;
use OCA\LibreFinanceAkaunting\Import\Database\RelatedRowCursor;
use PHPUnit\Framework\TestCase;

final class RelatedRowCursorTest extends TestCase {
    public function testNumericGroupingAndEmptyGroupWithoutRetainingSkippedRows(): void {
        $rows = (static function (): iterable {
            foreach ([['2', '1'], ['2', '2'], ['10', '3'], ['100', '4']] as [$key, $id]) {
                yield ['document_id' => $key, 'id' => $id];
            }
        })();
        $cursor = new RelatedRowCursor($rows, 'document_id');
        self::assertSame(['1', '2'], array_column(iterator_to_array($cursor->forId('2'), false), 'id'));
        self::assertSame([], iterator_to_array($cursor->forId('3'), false));
        self::assertSame(['3'], array_column(iterator_to_array($cursor->forId('10'), false), 'id'));
        self::assertSame(['4'], array_column(iterator_to_array($cursor->forId('100'), false), 'id'));
    }

    public function testAbandonedGroupCanAdvanceButEarlierGroupCannotBeReopened(): void {
        $cursor = new RelatedRowCursor([
            ['account_id' => '1', 'id' => '1'],
            ['account_id' => '1', 'id' => '2'],
            ['account_id' => '2', 'id' => '3'],
        ], 'account_id');
        foreach ($cursor->forId('1') as $row) {
            self::assertSame('1', $row['id']);
            break;
        }
        self::assertSame(['3'], array_column(iterator_to_array($cursor->forId('2'), false), 'id'));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('database_related_order');
        iterator_to_array($cursor->forId('1'), false);
    }
}
