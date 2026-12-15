<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Database;

/**
 * Pure verification of cash relationships among the rows of ONE company that AkauntingDatabaseExtractor
 * already read in a single consistent snapshot. No I/O, no framework, no destination knowledge.
 *
 * - A transfer is `verified` only when an explicit `transfers` row names two distinct, live, plain
 *   transactions of this company (expense/expense-transfer out, income/income-transfer in, no document link,
 *   parent or split), each used by exactly one transfer row, on two distinct existing accounts whose currency
 *   matches the leg currency. With one currency the exact amounts must be equal; with distinct currencies no
 *   conversion is inferred or checked. Amount alone never pairs rows. Proven legs are exposed as `transferLegs`
 *   and excluded from ordinary payment counts and account totals.
 * - A reconciliation is `verified` only when its `transactions` text is a JSON list of positive integer ids or
 *   the source selection object (`income_<id>` / `expense_<id>` keys; values are selection flags only), every
 *   member is a live transaction of the same account and matching direction, no member belongs to another
 *   live reconciliation, and the period is ordered. Anything else is reported, never guessed.
 * - Anything partial, contradictory or cross-company is `unverified` with stable reason codes; it never
 *   contributes to account totals and never becomes a posting.
 * - Account movement sums only plain income/expense transactions with exact scale-4 amounts and a currency
 *   equal to the account currency; the total is `complete` only when nothing had to be excluded.
 */
final class CashRelationshipExtractor {
    public const MAX_MEMBERS = 32;

    /**
     * @param array<string,list<array<string,?string>>> $tables Rows of one company, keyed by table name.
     * @param ?array{array<string,int>,array<string,array<string,bool>>} $claimEvidence
     *     Snapshot-wide member claim counts and hidden claimant IDs keyed by account, when analyzing a page.
     * @return array{transfers:array<string,array<string,mixed>>,reconciliations:array<string,array<string,mixed>>,
     *     payments:array<string,mixed>,transferLegs:list<string>,quarantinedLegs:list<string>,
     *     accounts:array<string,array<string,mixed>>}
     */
    public static function analyze(array $tables, ?array $claimEvidence = null): array {
        $tx = [];
        foreach ($tables['transactions'] ?? [] as $row) {
            $tx[(string)$row['id']] = $row;
        }
        $accounts = [];
        foreach ($tables['accounts'] ?? [] as $row) {
            $accounts[(string)$row['id']] = $row;
        }
        $documents = [];
        foreach ($tables['documents'] ?? [] as $row) {
            $documents[(string)$row['id']] = true;
        }
        $legUse = [];
        foreach ($tables['transfers'] ?? [] as $row) {
            foreach (['expense_transaction_id', 'income_transaction_id'] as $column) {
                $legUse[(string)($row[$column] ?? '')] = ($legUse[(string)($row[$column] ?? '')] ?? 0) + 1;
            }
        }
        $transfers = [];
        $transferLegs = [];
        foreach ($tables['transfers'] ?? [] as $row) {
            $id = (string)$row['id'];
            $transfers[$id] = self::transfer($row, $tx, $accounts, $legUse);
            if ($transfers[$id]['status'] === 'verified') {
                $transferLegs[$transfers[$id]['expense']] = true;
                $transferLegs[$transfers[$id]['income']] = true;
            }
        }
        $reconciliations = self::reconciliations($tables['reconciliations'] ?? [], $tx, $accounts, $claimEvidence);

        // Every leg named by ANY transfers row that did not verify is incomplete or contradictory transfer
        // evidence: it is quarantined from ordinary payments and totals, never counted as a plain payment.
        $quarantined = [];
        foreach ($tables['transfers'] ?? [] as $row) {
            foreach (['expense_transaction_id', 'income_transaction_id'] as $column) {
                $leg = (string)($row[$column] ?? '');
                if ($leg !== '' && $leg !== '0' && !isset($transferLegs[$leg])) {
                    $quarantined[$leg] = true;
                }
            }
        }

        $standalone = 0;
        $linked = 0;
        $dangling = 0;
        $quarantinedCount = 0;
        $shapeUnsupported = 0;
        $byDocument = [];
        foreach ($tx as $id => $row) {
            if (!in_array($row['type'] ?? null, ['income', 'expense'], true) || ($row['deleted_at'] ?? null) !== null
                || isset($transferLegs[(string)$id])) {
                continue;
            }
            if (isset($quarantined[(string)$id])) {
                ++$quarantinedCount;
                continue;
            }
            // Same shape rule as the converter: a split or child row is never an ordinary payment.
            if (!in_array($row['parent_id'] ?? null, [null, '', '0'], true)
                || !in_array($row['split_id'] ?? null, [null, '', '0'], true)) {
                ++$shapeUnsupported;
                continue;
            }
            $doc = (string)($row['document_id'] ?? '');
            if ($doc === '' || $doc === '0') {
                ++$standalone;
            } elseif (isset($documents[$doc])) {
                ++$linked;
                $byDocument[$doc][] = $id;
            } else {
                ++$dangling;
            }
        }
        ksort($byDocument, SORT_STRING);
        $multiple = array_keys(array_filter($byDocument, static fn(array $ids): bool => count($ids) > 1));

        return ['transfers' => $transfers, 'reconciliations' => $reconciliations,
            'payments' => ['standalone' => $standalone, 'documentLinked' => $linked, 'danglingDocument' => $dangling,
                'quarantinedTransferEvidence' => $quarantinedCount, 'splitOrChild' => $shapeUnsupported,
                'documentsWithMultiplePayments' => array_map('strval', $multiple)],
            'transferLegs' => array_map('strval', array_keys($transferLegs)),
            'quarantinedLegs' => array_map('strval', array_keys($quarantined)),
            'accounts' => self::accountMovement($accounts, $tx, $transferLegs, $quarantined)];
    }

    /**
     * @param array<string,?string> $row
     * @param array<string,array<string,?string>> $tx
     * @param array<string,array<string,?string>> $accounts
     * @param array<string,int> $legUse
     * @return array<string,mixed>
     */
    private static function transfer(array $row, array $tx, array $accounts, array $legUse): array {
        $reasons = [];
        if (($row['deleted_at'] ?? null) !== null) {
            $reasons[] = 'transfer_deleted';
        }
        $expense = (string)($row['expense_transaction_id'] ?? '');
        $income = (string)($row['income_transaction_id'] ?? '');
        $out = $tx[$expense] ?? null;
        $in = $tx[$income] ?? null;
        if ($out === null) {
            $reasons[] = 'expense_leg_unresolved';
        }
        if ($in === null) {
            $reasons[] = 'income_leg_unresolved';
        }
        if ($expense === $income) {
            $reasons[] = 'legs_not_distinct';
        }
        foreach ([$expense, $income] as $leg) {
            if (($legUse[$leg] ?? 0) > 1) {
                $reasons[] = 'leg_shared';
                break;
            }
        }
        $currencies = ['expense' => null, 'income' => null];
        $plain = false;
        if ($out !== null && $in !== null) {
            // The suffixed transfer types and the plain income/expense types are both observed as transfer legs
            // (source 3.3.3). The explicit transfers row is the only evidence of pairing; the type only has to
            // agree with the leg's direction, and a plain leg must not be used for anything else (no document).
            if (!in_array($out['type'] ?? null, ['expense-transfer', 'expense'], true)) {
                $reasons[] = 'expense_leg_type_mismatch';
            }
            if (!in_array($in['type'] ?? null, ['income-transfer', 'income'], true)) {
                $reasons[] = 'income_leg_type_mismatch';
            }
            foreach (['expense' => $out, 'income' => $in] as $side => $leg) {
                if (!in_array($leg['document_id'] ?? null, [null, '', '0'], true)) {
                    $reasons[] = $side . '_leg_document_linked';
                }
            }
            $plain = ($out['type'] ?? null) === 'expense' || ($in['type'] ?? null) === 'income';
            foreach (['expense' => $out, 'income' => $in] as $side => $leg) {
                if (($leg['deleted_at'] ?? null) !== null) {
                    $reasons[] = $side . '_leg_deleted';
                }
                if (!in_array($leg['parent_id'] ?? null, [null, '', '0'], true)
                    || !in_array($leg['split_id'] ?? null, [null, '', '0'], true)) {
                    $reasons[] = $side . '_leg_shape_unsupported';
                }
                $account = $accounts[(string)($leg['account_id'] ?? '')] ?? null;
                if ($account === null) {
                    $reasons[] = $side . '_account_unresolved';
                }
                $currency = $leg['currency_code'] ?? null;
                if (!is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
                    $reasons[] = $side . '_currency_unavailable';
                } else {
                    $currencies[$side] = $currency;
                    if ($account !== null && ($account['currency_code'] ?? null) !== $currency) {
                        $reasons[] = $side . '_currency_account_mismatch';
                    }
                }
                if (self::minor($leg['amount'] ?? null) === null) {
                    $reasons[] = $side . '_amount_ambiguous';
                }
            }
            if (($out['account_id'] ?? null) === ($in['account_id'] ?? null)) {
                $reasons[] = 'same_account';
            }
            $a = self::minor($out['amount'] ?? null);
            $b = self::minor($in['amount'] ?? null);
            if ($currencies['expense'] !== null && $currencies['expense'] === $currencies['income']
                && $a !== null && $b !== null && $a !== $b) {
                $reasons[] = 'amount_mismatch';
            }
        }
        $reasons = array_values(array_unique($reasons));
        return ['status' => $reasons === [] ? 'verified' : 'unverified', 'reasons' => $reasons,
            'expense' => $expense, 'income' => $income, 'plain_legs' => $plain,
            'distinct_currencies' => $currencies['expense'] !== null && $currencies['income'] !== null
                && $currencies['expense'] !== $currencies['income']];
    }

    /**
     * @param list<array<string,?string>> $rows
     * @param array<string,array<string,?string>> $tx
     * @param array<string,array<string,?string>> $accounts
     * @return array<string,array<string,mixed>>
     */
    private static function reconciliations(array $rows, array $tx, array $accounts, ?array $claimEvidence): array {
        $result = [];
        $claims = [];
        $hidden = [];
        $accountOf = [];
        foreach ($rows as $row) {
            $id = (string)$row['id'];
            [$members, $reasons, $direction] = self::members($row['transactions'] ?? null);
            if (($row['deleted_at'] ?? null) !== null) {
                $reasons[] = 'reconciliation_deleted';
            }
            $account = (string)($row['account_id'] ?? '');
            $accountOf[$id] = $account;
            if ($claimEvidence === null && ($row['deleted_at'] ?? null) === null && self::hidesMembership($reasons)) {
                // Hidden membership may select any transaction: it cannot be excluded from other claims.
                $hidden[$account][$id] = true;
            }
            if (!isset($accounts[$account])) {
                $reasons[] = 'account_unresolved';
            }
            $start = $row['started_at'] ?? null;
            $end = $row['ended_at'] ?? null;
            // DATETIME(6)/TIMESTAMP(6) are qualified, so up to six fractional digits are valid; compare them
            // padded to microseconds. No time zone is required or assumed for a DATETIME.
            $pattern = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D';
            $micro = static fn(string $v): string => str_contains($v, '.')
                ? str_pad($v, 26, '0') : $v . '.000000';
            $real = static function (string $v): bool {
                // Pattern already matched: the date part must also be a real calendar date (year >= 1).
                return (int)substr($v, 0, 4) >= 1
                    && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))
                    && (int)substr($v, 11, 2) <= 23 && (int)substr($v, 14, 2) <= 59
                    && (int)substr($v, 17, 2) <= 59;
            };
            if (!is_string($start) || !is_string($end) || preg_match($pattern, $start) !== 1
                || preg_match($pattern, $end) !== 1 || !$real($start) || !$real($end)
                || $micro($end) < $micro($start)) {
                $reasons[] = 'period_invalid';
            }
            // The neutral record carries the account reference plus at most 31 member references.
            $overLimit = count($members) > self::MAX_MEMBERS - 1;
            if ($overLimit) {
                $reasons[] = 'membership_references_over_limit';
            }
            foreach ($members as $member) {
                $leg = $tx[$member] ?? null;
                if ($leg === null) {
                    $reasons[] = 'member_unresolved';
                    continue;
                }
                if (($leg['account_id'] ?? null) !== $account) {
                    $reasons[] = 'member_account_mismatch';
                }
                if (isset($direction[$member]) && !in_array($leg['type'] ?? null,
                    [$direction[$member], $direction[$member] . '-transfer'], true)) {
                    $reasons[] = 'member_direction_mismatch';
                }
                if (($leg['deleted_at'] ?? null) !== null) {
                    $reasons[] = 'member_deleted';
                }
                if (($row['reconciled'] ?? null) === '1' && ($leg['reconciled'] ?? null) !== '1') {
                    $reasons[] = 'member_not_marked_reconciled';
                }
                if ($claimEvidence === null && ($row['deleted_at'] ?? null) === null) {
                    $claims[$member] = ($claims[$member] ?? 0) + 1;
                }
            }
            $sorted = $members;
            // Exact decimal-string order (ids have no leading zeros): shorter is smaller, then lexicographic.
            usort($sorted, static fn(string $a, string $b): int => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
            $result[$id] = ['status' => 'unverified', 'reasons' => array_values(array_unique($reasons)),
                'members' => $members, 'closed' => ($row['reconciled'] ?? null) === '1',
                'member_count' => count($members),
                'members_sha256' => hash('sha256', implode(',', $sorted))]
                + ($overLimit ? ['unresolved_dependency' => 'neutral_reference_limit'] : []);
        }
        if ($claimEvidence !== null) [$claims, $hidden] = $claimEvidence;
        foreach ($result as $id => &$item) {
            foreach ($hidden[$accountOf[$id] ?? ''] ?? [] as $other => $unused) {
                // Open or closed, a live reconciliation with hidden membership may select the same transactions.
                if ((string)$other !== (string)$id) {
                    $item['reasons'][] = 'competing_membership_unavailable';
                    break;
                }
            }
            foreach ($item['members'] as $member) {
                if (($claims[$member] ?? 0) > 1) {
                    $item['reasons'][] = 'member_in_multiple_reconciliations';
                    break;
                }
            }
            $item['reasons'] = array_values(array_unique($item['reasons']));
            $item['status'] = $item['reasons'] === [] ? 'verified' : 'unverified';
        }
        unset($item);
        return $result;
    }

    public static function hidesMembership(array $reasons): bool {
        return array_intersect(['membership_omitted', 'membership_depth_exceeded', 'membership_undecodable'],
            $reasons) !== [];
    }

    /**
     * Public, side-effect-free view of the membership parser for bounded staged proof: the members a
     * `transactions` text claims, the parser's reasons and the direction by member. Same rules as analyze().
     *
     * @return array{0:list<string>,1:list<string>,2:array<string,string>}
     */
    public static function claims(?string $text): array {
        return self::members($text);
    }

    /**
     * Counts JSON strings that are object keys (followed by optional whitespace and a colon) in one linear pass.
     * Escapes are skipped, so escaped spellings of one key are each counted; no backtracking is involved.
     */
    private static function keyCount(string $text): int {
        $length = strlen($text);
        $count = 0;
        $depth = 0;
        $i = 0;
        while ($i < $length) {
            if ($text[$i] === '{' || $text[$i] === '[') {
                ++$depth;
                ++$i;
                continue;
            }
            if ($text[$i] === '}' || $text[$i] === ']') {
                --$depth;
                ++$i;
                continue;
            }
            if ($text[$i] !== '"') {
                ++$i;
                continue;
            }
            for (++$i; $i < $length && $text[$i] !== '"'; ++$i) {
                if ($text[$i] === '\\') {
                    ++$i;
                }
            }
            ++$i;
            while ($i < $length && ctype_space($text[$i])) {
                ++$i;
            }
            if ($i < $length && $text[$i] === ':') {
                if ($depth === 1) {
                    ++$count;
                }
                ++$i;
            }
        }
        return $count;
    }

    /**
     * Two explicit spellings are recognized, nothing else:
     * - a JSON list of positive integer transaction ids (kept for compatibility, at most MAX_MEMBERS);
     * - a JSON object whose keys are `income_<id>` / `expense_<id>` (source 3.3.3 selection map). The VALUE is only
     *   selection evidence: a non-empty string other than the literal `false`, or boolean true, selects the key;
     *   an empty string, null, boolean false or the literal `false` leaves it unselected. Any other value type
     *   (numbers, arrays, `0`) is ambiguous: the field is never verified, but each identifiable key stays a claim so
     *   competing reconciliations are contested. With repeated keys every recognizable key is retained as a claim.
     *   Values are never read as identifiers.
     *
     * @return array{0:list<string>,1:list<string>,2:array<string,string>} members, reasons, direction by member
     */
    private static function members(?string $text): array {
        if ($text === null || $text === '') {
            return [[], ['membership_not_evidenced'], []];
        }
        if (str_starts_with($text, DatabaseSchema::OMITTED_MARKER)) {
            return [[], ['membership_omitted'], []];
        }
        if (str_starts_with($text, DatabaseSchema::LITERAL_MARKER)) {
            $text = substr($text, strlen(DatabaseSchema::LITERAL_MARKER));
        }
        // Decoded as objects so a JSON array and a JSON object with numeric keys (`{"0":10}`) stay distinguishable.
        // Wide (BIGINT) ids in a list stay exact decimal strings; object values keep the default decoding so a
        // large number there is still ambiguous (float) and rejected.
        $flags = str_starts_with(ltrim($text), '[') ? JSON_BIGINT_AS_STRING : 0;
        $decoded = json_decode($text, false, 8, $flags);
        if ($decoded === null && json_last_error() === JSON_ERROR_DEPTH) {
            // Valid-looking JSON nested beyond the bounded depth: explicit selections elsewhere in the same text
            // cannot be read, so they cannot be excluded from other claims. Treated like hidden membership.
            return [[], ['membership_format_unrecognized', 'membership_depth_exceeded'], []];
        }
        if (is_array($decoded)) {
            if ($decoded === []) {
                return [[], ['membership_format_unrecognized'], []];
            }
            $members = [];
            $malformed = false;
            foreach ($decoded as $value) {
                $id = is_int($value) ? (string)$value : $value;
                if (!is_string($id) || preg_match('/^[1-9][0-9]{0,19}$/D', $id) !== 1 || isset($members[$id])) {
                    // A repeated or unusable element makes the list unverifiable, but every individually
                    // identifiable positive id stays a (deduplicated) claim so a competing reconciliation
                    // on the same account is still seen as contested. Nothing is inferred from the bad element.
                    $malformed = true;
                    if (is_string($id) && preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1) {
                        $members[$id] = true;
                    }
                    continue;
                }
                $members[$id] = true;
            }
            $ids = array_map('strval', array_keys($members));
            $reasons = [];
            if ($malformed) {
                $reasons[] = 'membership_format_unrecognized';
            }
            // An oversized list is still returned so competing reconciliations can see its claims, but it is
            // never verified: the neutral record cannot carry more than MAX_MEMBERS references.
            if (count($ids) > self::MAX_MEMBERS) {
                $reasons[] = 'membership_too_large';
            }
            return [$ids, $reasons, []];
        }
        if ($decoded === null || is_scalar($decoded)) {
            // Truncated/corrupt text (syntax error) or a bare scalar: the claims are unknown, so the text is
            // treated like hidden membership and contests competing reconciliations of the same account.
            return [[], ['membership_format_unrecognized', 'membership_undecodable'], []];
        }
        if (!$decoded instanceof \stdClass) {
            return [[], ['membership_format_unrecognized'], []];
        }
        $data = get_object_vars($decoded);
        if ($data === []) {
            return [[], ['membership_format_unrecognized'], []];
        }
        // PHP keeps the last of repeated keys. Every JSON string followed by a colon is a key, whatever its
        // escaping (`income_10` and `income_10` are the same key); more of them than decoded keys is a duplicate.
        // An earlier repeated value may have selected a key the final value hides, so every recognizable key is
        // then retained as a claim, even when its final value is false.
        $duplicate = self::keyCount($text) !== count($data);
        $reasons = [];
        if ($duplicate) {
            $reasons[] = 'membership_duplicate_key';
        }
        $members = [];
        $direction = [];
        foreach ($data as $key => $value) {
            if (preg_match('/^(income|expense)_([1-9][0-9]{0,19})$/D', (string)$key, $m) !== 1) {
                // Unrecognizable key: the field is unverifiable, but identifiable keys remain claims.
                $reasons[] = 'membership_format_unrecognized';
                continue;
            }
            $unselected = $value === null || $value === false || $value === '' || $value === 'false';
            if ($unselected && !$duplicate) {
                continue;
            }
            if (!$unselected && ($value === '0' || ($value !== true && !is_string($value)))) {
                // Ambiguous selection evidence is a possible claim, never verified membership.
                $reasons[] = 'membership_format_unrecognized';
            }
            if (isset($direction[$m[2]])) {
                if ($direction[$m[2]] !== $m[1]) {
                    $reasons[] = 'membership_contradictory_direction';
                }
                continue;
            }
            $direction[$m[2]] = $m[1];
            $members[] = $m[2];
        }
        if ($members === [] && $reasons === []) {
            return [[], ['membership_none_selected'], []];
        }
        return [$members, array_values(array_unique($reasons)), $direction];
    }

    /**
     * @param array<string,array<string,?string>> $accounts
     * @param array<string,array<string,?string>> $tx
     * @param array<string,bool> $transferLegs
     * @return array<string,array<string,mixed>>
     */
    private static function accountMovement(array $accounts, array $tx, array $transferLegs, array $quarantined = []): array {
        $out = [];
        foreach ($accounts as $id => $account) {
            $out[$id] = ['currency' => $account['currency_code'] ?? null, 'income' => 0, 'expense' => 0,
                'included' => 0, 'excluded' => 0, 'verifiedTransferLegs' => 0, 'complete' => true];
        }
        ksort($out, SORT_STRING);
        foreach ($tx as $id => $row) {
            $account = (string)($row['account_id'] ?? '');
            if (!isset($out[$account])) {
                continue;
            }
            if (($row['deleted_at'] ?? null) !== null) {
                continue;
            }
            $type = $row['type'] ?? null;
            if (isset($transferLegs[$id])) {
                // Verified legs are movements between accounts; never added to an ordinary total here.
                ++$out[$account]['verifiedTransferLegs'];
                continue;
            }
            if (isset($quarantined[(string)$id])) {
                // Referenced by an unverified transfer row: never an authoritative ordinary amount.
                ++$out[$account]['excluded'];
                $out[$account]['complete'] = false;
                continue;
            }
            $minor = self::minor($row['amount'] ?? null);
            if (!in_array($type, ['income', 'expense'], true) || $minor === null
                || !is_string($row['currency_code'] ?? null)
                || preg_match('/^[A-Z]{3}$/D', $row['currency_code']) !== 1
                || $row['currency_code'] !== $out[$account]['currency']
                || !in_array($row['parent_id'] ?? null, [null, '', '0'], true)
                || !in_array($row['split_id'] ?? null, [null, '', '0'], true)) {
                ++$out[$account]['excluded'];
                $out[$account]['complete'] = false;
                continue;
            }
            $sum = $out[$account][$type] + (int)$minor;
            if (!is_int($sum)) {
                ++$out[$account]['excluded'];
                $out[$account]['complete'] = false;
                continue;
            }
            $out[$account][$type] = $sum;
            ++$out[$account]['included'];
        }
        foreach ($out as &$item) {
            if ($item['verifiedTransferLegs'] > 0) {
                // Transfer legs are not part of ordinary movement, so the ordinary total is not a balance.
                $item['complete'] = false;
            }
            $item['income'] = (string)$item['income'];
            $item['expense'] = (string)$item['expense'];
        }
        unset($item);
        return $out;
    }

    /** Exact scale-4 minor units of a plain decimal text of at most 15 significant digits, else null. */
    public static function minor(?string $text): ?string {
        if ($text === null || preg_match('/^(-?)(0|[1-9][0-9]*)(?:\.([0-9]{1,4}))?$/D', $text, $m) !== 1) {
            return null;
        }
        $fraction = $m[3] ?? '';
        if (strlen(ltrim($m[2] . $fraction, '0')) > 15) {
            return null;
        }
        $digits = ltrim($m[2] . str_pad($fraction, 4, '0'), '0');
        return $digits === '' ? '0' : $m[1] . $digits;
    }
}
