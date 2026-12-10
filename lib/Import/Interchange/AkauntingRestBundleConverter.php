<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Interchange;

use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\BundleRepacker;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use JsonException;
use OCA\LibreFinanceAkaunting\Import\Source\AkauntingRestExportSource;
use OCA\LibreFinance\Import\Source\SourceSystem;
use stdClass;

/**
 * Pure, offline, in-memory conversion of the decoded
 * `akaunting-3.3.2-public-rest-json` bundle into the existing
 * `librefinance.interchange.v1` transport. No network, DB, ledger or
 * filesystem access. It grants no source authorization and no apply
 * authority, and it makes no completeness or financial-equivalence claim.
 *
 * Structural checks (profile, version, namespaced instance labels, page
 * chains, totals, duplicate IDs, empty-only resources) are delegated to
 * AkauntingRestExportSource and are neither re-implemented nor loosened.
 * Everything else the export cannot prove (currency, scale, attachment bytes,
 * explicit record versions) is caller-supplied evidence that is only checked,
 * never invented. Error codes never contain source values.
 *
 * Evidence: [
 *   'instanceId' => string,   // stable source identity chosen by the caller, never derived from the roster
 *   'snapshotId' => string, 'cutoff' => string,    // must equal the bundle's (snapshotId: interchange-safe ID)
 *   'money' => [<instance>:<company> => [<source resource> => ['currency' => 'USD', 'scale' => 2]]],
 *   'versions' => [<instance>:<company> => [<source resource> => [<native id> => <version>]]],  // optional
 *   'artifacts' => [<artifact id> => ['workspaceId' => <instance>:<company>,
 *       'record' => '<instance>:<company>:<resource>:<native id>', 'role' => string,
 *       'mediaType' => string, 'bytes' => string, 'sha256' => ?string]],               // optional
 * ]
 * Money values must be exact decimal strings or integers; JSON floats are rejected.
 *
 * The manifest declares only complete/empty resources so the validator can
 * report `complete`. Resources the export cannot supply (reports, attachments,
 * fiscal_artifacts, companies, currencies, declared-unavailable names and
 * never-supplied empty-only collections) are returned in `unavailable`, never
 * as empty. A never-supplied data collection fails closed.
 */
final class AkauntingRestBundleConverter {
    private const MAX_CHUNK_RECORDS = 250;
    private const MAX_CHUNK_BYTES = 1048576;
    private const MAX_ARTIFACT_BYTES = 4194304;
    /** The validator's 16 MiB aggregate limit; the final inspection still adds chunk and manifest bytes. */
    private const MAX_ARTIFACT_TOTAL_BYTES = 16777216;
    private const DATA = ['accounts', 'categories', 'items', 'contacts', 'transactions', 'bills'];
    private const EMPTY_ONLY = ['invoices', 'taxes', 'transfers', 'reconciliations'];
    /**
     * Sales documents (akaunting 3.3.2 Document resource, type `invoice`) and their derived lines. Only a nonempty
     * invoice collection is converted; an empty one keeps the legacy empty-only handling, a missing one stays
     * `unavailable`. These neutral resources are appended after ORDER so legacy manifests are unchanged.
     */
    private const SALES = ['invoices', 'invoice_lines'];
    private const ALWAYS_UNAVAILABLE = ['reports', 'attachments', 'fiscal_artifacts', 'companies', 'currencies'];
    /** Neutral resources in dependency order: parents precede children. */
    private const ORDER = ['accounts', 'categories', 'items', 'contacts', 'bills', 'bill_lines', 'settlements'];
    private const COMMON = ['company_id', 'created_at', 'updated_at', 'deleted_at', 'enabled'];
    private const SECRET_KEY = '/password|passphrase|secret|credential|token|private[._-]?key|api[._-]?key|authorization[._-]?header/';
    /** field => [target resource, role, type] */
    private const CONFIG = [
        'accounts' => ['kind' => 'master_data', 'money' => ['opening_balance', 'current_balance'],
            'known' => ['name', 'type', 'currency_code'], 'refs' => [], 'currencyRequired' => false],
        'categories' => ['kind' => 'master_data', 'money' => [], 'known' => ['name', 'type'],
            'refs' => ['parent_id' => ['categories', 'parent_category', 'reference']], 'currencyRequired' => false],
        'items' => ['kind' => 'master_data', 'money' => ['sale_price', 'purchase_price'], 'known' => ['name', 'type'],
            'refs' => ['category_id' => ['categories', 'category', 'reference']], 'currencyRequired' => false],
        'contacts' => ['kind' => 'master_data', 'money' => [],
            'known' => ['name', 'type', 'currency_code', 'reference', 'user_id'], 'refs' => [], 'currencyRequired' => false],
        'transactions' => ['kind' => 'settlement', 'money' => ['amount'],
            'known' => ['type', 'number', 'paid_at', 'currency_code', 'currency_rate', 'payment_method', 'reference',
                'parent_id', 'split_id'],
            'refs' => ['account_id' => ['accounts', 'account', 'reference'],
                'category_id' => ['categories', 'category', 'reference'],
                'contact_id' => ['contacts', 'contact', 'reference'],
                'document_id' => ['bills', 'bill', 'parent']], 'currencyRequired' => true],
        'bills' => ['kind' => 'commercial_document', 'money' => ['amount'],
            'known' => ['type', 'document_number', 'status', 'issued_at', 'due_at', 'currency_code', 'currency_rate'],
            'refs' => ['category_id' => ['categories', 'category', 'reference'],
                'contact_id' => ['contacts', 'contact', 'reference']], 'currencyRequired' => true],
        'bill_lines' => ['kind' => 'commercial_document', 'money' => ['price', 'total'], 'known' => ['name'],
            'refs' => ['document_id' => ['bills', 'bill', 'parent'], 'item_id' => ['items', 'item', 'reference']],
            // Line money has no currency of its own: it must agree with the parent bill's currency_code.
            'currencyRequired' => true],
        // Observed 3.3.2 invoice document: same Document resource as bills; status/dates/discounts are preserved
        // as observed evidence only and are never interpreted as settlement or posting facts.
        'invoices' => ['kind' => 'commercial_document', 'money' => ['amount'],
            'known' => ['type', 'document_number', 'status', 'issued_at', 'due_at', 'currency_code', 'currency_rate'],
            'refs' => ['category_id' => ['categories', 'category', 'reference'],
                'contact_id' => ['contacts', 'contact', 'reference']], 'currencyRequired' => true],
        // DocumentItem exposes price and total only: quantity and discount_rate are NOT in the observed resource.
        'invoice_lines' => ['kind' => 'commercial_document', 'money' => ['price', 'total'], 'known' => ['name'],
            'refs' => ['document_id' => ['invoices', 'invoice', 'parent'], 'item_id' => ['items', 'item', 'reference']],
            'currencyRequired' => true],
    ];

    /** Most empty-object paths retained for one export; more is rejected before memory can be exhausted. */
    private const MAX_EMPTY_PATHS = 20000;
    /** Member names remembered per oversized preserved object for duplicate detection. */
    private const MAX_OVERFLOW_NAMES = 4096;
    /** Mirrors the adapter's private per-bill line limit (AkauntingRestExportSource::MAX_LINES_PER_BILL). */
    private const MAX_LINES_PER_BILL = 100;
    private int $versionsSeen = 0;
    /** Bundle cutoff as a UTC `Z` instant, set by checkEvidence(); bounds fractional-second timestamps. */
    private ?string $cutoffUtc = null;
    private bool $shapesKnown = false;
    /** Running JSON-size estimate of the record being built, reset by record(). */
    private int $recordBytes = 0;

    public function __construct(
        private readonly BundleValidator $validator = new BundleValidator(),
        private readonly BundleRepacker $repacker = new BundleRepacker(new BundleValidator()),
    ) {
    }

    /**
     * Converts raw JSON text. The source adapter's JSON shape check runs first, so an object where the
     * profile defines a list is rejected, and an object whose keys look like a list ({"0":..}) is rejected
     * because associative decoding would make it indistinguishable from a real list.
     * @param array<string,mixed> $evidence
     * @return array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>,
     *     inspection:array<string,mixed>,unavailable:array<string,array<string,string>>}
     * @throws DomainException With a stable code and never a source value.
     */
    public function convertJson(string $json, array $evidence): array {
        try {
            // Byte and syntax checks first, then repeated members, then the decoded profile checks.
            if ($json === '' || strlen($json) > AkauntingRestExportSource::MAX_JSON_BYTES) {
                $this->fail('akaunting_export_rejected');
            }
            // Syntax and depth only, without building a tree, so an empty-object overflow is rejected
            // before any decoded allocation.
            if (!json_validate($json, 32)) {
                $this->fail('akaunting_export_rejected');
            }
            // Decoding collapses repeated member names and loses {} vs [] and big integer tokens, so the text
            // itself is scanned once; the single authoritative decode below is then patched, never repeated.
            $scan = $this->scanJson($json);
            if (!$scan['duplicate']) {
                if ($scan['pageOverflow']) {
                    $this->fail('akaunting_collection_invalid_response');
                }
                if ($scan['overflow']) {
                    // Rejected from the scan alone: the object tree of such an export is never built.
                    $this->fail('akaunting_field_not_representable');
                }
                if ($scan['objectForList']) {
                    $this->fail('akaunting_export_rejected');
                }
                // A scalar root is rejected after the decode as a shape error, as before.
                $container = in_array(ltrim($json, " \t\r\n")[0] ?? '', ['{', '['], true);
                if ($container && $scan['listLike']) {
                    $this->fail('akaunting_field_shape_ambiguous');
                }
                if ($container && $scan['badBig']) {
                    // Integer tokens beyond the native int range outside a scalar money field: no decode.
                    $this->fail('akaunting_field_not_representable');
                }
                // Integer tokens beyond the native int range keep their digits; the scan has already rejected
                // every such token outside a scalar money field.
                $bundle = json_decode($json, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            }
        } catch (InvalidArgumentException|JsonException) {
            $this->fail('akaunting_export_rejected');
        }
        if ($scan['duplicate']) {
            $this->fail('akaunting_duplicate_member');
        }
        if ($scan['listLike'] || !is_array($bundle)) {
            $this->fail('akaunting_field_shape_ambiguous');
        }
        if ($scan['badBig']) {
            $this->fail('akaunting_field_not_representable');
        }
        return $this->convertBundle($bundle, $evidence, $scan['empties']);
    }

    /**
     * Scans already syntactically valid JSON text for an object that repeats a member name.
     * Names are compared after unescaping, so "a" and "a" collide. The same pass reports list-like objects,
     * big integer tokens outside scalar money fields, and the paths of empty objects inside rows.
     * @return array{duplicate:bool,listLike:bool,badBig:bool,overflow:bool,pageOverflow:bool,objectForList:bool,empties:list<list<string|int>>}
     */
    private function scanJson(string $json): array {
        $result = ['duplicate' => false, 'listLike' => false, 'badBig' => false, 'overflow' => false, 'pageOverflow' => false, 'objectForList' => false, 'empties' => []];
        $length = strlen($json);
        $stack = [];
        $overflow = false;
        $retained = 0;
        $totalRows = 0;
        $expectKey = false;
        for ($i = 0; $i < $length; ++$i) {
            $char = $json[$i];
            if ($char === '{' || $char === '[') {
                $frame = ['list' => $char === '[', 'keys' => [], 'key' => null, 'index' => 0];
                // Structural pages are bounded by the source adapter. Check
                // before either decoder allocates potentially millions of objects.
                // The same bound covers pages[].data rows and a bill's items.data lines.
                $depth = count($stack);
                if ($depth === 1 || $depth === 5 || $depth === 7 || $depth === 10) {
                    $path = $this->jsonPath($stack);
                    $limit = null;
                    if ($depth === 1) {
                        $listLocation = $path[0] === 'unavailable';
                    } else {
                        $listLocation = false;
                        if ($path[0] === 'instances' && $path[2] === 'collections' && $path[4] === 'pages') {
                            if ($depth === 5) {
                                $listLocation = true;
                                $limit = AkauntingRestExportSource::MAX_PAGES_PER_COLLECTION;
                            } elseif ($depth === 7 && $path[6] === 'data' && is_int($path[5])) {
                                $listLocation = true;
                                $limit = AkauntingRestExportSource::MAX_PAGE_ROWS;
                            } elseif ($depth === 10 && in_array($path[3], ['bills', 'invoices'], true) && is_int($path[5])
                                && $path[6] === 'data' && is_int($path[7]) && $path[8] === 'items'
                                && $path[9] === 'data') {
                                $listLocation = true;
                                $limit = self::MAX_LINES_PER_BILL;
                            }
                        }
                    }
                    if ($listLocation && $char === '{') {
                        // The profile defines a list here; an object is rejected as the adapter does.
                        $result['objectForList'] = true;
                    }
                    if ($listLocation && $char === '[') {
                        $frame['limit'] = $limit;
                        // Rows and bill lines share one export-wide budget in the adapter.
                        $frame['rows'] = $depth === 7 || $depth === 10;
                    }
                }
                $stack[] = $frame;
                $expectKey = $char === '{';
            } elseif ($char === '}' || $char === ']') {
                $frame = array_pop($stack);
                if ($char === ']' && ($frame['rows'] ?? false)) {
                    // Entries are commas plus one, unless the list is empty ('[' directly before ']').
                    $back = $i - 1;
                    while ($back >= 0 && ($json[$back] === ' ' || $json[$back] === "\t" || $json[$back] === "\n"
                        || $json[$back] === "\r")) {
                        --$back;
                    }
                    $totalRows += $json[$back] === '[' ? 0 : $frame['index'] + 1;
                    if ($totalRows > AkauntingRestExportSource::MAX_ROWS) {
                        $result['pageOverflow'] = true;
                    }
                }
                if ($char === '}' && $frame !== null && !$frame['list']) {
                    if ($frame['keys'] === []) {
                        // An empty object below a row member must stay an object ({} is not []).
                        $path = $this->jsonPath($stack);
                        $located = $this->rowPath($path);
                        if ($located !== null) {
                            // A list or object inside a preserved field holds at most 64 entries, so more empty
                            // objects in one such container can never be valid. A row member itself (depth 0)
                            // is a separate output key, not an entry of a container, so it is not counted there.
                            // Retained paths are also capped for the whole export so memory stays bounded.
                            if (!$overflow) {
                                // The count lives on the still-open parent frame, so no ancestor path is copied.
                                $top = array_key_last($stack);
                                $owned = 0;
                                if ($located['depth'] > 0 && $top !== null) {
                                    $owned = ($stack[$top]['empties'] ?? 0) + 1;
                                    $stack[$top]['empties'] = $owned;
                                }
                                if (++$retained > self::MAX_EMPTY_PATHS || $owned > 64) {
                                    // Keep scanning names so a repeated member is still reported first, but
                                    // drop all empty-object bookkeeping: the export is rejected anyway.
                                    $result['badBig'] = true;
                                    $result['overflow'] = true;
                                    $result['empties'] = [];
                                    $overflow = true;
                                } else {
                                    $result['empties'][] = $path;
                                }
                            }
                        }
                    } elseif ($this->isListKeySet(array_keys($frame['keys']))) {
                        $result['listLike'] = true;
                    }
                }
                $expectKey = false;
            } elseif ($char === ',') {
                $top = array_key_last($stack);
                if ($top !== null && $stack[$top]['list']) {
                    ++$stack[$top]['index'];
                    if (isset($stack[$top]['limit']) && $stack[$top]['index'] >= $stack[$top]['limit']) {
                        $result['pageOverflow'] = true;
                    }
                    // A preserved list holds at most 64 entries (the validator's limit). A wider one inside a row
                    // member is rejected from the text alone, before any decoded allocation.
                    if ($stack[$top]['index'] >= 64
                        && $this->rowPath($this->jsonPath(array_slice($stack, 0, -1))) !== null) {
                        $result['overflow'] = true;
                        $result['empties'] = [];
                        $overflow = true;
                    }
                }
                $expectKey = $top !== null && !$stack[$top]['list'];
            } elseif ($char === '"') {
                $start = $i;
                for (++$i; $i < $length && $json[$i] !== '"'; ++$i) {
                    if ($json[$i] === '\\') {
                        ++$i;
                    }
                }
                if ($expectKey) {
                    $name = json_decode(substr($json, $start, $i - $start + 1));
                    $top = array_key_last($stack);
                    if (!is_string($name) || $top === null) {
                        $result['duplicate'] = true;
                        return $result;
                    }
                    if ($stack[$top]['full'] ?? false) {
                        // Already beyond 64 members: the export is rejected, so names are retained only up to a
                        // fixed bound (memory stays bounded). A repeat of a retained name is reported as a
                        // duplicate member; names past the bound are counted but not remembered.
                        if (isset($stack[$top]['keys'][$name])) {
                            $result['duplicate'] = true;
                            return $result;
                        }
                        if (count($stack[$top]['keys']) < self::MAX_OVERFLOW_NAMES) {
                            $stack[$top]['keys'][$name] = true;
                        }
                        $stack[$top]['key'] = $name;
                        $expectKey = false;
                        continue;
                    }
                    if (isset($stack[$top]['keys'][$name])) {
                        $result['duplicate'] = true;
                        return $result;
                    }
                    $stack[$top]['keys'][$name] = true;
                    $stack[$top]['key'] = $name;
                    // A preserved object holds at most 64 members (the validator's limit); the row object itself
                    // is not a preserved container and is never limited here.
                    if (count($stack[$top]['keys']) > 64
                        && $this->rowPath($this->jsonPath(array_slice($stack, 0, -1))) !== null) {
                        $result['overflow'] = true;
                        $result['empties'] = [];
                        $overflow = true;
                        // Stop retaining names (memory stays bounded); see MAX_OVERFLOW_NAMES.
                        $stack[$top]['full'] = true;
                    }
                    $expectKey = false;
                }
            } elseif ($char === '-' || ctype_digit($char)) {
                preg_match('/-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/A', $json, $match, 0, $i);
                $token = $match[0] ?? $char;
                $digits = ltrim($token, '-');
                if ($digits !== '' && ctype_digit($digits)) {
                    $max = $token[0] === '-' ? '9223372036854775808' : '9223372036854775807';
                    if (strlen($digits) > 19 || (strlen($digits) === 19 && strcmp($digits, $max) > 0)) {
                        // Only a scalar money field may carry an integer the native int type cannot hold.
                        $field = $this->rowPath($this->jsonPath($stack));
                        if ($field === null || $field['depth'] !== 0
                            || !in_array($field['field'], self::CONFIG[$field['resource']]['money'], true)) {
                            $result['badBig'] = true;
                        }
                    }
                }
                $i += strlen($token) - 1;
            }
        }
        return $result;
    }

    /** True when the member names are exactly 0..n-1, whatever their order (a decoded list-like object). */
    private function isListKeySet(array $keys): bool {
        return $keys !== [] && count(array_filter($keys, 'is_int')) === count($keys)
            && min($keys) === 0 && max($keys) === count($keys) - 1;
    }

    /** @return list<string|int> Current key/index of every open container. */
    private function jsonPath(array $stack): array {
        $path = [];
        foreach ($stack as $frame) {
            $path[] = $frame['list'] ? $frame['index'] : $frame['key'];
        }
        return $path;
    }

    /**
     * Classifies a document path that lies inside a source row (or a bill line): the neutral source resource,
     * the row member name and how deep below that member the path is. Null for structural locations.
     * @param list<string|int|null> $p
     * @return ?array{resource:string,field:string,depth:int}
     */
    private function rowPath(array $p): ?array {
        if (count($p) < 9 || $p[0] !== 'instances' || $p[2] !== 'collections' || $p[4] !== 'pages'
            || $p[6] !== 'data' || !is_string($p[3]) || in_array($p[3], ['bill_lines', 'invoice_lines'], true)
            || !isset(self::CONFIG[$p[3]])
            || !is_int($p[5]) || !is_int($p[7]) || !is_string($p[8])) {
            return null;
        }
        if (in_array($p[3], ['bills', 'invoices'], true) && $p[8] === 'items') {
            if (count($p) < 12 || $p[9] !== 'data' || !is_int($p[10]) || !is_string($p[11])) {
                return null;
            }
            return ['resource' => $p[3] === 'bills' ? 'bill_lines' : 'invoice_lines', 'field' => $p[11],
                'depth' => count($p) - 12];
        }
        return ['resource' => $p[3], 'field' => $p[8], 'depth' => count($p) - 9];
    }

    /**
     * @param array<string,mixed> $bundle Decoded akaunting-3.3.2-public-rest-json bundle.
     * @param array<string,mixed> $evidence Caller-verified evidence (see class comment).
     * @return array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>,
     *     inspection:array<string,mixed>,unavailable:array<string,array<string,string>>}
     * @throws DomainException With a stable code and never a source value.
     */
    public function convert(array $bundle, array $evidence): array {
        return $this->convertBundle($bundle, $evidence, null);
    }

    /**
     * @param array<string,mixed> $bundle
     * @param array<string,mixed> $evidence
     * @param ?list<list<string|int>> $emptyObjects Paths of empty JSON objects inside rows (convertJson only);
     *     null when the original JSON shapes are unknown.
     * @return array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>,
     *     inspection:array<string,mixed>,unavailable:array<string,array<string,string>>}
     */
    private function convertBundle(array $bundle, array $evidence, ?array $emptyObjects): array {
        try {
            $source = new AkauntingRestExportSource($bundle);
        } catch (InvalidArgumentException) {
            $this->fail('akaunting_export_rejected');
        }
        $this->versionsSeen = 0;
        // Only decoded JSON text still knows whether an empty value was {} or []; a bare array does not.
        $this->shapesKnown = $emptyObjects !== null;
        // The adapter has validated the plain decode; only now do preserved empty objects become objects.
        foreach ($emptyObjects ?? [] as $path) {
            $ref = &$bundle;
            foreach ($path as $step) {
                if (!is_array($ref) || !array_key_exists($step, $ref)) {
                    unset($ref);
                    $this->fail('akaunting_field_shape_ambiguous');
                }
                $ref = &$ref[$step];
            }
            $ref = new stdClass();
            unset($ref);
        }
        $rowBundle = $bundle;
        $meta = $source->describe();
        if (!SourceSystem::valid($meta['sourceSystem'])) {
            $this->fail('akaunting_export_rejected');
        }
        // The wire format is narrower than the adapter's snapshot ID; never rewrite it silently.
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $bundle['snapshotId']) !== 1) {
            $this->fail('akaunting_snapshot_id_unsupported');
        }
        $labels = array_map('strval', array_keys($bundle['instances']));
        sort($labels, SORT_STRING);
        $ev = $this->checkEvidence($bundle, $labels, $evidence);
        $diagnostics = $source->diagnostics();

        $rows = [];
        $ids = [];
        $unavailable = [];
        $emptyOnly = [];
        /** @var array<string,bool> Workspaces whose invoice collection is nonempty and converted. */
        $salesPresent = [];
        foreach ($labels as $label) {
            $status = $diagnostics[$label] ?? [];
            foreach (array_merge(self::DATA, ['bill_lines']) as $resource) {
                $state = $status[$resource] ?? 'unavailable';
                if ($state !== 'ok') {
                    $this->fail('akaunting_collection_' . $state);
                }
                $rows[$label][$resource] = $resource === 'bill_lines'
                    ? $this->lines($rows[$label]['bills'])
                    : $this->flatten($rowBundle, $label, $resource);
                foreach ($rows[$label][$resource] as $raw) {
                    $ids[$label][$resource][$this->native($raw['id'] ?? null)] = true;
                }
                if (count($ids[$label][$resource] ?? []) !== count($rows[$label][$resource])) {
                    $this->fail('akaunting_source_disagreement');
                }
            }
            foreach (self::EMPTY_ONLY as $resource) {
                $state = $status[$resource] ?? 'unavailable';
                if ($resource === 'invoices' && $state === 'ok') {
                    $invoices = $this->flatten($rowBundle, $label, 'invoices');
                    if ($invoices !== []) {
                        // The derived line collection must be as complete as its parent; never defaulted to empty.
                        $lineState = $status['invoice_lines'] ?? 'unavailable';
                        if ($lineState !== 'ok') {
                            $this->fail('akaunting_collection_' . $lineState);
                        }
                        if (!$this->shapesKnown) {
                            foreach ($invoices as $invoice) {
                                // A bare empty array may have been {} before decoding: never claim verified-empty lines.
                                if (($invoice['items']['data'] ?? null) === []) {
                                    $this->fail('akaunting_field_shape_ambiguous');
                                }
                            }
                        }
                        $rows[$label]['invoices'] = $invoices;
                        $rows[$label]['invoice_lines'] = $this->lines($invoices);
                        foreach (self::SALES as $sales) {
                            foreach ($rows[$label][$sales] as $raw) {
                                $ids[$label][$sales][$this->native($raw['id'] ?? null)] = true;
                            }
                            if (count($ids[$label][$sales] ?? []) !== count($rows[$label][$sales])) {
                                $this->fail('akaunting_source_disagreement');
                            }
                        }
                        $salesPresent[$label] = true;
                        continue;
                    }
                }
                if ($state === 'unavailable') {
                    $unavailable[$label][$resource] = 'unavailable';
                } elseif ($state === 'ok') {
                    $emptyOnly[$label][] = $resource;
                    if ($resource === 'invoices' && ($status['invoice_lines'] ?? null) === 'ok') {
                        // A verified-empty parent makes the derived lines verified-empty too, so replay against a
                        // snapshot that had lines counts them as absent. A missing parent never reaches this branch.
                        $emptyOnly[$label][] = 'invoice_lines';
                    }
                } else {
                    $this->fail('akaunting_collection_' . $state);
                }
            }
            foreach (array_merge(self::ALWAYS_UNAVAILABLE, array_diff(array_keys($meta['resources']),
                array_keys($meta['resources'], 'supported', true))) as $resource) {
                // A declared name must not collide with a resource this bundle emits (e.g. settlements).
                // The adapter already rejects source-resource names; `settlements` is the remaining neutral name.
                if (in_array($resource, self::ORDER, true)) {
                    $this->fail('akaunting_unavailable_name_ambiguous');
                }
                if ($resource !== 'payments' && !isset($unavailable[$label][$resource])) {
                    $unavailable[$label][$resource] = 'missing_capability';
                }
            }
            ksort($unavailable[$label], SORT_STRING);
        }
        $artifactPlan = $this->artifactPlan($ev['artifacts'], $labels, $ids);

        // Records are encoded as they are built and only the encoded text plus the identity needed for the
        // cross-check is retained, so the aggregate byte budget is enforced before more copies accumulate.
        $built = [];
        $budget = 0;
        foreach ($artifactPlan['entries'] as $entry) {
            $budget += strlen($entry['bytes']);
        }
        foreach ($labels as $label) {
            $billCurrency = ['bills' => [], 'invoices' => []];
            foreach (['bills', 'invoices'] as $documents) {
                foreach ($rows[$label][$documents] ?? [] as $document) {
                    $billCurrency[$documents][$this->native($document['id'])] = $document['currency_code'] ?? null;
                }
            }
            $this->assertEmbeddedPaymentsAgree($rows[$label], $ev['money'][$label]['transactions'] ?? null, $label);
            foreach ($rows[$label] as $resource => $list) {
                foreach ($list as $raw) {
                    [$neutral, $record] = $this->record($label, $resource, $raw, $ids[$label], $ev, $artifactPlan,
                        $billCurrency);
                    $json = $this->encode($record);
                    $budget += strlen($json);
                    if ($budget > 16777216) {
                        $this->fail('akaunting_bundle_too_large');
                    }
                    $built[$label][$neutral][] = ['json' => $json, 'id' => $record['id'],
                        'references' => $record['references']];
                }
            }
        }
        if ($this->versionsSeen !== $ev['versionCount']) {
            $this->fail('akaunting_invalid_evidence');
        }
        $this->verifySourceIdentities($source, $bundle['snapshotId'], $labels, $built, $salesPresent);

        $workspaces = [];
        $descriptors = [];
        $chunks = [];
        $retained = 0;
        foreach ($artifactPlan['entries'] as $entry) {
            $retained += strlen($entry['bytes']);
        }
        foreach ($labels as $label) {
            $resources = [];
            foreach (array_merge(self::ORDER, ($salesPresent[$label] ?? false) ? self::SALES : []) as $neutral) {
                $records = $built[$label][$neutral] ?? [];
                $resources[] = ['resource' => $neutral, 'status' => $records === [] ? 'empty' : 'complete',
                    'count' => count($records)];
                foreach ($this->partition($records, $label, $neutral) as $part) {
                    $id = sprintf('chunk-%03d', count($descriptors) + 1);
                    // The compact encoding is additive: the empty envelope without its closing `]}` plus the records.
                    $prefix = substr($this->encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $id,
                        'workspaceId' => $label, 'resource' => $neutral, 'records' => []]), 0, -2);
                    $bytes = $prefix . implode(',', array_column($part, 'json')) . ']}';
                    // Reject before retaining more than the validator's aggregate budget; inspect() enforces the exact limit.
                    $retained += strlen($bytes);
                    if ($retained > 16777216) {
                        $this->fail('akaunting_bundle_too_large');
                    }
                    $chunks[$id] = $bytes;
                    $descriptors[] = ['id' => $id, 'workspaceId' => $label, 'resource' => $neutral,
                        'count' => count($part), 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
                }
            }
            foreach ($emptyOnly[$label] ?? [] as $resource) {
                $resources[] = ['resource' => $resource, 'status' => 'empty', 'count' => 0];
            }
            $workspaces[] = ['id' => $label, 'resources' => $resources];
        }
        $artifactDescriptors = [];
        $artifactBytes = [];
        foreach ($artifactPlan['entries'] as $id => $entry) {
            $artifactBytes[$id] = $entry['bytes'];
            // PHP turns a numeric string key into an int; the wire ID is always a string.
            $artifactDescriptors[] = ['id' => (string)$id, 'workspaceId' => $entry['workspaceId'],
                'bytes' => strlen($entry['bytes']), 'sha256' => hash('sha256', $entry['bytes']),
                'mediaType' => $entry['mediaType']];
        }
        // Source identity is established by the caller and never derived from the workspace roster.
        $manifest = $this->encode(['format' => BundleValidator::FORMAT,
            'source' => ['system' => $meta['sourceSystem'], 'instanceId' => $ev['instanceId'],
                'version' => $meta['sourceVersion']],
            'snapshotId' => $bundle['snapshotId'], 'cutoff' => $bundle['cutoff'],
            'workspaces' => $workspaces, 'chunks' => $descriptors, 'artifacts' => $artifactDescriptors]);

        $inspection = $this->validator->inspect($manifest, $chunks, $artifactBytes);
        if ($inspection['status'] !== 'complete' || $inspection['applyAuthorized'] !== false
            || $inspection['sourceAttested'] !== false) {
            $this->fail('akaunting_conversion_not_complete');
        }
        return ['manifest' => $manifest, 'chunks' => $chunks, 'artifacts' => $artifactBytes,
            'inspection' => $inspection, 'unavailable' => $unavailable];
    }

    /**
     * Splits records in order so every encoded chunk stays within both the record
     * and the byte limit of the validator. The compact encoding is additive, so the
     * size is the empty envelope plus each record and the separating commas.
     * @param list<array{json:string,id:string,references:list<array<string,mixed>>}> $records
     * @return list<list<array{json:string,id:string,references:list<array<string,mixed>>}>>
     */
    private function partition(array $records, string $label, string $neutral): array {
        // Reserve the longest ID BundleRepacker can assign so a later repartition never overflows the limit.
        $envelope = strlen($this->encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => 'repacked-256',
            'workspaceId' => $label, 'resource' => $neutral, 'records' => []]));
        $parts = [];
        $current = [];
        $size = $envelope;
        foreach ($records as $record) {
            $length = strlen($record['json']);
            if ($envelope + $length > self::MAX_CHUNK_BYTES) {
                $this->fail('akaunting_record_too_large');
            }
            $added = $length + ($current === [] ? 0 : 1);
            if ($current !== [] && (count($current) >= self::MAX_CHUNK_RECORDS || $size + $added > self::MAX_CHUNK_BYTES)) {
                $parts[] = $current;
                $current = [];
                $size = $envelope;
                $added = $length;
            }
            $current[] = $record;
            $size += $added;
        }
        if ($current !== []) {
            $parts[] = $current;
        }
        return $parts;
    }

    /**
     * Lossless repartitioning through the existing BundleRepacker.
     * @param array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>} $converted
     * @return array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>}
     */
    public function repartition(array $converted, int $recordsPerChunk): array {
        return $this->repacker->repack($converted['manifest'], $converted['chunks'], $converted['artifacts'],
            $recordsPerChunk);
    }

    /** @return array{instanceId:string,money:array<string,array<string,array{currency:string,scale:int}>>,
     *     versions:array<string,array<string,array<string,string>>>,artifacts:array<string,mixed>,versionCount:int} */
    private function checkEvidence(array $bundle, array $labels, array $evidence): array {
        if (array_diff(array_keys($evidence), ['instanceId', 'snapshotId', 'cutoff', 'money', 'versions', 'artifacts']) !== []
            || !is_string($evidence['instanceId'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $evidence['instanceId']) !== 1
            || ($evidence['snapshotId'] ?? null) !== $bundle['snapshotId']
            || ($evidence['cutoff'] ?? null) !== $bundle['cutoff']
            || !is_array($evidence['money'] ?? null)) {
            $this->fail('akaunting_invalid_evidence');
        }
        $this->cutoffUtc = null;
        $this->cutoffUtc = is_string($bundle['cutoff'] ?? null) ? $this->timestamp($bundle['cutoff']) : null;
        $money = [];
        foreach ($evidence['money'] as $label => $resources) {
            if (!in_array((string)$label, $labels, true) || !is_array($resources)) {
                $this->fail('akaunting_invalid_evidence');
            }
            foreach ($resources as $resource => $unit) {
                if (!in_array((string)$resource, ['accounts', 'items', 'transactions', 'bills', 'bill_lines',
                        'invoices', 'invoice_lines'], true)
                    || !is_array($unit) || count($unit) !== 2 || !isset($unit['currency'], $unit['scale'])
                    || !is_string($unit['currency']) || preg_match('/^[A-Z]{3}$/D', $unit['currency']) !== 1
                    || !is_int($unit['scale']) || $unit['scale'] < 0 || $unit['scale'] > 9) {
                    $this->fail('akaunting_invalid_evidence');
                }
                $money[(string)$label][(string)$resource] = $unit;
            }
        }
        $versions = [];
        $count = 0;
        $versionEvidence = array_key_exists('versions', $evidence) ? $evidence['versions'] : [];
        if (!is_array($versionEvidence)) {
            $this->fail('akaunting_invalid_evidence');
        }
        foreach ($versionEvidence as $label => $resources) {
            if (!in_array((string)$label, $labels, true) || !is_array($resources)) {
                $this->fail('akaunting_invalid_evidence');
            }
            foreach ($resources as $resource => $byId) {
                if (!in_array((string)$resource, array_merge(self::DATA, ['bill_lines'], self::SALES), true)
                    || !is_array($byId)) {
                    $this->fail('akaunting_invalid_evidence');
                }
                foreach ($byId as $native => $version) {
                    if (!is_string($version) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/D', $version) !== 1
                        || strlen($version) > 128) {
                        $this->fail('akaunting_invalid_evidence');
                    }
                    $versions[(string)$label][(string)$resource][(string)$native] = $version;
                    ++$count;
                }
            }
        }
        $artifacts = array_key_exists('artifacts', $evidence) ? $evidence['artifacts'] : [];
        if (!is_array($artifacts)) {
            $this->fail('akaunting_invalid_evidence');
        }
        return ['instanceId' => $evidence['instanceId'], 'money' => $money, 'versions' => $versions,
            'artifacts' => $artifacts, 'versionCount' => $count];
    }

    /**
     * @param array<string,mixed> $artifacts
     * @param list<string> $labels
     * @param array<string,array<string,array<string,bool>>> $ids
     * @return array{entries:array<string,array<string,string>>,byRecord:array<string,list<array{id:string,role:string}>>}
     */
    private function artifactPlan(array $artifacts, array $labels, array $ids): array {
        $entries = [];
        $byRecord = [];
        $total = 0;
        $declared = [];
        // The validator's 256-artifact limit is applied before any sorting or per-entry work.
        if (count($artifacts) > 256) {
            $this->fail('akaunting_artifact_too_large');
        }
        ksort($artifacts, SORT_STRING);
        foreach ($artifacts as $artifactId => $entry) {
            $artifactId = (string)$artifactId;
            $keys = is_array($entry) ? array_keys($entry) : [];
            sort($keys, SORT_STRING);
            if (!is_array($entry) || array_diff($keys, ['workspaceId', 'record', 'role', 'mediaType', 'bytes', 'sha256']) !== []
                || array_diff(['workspaceId', 'record', 'role', 'mediaType', 'bytes'], $keys) !== []
                || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $artifactId) !== 1
                || !is_string($entry['role']) || preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $entry['role']) !== 1
                || !is_string($entry['record']) || !is_string($entry['workspaceId'])
                || preg_match('/^([a-z][a-z0-9-]{0,62}:[1-9][0-9]{0,9}):(accounts|categories|items|contacts|transactions|bills|bill_lines|invoices|invoice_lines):([1-9][0-9]{0,18})$/D',
                    $entry['record'], $m) !== 1) {
                $this->fail('akaunting_artifact_reference_invalid');
            }
            if (!in_array($m[1], $labels, true) || $entry['workspaceId'] !== $m[1]) {
                $this->fail('akaunting_artifact_scope_mismatch');
            }
            if (!isset($ids[$m[1]][$m[2]][$m[3]])) {
                $this->fail('akaunting_artifact_unreferenced');
            }
            if (!is_string($entry['mediaType'])
                || preg_match('/^[a-z0-9][a-z0-9.+-]{0,63}\/[a-z0-9][a-z0-9.+-]{0,63}$/D', $entry['mediaType']) !== 1) {
                $this->fail('akaunting_artifact_media_type_invalid');
            }
            if (!is_string($entry['bytes']) || $entry['bytes'] === '') {
                $this->fail('akaunting_artifact_missing_content');
            }
            // Both budgets are checked before any hashing so oversized sets never cost CPU.
            $total += strlen($entry['bytes']);
            if (strlen($entry['bytes']) > self::MAX_ARTIFACT_BYTES || $total > self::MAX_ARTIFACT_TOTAL_BYTES) {
                $this->fail('akaunting_artifact_too_large');
            }
            if (array_key_exists('sha256', $entry) && $entry['sha256'] !== null) {
                $declared[] = [$entry['sha256'], $entry['bytes']];
            }
            // The validator's 16-artifact per-record limit is applied before the reference is appended.
            if (count($byRecord[$m[1] . '|' . $m[2] . '|' . $m[3]] ?? []) >= 16) {
                $this->fail('akaunting_artifact_too_large');
            }
            $entries[$artifactId] = ['workspaceId' => $m[1], 'bytes' => $entry['bytes'], 'mediaType' => $entry['mediaType']];
            $byRecord[$m[1] . '|' . $m[2] . '|' . $m[3]][] = ['id' => $artifactId, 'role' => $entry['role']];
        }
        // Second pass: declared digests are verified only after every size budget has passed.
        foreach ($declared as [$sha, $bytes]) {
            if (!is_string($sha) || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1) {
                $this->fail('akaunting_artifact_hash_invalid');
            }
            if (!hash_equals($sha, hash('sha256', $bytes))) {
                $this->fail('akaunting_artifact_hash_mismatch');
            }
        }
        return ['entries' => $entries, 'byRecord' => $byRecord];
    }

    /** @return list<array<string,mixed>> Rows of an already validated page chain. */
    private function flatten(array $bundle, string $label, string $resource): array {
        $byCursor = [];
        foreach ($bundle['instances'][$label]['collections'][$resource]['pages'] as $page) {
            $byCursor[$page['cursor'] === null ? '' : 'c:' . $page['cursor']] = $page;
        }
        $rows = [];
        $key = '';
        $seen = [];
        while (isset($byCursor[$key]) && !isset($seen[$key])) {
            $seen[$key] = true;
            foreach ($byCursor[$key]['data'] as $row) {
                $rows[] = $row;
            }
            if ($byCursor[$key]['next'] === null) {
                return $rows;
            }
            $key = 'c:' . $byCursor[$key]['next'];
        }
        $this->fail('akaunting_source_disagreement');
    }

    /** @return list<array<string,mixed>> */
    private function lines(array $bills): array {
        $lines = [];
        foreach ($bills as $bill) {
            foreach ($bill['items']['data'] as $line) {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    /**
     * @param array<string,array<string,bool>> $ids
     * @return array{0:string,1:array<string,mixed>}
     */
    private function record(string $label, string $resource, array $raw, array $ids, array $ev, array $plan,
        array $billCurrency): array {
        $config = self::CONFIG[$resource];
        $this->recordBytes = 0;
        $native = $this->native($raw['id']);
        // One stable neutral identity per transaction; a bill link is only the explicit parent reference.
        $neutral = $resource === 'transactions' ? 'settlements' : $resource;

        $references = [];
        foreach ($config['refs'] as $field => [$target, $role, $type]) {
            if (($raw[$field] ?? null) === null) {
                continue;
            }
            $targetId = $this->native($raw[$field]);
            if (!isset($ids[$target][$targetId])) {
                $this->fail('akaunting_missing_reference');
            }
            $references[] = ['workspaceId' => $label, 'resource' => $target, 'id' => $targetId,
                'role' => $role, 'type' => $type];
        }

        // Line money has no currency of its own: it must agree with the parent document's currency_code.
        $parents = ['bill_lines' => 'bills', 'invoice_lines' => 'invoices'];
        $currencySource = isset($parents[$resource])
            ? ['currency_code' => $billCurrency[$parents[$resource]][$this->native($raw['document_id'])] ?? null] : null;
        [$money, $absent] = $this->moneyRows($raw, $config['money'], $ev['money'][$label][$resource] ?? null,
            $config['currencyRequired'], $currencySource);

        $observed = [];
        foreach (array_merge($config['known'], self::COMMON) as $field) {
            if (array_key_exists($field, $raw)) {
                $observed[$field] = $this->plain($raw[$field], 0);
            }
        }
        $handled = array_merge(['id'], $config['known'], self::COMMON, $config['money'],
            array_keys($config['refs']), in_array($resource, ['bills', 'invoices'], true) ? ['items'] : []);
        $unmapped = [];
        foreach ($raw as $key => $value) {
            // An unsupported money value is never emitted as money, but stays verbatim as evidence.
            if (!in_array((string)$key, $handled, true) || ($absent[(string)$key] ?? null) === 'unsupported') {
                $this->fieldKey((string)$key);
                $unmapped[(string)$key] = $this->plain($value, 0);
            }
        }

        $hashed = $raw;
        if (in_array($resource, ['bills', 'invoices'], true)) {
            unset($hashed['items']);
        }
        $version = $ev['versions'][$label][$resource][$native] ?? null;
        if ($version !== null) {
            ++$this->versionsSeen;
        }
        if ($version === null) {
            // Equivalent ID forms (1 and "1") must hash identically: use the normalized identities.
            // A PHP array copy retains caller-owned reference slots.
            // Unset before assignment so normalization never mutates input.
            unset($hashed['id']);
            $hashed['id'] = $native;
            foreach (array_keys($config['refs']) as $refField) {
                if (($hashed[$refField] ?? null) !== null) {
                    $normalized = $this->native($hashed[$refField]);
                    unset($hashed[$refField]);
                    $hashed[$refField] = $normalized;
                }
            }
        }
        $version ??= 'row-' . substr(hash('sha256', $this->canonical($hashed)), 0, 32);

        // The default applies only when the key is absent; an explicit null is rejected below.
        $enabled = array_key_exists('enabled', $raw) ? $raw['enabled'] : true;
        if (!in_array($enabled, [true, false, 1, 0, '1', '0'], true)) {
            $this->fail('akaunting_invalid_state');
        }
        $deleted = $raw['deleted_at'] ?? null;
        if ($deleted !== null && (!is_string($deleted) || !$this->validDeletionMarker($deleted))) {
            $this->fail('akaunting_invalid_state');
        }
        $state = $deleted !== null ? 'deleted' : (in_array($enabled, [false, 0, '0'], true) ? 'archived' : 'active');

        $createdAt = $this->timestamp($raw['created_at'] ?? null, true);
        $updatedAt = $this->timestamp($raw['updated_at'] ?? null, true);
        $this->assertFractionalOrder($this->instant($raw['created_at'] ?? null), $this->instant($raw['updated_at'] ?? null));

        return [$neutral, [
            'id' => $native, 'version' => $version, 'kind' => $config['kind'], 'state' => $state,
            'createdAt' => $createdAt,
            'updatedAt' => $updatedAt,
            'money' => $money, 'references' => $references,
            'artifacts' => $plan['byRecord'][$label . '|' . $resource . '|' . $native] ?? [],
            'fields' => (object)['observed' => (object)$observed,
                'unmapped' => (object)['status' => $unmapped === [] ? 'none' : 'preserved_unmapped',
                    'fields' => (object)$unmapped],
                'absent' => (object)$absent],
        ]];
    }

    /**
     * @param list<string> $fields
     * @param ?array{currency:string,scale:int} $unit
     * @return array{0:list<array<string,mixed>>,1:array<string,string>}
     */
    private function moneyRows(array $raw, array $fields, ?array $unit, bool $currencyRequired,
        ?array $currencySource = null): array {
        $rows = [];
        $absent = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $raw)) {
                $absent[$field] = 'absent';
                continue;
            }
            $value = $raw[$field];
            if ($value === null) {
                $absent[$field] = 'null';
                continue;
            }
            if (is_float($value)) {
                $this->fail('akaunting_money_inexact');
            }
            if (!is_int($value) && !is_string($value)) {
                $absent[$field] = 'unsupported';
                continue;
            }
            if ($unit === null) {
                $this->fail('akaunting_money_evidence_missing');
            }
            $code = ($currencySource ?? $raw)['currency_code'] ?? null;
            if ($code !== null ? $code !== $unit['currency'] : $currencyRequired) {
                $this->fail('akaunting_currency_mismatch');
            }
            $rows[] = ['role' => $field, 'minor' => $this->minor($value, $unit['scale']),
                'currency' => $unit['currency'], 'scale' => $unit['scale']];
        }
        return [$rows, $absent];
    }

    /**
     * A bill may embed the payments it links to. The standalone transaction is the only emitted settlement; an
     * embedded amount that disagrees with it is a record conflict. Nothing is emitted from the embedded copy, and
     * absent embeds, absent amounts or unknown embedded IDs are skipped.
     * @param array<string,list<array<string,mixed>>> $rows
     * @param ?array{currency:string,scale:int} $unit
     */
    private function assertEmbeddedPaymentsAgree(array $rows, ?array $unit, string $label): void {
        // The workspace label is `<instance>:<company>`; an embed inherits the enclosing company.
        $company = substr($label, (int)strrpos($label, ':') + 1);
        $standalone = [];
        foreach ($rows['transactions'] as $transaction) {
            $standalone[$this->native($transaction['id'])] = [$transaction['amount'] ?? null,
                $transaction['document_id'] ?? null, $transaction['currency_code'] ?? null,
                $transaction['account_id'] ?? null, $transaction['type'] ?? null,
                $transaction['contact_id'] ?? null, $transaction['category_id'] ?? null];
        }
        foreach ($rows['bills'] as $bill) {
            // Read-only view of an array or object container; the preserved value is never modified.
            $container = $bill['transactions'] ?? null;
            if ($container === null) {
                continue;
            }
            // The envelope must be an object: a scalar or a list (including []) is rejected before any
            // stdClass conversion, so an empty object stays valid.
            if (!($container instanceof stdClass) && (!is_array($container) || array_is_list($container))) {
                $this->fail('akaunting_payment_amount_conflict');
            }
            if ($container instanceof stdClass) {
                $container = get_object_vars($container);
            }
            if (!array_key_exists('data', $container)) {
                continue;
            }
            $embedded = $container['data'];
            // Akaunting emits a collection here: a supplied value that is not a list is rejected, never skipped.
            if (!is_array($embedded) || !array_is_list($embedded)) {
                $this->fail('akaunting_payment_amount_conflict');
            }
            $billId = $this->native($bill['id']);
            foreach ($embedded as $entry) {
                // A list-shaped entry (including an empty list) is not a row; shape is checked before any
                // stdClass conversion, so an empty object stays valid.
                if (is_array($entry) && array_is_list($entry)) {
                    $this->fail('akaunting_payment_amount_conflict');
                }
                // Read-only view; the preserved entry is never modified.
                if ($entry instanceof stdClass) {
                    $entry = get_object_vars($entry);
                }
                // The embedded collection holds rows: a non-object entry is rejected, never skipped. An object
                // without an id stays valid.
                if (!is_array($entry)) {
                    $this->fail('akaunting_payment_amount_conflict');
                }
                // A supplied embedded document_id must name the enclosing bill, even for an unresolved embed
                // or an entry without a usable id.
                if (array_key_exists('document_id', $entry)) {
                    $embeddedDocument = $entry['document_id'];
                    if (!(is_string($embeddedDocument) || is_int($embeddedDocument))
                        || (string)$embeddedDocument !== $billId) {
                        $this->fail('akaunting_payment_amount_conflict');
                    }
                }
                // A supplied embedded company_id must name the enclosing workspace company.
                if (array_key_exists('company_id', $entry)) {
                    $embeddedCompany = $entry['company_id'];
                    if (!(is_string($embeddedCompany) || is_int($embeddedCompany))
                        || (string)$embeddedCompany !== $company) {
                        $this->fail('akaunting_payment_amount_conflict');
                    }
                }
                // An unknown or absent transaction ID is preserved unchanged and emits nothing.
                if (!isset($entry['id']) || !(is_string($entry['id']) || is_int($entry['id']))
                    || !array_key_exists((string)$entry['id'], $standalone)) {
                    continue;
                }
                [$right, $document, $currency, $account, $type, $contact, $category] = $standalone[(string)$entry['id']];
                // One transaction pays one bill: the enclosing bill must be the one the transaction names.
                if (!(is_string($document) || is_int($document)) || (string)$document !== $billId) {
                    $this->fail('akaunting_payment_amount_conflict');
                }
                // A supplied embedded currency must be a string equal to the standalone transaction currency.
                if (array_key_exists('currency_code', $entry)
                    && (!is_string($entry['currency_code']) || !is_string($currency)
                        || $entry['currency_code'] !== $currency)) {
                    $this->fail('akaunting_payment_amount_conflict');
                }
                // A supplied embedded account_id must name the standalone transaction's account (int and string
                // forms of one ID are equal); a supplied type must equal the standalone direction.
                if (array_key_exists('account_id', $entry)
                    && (!(is_string($entry['account_id']) || is_int($entry['account_id']))
                        || !(is_string($account) || is_int($account))
                        || (string)$entry['account_id'] !== (string)$account)) {
                    $this->fail('akaunting_payment_amount_conflict');
                }
                if (array_key_exists('type', $entry)
                    && (!is_string($entry['type']) || !is_string($type) || $entry['type'] !== $type)) {
                    $this->fail('akaunting_payment_amount_conflict');
                }
                // Supplied embedded contact_id and category_id must equal the standalone references; an explicit
                // null agrees only with an absent or null standalone value. Omitted fields are not compared.
                foreach (['contact_id' => $contact, 'category_id' => $category] as $field => $standaloneId) {
                    if (!array_key_exists($field, $entry)) {
                        continue;
                    }
                    $embedded = $entry[$field];
                    if ($embedded === null || $standaloneId === null) {
                        if ($embedded !== $standaloneId) {
                            $this->fail('akaunting_payment_amount_conflict');
                        }
                        continue;
                    }
                    if (!(is_string($embedded) || is_int($embedded))
                        || !(is_string($standaloneId) || is_int($standaloneId))
                        || (string)$embedded !== (string)$standaloneId) {
                        $this->fail('akaunting_payment_amount_conflict');
                    }
                }
                if (!array_key_exists('amount', $entry) || $unit === null
                    || !(is_string($right) || is_int($right))) {
                    continue;
                }
                $left = $entry['amount'];
                // Against a known exact amount, a supplied embedded amount (including null) that is not exact
                // cannot agree.
                if (!(is_string($left) || is_int($left))) {
                    $this->fail('akaunting_payment_amount_conflict');
                }
                // The standalone amount is normalized first so its own errors keep their codes; an embedded
                // amount with more fractional digits than the scale cannot agree and is a payment conflict.
                $standaloneMinor = $this->minor($right, $unit['scale']);
                if (preg_match('/^-?[0-9]+\.([0-9]+)$/D', (string)$left, $fm) === 1
                    && strlen($fm[1]) > $unit['scale']) {
                    $this->fail('akaunting_payment_amount_conflict');
                }
                try {
                    $embeddedMinor = $this->minor($left, $unit['scale']);
                } catch (DomainException $e) {
                    // Only an embedded value outside the representable range is a conflict with the standalone row.
                    if ($e->getMessage() !== 'akaunting_money_out_of_range') {
                        throw $e;
                    }
                    $this->fail('akaunting_payment_amount_conflict');
                }
                if ($embeddedMinor !== $standaloneMinor) {
                    $this->fail('akaunting_payment_amount_conflict');
                }
            }
        }
    }

    /** Exact decimal string to canonical minor units by string arithmetic only. */
    private function minor(string|int $value, int $scale): string {
        if (preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/D', (string)$value, $m) !== 1) {
            $this->fail('akaunting_money_not_numeric');
        }
        $fraction = $m[3] ?? '';
        if (strlen($fraction) > $scale) {
            $this->fail('akaunting_money_excess_precision');
        }
        $digits = ltrim($m[2] . str_pad($fraction, $scale, '0'), '0');
        if ($digits === '') {
            return '0';
        }
        if (strlen($digits) > 38) {
            $this->fail('akaunting_money_out_of_range');
        }
        return $m[1] . $digits;
    }

    private function timestamp(mixed $value, bool $strict = false): ?string {
        $instant = $this->instant($value);
        if ($instant === null) {
            // An offset-qualified layout with an impossible date or offset is rejected for record timestamps;
            // absent values and zone-free layouts stay unknown (null).
            if ($strict && is_string($value)
                && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value) === 1) {
                // Includes fractions beyond 9 digits: they are never rounded or treated as unknown.
                $this->fail('akaunting_invalid_timestamp');
            }
            return null;
        }
        // Fractional seconds are never projected (no rounding) but the exact instant must not postdate the cutoff.
        if ($instant[1] !== '') {
            $this->assertNotAfterCutoff($instant);
            return null;
        }
        return $instant[0];
    }

    /**
     * Exact instant of an offset-qualified ISO-8601 value: UTC whole-second string and the raw fraction digits
     * (empty when absent). Null when the layout, offset range or calendar date is invalid.
     * @return ?array{0:string,1:string}
     */
    private function instant(mixed $value): ?array {
        if (!is_string($value)
            || preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/D', $value, $f) !== 1) {
            return null;
        }
        $whole = $this->wholeSecond($f[1] . $f[3]);
        return $whole === null ? null : [$whole, $f[2]];
    }

    /** @param array{0:string,1:string} $instant */
    private function assertNotAfterCutoff(array $instant): void {
        if ($this->cutoffUtc !== null
            && ($this->compareUtc($instant[0], $this->cutoffUtc) > 0
                || ($instant[0] === $this->cutoffUtc && trim($instant[1], '0') !== ''))) {
            $this->fail('akaunting_timestamp_after_cutoff');
        }
    }

    /** Orders two UTC whole-second strings; the year is compared as a number because UTC may reach year 10000. */
    private function compareUtc(string $a, string $b): int {
        $year = (int)$a <=> (int)$b;
        return $year !== 0 ? $year : strcmp(substr($a, (int)strpos($a, '-')), substr($b, (int)strpos($b, '-')));
    }

    /**
     * Fractional values are not projected, so the validator cannot order them; reject an update before its creation.
     * @param ?array{0:string,1:string} $created
     * @param ?array{0:string,1:string} $updated
     */
    private function assertFractionalOrder(?array $created, ?array $updated): void {
        if ($created === null || $updated === null || ($created[1] === '' && $updated[1] === '')) {
            return;
        }
        $order = $this->compareUtc($created[0], $updated[0]);
        if ($order > 0 || ($order === 0 && strcmp(str_pad($created[1], 9, '0'), str_pad($updated[1], 9, '0')) > 0)) {
            $this->fail('akaunting_timestamp_order');
        }
    }

    private function wholeSecond(string $value): ?string {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            return null;
        }
        if (preg_match('/([+-])(\d{2}):(\d{2})$/D', $value, $offset) === 1
            && ((int)$offset[2] > 23 || (int)$offset[3] > 59)) {
            return null;
        }
        // `Z` and `-00:00` (RFC 3339: UTC with unknown local offset) both denote UTC; normalised for parsing only.
        $normalized = str_ends_with($value, 'Z') ? substr($value, 0, -1) . '+00:00'
            : (str_ends_with($value, '-00:00') ? substr($value, 0, -6) . '+00:00' : $value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);
        if ($date === false || $date->format('Y-m-d\TH:i:sP') !== $normalized) {
            return null;
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** A deletion marker is a full ISO-8601 timestamp with offset or a plain `Y-m-d H:i:s` / `Y-m-d\TH:i:s` datetime. */
    private function validDeletionMarker(string $value): bool {
        // Validity is independent of projection: fractional markers are valid but never rounded. An
        // offset-qualified marker must not postdate the cutoff; offset-free markers carry no zone and are not compared.
        $instant = $this->instant($value);
        if ($instant !== null) {
            $this->assertNotAfterCutoff($instant);
            return true;
        }
        // Check the offset-free layout before the date parser, which throws on NUL bytes.
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/D', $value) !== 1) {
            return false;
        }
        foreach (['!Y-m-d H:i:s', '!Y-m-d\TH:i:s'] as $format) {
            // Explicit UTC: the check is calendar-only and must not depend on the PHP default zone (DST gaps).
            $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
            if ($date !== false && $date->format(substr($format, 1)) === $value) {
                return true;
            }
        }
        return false;
    }

    private function fieldKey(string $key): void {
        if (preg_match(self::SECRET_KEY, $key) === 1) {
            $this->fail('akaunting_secret_like_field');
        }
        if (preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $key) !== 1) {
            $this->fail('akaunting_field_not_representable');
        }
    }

    /** Charges the per-record byte budget; fails before any oversized nested copy or canonical string is built. */
    private function charge(int $bytes): void {
        $this->recordBytes += $bytes;
        // Only content that cannot fit a chunk at all is stopped early; partition() decides borderline records
        // from the encoded record and the actual envelope.
        if ($this->recordBytes > self::MAX_CHUNK_BYTES) {
            $this->fail('akaunting_record_too_large');
        }
    }

    /** Verbatim value, or an explicit rejection. Never drops or coerces. */
    private function plain(mixed $value, int $depth): mixed {
        if ($depth > 8) {
            $this->fail('akaunting_field_not_representable');
        }
        if ($value === null || is_bool($value)) {
            // null and true are 4 bytes, false is 5; separators are charged by the containing object or list.
            $this->charge($value === false ? 5 : 4);
            return $value;
        }
        if (is_string($value)) {
            if (strlen($value) > 4096) {
                $this->fail('akaunting_field_not_representable');
            }
            // Same flags as the wire encoder, so UTF-8 text and slashes are measured at their wire size.
            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_LINE_TERMINATORS);
            if ($encoded === false) {
                $this->fail('akaunting_field_not_representable');
            }
            // Upper bound of the JSON-escaped length, charged before anything is copied.
            $this->charge(strlen($encoded));
            return $value;
        }
        if (is_int($value)) {
            if ($value < -9007199254740991 || $value > 9007199254740991) {
                $this->fail('akaunting_field_not_representable');
            }
            $this->charge(strlen((string)$value));
            return $value;
        }
        if ($value instanceof stdClass) {
            // A genuine JSON object keeps its shape; numeric keys are not representable and are rejected.
            $this->charge(2);
            $members = get_object_vars($value);
            // The validator's 64-member limit is checked before anything is copied (as the text scan does).
            if (count($members) > 64) {
                $this->fail('akaunting_field_not_representable');
            }
            $object = new stdClass();
            $first = true;
            foreach ($members as $key => $item) {
                $this->fieldKey((string)$key);
                // Quotes and colon, plus a comma on every member after the first.
                $this->charge(strlen((string)$key) + 3 + ($first ? 0 : 1));
                $first = false;
                $object->{(string)$key} = $this->plain($item, $depth + 1);
            }
            return $object;
        }
        if (is_array($value)) {
            // From convertJson() an empty array is a real JSON []; a bare array may have been {} or [], so fail closed.
            $this->charge(2);
            if ($value === []) {
                if (!$this->shapesKnown) {
                    $this->fail('akaunting_field_shape_ambiguous');
                }
                return [];
            }
            // Width is checked before copying: the validator allows at most 64 entries or members.
            if (count($value) > 64) {
                $this->fail('akaunting_field_not_representable');
            }
            if (array_is_list($value)) {
                // Items are converted one at a time so the budget stops the copy as soon as it is exceeded.
                $copy = [];
                foreach ($value as $item) {
                    if ($copy !== []) {
                        $this->charge(1); // comma between list items
                    }
                    $copy[] = $this->plain($item, $depth + 1);
                }
                return $copy;
            }
            $object = new stdClass();
            $first = true;
            foreach ($value as $key => $item) {
                $this->fieldKey((string)$key);
                $this->charge(strlen((string)$key) + 3 + ($first ? 0 : 1));
                $first = false;
                $object->{(string)$key} = $this->plain($item, $depth + 1);
            }
            return $object;
        }
        $this->fail('akaunting_field_not_representable');
    }

    private function canonical(mixed $value): string {
        $sort = function (mixed $v) use (&$sort): mixed {
            if ($v instanceof stdClass) {
                $members = get_object_vars($v);
                ksort($members, SORT_STRING);
                return (object)array_map($sort, $members);
            }
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v, SORT_STRING);
            }
            return array_map($sort, $v);
        };
        try {
            return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            $this->fail('akaunting_field_not_representable');
        }
    }

    private function native(mixed $value): string {
        if (is_int($value) && $value > 0) {
            return (string)$value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,18}$/D', $value) === 1) {
            return $value;
        }
        $this->fail('akaunting_source_disagreement');
    }

    /**
     * Cross-checks the converted identities and relations against what the
     * source adapter itself reports for the same snapshot.
     * @param list<string> $labels
     * @param array<string,array<string,list<array<string,mixed>>>> $built
     */
    private function verifySourceIdentities(AkauntingRestExportSource $source, string $snapshotId,
        array $labels, array $built, array $salesPresent = []): void {
        foreach ($labels as $label) {
            $expected = [];
            $expectedRefs = [];
            foreach ($built[$label] ?? [] as $neutral => $records) {
                foreach ($records as $record) {
                    $resource = in_array($neutral, ['settlements', 'payments'], true) ? 'transactions' : $neutral;
                    $id = $label . ':' . $resource . ':' . $record['id'];
                    $expected[] = $id;
                    foreach ($record['references'] as $ref) {
                        $expectedRefs[] = $id . '>' . $label . ':' . $ref['resource'] . ':' . $ref['id'];
                    }
                }
            }
            $actual = [];
            $actualRefs = [];
            foreach (array_merge(self::DATA, ['bill_lines'], ($salesPresent[$label] ?? false) ? self::SALES : []) as $resource) {
                $cursor = null;
                do {
                    $page = $source->records($snapshotId, $label, $resource, $cursor, 250);
                    if ($page->status !== 'ok') {
                        $this->fail('akaunting_source_disagreement');
                    }
                    foreach ($page->records as $row) {
                        $actual[] = $row['id'];
                        foreach ($row['references'] ?? [] as $ref) {
                            $actualRefs[] = $row['id'] . '>' . $ref['id'];
                        }
                    }
                    $cursor = $page->nextCursor;
                } while ($cursor !== null);
            }
            sort($expected, SORT_STRING);
            sort($actual, SORT_STRING);
            sort($expectedRefs, SORT_STRING);
            sort($actualRefs, SORT_STRING);
            if ($expected !== $actual || $expectedRefs !== $actualRefs) {
                $this->fail('akaunting_source_disagreement');
            }
        }
    }

    private function encode(mixed $value): string {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        } catch (JsonException) {
            $this->fail('akaunting_field_not_representable');
        }
    }

    private function fail(string $code): never {
        throw new DomainException($code);
    }
}
