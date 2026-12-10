<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Source;

use OCA\LibreFinance\Import\Source\DiscoverySource;
use OCA\LibreFinance\Import\Source\DiscoveryPage;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\PublicAPI\ImportSourceInterface;

/**
 * Read-only, in-memory adapter for the single observed profile
 * `akaunting-3.3.2-public-rest-json` (page and identity contracts: docs/SOURCE-DISCOVERY.md in
 * LibreCodeCoop/librefinance at core revision 5a501c0187ce9f2e0d7366d105cdc1cecb3989e1; the file is
 * not part of this app). It never
 * opens a network connection and accepts no credential, URL or file path: the
 * caller supplies an already exported bundle (decoded array or bounded JSON).
 *
 * Bundle layout (REST field names, not the normalized illustrative fixture):
 *   profile, sourceVersion, cutoff, snapshotId, [unavailable: list<string>],
 *   instances: { "<instance>:<native company id>": { collections: {
 *     <resource>: { pages: [ { cursor: ?string, next: ?string, total?: ?int,
 *                              data: list<REST row> } ] } } } }
 *
 * A collection is complete only when its pages form one chain from the null
 * cursor to an explicit null `next`. Absent collections, missing/orphan/looping
 * pages, total mismatches, duplicate IDs and malformed rows are never an empty
 * result. Only namespaced opaque IDs and references leave this class.
 *
 * Extracted from LibreFinance core; source identity, profile and historical
 * origin identity remain unchanged. Core retains destination write authority.
 */
final class AkauntingRestExportSource implements DiscoverySource, ImportSourceInterface {
    public const PROFILE = 'akaunting-3.3.2-public-rest-json';
    public const VERSION = '3.3.2';
    public const MAX_JSON_BYTES = 8388608;
    public const MAX_INSTANCES = 100;
    public const MAX_ROWS = 20000;
    public const MAX_PAGES_PER_COLLECTION = 200;
    public const MAX_PAGE_ROWS = 250;
    private const MAX_LINES_PER_BILL = 100;

    /** Resources with an observed REST layout (bill_lines are nested in bills). */
    private const SUPPORTED = ['accounts', 'categories', 'items', 'contacts', 'transactions',
        'bills', 'bill_lines', 'invoices', 'invoice_lines', 'taxes', 'transfers', 'reconciliations'];
    /**
     * Observed only as empty lists: any row has an unverified layout. Invoices left this list once the
     * sales layout was qualified against akaunting 3.3.2 (resource and model schema, see README); other
     * invoice-adjacent layouts (taxes, transfers, reconciliations) remain unverified.
     */
    private const EMPTY_ONLY = ['taxes', 'transfers', 'reconciliations'];
    /** Derived collections: lines exist only nested in their parent documents. */
    private const DERIVED = ['bill_lines', 'invoice_lines'];
    /** Document collections with nested `items.data` lines, and the derived line collection of each. */
    private const DOCUMENTS = ['bills' => ['bill', 'bill_lines'], 'invoices' => ['invoice', 'invoice_lines']];
    private const UNVERIFIED = ['reports', 'attachments', 'fiscal_artifacts', 'companies', 'currencies'];
    private const REFERENCES = [
        'categories' => ['parent_id' => 'categories'],
        'items' => ['category_id' => 'categories'],
        'transactions' => ['account_id' => 'accounts', 'category_id' => 'categories',
            'contact_id' => 'contacts', 'document_id' => 'bills'],
        'bills' => ['category_id' => 'categories', 'contact_id' => 'contacts'],
        // Observed invoice document fields (Document resource, 3.3.2): contact_id and category_id.
        'invoices' => ['category_id' => 'categories', 'contact_id' => 'contacts'],
    ];

    private string $cutoff;
    private string $snapshotId;
    /** @var list<string> */
    private array $declaredUnavailable;
    /** @var array<string,array<string,array{status:string,rows:list<array<string,mixed>>,total:?int}>> */
    private array $data = [];
    private int $rowBudget = self::MAX_ROWS;

    /** @param array<string,mixed> $bundle */
    public function __construct(array $bundle) {
        $allowed = ['profile', 'sourceVersion', 'cutoff', 'snapshotId', 'unavailable', 'instances'];
        if (array_diff(array_keys($bundle), $allowed) !== []
            || ($bundle['profile'] ?? null) !== self::PROFILE
            || ($bundle['sourceVersion'] ?? null) !== self::VERSION
            || !is_string($bundle['snapshotId'] ?? null)
            || preg_match('/^[\x21-\x7e]{1,512}$/D', $bundle['snapshotId']) !== 1
            || !$this->validCutoff($bundle['cutoff'] ?? null)
            || !is_array($bundle['instances'] ?? null)
            || $bundle['instances'] === [] || count($bundle['instances']) > self::MAX_INSTANCES) {
            throw new InvalidArgumentException('Unsupported Akaunting export profile');
        }
        $this->cutoff = $bundle['cutoff'];
        $this->snapshotId = $bundle['snapshotId'];
        $unavailable = $bundle['unavailable'] ?? [];
        if (!is_array($unavailable) || !array_is_list($unavailable) || count($unavailable) > 20) {
            throw new InvalidArgumentException('Invalid Akaunting export declaration');
        }
        foreach ($unavailable as $name) {
            if (!is_string($name) || preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $name) !== 1
                || ($name !== 'invoice_lines' && in_array($name, self::SUPPORTED, true)) || $name === 'payments') {
                throw new InvalidArgumentException('Invalid Akaunting export declaration');
            }
        }
        // Legacy exports could declare `invoice_lines` unavailable (it was not a supported name then). It is now a
        // derived collection whose status comes only from the parent `invoices` collection: the declaration is
        // tolerated but neither downgrades a verified parent nor makes the lines look verified.
        $this->declaredUnavailable = array_values(array_unique(array_filter(
            $unavailable, static fn(string $name): bool => $name !== 'invoice_lines')));
        foreach ($bundle['instances'] as $label => $instance) {
            $label = (string)$label;
            if (preg_match('/^[a-z][a-z0-9-]{0,62}:([1-9][0-9]{0,9})$/D', $label, $m) !== 1
                || !is_array($instance) || array_keys($instance) !== ['collections']
                || !is_array($instance['collections'])) {
                throw new InvalidArgumentException('Invalid Akaunting export instance');
            }
            foreach (array_keys($instance['collections']) as $name) {
                if (!in_array($name, self::SUPPORTED, true) || in_array($name, self::DERIVED, true)) {
                    throw new InvalidArgumentException('Unsupported Akaunting export collection');
                }
            }
            $this->data[$label] = $this->parseInstance($label, $m[1], $instance['collections']);
        }
        ksort($this->data, SORT_STRING);
    }

    public static function fromJson(string $json): self {
        if ($json === '' || strlen($json) > self::MAX_JSON_BYTES) {
            throw new InvalidArgumentException('Invalid Akaunting export bundle');
        }
        try {
            // Objects and lists are indistinguishable once decoded as arrays ({} vs []).
            $root = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
            // Ordinary decoding keeps only the last of repeated member names (also when one is written
            // with escapes), silently losing data: ambiguous names are rejected on the text itself.
            if (self::hasRepeatedMember($json) || !self::listFieldsAreArrays($root)) {
                throw new InvalidArgumentException('Invalid Akaunting export bundle');
            }
            $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('Invalid Akaunting export bundle');
        }
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new InvalidArgumentException('Invalid Akaunting export bundle');
        }
        return new self($decoded);
    }

    /**
     * Bundle-less descriptor instance for registry discovery only. It carries
     * no data (every collection is unavailable) and is never used to read.
     */
    public static function provider(): self {
        return new self(['profile' => self::PROFILE, 'sourceVersion' => self::VERSION,
            'cutoff' => '1970-01-01T00:00:00Z', 'snapshotId' => 'akaunting-adapter-descriptor',
            'instances' => ['akaunting:1' => ['collections' => []]]]);
    }

    public function sourceId(): string {
        return 'akaunting';
    }

    public function contractVersion(): int {
        return 1;
    }

    public function appId(): string {
        return 'librefinance_akaunting';
    }

    public function formats(): array {
        return [self::PROFILE];
    }

    public function capabilities(): array {
        return ['librefinance_import'];
    }

    public function createSource(string $format, string $bundleJson): DiscoverySource {
        if ($format !== self::PROFILE) {
            throw new InvalidArgumentException('Unsupported Akaunting export profile');
        }
        return self::fromJson($bundleJson);
    }

    /**
     * True when any JSON object repeats a member name, comparing names after unescaping
     * ("a" and "a" are the same name). The text must already be syntactically valid
     * and depth/size bounded; one linear pass, memory bounded by the input size.
     */
    private static function hasRepeatedMember(string $json): bool {
        $length = strlen($json);
        /** @var list<?array{keys:array<string,true>,expect:bool}> $stack */
        $stack = [];
        for ($i = 0; $i < $length; $i++) {
            $c = $json[$i];
            if ($c === '{') {
                $stack[] = ['keys' => [], 'expect' => true];
            } elseif ($c === '[') {
                $stack[] = null;
            } elseif ($c === '}' || $c === ']') {
                array_pop($stack);
            } elseif ($c === ',') {
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top] !== null) {
                    $stack[$top]['expect'] = true;
                }
            } elseif ($c === '"') {
                $start = $i;
                for ($i++; $i < $length && $json[$i] !== '"'; $i++) {
                    if ($json[$i] === '\\') {
                        $i++;
                    }
                }
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top] !== null && $stack[$top]['expect']) {
                    $stack[$top]['expect'] = false;
                    $name = json_decode(substr($json, $start, $i - $start + 1), false, 2);
                    if (!is_string($name)) {
                        return true;
                    }
                    // Prefix keeps numeric-looking names from being coerced to integer keys.
                    if (isset($stack[$top]['keys']['k' . $name])) {
                        return true;
                    }
                    $stack[$top]['keys']['k' . $name] = true;
                }
            }
        }
        return false;
    }

    /**
     * Rejects a JSON object where the profile defines a list, at those schema locations only:
     * unavailable, instances.*.collections.*.pages, pages[].data and bills rows' items.data.
     * Unknown members (e.g. a row's own "data") are preserved-only and never inspected.
     * Other shape errors are left to the constructor.
     */
    private static function listFieldsAreArrays(mixed $root): bool {
        if (!$root instanceof \stdClass) {
            return true;
        }
        if (($root->unavailable ?? null) instanceof \stdClass) {
            return false;
        }
        $instances = $root->instances ?? null;
        if (!$instances instanceof \stdClass) {
            return true;
        }
        foreach (get_object_vars($instances) as $instance) {
            $collections = $instance instanceof \stdClass ? ($instance->collections ?? null) : null;
            if (!$collections instanceof \stdClass) {
                continue;
            }
            foreach (get_object_vars($collections) as $resource => $collection) {
                $pages = $collection instanceof \stdClass ? ($collection->pages ?? null) : null;
                if ($pages instanceof \stdClass) {
                    return false;
                }
                foreach (is_array($pages) ? $pages : [] as $page) {
                    $rows = $page instanceof \stdClass ? ($page->data ?? null) : null;
                    if ($rows instanceof \stdClass) {
                        return false;
                    }
                    if (!isset(self::DOCUMENTS[(string)$resource])) {
                        continue;
                    }
                    foreach (is_array($rows) ? $rows : [] as $row) {
                        $envelope = $row instanceof \stdClass ? ($row->items ?? null) : null;
                        if ($envelope instanceof \stdClass && ($envelope->data ?? null) instanceof \stdClass) {
                            return false;
                        }
                    }
                }
            }
        }
        return true;
    }

    public function describe(): array {
        $resources = [];
        foreach (self::SUPPORTED as $resource) {
            $resources[$resource] = 'supported';
        }
        foreach (array_merge(self::UNVERIFIED, $this->declaredUnavailable) as $resource) {
            $resources[$resource] = 'missing_capability';
        }
        // Same rows as expense transactions linked by document_id; never counted twice.
        $resources['payments'] = 'excluded';
        return ['sourceSystem' => 'akaunting', 'sourceVersion' => self::VERSION,
            'cutoff' => $this->cutoff, 'snapshotId' => $this->snapshotId, 'resources' => $resources,
            'features' => ['rest_json_profile' => true, 'manual_spreadsheet_export' => false,
                'invoice_layout_verified' => true, 'payments_linked_to_transactions' => true]];
    }

    public function workspaces(string $snapshotId, ?string $cursor, int $limit): DiscoveryPage {
        if ($snapshotId !== $this->snapshotId) {
            return new DiscoveryPage('ok', $this->snapshotId);
        }
        $ids = array_map('strval', array_keys($this->data));
        return $this->slice($ids, $cursor, $limit, count($ids), array_map(
            static fn(string $id): array => ['id' => $id], $ids));
    }

    public function records(string $snapshotId, string $workspaceId, string $resource,
        ?string $cursor, int $limit): DiscoveryPage {
        if ($snapshotId !== $this->snapshotId) {
            return new DiscoveryPage('ok', $this->snapshotId);
        }
        if (!isset($this->data[$workspaceId])) {
            return new DiscoveryPage('unavailable', $this->snapshotId);
        }
        if (!in_array($resource, self::SUPPORTED, true)) {
            return new DiscoveryPage('missing_capability', $this->snapshotId);
        }
        $collection = $this->data[$workspaceId][$resource];
        if ($collection['status'] !== 'ok') {
            return new DiscoveryPage($collection['status'], $this->snapshotId);
        }
        return $this->slice($collection['rows'], $cursor, $limit, $collection['total'], $collection['rows']);
    }

    /**
     * Status codes only; never record values, cursors, file content or exceptions.
     * @return array<string,array<string,string>>
     */
    public function diagnostics(): array {
        $out = [];
        foreach ($this->data as $label => $resources) {
            foreach ($resources as $resource => $collection) {
                $out[(string)$label][$resource] = $collection['status'];
            }
        }
        return $out;
    }

    /**
     * @param list<mixed> $items
     * @param list<array<string,mixed>> $records
     */
    private function slice(array $items, ?string $cursor, int $limit, ?int $total, array $records): DiscoveryPage {
        $count = count($items);
        if ($limit < 1 || $limit > self::MAX_PAGE_ROWS
            || ($cursor !== null && preg_match('/^(0|[1-9][0-9]{0,5})$/D', $cursor) !== 1)
            || ($cursor !== null && (int)$cursor > $count)) {
            return new DiscoveryPage('invalid_response', $this->snapshotId);
        }
        $offset = $cursor === null ? 0 : (int)$cursor;
        $page = array_slice($records, $offset, $limit);
        $next = $offset + count($page);
        return new DiscoveryPage('ok', $this->snapshotId, $page, $next < $count ? (string)$next : null, $total);
    }

    private function validCutoff(mixed $date): bool {
        if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $date) !== 1) {
            return false;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $date, new DateTimeZone('UTC'));
        return $parsed !== false && $parsed->format('Y-m-d\TH:i:s\Z') === $date;
    }

    /**
     * @param array<mixed> $collections
     * @return array<string,array{status:string,rows:list<array<string,mixed>>,total:?int}>
     */
    private function parseInstance(string $label, string $company, array $collections): array {
        $out = [];
        $lines = [];
        foreach (self::SUPPORTED as $resource) {
            if (in_array($resource, self::DERIVED, true)) {
                continue;
            }
            if (!array_key_exists($resource, $collections)) {
                // Missing file/collection: unavailable, never a verified empty one.
                $out[$resource] = ['status' => 'unavailable', 'rows' => [], 'total' => null];
                continue;
            }
            try {
                [$rows, $total, $resourceLines] = $this->parseCollection($resource, $collections[$resource], $label, $company);
                $out[$resource] = ['status' => 'ok', 'rows' => $rows, 'total' => $total];
                if (isset(self::DOCUMENTS[$resource])) {
                    $lines[$resource] = $resourceLines;
                }
            } catch (DomainException $e) {
                $out[$resource] = ['status' => $e->getMessage(), 'rows' => [], 'total' => null];
            }
        }
        // A line collection is exactly as complete as its parent document collection; never empty by default.
        foreach (self::DOCUMENTS as $documents => [, $derived]) {
            $parent = $out[$documents];
            if ($parent['status'] !== 'ok') {
                $out[$derived] = ['status' => $parent['status'], 'rows' => [], 'total' => null];
                continue;
            }
            $ids = [];
            foreach ($lines[$documents] ?? [] as $line) {
                $ids[$line['id']] = true;
            }
            $out[$derived] = count($ids) !== count($lines[$documents] ?? [])
                ? ['status' => 'invalid_response', 'rows' => [], 'total' => null]
                : ['status' => 'ok', 'rows' => $lines[$documents] ?? [], 'total' => count($lines[$documents] ?? [])];
        }
        return $out;
    }

    /**
     * @return array{list<array<string,mixed>>,?int,list<array<string,mixed>>}
     */
    private function parseCollection(string $resource, mixed $collection, string $label, string $company): array {
        if (!is_array($collection) || array_keys($collection) !== ['pages'] || !is_array($collection['pages'])
            || !array_is_list($collection['pages']) || $collection['pages'] === []
            || count($collection['pages']) > self::MAX_PAGES_PER_COLLECTION) {
            throw new DomainException('invalid_response');
        }
        $byCursor = [];
        foreach ($collection['pages'] as $page) {
            if (!is_array($page) || array_diff(array_keys($page), ['cursor', 'next', 'total', 'data']) !== []
                || !array_key_exists('cursor', $page) || !array_key_exists('next', $page)
                || !array_key_exists('data', $page) || !is_array($page['data'])
                || !array_is_list($page['data']) || count($page['data']) > self::MAX_PAGE_ROWS) {
                throw new DomainException('invalid_response');
            }
            foreach (['cursor', 'next'] as $field) {
                if ($page[$field] !== null && (!is_string($page[$field])
                    || preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $page[$field]) !== 1)) {
                    throw new DomainException('invalid_response');
                }
            }
            if (isset($page['total']) && (!is_int($page['total']) || $page['total'] < 0)) {
                throw new DomainException('invalid_response');
            }
            $key = $page['cursor'] === null ? '' : 'c:' . $page['cursor'];
            if (isset($byCursor[$key])) {
                throw new DomainException('invalid_response');
            }
            $byCursor[$key] = $page;
        }
        $key = '';
        $seen = [];
        $rows = [];
        $lines = [];
        $ids = [];
        $total = null;
        while (true) {
            // A missing first/continuation page or a loop is truncation, not emptiness.
            if (!isset($byCursor[$key]) || isset($seen[$key])) {
                throw new DomainException('truncated');
            }
            $seen[$key] = true;
            $page = $byCursor[$key];
            $declared = $page['total'] ?? null;
            if ($declared !== null) {
                if ($total !== null && $total !== $declared) {
                    throw new DomainException('invalid_response');
                }
                $total = $declared;
            }
            foreach ($page['data'] as $raw) {
                [$row, $rowLines] = $this->row($resource, $raw, $label, $company);
                if (isset($ids[$row['id']])) {
                    throw new DomainException('invalid_response');
                }
                if (--$this->rowBudget < 0) {
                    throw new InvalidArgumentException('Akaunting export exceeds the row limit');
                }
                $ids[$row['id']] = true;
                $rows[] = $row;
                foreach ($rowLines as $line) {
                    if (--$this->rowBudget < 0) {
                        throw new InvalidArgumentException('Akaunting export exceeds the row limit');
                    }
                    $lines[] = $line;
                }
            }
            if ($page['next'] === null) {
                break;
            }
            $key = 'c:' . $page['next'];
        }
        if (count($seen) !== count($byCursor)) {
            throw new DomainException('invalid_response');
        }
        if ($total !== null && count($rows) !== $total) {
            throw new DomainException('truncated');
        }
        return [$rows, $total, $lines];
    }

    /** @return array{array<string,mixed>,list<array<string,mixed>>} */
    private function row(string $resource, mixed $raw, string $label, string $company): array {
        if (!is_array($raw)) {
            throw new DomainException('invalid_response');
        }
        if (in_array($resource, self::EMPTY_ONLY, true)) {
            // Observed only empty; a row would require an unverified layout.
            throw new DomainException('unsupported');
        }
        $native = $this->nativeId($raw['id'] ?? null);
        $this->sameCompany($raw, $company);
        if ($resource === 'invoices' && ($raw['type'] ?? null) !== 'invoice') {
            // Only the observed sales document layout is interpreted; anything else keeps the legacy refusal.
            throw new DomainException('unsupported');
        }
        $fields = self::REFERENCES[$resource] ?? [];
        foreach (array_keys($fields) as $field) {
            if (!array_key_exists($field, $raw)) {
                throw new DomainException('invalid_response');
            }
        }
        if ($resource === 'transactions') {
            foreach (['type', 'parent_id', 'split_id'] as $field) {
                if (!array_key_exists($field, $raw)) {
                    throw new DomainException('invalid_response');
                }
            }
            if (!in_array($raw['type'], ['income', 'expense'], true)
                || $raw['parent_id'] !== null || $raw['split_id'] !== null) {
                throw new DomainException('unsupported');
            }
            // Akaunting requires both on store; a null cannot be checked as a link.
            if ($raw['account_id'] === null || $raw['category_id'] === null) {
                throw new DomainException('invalid_response');
            }
            // document_id is only verified for bill payments; invoice-linked income is not in this profile.
            if ($raw['type'] === 'income' && $raw['document_id'] !== null) {
                throw new DomainException('unsupported');
            }
        } elseif ($resource === 'contacts') {
            if (!in_array($raw['type'] ?? null, ['customer', 'vendor'], true)) {
                throw new DomainException('unsupported');
            }
        } elseif (isset(self::DOCUMENTS[$resource])) {
            if (($raw['type'] ?? null) !== self::DOCUMENTS[$resource][0]) {
                throw new DomainException('unsupported');
            }
            // Akaunting 3.3.2 document resources nest lines as {"items": {"data": [...]}}.
            if (!is_array($raw['items'] ?? null) || array_keys($raw['items']) !== ['data']
                || !is_array($raw['items']['data']) || !array_is_list($raw['items']['data'])
                || count($raw['items']['data']) > self::MAX_LINES_PER_BILL) {
                throw new DomainException('invalid_response');
            }
        }
        $references = [];
        foreach ($fields as $field => $target) {
            if ($raw[$field] !== null) {
                $references[] = ['resource' => $target,
                    'id' => $this->identity($label, $target, $this->nativeId($raw[$field]))];
            }
        }
        $lines = [];
        if (isset(self::DOCUMENTS[$resource])) {
            $derived = self::DOCUMENTS[$resource][1];
            foreach ($raw['items']['data'] as $line) {
                if (!is_array($line) || !array_key_exists('item_id', $line)
                    || $this->nativeId($line['document_id'] ?? null) !== $native) {
                    throw new DomainException('invalid_response');
                }
                $lineId = $this->nativeId($line['id'] ?? null);
                $this->sameCompany($line, $company);
                $lineRefs = [['resource' => $resource, 'id' => $this->identity($label, $resource, $native)]];
                if ($line['item_id'] !== null) {
                    $lineRefs[] = ['resource' => 'items',
                        'id' => $this->identity($label, 'items', $this->nativeId($line['item_id']))];
                }
                $lines[] = ['id' => $this->identity($label, $derived, $lineId), 'references' => $lineRefs];
            }
        }
        return [['id' => $this->identity($label, $resource, $native), 'references' => $references], $lines];
    }

    /** @param array<mixed> $raw */
    private function sameCompany(array $raw, string $company): void {
        if (array_key_exists('company_id', $raw) && $this->nativeId($raw['company_id']) !== $company) {
            throw new DomainException('invalid_response');
        }
    }

    private function identity(string $label, string $resource, string $native): string {
        return $label . ':' . $resource . ':' . $native;
    }

    private function nativeId(mixed $value): string {
        if (is_int($value) && $value > 0) {
            return (string)$value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,18}$/D', $value) === 1) {
            return $value;
        }
        throw new DomainException('invalid_response');
    }
}
