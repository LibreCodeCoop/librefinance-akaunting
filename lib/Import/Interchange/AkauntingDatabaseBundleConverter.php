<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Import\Interchange;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayout;
use OCA\LibreFinanceAkaunting\Import\Database\CashRelationshipExtractor;
use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;
use OCA\LibreFinanceAkaunting\Import\Database\AkauntingDatabaseExtractor;
use OCA\LibreFinanceAkaunting\Import\Database\RelatedRowCursor;
use OCA\LibreFinanceAkaunting\Import\Database\ReconciliationClaimIndex;
use PDO;

/**
 * Pure conversion of the rows read by AkauntingDatabaseExtractor into the existing neutral
 * `librefinance.interchange.v1` manifest and chunks (same source system `akaunting`, same workspace
 * `<instance>:<company>` and native record IDs as the REST converter, so origins are stable across
 * both paths). No DB, network or filesystem access; no apply authority; no completeness claim beyond
 * the declared resources.
 *
 * - Every selected column is preserved verbatim as text under `fields.observed`.
 * - A money value becomes a money row only when its server text is a plain decimal with at most 4
 *   fractional digits and 15 significant digits and a three-letter currency exists in the row (or its
 *   parent document). FLOAT/DOUBLE columns never prove decimal intent, so anything else is NOT emitted
 *   as money: it is listed under `fields.absent` and in `report.ambiguities`.
 * - Over-long (>4096 bytes) or non-UTF-8 text is omitted with its length and SHA-256, never truncated.
 * - Dangling or cross-company references are omitted, marked `unresolved_reference` and counted.
 * - `fields.layout` plus canonical fields are set only for categories and contacts whose required evidence
 *   is present and already canonical (no case-folding or guessing). Accounts qualify only from a complete
 *   ordinary same-currency transaction snapshot at declared precision. Items require separately declared
 *   catalog currency and exact prices. Missing or ambiguous facts remain explicitly withheld.
 *   Bills/invoices and their lines are qualified only for a company with administrator-declared country,
 *   currency and precision AND row-level proof (exact totals, zero tax/discount, quantity 1, linked payments
 *   for `paid`); otherwise they are withheld with named reasons. Nothing is manufactured.
 * - Exceeding a core bundle limit fails with `database_bundle_limit`; nothing is truncated.
 */
final class AkauntingDatabaseBundleConverter {
    public const SOURCE_SYSTEM = 'akaunting';
    private const RESOURCES = ['accounts', 'categories', 'items', 'contacts', 'bills', 'bill_lines', 'invoices',
        'invoice_lines', 'other_documents', 'other_document_lines', 'settlements',
        'taxes', 'document_totals', 'document_item_taxes', 'item_taxes', 'transfers', 'reconciliations',
        'currencies', 'media'];
    /** Additive projections emitted only by stream()/convertPage(derive: true); never counted as source rows. */
    private const DERIVED = ['movements', 'transfer_legs', 'historical_payments', 'statement_closings', 'tax_rules'];
    /** Additive projections of the optional Field Studio module, declared only when the source has it. */
    private const CUSTOM_FIELD_RESOURCES = ['custom_field_definitions', 'custom_field_values'];
    /** ISO 3166-1 alpha-2 codes, the same allowlist the core contact profile validates against. */
    private const ISO_COUNTRIES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';
    /** Master resources whose rows soft-deleted at the source are imported as archived history. */
    private const ARCHIVED_WHEN_DELETED = ['contacts', 'categories', 'items', 'bills', 'invoices'];
    /**
     * Akaunting soft-deletes a document's items, taxes, totals and transactions in the same request, just before
     * the document itself. Only children deleted at most this many seconds before (and never after) their
     * document belong to its archived history; earlier deletions are edit leftovers or removed payments.
     */
    private const DELETED_WITH_DOCUMENT_SECONDS = 60;
    private const HISTORICAL_PAYMENT_LAYOUT = 'librefinance.neutral.historical_payment.v1';
    private const MOVEMENT_LAYOUT = 'librefinance.neutral.movement.v1';
    private const STATEMENT_CLOSING_LAYOUT = 'librefinance.neutral.statement_closing.v1';
    private const TAX_RULE_LAYOUT = 'librefinance.neutral.tax_rule.v1';
    /**
     * Akaunting tax type => [neutral tax kind, inclusive]. An Akaunting "inclusive" tax is the ISS the customer
     * withholds (owner decision): it is a withholding, never tax-inclusive. Other types are not mapped.
     */
    private const TAX_RULE_KINDS = ['withholding' => ['withholding', false], 'inclusive' => ['withholding', false],
        'normal' => ['sales', false]];
    /** Ledger account codes the imported root categories point at (cash-basis counter accounts). */
    public const CATEGORY_ACCOUNT_CODES = ['income' => 'AKA-RECEITAS', 'expense' => 'AKA-DESPESAS'];
    /**
     * Counter account of a cash transaction on a category that is neither income nor expense (owner decision
     * 18/12: ONE clearing account "Compensação (Akaunting)", created by the operator, reviewed later).
     */
    public const OTHER_CATEGORY_ACCOUNT_CODE = 'AKA-COMPENSACAO';
    private const TRANSFER_LEG_LAYOUT = 'librefinance.neutral.transfer_leg.v1';
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;
    private const CHUNK_BYTES = 1000000;
    /** Core rejects a bundleJson string over this many bytes (stated by the pinned handoff; not read from core). */
    public const MAX_ENVELOPE_BYTES = 8388608;
    private const MAX_AMBIGUITY_LIST = 100;
    private const MAX_TAX_COMPONENTS = 10;
    private const MAX_DOCUMENT_TOTAL_ROWS = 256;
    /** Description of the explicit one-unit rounding line (wording approved 17/12). */
    private const ROUNDING_ADJUSTMENT_LABEL = 'Ajuste de arredondamento (Akaunting)';
    /** @var array<string,array{alias:array<string,string>,kind:array<string,string>}> per company label and cutoff */
    private array $contactRoleCache = [];
    /** Largest source discount (minor units) accepted as a rounding residue the document total ignores. */
    private const MAX_CENT_DISCOUNT = 4;
    /**
     * Lines read per live document: one source page (the extractor bounds a live-line lookup to one page), below
     * the core's technical ceiling (NeutralRecordLayout::MAX_BILL_LINES); the extra row proves "too many".
     */
    private const MAX_DOCUMENT_LINES = DatabaseSchema::PAGE - 1;
    private const MAX_DOCUMENT_TAX_ROWS = self::MAX_DOCUMENT_LINES * self::MAX_TAX_COMPONENTS;

    public function __construct(private readonly BundleValidator $validator = new BundleValidator()) {
    }

    /**
     * @param array{cutoff:string,companies:array<int,array<string,list<array<string,?string>>>>,
     *     storage:array<string,string>,unavailable:list<string>} $extraction
     * @param list<array{company:int,country:string,region:string,currency:string,precision:int}> $evidence
     *     Administrator-declared, nonsecret document jurisdiction and currency/precision per company. Without an
     *     entry for a company its bills and invoices stay withheld; nothing is defaulted or inferred.
     * @return array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>,
     *     inspection:array<string,mixed>,report:array<string,mixed>}
     * @throws DomainException Stable code, never a source value.
     */
    public function convert(array $extraction, string $instanceId, array $evidence = []): array {
        $declared = $this->evidence($evidence);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/D', $instanceId) !== 1) {
            $this->fail('database_invalid_instance');
        }
        $cutoff = $extraction['cutoff'] ?? '';
        if (!is_string($cutoff) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $cutoff) !== 1) {
            $this->fail('database_invalid_cutoff');
        }
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0, 'records' => 0,
            'companies' => [], 'unavailable' => array_values($extraction['unavailable'] ?? []),
            'numericStorage' => $extraction['storage'] ?? []];
        $companies = $extraction['companies'] ?? [];
        ksort($companies, SORT_NUMERIC);
        $workspaces = [];
        $descriptors = [];
        $chunks = [];
        $total = 0;
        foreach ($companies as $company => $tables) {
            $label = $instanceId . ':' . (int)$company;
            $built = $this->company($label, $tables, $cutoff, $report, $declared[(int)$company] ?? null);
            $resources = [];
            $counts = [];
            foreach (self::RESOURCES as $resource) {
                $records = $built[$resource] ?? [];
                $counts[$resource] = count($records);
                $resources[] = ['resource' => $resource, 'status' => $records === [] ? 'empty' : 'complete',
                    'count' => count($records)];
                $part = [];
                $size = 0;
                $flush = function () use (&$part, &$size, &$descriptors, &$chunks, &$total, $label, $resource): void {
                    if ($part === []) {
                        return;
                    }
                    $id = sprintf('chunk-%03d', count($descriptors) + 1);
                    $head = substr($this->encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $id,
                        'workspaceId' => $label, 'resource' => $resource, 'records' => []]), 0, -2);
                    $bytes = $head . implode(',', $part) . ']}';
                    $total += strlen($bytes);
                    if (count($descriptors) >= 256 || $total > self::MAX_ENVELOPE_BYTES) {
                        $this->fail('database_bundle_limit');
                    }
                    $chunks[$id] = $bytes;
                    $descriptors[] = ['id' => $id, 'workspaceId' => $label, 'resource' => $resource,
                        'count' => count($part), 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
                    $part = [];
                    $size = 0;
                };
                foreach ($records as $json) {
                    if (count($part) >= 250 || ($part !== [] && $size + strlen($json) + 200 > self::CHUNK_BYTES)) {
                        $flush();
                    }
                    $part[] = $json;
                    $size += strlen($json) + 1;
                }
                $flush();
            }
            $workspaces[] = ['id' => $label, 'resources' => $resources];
            $report['companies'][(string)$company] = $counts;
            $report['records'] += array_sum($counts);
        }
        $digest = hash('sha256', $cutoff . '|' . implode('|', array_column($descriptors, 'sha256')));
        $manifest = $this->encode(['format' => BundleValidator::FORMAT,
            'source' => ['system' => self::SOURCE_SYSTEM, 'instanceId' => $instanceId, 'version' => DatabaseSchema::PROTOCOL],
            'snapshotId' => 'db-' . substr($digest, 0, 32), 'cutoff' => $cutoff,
            'workspaces' => $workspaces, 'chunks' => $descriptors, 'artifacts' => []]);
        // The envelope (escaped manifest and chunks inside one JSON document) is what core receives.
        if (strlen(self::envelope(['manifest' => $manifest, 'chunks' => $chunks, 'artifacts' => []]))
            > self::MAX_ENVELOPE_BYTES) {
            $this->fail('database_bundle_limit');
        }
        $inspection = $this->validator->inspect($manifest, $chunks, []);
        if (($inspection['status'] ?? null) !== 'complete' || ($inspection['applyAuthorized'] ?? null) !== false
            || ($inspection['sourceAttested'] ?? null) !== false) {
            $this->fail('database_conversion_not_complete');
        }
        $report['sourceAttested'] = false;
        $report['applyAuthorized'] = false;
        return ['manifest' => $manifest, 'chunks' => $chunks, 'artifacts' => [], 'inspection' => $inspection,
            'report' => $report];
    }

    /** All resources that can be captured by this provider, including unqualified source evidence. */
    public function resources(): array {
        return self::RESOURCES;
    }

    /**
     * Resources declared by a staged (streaming) capture: every raw source resource plus the additive derived
     * projection. Derived resources are capture-only; the direct bundle (convert()) never contains them.
     */
    public function stagedResources(array $extensions = []): array {
        return [...self::RESOURCES, ...self::DERIVED,
            ...(in_array(DatabaseSchema::FIELD_STUDIO, $extensions, true) ? self::CUSTOM_FIELD_RESOURCES : [])];
    }

    /**
     * Convert within the source's single consistent snapshot. Every callback
     * contains only a bounded group of records; no whole-company envelope or
     * collection is assembled. The receiver must not seal its capture until
     * this method returns and the source/count receipts have been reconciled.
     *
     * @param callable(string,array,list<string>):void $begin
     * @param callable(int,string,list<array>):void $consume
     */
    public function stream(AkauntingDatabaseExtractor $source, array $companyIds, string $instanceId,
        array $evidence, callable $begin, callable $consume): array {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/D', $instanceId) !== 1) {
            $this->fail('database_invalid_instance');
        }
        $declared = $this->evidence($evidence);
        $report = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0,
            'records' => 0, 'companies' => [], 'unavailable' => [], 'numericStorage' => [],
            'derived' => [], 'derivedRecords' => 0];
        // Contact roles are read once per scan from its own snapshot, never reused from an earlier scan.
        $this->contactRoleCache = [];
        $fieldStudio = new FieldStudioProjection();
        $cutoff = '';
        $claimIndex = null;
        $claimCompany = null;
        $receipt = $source->scan($companyIds,
            function (int $company, string $table, array $page, int $bytes, callable $lookup)
                use ($instanceId, $declared, $consume, &$report, &$cutoff, &$claimIndex, &$claimCompany,
                    $fieldStudio): void {
                if (isset(DatabaseSchema::fieldStudioTables()[$table])) {
                    // Optional custom fields: counted apart from the raw receipt, like every derived projection.
                    foreach ($fieldStudio->page($table, $page, $lookup, $instanceId . ':' . $company,
                        $report['fieldStudio']) as $resource => $records) {
                        if ($records === []) continue;
                        $consume($company, $resource, $records);
                        $report['derived'][$company][$resource] += count($records);
                        $report['derivedRecords'] += count($records);
                    }
                    return;
                }
                if ($company !== $claimCompany) {
                    $claimIndex = null;
                    $claimCompany = $company;
                }
                if ($table === 'reconciliations' && $claimIndex === null && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                    $claimIndex = new ReconciliationClaimIndex($lookup('reconciliations', 'company_id', [(string)$company]));
                }
                foreach (array_chunk($page, 10) as $part) {
                    $mapped = $this->convertPage($company, $table, $part, $lookup,
                        $instanceId . ':' . $company, $cutoff, $report, $declared[$company] ?? null, $claimIndex, true);
                    foreach ($mapped as $resource => $records) {
                        $consume($company, $resource, $records);
                        if (in_array($resource, self::DERIVED, true)) {
                            // Derived rows are counted apart: they are never source rows and never enter the raw receipt.
                            $report['derived'][$company][$resource] += count($records);
                            $report['derivedRecords'] += count($records);
                            continue;
                        }
                        $report['companies'][$company][$resource] += count($records);
                        $report['records'] += count($records);
                    }
                }
            },
            function (string $at, array $storage, array $unavailable, array $extensions = []) use (
                &$cutoff, &$report, $companyIds, $begin): void {
                $cutoff = $at;
                $report['numericStorage'] = $storage;
                $report['unavailable'] = $unavailable;
                $custom = in_array(DatabaseSchema::FIELD_STUDIO, $extensions, true);
                foreach ($companyIds as $company) {
                    $report['companies'][$company] = array_fill_keys(self::RESOURCES, 0);
                    $report['derived'][$company] = array_fill_keys(self::DERIVED, 0)
                        + ($custom ? array_fill_keys(self::CUSTOM_FIELD_RESOURCES, 0) : []);
                }
                if ($custom) {
                    $report['fieldStudio'] = ['definitions' => 0, 'values' => 0, 'dropped' => []];
                }
                $begin($at, $storage, $unavailable, $extensions);
            });
        if ($report['records'] !== $receipt['records']) {
            $this->fail('database_conversion_count_mismatch');
        }
        foreach ($companyIds as $company) {
            if (array_sum($report['companies'][$company]) !== array_sum($receipt['counts'][$company])) {
                $this->fail('database_conversion_count_mismatch');
            }
        }
        return ['source' => $receipt, 'report' => $report + ['sourceAttested' => false, 'applyAuthorized' => false]];
    }

    /**
     * Resolve exactly the dependencies of one small, company-scoped source
     * page in ascending primary-key order. Related reads are grouped by their keys and streamed; large
     * accounts and documents do not require a whole transaction collection.
     * The lookup is supplied by the active read-only source snapshot.
     *
     * @param callable(string,string,list<string>,?int=):iterable $lookup Optional limit for one parent's live lines.
     * @return array<string,list<array>>
     */
    public function convertPage(int $company, string $table, array $page, callable $lookup,
        string $label, string $cutoff, array &$report, ?array $evidence = null,
        ?ReconciliationClaimIndex $claimIndex = null, bool $derive = false): array {
        $schema = DatabaseSchema::tables();
        if (!isset($schema[$table]) || !array_is_list($page) || count($page) > 10) {
            $this->fail('database_invalid_page');
        }
        $tables = [];
        $last = '0';
        foreach ($page as $row) {
            if (($row['company_id'] ?? null) !== (string)$company
                || preg_match('/^[1-9][0-9]{0,19}$/D', (string)($row['id'] ?? '')) !== 1
                || self::compareId((string)$row['id'], $last) <= 0) {
                $this->fail('database_scope_violation');
            }
            $last = (string)$row['id'];
            $tables[$table][$last] = $row;
        }
        $fetch = function (string $target, array $ids) use (&$tables, $lookup, $company): void {
            $ids = array_values(array_unique(array_filter(array_map('strval', $ids),
                static fn(string $id): bool => preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1)));
            $ids = array_values(array_filter($ids, static fn(string $id): bool => !isset($tables[$target][$id])));
            foreach (array_chunk($ids, DatabaseSchema::PAGE) as $part) {
                foreach ($lookup($target, 'id', $part) as $row) {
                    if (($row['company_id'] ?? null) !== (string)$company
                        || !in_array((string)$row['id'], $part, true)) {
                        $this->fail('database_scope_violation');
                    }
                    $tables[$target][$row['id']] = $row;
                }
            }
        };
        $fetchReferences = static function (string $from, array $rows) use ($schema, $fetch): void {
            $needed = [];
            foreach ($rows as $row) {
                foreach ($schema[$from]['refs'] as $column => [$target]) {
                    $needed[$target][] = $row[$column] ?? '';
                }
            }
            foreach ($needed as $target => $ids) $fetch($target, $ids);
        };
        $fetchReferences($table, $page);
        // Resolve the page relationships against company-scoped snapshot evidence.
        $cashProof = in_array($table, ['transfers', 'reconciliations'], true)
            ? $this->streamCashProof($company, $table, $page, $tables, $fetch, $lookup, $claimIndex) : [];
        // A line's neutral resource and currency are properties of its parent,
        // not of the row that happens to reference the line.
        $fetch('documents', array_column($tables['document_items'] ?? [], 'document_id'));
        $documents = [];
        if ($table === 'documents') {
            $documents = $tables['documents'] ?? [];
        } elseif ($table === 'document_items') {
            foreach ($page as $row) {
                $id = (string)($row['document_id'] ?? '');
                if (isset($tables['documents'][$id])) $documents[$id] = $tables['documents'][$id];
            }
        }
        $fetchReferences('documents', $documents);
        $docRes = [];
        $docCurrency = [];
        foreach ($tables['documents'] ?? [] as $id => $row) {
            $docRes[$id] = ['bill' => 'bills', 'invoice' => 'invoices'][(string)$row['type']] ?? 'other_documents';
            $docCurrency[$id] = $row['currency_code'];
        }
        $lineRes = [];
        $lineDoc = [];
        foreach ($tables['document_items'] ?? [] as $id => $row) {
            $lineDoc[$id] = (string)($row['document_id'] ?? '');
            $lineRes[$id] = ['bills' => 'bill_lines', 'invoices' => 'invoice_lines']
                [$docRes[$lineDoc[$id]] ?? ''] ?? 'other_document_lines';
        }
        $ids = [];
        foreach ($tables as $name => $rows) {
            foreach ($rows as $id => $row) {
                $resource = match ($name) {
                    'documents' => $docRes[$id],
                    'document_items' => $lineRes[$id],
                    default => $schema[$name]['resource'],
                };
                $ids[$resource][$id] = true;
            }
        }
        $contactRoles = ['alias' => [], 'kind' => []];
        if (in_array($table, ['contacts', 'documents', 'document_items'], true)) {
            $contactRoles = $this->pageContactRoles($company, $label . '|' . $cutoff, $lookup);
            // A document of a merged contact names the contact it was merged into: load it with the same evidence.
            $merged = [];
            foreach ($tables['contacts'] ?? [] as $id => $row) {
                if (isset($contactRoles['alias'][(string)$id])) $merged[] = $contactRoles['alias'][(string)$id];
            }
            $fetch('contacts', $merged);
            foreach ($merged as $target) {
                if (isset($tables['contacts'][$target])) $ids['contacts'][$target] = true;
            }
        }
        $contactType = [];
        $contactLifecycle = [];
        $contactQualified = [];
        foreach ($tables['contacts'] ?? [] as $id => $row) {
            $contactType[$id] = $row['type'] ?? null;
            $state = self::contactLifecycle($row);
            $contactLifecycle[$id] = self::documentPartyLifecycle($row);
            if ($this->qualify('contacts', $row, [], $state, ['contactRoles' => $contactRoles])[0] !== null) {
                $contactQualified[$id] = true;
            }
        }
        $owners = [];
        // Per-row transfer-leg membership is looked up in bounded batches and carried on the row annotation.
        $context = ['cash' => ['legSet' => [], 'annotated' => true] + $cashProof,
            'accountTransactions' => [], 'transactionsComplete' => true, 'ids' => $ids,
            'docRes' => $docRes, 'docCurrency' => $docCurrency, 'lineRes' => $lineRes,
            'contactType' => $contactType, 'lineDoc' => $lineDoc, 'totals' => [], 'evidence' => $evidence,
            'cutoff' => $cutoff, 'contactLifecycle' => $contactLifecycle, 'lines' => [], 'taxDocs' => [],
            'taxLines' => [], 'taxCatalog' => [], 'payments' => [], 'contactQualified' => $contactQualified, 'docQualified' => [],
            'contactRoles' => $contactRoles, 'documentRows' => array_map(static fn(array $d): array => $d, $tables['documents'] ?? []),
            'deletedCategories' => self::deletedIds($tables['categories'] ?? []),
            // Exact, company-scoped, bounded source lookup of a derived code/SKU: any other row carrying exactly
            // that value (live, archived or deleted) is a collision. A failing lookup fails the page closed.
            // The lookup is batched once per page and resource (at most 10 derived values, the page limit), not
            // once per row. The source schema proves no index on code/sku, so each lookup is a company-scoped
            // paged scan; batching bounds the scans per page but does not make them indexed.
            'collide' => static function (string $resource, string $value, string $id) use ($lookup, $page, $table, $label, &$owners): bool {
                if ($resource === 'documents') {
                    return self::documentNumberCollides($lookup, $page, $table, $label, $value, $id, $owners);
                }
                $column = $resource === 'items' ? 'sku' : 'code';
                $key = $label . '|' . $resource;
                if (!isset($owners[$key])) {
                    $values = [$value];
                    if ($table === $resource) {
                        foreach ($page as $r) {
                            $rid = (string)($r['id'] ?? '');
                            if (self::needsDerivedIdentity($resource, $r)) {
                                $values[] = self::derivedValue($label, $resource, $rid);
                            }
                        }
                    }
                    $values = array_values(array_unique($values));
                    $owners[$key] = ['queried' => array_fill_keys($values, true), 'owners' => []];
                    foreach ($lookup($resource, $column, $values) as $found) {
                        if (is_string($found[$column] ?? null) && isset($owners[$key]['queried'][$found[$column]])) {
                            $owners[$key]['owners'][$found[$column]][(string)($found['id'] ?? '')] = true;
                        }
                    }
                } elseif (!isset($owners[$key]['queried'][$value])) {
                    $owners[$key]['queried'][$value] = true;
                    foreach ($lookup($resource, $column, [$value]) as $found) {
                        if (($found[$column] ?? null) === $value) {
                            $owners[$key]['owners'][$value][(string)($found['id'] ?? '')] = true;
                        }
                    }
                }
                foreach (array_keys($owners[$key]['owners'][$value] ?? []) as $owner) {
                    if ($owner !== $id) {
                        return true;
                    }
                }
                return false;
            }];

        // Preserve every relevant total amount up to an explicit document
        // capacity, including one overflow row. Compressing nonzero taxes
        // by sign/cardinality would lose the independent withholding proof.
        if ($documents !== []) {
            uksort($documents, self::compareId(...));
            $docIds = array_map('strval', array_keys($documents));
            foreach ($lookup('document_totals', 'document_id', $docIds) as $row) {
                if (!self::childOf($documents[(string)$row['document_id']] ?? [], $row)) continue;
                $id = (string)$row['document_id'];
                if (count($context['totals'][$id] ?? []) > self::MAX_DOCUMENT_TOTAL_ROWS) continue;
                $context['totals'][$id][] = self::totalEvidence($row);
            }
            if ($evidence !== null) {
                $lineIds = [];
                $eligibleDocs = [];
                foreach ($docIds as $id) {
                    $limit = self::MAX_DOCUMENT_LINES + 1;
                    // A live document reads only its live lines (bounded in the source query); archived history
                    // reads its lines and keeps the ones deleted together with it.
                    $deletedDocument = ($documents[$id]['deleted_at'] ?? null) !== null;
                    foreach ($lookup('document_items', 'document_id', [$id], $deletedDocument ? null : $limit) as $row) {
                        if (!self::childOf($documents[$id], $row)) continue;
                        $context['lines'][$id][] = $row;
                        if (count($context['lines'][$id]) === $limit) break;
                    }
                    if (count($context['lines'][$id] ?? []) === $limit) continue;
                    $eligibleDocs[] = $id;
                    foreach ($context['lines'][$id] ?? [] as $row) $lineIds[] = (string)$row['id'];
                }
                $presentLines = [];
                foreach ($eligibleDocs as $id) {
                    foreach ($context['lines'][$id] ?? [] as $row) $presentLines[(string)$row['id']] = $id;
                }
                $documentTaxes = $eligibleDocs === [] ? [] : $lookup('document_item_taxes', 'document_id', $eligibleDocs);
                foreach ($documentTaxes as $row) {
                    if (!self::childOf($documents[(string)$row['document_id']] ?? [], $row)) continue;
                    $id = (string)$row['document_id'];
                    // A row whose line was removed in the source is stale; the document tax total still has to match.
                    if (($presentLines[(string)($row['document_item_id'] ?? '')] ?? null) !== $id) continue;
                    if (count($context['taxDocs'][$id] ?? []) <= self::MAX_DOCUMENT_TAX_ROWS) {
                        $context['taxDocs'][$id][(string)$row['id']] = true;
                    }
                }
                $taxIds = [];
                foreach (array_chunk(array_values(array_unique($lineIds)), DatabaseSchema::PAGE) as $part) {
                    foreach ($lookup('document_item_taxes', 'document_item_id', $part) as $row) {
                        if (!self::childOf($documents[(string)($row['document_id'] ?? '')] ?? [], $row)) continue;
                        $lineId = (string)$row['document_item_id'];
                        if (count($context['taxLines'][$lineId] ?? []) > self::MAX_TAX_COMPONENTS) continue;
                        $context['taxLines'][$lineId][] = $row;
                        $taxIds[] = (string)$row['tax_id'];
                    }
                }
                $fetch('taxes', $taxIds);
                $context['taxCatalog'] = $tables['taxes'] ?? [];
                if ($eligibleDocs !== []) {
                    $payments = new RelatedRowCursor(
                        $this->annotateLegs($lookup('transactions', 'document_id', $eligibleDocs), $lookup), 'document_id');
                    foreach ($eligibleDocs as $id) $context['payments'][$id] = $payments->forId($id);
                }
                if ($table === 'document_items') {
                    // Parent qualification is reproduced from the same source
                    // snapshot. Its diagnostics belong to its own source page.
                    $scratch = ['ambiguities' => [], 'ambiguityCount' => 0, 'unresolvedReferences' => 0,
                        'numericStorage' => $report['numericStorage']];
                    foreach ($documents as $id => $document) {
                        $parent = $this->record($label, 'documents', $docRes[$id], $document, $context, $cutoff, $scratch);
                        if (isset($parent['fields']->layout)) {
                            $context['docQualified'][$id] = $parent['fields']->evidence->document ?? true;
                        }
                    }
                }
            }
        }
        if ($table === 'accounts' && $evidence !== null) {
            $accountIds = array_map('strval', array_column($page, 'id'));
            $transactions = new RelatedRowCursor(
                $this->annotateLegs($lookup('transactions', 'account_id', $accountIds), $lookup, $company), 'account_id');
            foreach ($accountIds as $id) $context['accountTransactions'][$id] = $transactions->forId($id);
        }
        if ($table === 'transactions') {
            // The page's own rows may be legs of a transfer: look both legs up for exactly these ids.
            // Only a derived capture needs the verified-pair proof (bounded, same analyzer as the account path).
            $page = iterator_to_array($this->annotateLegs($page, $lookup,
                $derive && $evidence !== null ? $company : null), false);
        }
        $built = [];
        foreach ($page as $row) {
            $id = (string)$row['id'];
            $resource = match ($table) {
                'documents' => $docRes[$id],
                'document_items' => $lineRes[$id],
                default => $schema[$table]['resource'],
            };
            $built[$resource][] = $this->record($label, $table, $resource, $row, $context, $cutoff, $report);
            if ($derive && $table === 'transactions' && $evidence !== null) {
                // Additive, capture-only projection of the same already-annotated source row.
                $movement = $this->movement($label, $row, $tables['accounts'] ?? [], $tables['categories'] ?? [],
                    $evidence, $cutoff, $report);
                if ($movement !== null) {
                    $built['movements'][] = $movement;
                }
                $leg = $this->transferLeg($label, $row, $evidence, $cutoff, $report);
                if ($leg !== null) {
                    $built['transfer_legs'][] = $leg;
                }
            }
            if ($derive && $table === 'reconciliations' && $evidence !== null) {
                // Additive, capture-only projection: the closing of the reconciliation, as statement history.
                $closing = $this->statementClosing($label, $row, $tables['accounts'] ?? [], $evidence, $cutoff,
                    $report);
                if ($closing !== null) {
                    $built['statement_closings'][] = $closing;
                }
            }
            if ($derive && $table === 'taxes' && $evidence !== null) {
                // Additive, capture-only projection: the source tax as a tax rule. The raw tax row is unchanged.
                $rule = $this->taxRule($label, $row, $evidence, $cutoff, $report);
                if ($rule !== null) {
                    $built['tax_rules'][] = $rule;
                }
            }
        }
        if ($derive && $table === 'documents' && $evidence !== null) {
            $excess = [];
            $payments = $this->historicalPayments($label, $built, $evidence, $cutoff, $report, $lookup, $fetch, $tables,
                $excess);
            if ($payments !== []) {
                $built['historical_payments'] = $payments;
            }
            foreach ($excess as $movement) {
                $built['movements'][] = $movement;
            }
            // Cash history of an ACTIVE document that is itself withheld (owner decision 18/12): its payments
            // still enter as standalone movements, so bank balances match the source while the document waits.
            // The same holds for a qualified document whose payment group could not be proven: its cash is kept.
            $withHistory = [];
            foreach ($payments as $payment) {
                $withHistory[(string)$payment['fields']->evidence->document_id] = true;
            }
            foreach ($this->withheldDocumentMovements($label, $built, $evidence, $cutoff, $report, $lookup, $fetch,
                $tables, $withHistory) as $movement) {
                $built['movements'][] = $movement;
            }
        }
        return $built;
    }

    /**
     * Payments of active, non-draft source documents with no historical payments emitted on this page (withheld
     * documents, or qualified ones whose payment group could not be proven) as standalone movements: each
     * related transaction goes through the same movement() rules as an undocumented one, except that its
     * document link is allowed and kept in evidence (withheld_document_id). A deleted or draft document, or a
     * document whose payments are emitted as historical payments, emits nothing here. A document with more than
     * 100 related transactions emits none of them and is counted as withheld_document_group_over_limit.
     *
     * @param array<string,list<array>> $built
     * @return list<array<string,mixed>>
     */
    private function withheldDocumentMovements(string $label, array $built, array $ev, string $cutoff,
        array &$report, callable $lookup, callable $fetch, array &$tables, array $withHistory): array {
        $ids = [];
        foreach (['bills', 'invoices'] as $resource) {
            foreach ($built[$resource] ?? [] as $record) {
                if (($record['state'] ?? null) === 'active' && !isset($withHistory[(string)$record['id']])
                    && ($tables['documents'][(string)$record['id']]['deleted_at'] ?? null) === null
                    && ($tables['documents'][(string)$record['id']]['status'] ?? null) !== 'draft') {
                    $ids[] = (string)$record['id'];
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        usort($ids, self::compareId(...));
        $cursor = new RelatedRowCursor($this->annotateLegs($lookup('transactions', 'document_id', $ids), $lookup),
            'document_id');
        $rows = [];
        foreach ($ids as $id) {
            foreach ($cursor->forId($id) as $tx) {
                if (count($rows[$id] ?? []) >= 100) {
                    // Never partial: the whole group is withheld and reported.
                    unset($rows[$id]);
                    $report['derivedWithheld']['movements']['withheld_document_group_over_limit']
                        = ($report['derivedWithheld']['movements']['withheld_document_group_over_limit'] ?? 0) + 1;
                    break;
                }
                $rows[$id][] = $tx;
            }
        }
        $accountIds = [];
        $categoryIds = [];
        foreach ($rows as $group) {
            foreach ($group as $tx) {
                $accountIds[] = (string)($tx['account_id'] ?? '');
                $categoryIds[] = (string)($tx['category_id'] ?? '');
            }
        }
        $fetch('accounts', $accountIds);
        $fetch('categories', $categoryIds);
        $out = [];
        foreach ($rows as $id => $group) {
            foreach ($group as $tx) {
                if ((string)($tx['document_id'] ?? '') !== (string)$id
                    || ($tx['company_id'] ?? null) !== ($tables['documents'][(string)$id]['company_id'] ?? null)) {
                    continue;
                }
                $movement = $this->movement($label, $tx, $tables['accounts'] ?? [], $tables['categories'] ?? [], $ev,
                    $cutoff, $report, (string)$id);
                if ($movement !== null) {
                    $out[] = $movement;
                }
            }
        }
        usort($out, static fn(array $a, array $b): int => self::compareId($a['id'], $b['id']));
        return $out;
    }

    /**
     * Additive, capture-only projection of the already proven paid amount of a canonical bill/invoice into its
     * individual historical payments. Only a bounded (at most 100) related transaction group is re-read from the
     * same snapshot, for the current page's paid documents; it must reproduce the canonical proof exactly (count,
     * ordered id digest and minor sum) and every row must be ordinary, active, in the document currency at unit
     * rate, before the cutoff day, positive and on an existing same-company bank/cash account of that currency.
     * Otherwise NO row of that document is emitted (never partial) and the reason is counted under
     * report.derivedWithheld.historical_payments. Raw rows are unchanged. No posting, allocation or settlement.
     *
     * @param array<string,list<array>> $built
     * @return list<array<string,mixed>>
     */
    private function historicalPayments(string $label, array $built, array $ev, string $cutoff, array &$report,
        callable $lookup, callable $fetch, array &$tables, array &$excess = []): array {
        $candidates = [];
        foreach (['bills' => 'bill', 'invoices' => 'invoice'] as $resource => $role) {
            foreach ($built[$resource] ?? [] as $record) {
                $fields = $record['fields'];
                if (($record['state'] ?? null) !== 'active' || !isset($fields->layout)
                    || !isset($fields->evidence->document)) {
                    continue;
                }
                $paid = null;
                foreach ($record['money'] as $money) {
                    if ($money['role'] === 'paid') {
                        $paid = $money['minor'];
                    }
                }
                if ($paid !== null && $paid !== '0' && preg_match('/^[1-9][0-9]*$/D', $paid) === 1) {
                    $candidates[(string)$record['id']] = [$resource, $role, $record, $paid];
                }
            }
        }
        if ($candidates === []) {
            return [];
        }
        uksort($candidates, self::compareId(...));
        $ids = array_map('strval', array_keys($candidates));
        $cap = 100;
        // Re-read ONLY these documents' related transactions (the first cursor is consumed), bounded per document.
        $cursor = new RelatedRowCursor($this->annotateLegs($lookup('transactions', 'document_id', $ids), $lookup),
            'document_id');
        $groups = [];
        $overflow = [];
        foreach ($ids as $id) {
            foreach ($cursor->forId($id) as $tx) {
                if (count($groups[$id] ?? []) >= $cap) {
                    $overflow[$id] = true;
                    break;
                }
                $groups[$id][] = $tx;
            }
        }
        $accountIds = [];
        foreach ($groups as $rows) {
            foreach ($rows as $tx) {
                $accountIds[] = (string)($tx['account_id'] ?? '');
            }
        }
        $fetch('accounts', $accountIds);
        $accounts = $tables['accounts'] ?? [];
        $categoryIds = [];
        foreach ($groups as $rows) {
            foreach ($rows as $tx) {
                $categoryIds[] = (string)($tx['category_id'] ?? '');
            }
        }
        $fetch('categories', $categoryIds);
        $categories = $tables['categories'] ?? [];
        $uncategorized = [];
        $out = [];
        $why = static function (string $reason) use (&$report): void {
            $report['derivedWithheld']['historical_payments'][$reason]
                = ($report['derivedWithheld']['historical_payments'][$reason] ?? 0) + 1;
        };
        $p = $ev['precision'];
        foreach ($candidates as $id => [$resource, $role, $record, $paid]) {
            if (isset($overflow[$id])) {
                $why('group_over_limit');
                continue;
            }
            $built = [];
            $txById = [];
            $uncategorized = [];
            $sum = 0;
            $reason = null;
            $digest = hash_init('sha256');
            hash_update($digest, '[');
            foreach ($groups[$id] ?? [] as $tx) {
                if (($tx['deleted_at'] ?? null) !== null) {
                    // A soft-deleted payment is not part of the paid proof either: it is
                    // skipped, never withholding the remaining proven history of the document.
                    continue;
                }
                if ($this->unsupportedShape('transactions', $tx, [], true) !== null
                    || ($tx[self::LEG_KEY] ?? false) === true
                    || !in_array($tx['parent_id'] ?? null, [null, '', '0'], true)
                    || !in_array($tx['split_id'] ?? null, [null, '', '0'], true)
                    || ($tx['type'] ?? null) !== ($role === 'bill' ? 'expense' : 'income')
                    || (string)($tx['document_id'] ?? '') !== (string)$id
                    || ($tx['company_id'] ?? null) !== ($tables['documents'][(string)$id]['company_id'] ?? null)) {
                    $reason = 'payment_shape_unsupported';
                    break;
                }
                if (($tx['currency_code'] ?? null) !== $ev['currency']
                    || preg_match('/^1(?:\.0{1,8})?$/D', (string)($tx['currency_rate'] ?? '')) !== 1) {
                    $reason = 'currency_unproven';
                    break;
                }
                $accountId = (string)($tx['account_id'] ?? '');
                $account = $accounts[$accountId] ?? null;
                if ($account === null || ($account['company_id'] ?? null) !== ($tx['company_id'] ?? null)
                    || ($account['deleted_at'] ?? null) !== null
                    || ($account['currency_code'] ?? null) !== $ev['currency']
                    || !in_array($account['type'] ?? null, ['bank', 'cash'], true)) {
                    $reason = 'account_unproven';
                    break;
                }
                $day = $this->day($tx['paid_at'] ?? null);
                if ($day === null || $day >= substr($cutoff, 0, 10)) {
                    $reason = 'date_unqualified';
                    break;
                }
                $minor = $this->scaled($tx['amount'] ?? null, $p);
                if ($minor === null || preg_match('/^[1-9][0-9]*$/D', $minor) !== 1
                    || (int)$minor > PHP_INT_MAX - $sum) {
                    $reason = 'amount_unqualified';
                    break;
                }
                $sum += (int)$minor;
                $txById[(string)$tx['id']] = $tx;
                hash_update($digest, ($built === [] ? '' : ',') . json_encode((string)$tx['id'], JSON_THROW_ON_ERROR));
                $createdAt = $this->instant($tx['created_at'] ?? null, $cutoff);
                $updatedAt = $this->instant($tx['updated_at'] ?? null, $cutoff);
                if ($createdAt !== null && $updatedAt !== null && $updatedAt < $createdAt) {
                    $updatedAt = null;
                }
                $canonical = ['layout' => self::HISTORICAL_PAYMENT_LAYOUT, 'origin_id' => (string)$tx['id'],
                    'date' => $day, 'direction' => $role === 'bill' ? 'out' : 'in'];
                $money = [['role' => 'amount', 'minor' => $minor, 'currency' => $ev['currency'], 'scale' => $p]];
                $row = $tx;
                unset($row[self::LEG_KEY], $row[self::PROOF_KEY], $row[self::PAIR_KEY]);
                ksort($row, SORT_STRING);
                $built[] = ['id' => (string)$tx['id'],
                    'version' => 'hp-' . substr(hash('sha256', 'historical_payments|' . serialize([$row, $canonical,
                        $money, $id])), 0, 32),
                    'kind' => 'settlement', 'state' => 'active', 'createdAt' => $createdAt, 'updatedAt' => $updatedAt,
                    'money' => $money,
                    'references' => [
                        ['workspaceId' => $label, 'resource' => 'accounts', 'id' => $accountId,
                            'role' => 'account', 'type' => 'reference'],
                        ['workspaceId' => $label, 'resource' => $resource, 'id' => (string)$id,
                            'role' => $role, 'type' => 'reference'],
                        ...$this->cashCategoryReference($label, $tx, $categories, 'historical_payments',
                            $uncategorized),
                    ],
                    'artifacts' => [],
                    'fields' => (object)($canonical + [
                        'evidence' => (object)['table' => 'transactions', 'protocol' => DatabaseSchema::PROTOCOL,
                            'method' => 'document_payment_group', 'source_attested' => false,
                            'settlement_id' => (string)$tx['id'], 'document_id' => (string)$id,
                            'precision' => $p]]),
                ];
            }
            hash_update($digest, ']');
            if ($reason === null) {
                $proof = $record['fields']->evidence->document;
                $sourcePaid = isset($proof->source_paid_minor) ? (string)$proof->source_paid_minor : $paid;
                if ($built === [] || (string)$sum !== $sourcePaid || count($built) !== ($proof->payment_count ?? null)
                    || hash_final($digest) !== ($proof->payment_ids_sha256 ?? null)) {
                    $reason = 'group_unproven';
                }
            }
            if ($reason !== null) {
                $why($reason);
                continue;
            }
            if ($sourcePaid !== $paid) {
                // Overpaid document (owner decision 18/12): the payments settle its total in date order; what is
                // paid beyond it stays standalone cash against the clearing account, from the same transaction.
                usort($built, static fn(array $a, array $b): int => [$a['fields']->date, self::compareId($a['id'], $b['id'])]
                    <=> [$b['fields']->date, 0]);
                $remaining = (int)$paid;
                $capped = [];
                $docExcess = [];
                foreach ($built as $payment) {
                    $amount = (int)$payment['money'][0]['minor'];
                    $part = min($amount, $remaining);
                    $remaining -= $part;
                    if ($part < $amount) {
                        $movement = $this->movement($label, $txById[$payment['id']], $accounts, $categories, $ev,
                            $cutoff, $report, null, (string)$id, (string)($amount - $part));
                        if ($movement === null) {
                            $reason = 'overpayment_excess_unqualified';
                            break;
                        }
                        $docExcess[] = $movement;
                    }
                    if ($part > 0) {
                        $payment['money'][0]['minor'] = (string)$part;
                        $payment['version'] = 'hp-' . substr(hash('sha256', $payment['version'] . '|capped|' . $part), 0, 32);
                        $capped[] = $payment;
                    }
                }
                if ($reason !== null) {
                    // Nothing of a rejected group is emitted: its cash stays whole as withheld-document movements.
                    $why($reason);
                    continue;
                }
                foreach ($docExcess as $movement) {
                    $excess[] = $movement;
                }
                $built = $capped;
            }
            foreach ($built as $payment) {
                $out[] = $payment;
            }
            // $why is the withheld-reason closure above: the loop must not overwrite it.
            foreach ($uncategorized['derivedUncategorized']['historical_payments'] ?? [] as $cause => $n) {
                $report['derivedUncategorized']['historical_payments'][$cause]
                    = ($report['derivedUncategorized']['historical_payments'][$cause] ?? 0) + $n;
            }
        }
        usort($out, static fn(array $a, array $b): int => self::compareId($a['id'], $b['id']));
        return $out;
    }

    /**
     * Standalone bank-evidence movement for one active, ordinary income/expense transaction. Every condition is
     * proven by the row itself or its same-company account; any doubt emits nothing (the raw settlement is
     * unchanged either way) and is counted by reason under report.derivedWithheld.movements. Nothing is guessed:
     * no currency, date, description or account is defaulted, trimmed or converted. A row that is a document
     * payment, claimed by any transfer (verified or not, even deleted), split, child or of another type is never
     * a movement. Source-derived, not independently attested.
     *
     * @param array<string,array<string,?string>> $accounts company-scoped account rows fetched for the page
     * @return ?array<string,mixed>
     */
    private function movement(string $label, array $row, array $accounts, array $categories, array $ev, string $cutoff,
        array &$report, ?string $withheldDocument = null, ?string $excessOf = null, ?string $excessMinor = null): ?array {
        $reason = static function (string $why) use (&$report): ?array {
            $report['derivedWithheld']['movements'][$why] = ($report['derivedWithheld']['movements'][$why] ?? 0) + 1;
            return null;
        };
        $id = (string)($row['id'] ?? '');
        $sourceId = $id;
        if ($excessOf !== null) {
            // The part of a document payment beyond the document total: its own derived record.
            $id .= ':excess';
            $withheldDocument = $excessOf;
        }
        if ($this->unsupportedShape('transactions', $row, [], true) !== null) {
            return $reason('shape_or_transfer_claim');
        }
        if (($row['deleted_at'] ?? null) !== null) {
            return $reason('state_not_active');
        }
        if (!in_array($row['document_id'] ?? null, [null, '', '0'], true) && $withheldDocument === null) {
            return $reason('document_linked');
        }
        if (($row['currency_code'] ?? null) !== $ev['currency']
            || preg_match('/^1(?:\.0{1,8})?$/D', (string)($row['currency_rate'] ?? '')) !== 1) {
            return $reason('currency_unproven');
        }
        $accountId = (string)($row['account_id'] ?? '');
        $account = $accounts[$accountId] ?? null;
        if ($account === null || ($account['company_id'] ?? null) !== ($row['company_id'] ?? null)
            || ($account['deleted_at'] ?? null) !== null || ($account['currency_code'] ?? null) !== $ev['currency']
            || !in_array($account['type'] ?? null, ['bank', 'cash'], true)) {
            return $reason('account_unproven');
        }
        $day = $this->day($row['paid_at'] ?? null);
        // A DATETIME on the UTC cutoff day does not prove its ordering (same rule as the account balance proof).
        if ($day === null || $day >= substr($cutoff, 0, 10)) {
            return $reason('date_unqualified');
        }
        $minor = $this->scaled($row['amount'] ?? null, $ev['precision']);
        if ($minor === null || $minor === '0') {
            return $reason('amount_unqualified');
        }
        if ($excessOf !== null) {
            if ($excessMinor === null || preg_match('/^[1-9][0-9]*$/D', $excessMinor) !== 1
                || (int)$excessMinor > (int)$minor) {
                return $reason('amount_unqualified');
            }
            $minor = $excessMinor;
        }
        [$description, $descriptionSource] = $this->bankDescription($row['description'] ?? null,
            'Akaunting transaction AKA-TX-' . $sourceId, 'derived_from_transaction_id');
        if ($description === null) {
            return $reason('description_unqualified');
        }
        $createdAt = $this->instant($row['created_at'] ?? null, $cutoff);
        $updatedAt = $this->instant($row['updated_at'] ?? null, $cutoff);
        if ($createdAt !== null && $updatedAt !== null && $updatedAt < $createdAt) {
            $updatedAt = null;
        }
        $canonical = ['layout' => self::MOVEMENT_LAYOUT, 'origin_id' => $id, 'date' => $day,
            'direction' => $row['type'] === 'income' ? 'in' : 'out', 'description' => $description];
        $counterCode = $excessOf !== null ? self::OTHER_CATEGORY_ACCOUNT_CODE
            : $this->cashCounterAccountCode($row, $categories);
        if ($counterCode !== null) {
            $canonical['counter_account_code'] = $counterCode;
        }
        $money = [['role' => 'amount', 'minor' => $minor, 'currency' => $ev['currency'], 'scale' => $ev['precision']]];
        $references = [['workspaceId' => $label, 'resource' => 'accounts', 'id' => $accountId,
            'role' => 'account', 'type' => 'reference'],
            ...$this->cashCategoryReference($label, $row, $categories, 'movements', $report)];
        unset($row[self::LEG_KEY], $row[self::PROOF_KEY], $row[self::PAIR_KEY]);
        ksort($row, SORT_STRING);
        return ['id' => $id,
            'version' => 'mov-' . substr(hash('sha256', 'movements|' . serialize([$row, $canonical, $money])), 0, 32),
            'kind' => 'bank_evidence', 'state' => 'active', 'createdAt' => $createdAt, 'updatedAt' => $updatedAt,
            'money' => $money, 'references' => $references, 'artifacts' => [],
            'fields' => (object)($canonical + [
                'evidence' => (object)(['table' => 'transactions', 'protocol' => DatabaseSchema::PROTOCOL,
                    'method' => $excessOf !== null ? 'document_overpayment_excess'
                        : ($withheldDocument === null ? 'ordinary_income_expense_row' : 'withheld_document_payment'),
                    'source_attested' => false,
                    'settlement_id' => $sourceId, 'description_source' => $descriptionSource,
                    'precision' => $ev['precision']]
                    + ($excessOf !== null ? ['overpaid_document_id' => $excessOf]
                        : ($withheldDocument === null ? [] : ['withheld_document_id' => $withheldDocument])))])];
    }

    /**
     * Read-only statement closing of one source reconciliation: its account, the covered period (the dates of
     * started_at and ended_at), the closing balance and the reconciled flag. A reconciliation deleted at the
     * source is archived history (source_deleted_at). The balance is never recomputed, converted or adjusted:
     * the core compares it with the ledger and posts nothing. Any doubt emits nothing and is counted under
     * report.derivedWithheld.statement_closings. Source-derived, not independently attested.
     *
     * @param array<string,array<string,?string>> $accounts company-scoped account rows fetched for the page
     * @return ?array<string,mixed>
     */
    private function statementClosing(string $label, array $row, array $accounts, array $ev, string $cutoff,
        array &$report): ?array {
        $reason = static function (string $why) use (&$report): ?array {
            $report['derivedWithheld']['statement_closings'][$why]
                = ($report['derivedWithheld']['statement_closings'][$why] ?? 0) + 1;
            return null;
        };
        $id = (string)($row['id'] ?? '');
        $accountId = (string)($row['account_id'] ?? '');
        $account = $accounts[$accountId] ?? null;
        if ($account === null || ($account['company_id'] ?? null) !== ($row['company_id'] ?? null)
            || ($account['deleted_at'] ?? null) !== null || ($account['currency_code'] ?? null) !== $ev['currency']
            || !in_array($account['type'] ?? null, ['bank', 'cash'], true)) {
            return $reason('account_unproven');
        }
        $through = $this->day($row['ended_at'] ?? null);
        $from = ($row['started_at'] ?? null) === null ? null : $this->day($row['started_at']);
        if ($through === null || (($row['started_at'] ?? null) !== null && $from === null)
            || ($from !== null && $from > $through) || $through >= substr($cutoff, 0, 10)) {
            return $reason('period_unqualified');
        }
        $minor = $this->scaled($row['closing_balance'] ?? null, $ev['precision'], true);
        if ($minor === null) {
            return $reason('amount_unqualified');
        }
        $reconciled = match ((string)($row['reconciled'] ?? '')) {'1', 'true' => true, '0', 'false' => false,
            default => null};
        if ($reconciled === null) {
            return $reason('reconciled_unqualified');
        }
        $deletedAt = null;
        if (($row['deleted_at'] ?? null) !== null) {
            $deletedAt = $this->instant($row['deleted_at'], $cutoff);
            if ($deletedAt === null) {
                return $reason('deleted_at_unqualified');
            }
        }
        $canonical = ['layout' => self::STATEMENT_CLOSING_LAYOUT, 'origin_id' => $id, 'period_through' => $through,
            'reconciled' => $reconciled]
            + ($from === null ? [] : ['period_from' => $from])
            + ($deletedAt === null ? [] : ['source_deleted_at' => $deletedAt]);
        $money = [['role' => 'closing', 'minor' => $minor, 'currency' => $ev['currency'], 'scale' => $ev['precision']]];
        $references = [['workspaceId' => $label, 'resource' => 'accounts', 'id' => $accountId,
            'role' => 'account', 'type' => 'reference']];
        $createdAt = $this->instant($row['created_at'] ?? null, $cutoff);
        $updatedAt = $this->instant($row['updated_at'] ?? null, $cutoff);
        if ($createdAt !== null && $updatedAt !== null && $updatedAt < $createdAt) {
            $updatedAt = null;
        }
        $source = $row;
        ksort($source, SORT_STRING);
        return ['id' => $id,
            'version' => 'stc-' . substr(hash('sha256', 'statement_closings|' . serialize([$source, $canonical,
                $money])), 0, 32),
            'kind' => 'bank_evidence', 'state' => $deletedAt === null ? 'active' : 'archived',
            'createdAt' => $createdAt, 'updatedAt' => $updatedAt,
            'money' => $money, 'references' => $references, 'artifacts' => [],
            'fields' => (object)($canonical + [
                'evidence' => (object)['table' => 'reconciliations', 'protocol' => DatabaseSchema::PROTOCOL,
                    'method' => 'reconciliation_closing', 'source_attested' => false,
                    'precision' => $ev['precision']]])];
    }

    /**
     * One source tax as a neutral tax rule (librefinance.neutral.tax_rule.v1). Code `AKT-<id>`, the name as label
     * (whitespace normalized, cut to 150 characters), the declared company country, the kind from TAX_RULE_KINDS,
     * the percent rate as exact whole basis points and validity from the creation day. A tax deleted at the source
     * is valid through its deletion day; a disabled tax through the day of its last update (the disabling edit).
     * The rule is always active: the core keeps an ended rule by its validity, not by an archived state. Any doubt
     * emits nothing and is counted under report.derivedWithheld.tax_rules. Source-derived, not attested.
     *
     * @return ?array<string,mixed>
     */
    private function taxRule(string $label, array $row, array $ev, string $cutoff, array &$report): ?array {
        $reason = static function (string $why) use (&$report): ?array {
            $report['derivedWithheld']['tax_rules'][$why] = ($report['derivedWithheld']['tax_rules'][$why] ?? 0) + 1;
            return null;
        };
        $id = (string)($row['id'] ?? '');
        $type = (string)($row['type'] ?? '');
        if (!isset(self::TAX_RULE_KINDS[$type])) {
            return $reason('tax_type_unsupported');
        }
        [$kind, $inclusive] = self::TAX_RULE_KINDS[$type];
        $name = $row['name'] ?? null;
        if (is_string($name) && str_starts_with($name, DatabaseSchema::LITERAL_MARKER)) {
            $name = substr($name, strlen(DatabaseSchema::LITERAL_MARKER));
        } elseif (is_string($name) && str_starts_with($name, DatabaseSchema::OMITTED_MARKER)) {
            $name = null;
        }
        $name = is_string($name) && preg_match('//u', $name) === 1
            ? trim((string)preg_replace('/[\p{Cc}\s\p{Z}]+/u', ' ', $name)) : '';
        if ($name === '') {
            return $reason('label_unqualified');
        }
        $name = rtrim(mb_substr($name, 0, 150));
        $rate = (string)($row['rate'] ?? '');
        if (preg_match('/^([0-9]{1,4})(?:\.([0-9]{1,8}))?$/D', $rate, $m) !== 1) {
            return $reason('rate_unqualified');
        }
        $fraction = str_pad($m[2] ?? '', 8, '0');
        if (substr($fraction, 2) !== '000000') {
            return $reason('rate_not_whole_basis_points');
        }
        $bps = (int)$m[1] * 100 + (int)substr($fraction, 0, 2);
        if ($bps > 100000) {
            return $reason('rate_unqualified');
        }
        $createdAt = $this->instant($row['created_at'] ?? null, $cutoff);
        if ($createdAt === null) {
            return $reason('valid_from_unqualified');
        }
        $from = substr($createdAt, 0, 10);
        $enabled = $row['enabled'] ?? null;
        if (!in_array($enabled, ['0', '1'], true)) {
            return $reason('enabled_unqualified');
        }
        $through = null;
        $throughSource = null;
        if (($row['deleted_at'] ?? null) !== null) {
            $end = $this->instant($row['deleted_at'], $cutoff);
            if ($end === null) {
                return $reason('deleted_at_unqualified');
            }
            [$through, $throughSource] = [substr($end, 0, 10), 'deleted_at'];
        } elseif ($enabled === '0') {
            $end = $this->instant($row['updated_at'] ?? null, $cutoff);
            if ($end === null) {
                return $reason('disabled_end_unknown');
            }
            [$through, $throughSource] = [substr($end, 0, 10), 'updated_at_of_disabled_tax'];
        }
        if ($through !== null && $through < $from) {
            return $reason('validity_unqualified');
        }
        $canonical = ['layout' => self::TAX_RULE_LAYOUT, 'code' => 'AKT-' . $id, 'label' => $name,
            'country' => $ev['country'], 'tax_kind' => $kind, 'rate_bps' => $bps, 'inclusive' => $inclusive,
            'valid_from' => $from]
            + ($through === null ? [] : ['valid_through' => $through])
            + ['source_ref' => $label . ':taxes:' . $id];
        $updatedAt = $this->instant($row['updated_at'] ?? null, $cutoff);
        if ($updatedAt !== null && $updatedAt < $createdAt) {
            $updatedAt = null;
        }
        $source = $row;
        ksort($source, SORT_STRING);
        return ['id' => $id,
            'version' => 'txr-' . substr(hash('sha256', 'tax_rules|' . serialize([$source, $canonical])), 0, 32),
            'kind' => 'master_data', 'state' => 'active',
            'createdAt' => $createdAt, 'updatedAt' => $updatedAt,
            'money' => [], 'references' => [], 'artifacts' => [],
            'fields' => (object)($canonical + [
                'evidence' => (object)['table' => 'taxes', 'protocol' => DatabaseSchema::PROTOCOL,
                    'method' => 'akaunting_tax', 'source_attested' => false, 'source_type' => $type,
                    'source_rate' => $rate, 'source_enabled' => $enabled === '1',
                    'valid_through_source' => $throughSource]])];
    }

    /**
     * Cash-basis counter ledger account of a transaction whose own category (same company, live or deleted at
     * the source) is neither income nor expense, e.g. Akaunting's "Transfer" category on a one-sided transfer
     * or a member advance. All of them name the one clearing account OTHER_CATEGORY_ACCOUNT_CODE, created by
     * the operator; the core leaves the row unposted otherwise.
     *
     * @param array<string,array<string,?string>> $categories company-scoped category rows fetched for the page
     */
    private function cashCounterAccountCode(array $tx, array $categories): ?string {
        $id = (string)($tx['category_id'] ?? '');
        $category = preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1 ? ($categories[$id] ?? null) : null;
        if ($category === null || ($category['company_id'] ?? null) !== ($tx['company_id'] ?? null)
            || in_array($category['type'] ?? null, ['income', 'expense'], true)) {
            return null;
        }
        return self::OTHER_CATEGORY_ACCOUNT_CODE;
    }

    /**
     * Cash-basis category of one income/expense transaction: the transaction's own Akaunting category, referenced
     * only when it is an income/expense category of the same company, live or deleted at the source (imported as
     * archived history, which the core accepts for historical posting). Anything else carries no reference and is counted by reason under report.derivedUncategorized.<kind>;
     * the derived row itself is never withheld for its category (the core reports it as not posted).
     *
     * @param array<string,array<string,?string>> $categories company-scoped category rows fetched for the page
     * @return list<array<string,string>>
     */
    private function cashCategoryReference(string $label, array $tx, array $categories, string $kind,
        array &$report): array {
        $id = (string)($tx['category_id'] ?? '');
        $category = preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1 ? ($categories[$id] ?? null) : null;
        $why = match (true) {
            $category === null => 'category_missing',
            ($category['company_id'] ?? null) !== ($tx['company_id'] ?? null) => 'category_unproven',
            // A category deleted at the source is imported as archived history; the core accepts archived
            // categories for historical posting, so the cash row keeps it (cash basis follows the row).
            !in_array($category['type'] ?? null, ['income', 'expense'], true) => 'category_type_unsupported',
            default => null,
        };
        if ($why !== null) {
            $report['derivedUncategorized'][$kind][$why] = ($report['derivedUncategorized'][$kind][$why] ?? 0) + 1;
            return [];
        }
        return [['workspaceId' => $label, 'resource' => 'categories', 'id' => $id, 'role' => 'category',
            'type' => 'reference']];
    }

    /**
     * Qualification of ONE leg of a verified transfer pair. Null reason = qualified; the minor amount is returned.
     *
     * @return array{0:?string,1:?string} [reason, minor]
     */
    private function legQualification(array $leg, ?array $account, array $ev, string $cutoff, ?string $company): array {
        if (($leg['deleted_at'] ?? null) !== null) {
            return ['state_not_active', null];
        }
        if (!in_array($leg['document_id'] ?? null, [null, '', '0'], true)
            || !in_array($leg['parent_id'] ?? null, [null, '', '0'], true)
            || !in_array($leg['split_id'] ?? null, [null, '', '0'], true)
            || ($company !== null && ($leg['company_id'] ?? null) !== $company)) {
            return ['shape_unsupported', null];
        }
        if (($leg['currency_code'] ?? null) !== $ev['currency']
            || preg_match('/^1(?:\.0{1,8})?$/D', (string)($leg['currency_rate'] ?? '')) !== 1) {
            return ['currency_unproven', null];
        }
        if ($account === null || ($account['company_id'] ?? null) !== ($leg['company_id'] ?? null)
            || ($account['id'] ?? null) !== ($leg['account_id'] ?? null)
            || ($account['deleted_at'] ?? null) !== null || ($account['currency_code'] ?? null) !== $ev['currency']
            || !in_array($account['type'] ?? null, ['bank', 'cash'], true)) {
            return ['account_unproven', null];
        }
        $day = $this->day($leg['paid_at'] ?? null);
        if ($day === null || $day >= substr($cutoff, 0, 10)) {
            return ['date_unqualified', null];
        }
        $minor = $this->scaled($leg['amount'] ?? null, $ev['precision']);
        if ($minor === null || $minor === '0' || str_starts_with($minor, '-')) {
            return ['amount_unqualified', null];
        }
        return [null, $minor];
    }

    /**
     * One side of a transfer proven complete and unique (same currency, no competing claim) by
     * CashRelationshipExtractor through the bounded leg proof. Emitted only when BOTH legs qualify together, so a
     * leg never references a reciprocal that is not emitted. Same source id as the raw transaction; never an
     * ordinary movement (shape_or_transfer_claim) and never a second source row. Any doubt emits nothing and is
     * counted under report.derivedWithheld.transfer_legs. Source-derived, not independently attested.
     *
     * The proof annotation carries both accounts, so qualification does not depend on the page's own fetches.
     *
     * @return ?array<string,mixed>
     */
    private function transferLeg(string $label, array $row, array $ev, string $cutoff, array &$report): ?array {
        $reason = static function (string $why) use (&$report): ?array {
            $report['derivedWithheld']['transfer_legs'][$why] = ($report['derivedWithheld']['transfer_legs'][$why] ?? 0) + 1;
            return null;
        };
        $pair = $row[self::PAIR_KEY] ?? null;
        if (($row[self::LEG_KEY] ?? null) !== true) {
            return null; // not named by any transfer: an ordinary row, handled by movement()
        }
        $direction = $row[self::PROOF_KEY] ?? null;
        if (!is_array($pair) || !in_array($direction, ['income', 'expense'], true) || !is_array($pair['peer'] ?? null)) {
            return $reason('transfer_unverified');
        }
        $id = (string)($row['id'] ?? '');
        $peer = $pair['peer'];
        $peerId = (string)($peer['id'] ?? '');
        $company = $row['company_id'] ?? null;
        [$why, $minor] = $this->legQualification($row, $pair['own_account'] ?? null, $ev, $cutoff, $company);
        if ($why !== null) {
            return $reason($why);
        }
        [$peerWhy, $peerMinor] = $this->legQualification($peer, $pair['peer_account'] ?? null, $ev, $cutoff, $company);
        if ($peerWhy !== null) {
            return $reason('counterpart_' . $peerWhy);
        }
        if ($peerMinor !== $minor || $peerId === '' || $peerId === $id
            || ($peer['account_id'] ?? null) === ($row['account_id'] ?? null)) {
            return $reason('pair_inconsistent');
        }
        // The destination rejects a pair whose legs are booked on different days, so both are withheld here.
        if ($this->day($row['paid_at'] ?? null) !== $this->day($peer['paid_at'] ?? null)) {
            return $reason('pair_date_mismatch');
        }
        // The counterpart is emitted only if its own description qualifies too (the same rule applied
        // below to this leg). Otherwise this leg would reference a reciprocal that is never emitted and
        // the capture could not seal (interchange_missing_reference).
        $transferId = (string)($pair['transfer'] ?? '');
        $derived = 'Transfer AKA-TR-' . $transferId;
        if ($this->bankDescription($peer['description'] ?? null, $derived, 'derived_from_transfer_id')[0] === null) {
            return $reason('counterpart_description_unqualified');
        }
        [$description, $descriptionSource] = $this->bankDescription($row['description'] ?? null, $derived,
            'derived_from_transfer_id');
        if ($description === null) {
            return $reason('description_unqualified');
        }
        $createdAt = $this->instant($row['created_at'] ?? null, $cutoff);
        $updatedAt = $this->instant($row['updated_at'] ?? null, $cutoff);
        if ($createdAt !== null && $updatedAt !== null && $updatedAt < $createdAt) {
            $updatedAt = null;
        }
        $canonical = ['layout' => self::TRANSFER_LEG_LAYOUT, 'origin_id' => $id,
            'date' => $this->day($row['paid_at'] ?? null), 'direction' => $direction === 'income' ? 'in' : 'out',
            'description' => $description];
        $money = [['role' => 'amount', 'minor' => $minor, 'currency' => $ev['currency'], 'scale' => $ev['precision']]];
        $references = [
            ['workspaceId' => $label, 'resource' => 'accounts', 'id' => (string)$row['account_id'],
                'role' => 'account', 'type' => 'reference'],
            ['workspaceId' => $label, 'resource' => 'transfer_legs', 'id' => $peerId,
                'role' => 'counterpart', 'type' => 'reference'],
        ];
        unset($row[self::LEG_KEY], $row[self::PROOF_KEY], $row[self::PAIR_KEY]);
        ksort($row, SORT_STRING);
        return ['id' => $id,
            'version' => 'tl-' . substr(hash('sha256', 'transfer_legs|' . serialize([$row, $canonical, $money,
                $transferId, $peerId])), 0, 32),
            'kind' => 'bank_evidence', 'state' => 'active', 'createdAt' => $createdAt, 'updatedAt' => $updatedAt,
            'money' => $money, 'references' => $references, 'artifacts' => [],
            'fields' => (object)($canonical + [
                'evidence' => (object)['table' => 'transactions', 'protocol' => DatabaseSchema::PROTOCOL,
                    'method' => 'verified_transfer_pair', 'source_attested' => false,
                    'settlement_id' => $id, 'transfer_id' => $transferId, 'counterpart_id' => $peerId,
                    'description_source' => $descriptionSource, 'precision' => $ev['precision']]])];
    }

    /**
     * Bounded per-page proof of transfer / reconciliation relationships, using the same pure analyzer as the
     * whole-company path. Legs, members and accounts are fetched by id. Transfer claimants are capped per leg;
     * reconciliation claims come from the company snapshot, with hidden membership scoped to each account.
     *
     * @param array<string,array<string,array<string,?string>>> $tables
     * @return array<string,array<string,array<string,mixed>>>
     */
    private function streamCashProof(int $company, string $table, array $page, array &$tables, callable $fetch,
        callable $lookup, ?ReconciliationClaimIndex $claimIndex): array {
        $valid = static fn(string $id): bool => preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1;
        $pageIds = [];
        foreach ($page as $row) {
            $pageIds[(string)$row['id']] = true;
        }
        $rows = [];
        foreach ($page as $row) {
            $rows[(string)$row['id']] = $row;
        }
        if ($table === 'transfers') {
            $columns = ['expense_transaction_id', 'income_transaction_id'];
            $legs = [];
            foreach ($page as $row) {
                foreach ($columns as $column) {
                    $leg = (string)($row[$column] ?? '');
                    if ($valid($leg)) $legs[$leg] = true;
                }
            }
            $legIds = array_map('strval', array_keys($legs));
            $fetch('transactions', $legIds);
            $accountIds = [];
            foreach ($legIds as $leg) {
                if (isset($tables['transactions'][$leg])) $accountIds[] = (string)($tables['transactions'][$leg]['account_id'] ?? '');
            }
            $fetch('accounts', $accountIds);
            $seen = [];
            foreach ($page as $row) {
                foreach ($columns as $column) {
                    $leg = (string)($row[$column] ?? '');
                    if (isset($legs[$leg])) $seen[$leg][(string)$row['id']] = true;
                }
            }
            foreach ($columns as $column) {
                foreach ($legIds as $requested) {
                    if (count($seen[$requested] ?? []) >= 2) continue;
                    foreach ($lookup('transfers', $column, [$requested]) as $other) {
                        $id = (string)$other['id'];
                        if (isset($rows[$id])) continue;
                        $rows[$id] = $other;
                        foreach ($columns as $named) {
                            $leg = (string)($other[$named] ?? '');
                            if (isset($legs[$leg]) && count($seen[$leg] ?? []) < 2) {
                                $seen[$leg][$id] = true;
                            }
                        }
                        if (count($seen[$requested] ?? []) >= 2) break;
                    }
                }
            }
            $analysis = CashRelationshipExtractor::analyze(['transfers' => array_values($rows),
                'transactions' => array_values($tables['transactions'] ?? []),
                'accounts' => array_values($tables['accounts'] ?? [])]);
            return ['transfers' => array_intersect_key($analysis['transfers'], $pageIds)];
        }

        // Explicit claims are company-wide; only hidden membership is scoped to the row's account.
        $wanted = [];
        $claimMembers = [];
        $accounts = [];
        $overLimit = [];
        foreach ($page as $row) {
            [$members] = CashRelationshipExtractor::claims($row['transactions'] ?? null);
            foreach ($members as $member) $claimMembers[$member] = true;
            if (count($members) > CashRelationshipExtractor::MAX_MEMBERS) {
                $overLimit[(string)$row['id']] = true;
                $members = array_slice($members, 0, CashRelationshipExtractor::MAX_MEMBERS);
            }
            foreach ($members as $member) $wanted[$member] = true;
            $accounts[(string)($row['account_id'] ?? '')] = true;
        }
        $fetch('transactions', array_map('strval', array_keys($wanted)));
        $claims = $claimIndex !== null ? $claimIndex->evidence($claimMembers, $accounts)
            : ReconciliationClaimIndex::forPage(
                $lookup('reconciliations', 'company_id', [(string)$company]), $claimMembers, $accounts);
        $analysis = CashRelationshipExtractor::analyze(['reconciliations' => $page,
            'transactions' => array_values($tables['transactions'] ?? []),
            'accounts' => array_values($tables['accounts'] ?? [])], $claims);
        $result = array_intersect_key($analysis['reconciliations'], $pageIds);
        foreach ($result as $id => &$item) {
            if (isset($overLimit[(string)$id])) {
                // Members beyond the fetch cap were not looked up: never report them as unresolved, never verify.
                $item['reasons'] = array_values(array_unique(array_merge(
                    array_diff($item['reasons'], ['member_unresolved']), ['member_proof_over_limit'])));
                $item['status'] = 'unverified';
            }
        }
        unset($item);
        return ['reconciliations' => $result];
    }

    /**
     * Akaunting keeps a category color either as #RRGGBB or as a Tailwind CSS class name (its color picker):
     * classes map to the Tailwind v3 default palette. Any other shape returns null (core default color).
     */
    private const TAILWIND_COLORS = [
        'green-500' => '#22C55E', 'green-600' => '#16A34A', 'red-500' => '#EF4444', 'red-600' => '#DC2626',
        'blue-500' => '#3B82F6', 'blue-600' => '#2563EB', 'indigo-500' => '#6366F1', 'indigo-600' => '#4F46E5',
        'indigo-800' => '#3730A3', 'purple-500' => '#A855F7', 'purple-600' => '#9333EA', 'yellow-500' => '#EAB308',
        'orange-500' => '#F97316', 'pink-500' => '#EC4899', 'gray-500' => '#6B7280', 'teal-500' => '#14B8A6',
    ];

    public static function categoryColor(mixed $color): ?string {
        if (!is_string($color)) {
            return null;
        }
        $color = strtolower(trim($color));
        if (preg_match('/^#[0-9a-f]{6}$/D', $color) === 1) {
            return strtoupper($color);
        }
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/D', $color, $m) === 1) {
            return strtoupper('#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3]);
        }
        return self::TAILWIND_COLORS[$color] ?? null;
    }

    private static function compareId(string $a, string $b): int {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }

    private function evidence(array $evidence): array {
        $declared = [];
        foreach ($evidence as $entry) {
            if (!is_array($entry) || !is_int($entry['company'] ?? null)
                || preg_match('/^[A-Z]{2}$/D', (string)($entry['country'] ?? '')) !== 1
                || preg_match('/^[A-Z0-9-]{0,32}$/D', (string)($entry['region'] ?? '')) !== 1
                || preg_match('/^[A-Z]{3}$/D', (string)($entry['currency'] ?? '')) !== 1
                || !is_int($entry['precision'] ?? null) || $entry['precision'] < 0 || $entry['precision'] > 4
                || isset($declared[$entry['company']])) {
                $this->fail('database_invalid_evidence');
            }
            $declared[$entry['company']] = ['country' => $entry['country'], 'region' => (string)($entry['region'] ?? ''),
                'currency' => $entry['currency'], 'precision' => $entry['precision']];
            if (array_key_exists('catalogCurrency', $entry) || array_key_exists('catalogPrecision', $entry)) {
                $cc = $entry['catalogCurrency'] ?? null;
                $cp = $entry['catalogPrecision'] ?? null;
                if (!is_string($cc) || preg_match('/^[A-Z]{3}$/D', $cc) !== 1
                    || !is_int($cp) || $cp < 0 || $cp > 4) {
                    $this->fail('database_invalid_evidence');
                }
                $declared[$entry['company']]['catalogCurrency'] = $cc;
                $declared[$entry['company']]['catalogPrecision'] = $cp;
            }
        }
        return $declared;
    }

    /** Single JSON document that carries the exact byte strings for supplying to core's review UI. */
    public static function envelope(array $result): string {
        return json_encode(['manifest' => $result['manifest'], 'chunks' => (object)$result['chunks'],
            'artifacts' => (object)$result['artifacts']], self::FLAGS);
    }

    /**
     * @param array<string,list<array<string,?string>>> $tables
     * @return array<string,list<string>> resource => encoded records
     */
    private function company(string $label, array $tables, string $cutoff, array &$report, ?array $evidence = null): array {
        $docRes = [];
        $docCurrency = [];
        foreach ($tables['documents'] ?? [] as $d) {
            $docRes[(string)$d['id']] = ['bill' => 'bills', 'invoice' => 'invoices'][(string)$d['type']] ?? 'other_documents';
            $docCurrency[(string)$d['id']] = $d['currency_code'];
        }
        $ids = [];
        $plan = [];
        foreach (DatabaseSchema::order() as $table) {
            $cfg = DatabaseSchema::tables()[$table];
            foreach ($tables[$table] ?? [] as $row) {
                // Positive decimal id of at most 20 digits, the same range the extractor accepts (BIGINT UNSIGNED).
                if (preg_match('/^[1-9][0-9]{0,19}$/D', (string)$row['id']) !== 1) {
                    $this->fail('database_invalid_identity');
                }
                $resource = match ($table) {
                    'documents' => $docRes[(string)$row['id']],
                    'document_items' => ['bills' => 'bill_lines', 'invoices' => 'invoice_lines']
                        [$docRes[(string)$row['document_id']] ?? ''] ?? 'other_document_lines',
                    default => $cfg['resource'],
                };
                if (isset($ids[$resource][(string)$row['id']])) {
                    $this->fail('database_duplicate_identity');
                }
                $ids[$resource][(string)$row['id']] = true;
                $plan[] = [$table, $resource, $row];
            }
        }
        $lineRes = [];
        foreach ($plan as [$table, $resource, $row]) {
            if ($table === 'document_items') {
                $lineRes[(string)$row['id']] = $resource;
            }
        }
        $contactType = [];
        foreach ($tables['contacts'] ?? [] as $c) {
            $contactType[(string)$c['id']] = $c['type'] ?? null;
        }
        $lineDoc = [];
        foreach ($tables['document_items'] ?? [] as $l) {
            $lineDoc[(string)$l['id']] = (string)($l['document_id'] ?? '');
        }
        $documentRows = [];
        foreach ($tables['documents'] ?? [] as $d) {
            $documentRows[(string)($d['id'] ?? '')] = $d;
        }
        $totals = [];
        foreach ($tables['document_totals'] ?? [] as $t) {
            if (!self::childOf($documentRows[(string)($t['document_id'] ?? '')] ?? [], $t)) continue;
            // Only totals that belong to a document of this company and carry the same document type.
            $id = (string)($t['document_id'] ?? '');
            if (count($totals[$id] ?? []) <= self::MAX_DOCUMENT_TOTAL_ROWS) $totals[$id][] = self::totalEvidence($t);
        }
        $contactLifecycle = [];
        foreach ($tables['contacts'] ?? [] as $c) {
            $contactLifecycle[(string)$c['id']] = self::documentPartyLifecycle($c);
        }
        $invoiceParties = [];
        foreach ($tables['documents'] ?? [] as $d) {
            if (($d['type'] ?? null) === 'invoice' && ($d['deleted_at'] ?? null) === null) {
                $invoiceParties[(string)($d['contact_id'] ?? '')] = true;
            }
        }
        $contactRoles = $this->contactRoles($tables['contacts'] ?? [], $invoiceParties);
        $lines = [];
        foreach ($tables['document_items'] ?? [] as $l) {
            $lines[(string)($l['document_id'] ?? '')][] = $l;
        }
        $presentLines = [];
        foreach ($tables['document_items'] ?? [] as $l) {
            if (self::childOf($documentRows[(string)($l['document_id'] ?? '')] ?? [], $l)) {
                $presentLines[(string)($l['id'] ?? '')] = (string)($l['document_id'] ?? '');
            }
        }
        $taxDocs = [];
        $taxLines = [];
        foreach ($tables['document_item_taxes'] ?? [] as $t) {
            if (self::childOf($documentRows[(string)($t['document_id'] ?? '')] ?? [], $t)) {
                $docId = (string)($t['document_id'] ?? '');
                $lineId = (string)($t['document_item_id'] ?? '');
                // A row whose line was removed in the source is stale document evidence; the document tax total
                // still has to match. It stays line evidence, so a row naming a present line of another document
                // still withholds that line.
                if (($presentLines[$lineId] ?? null) === $docId
                    && count($taxDocs[$docId] ?? []) <= self::MAX_DOCUMENT_TAX_ROWS) {
                    $taxDocs[$docId][(string)$t['id']] = true;
                }
                if (count($taxLines[$lineId] ?? []) <= self::MAX_TAX_COMPONENTS) $taxLines[$lineId][] = $t;
            }
        }
        $payments = [];
        foreach ($tables['transactions'] ?? [] as $t) {
            $linked = (string)($t['document_id'] ?? '');
            if ($linked !== '' && $linked !== '0') {
                $payments[$linked][] = $t;
            }
        }
        $accountTransactions = [];
        foreach ($tables['transactions'] ?? [] as $tx) {
            $accountTransactions[(string)($tx['account_id'] ?? '')][] = $tx;
        }
        // Cash relationships (transfer pairs, reconciliation membership, payment shapes) are verified against the
        // same company-scoped rows; nothing outside them can ever verify a relationship.
        $cash = CashRelationshipExtractor::analyze($tables);
        // Legs of verified AND of unverified transfer rows are never ordinary settlement money: the first are
        // proven transfer movements, the second are incomplete or contradictory evidence kept as raw text only.
        // Direction of every leg of a VERIFIED transfer only (expense column = outflow, income column = inflow);
        // quarantined legs never appear here, so they stay withheld from account movement.
        $cash['verifiedLegs'] = [];
        foreach ($cash['transfers'] as $transfer) {
            // Distinct-currency pairs are verified as pairs but no conversion is proven: not counted here.
            if (($transfer['status'] ?? null) === 'verified' && ($transfer['distinct_currencies'] ?? true) === false) {
                $cash['verifiedLegs'][(string)$transfer['expense']] = 'expense';
                $cash['verifiedLegs'][(string)$transfer['income']] = 'income';
            }
        }
        $cash['transferLegs'] = array_values(array_unique(array_merge($cash['transferLegs'], $cash['quarantinedLegs'])));
        // Keyed once per company so every per-record check is an isset() lookup, not a list scan.
        $cash['legSet'] = array_fill_keys($cash['transferLegs'], true);
        $report['cashRelationships'][$label] = [
            // Counted per emitted record in record(), after the converter's own downgrades.
            'transfers' => [],
            'reconciliations' => [],
            'payments' => $cash['payments'], 'accounts' => $cash['accounts']];
        // Every source code/SKU of this company only, compared exactly; nothing from another company counts.
        $known = ['categories' => [], 'items' => [], 'documents' => []];
        // Native-compatible document numbers of every document of this company (any type or state), normalized as
        // the native mapper does. A server-omitted over-long value cannot be normalized and blocks every derivation.
        foreach ($tables['documents'] ?? [] as $r) {
            $v = $r['document_number'] ?? null;
            if (!is_string($v)) {
                continue;
            }
            if (str_starts_with($v, "\0lfa-omitted:")) {
                $known['documents']["\0omitted"] = true;
            } elseif (($n = self::nativeNumber($v)) !== null) {
                $known['documents'][$n] = true;
            }
        }
        foreach (['categories' => 'code', 'items' => 'sku'] as $resource => $column) {
            foreach ($tables[$resource] ?? [] as $r) {
                if (is_string($r[$column] ?? null)) {
                    $known[$resource][$r[$column]] = true;
                }
            }
        }
        $context = ['cash' => $cash, 'accountTransactions' => $accountTransactions,
            'transactionsComplete' => isset($tables['transactions']) && is_array($tables['transactions']),
            'ids' => $ids, 'docRes' => $docRes, 'docCurrency' => $docCurrency, 'lineRes' => $lineRes,
            'contactType' => $contactType, 'lineDoc' => $lineDoc, 'totals' => $totals,
            'evidence' => $evidence, 'cutoff' => $cutoff, 'contactLifecycle' => $contactLifecycle, 'lines' => $lines,
            'taxDocs' => $taxDocs, 'taxLines' => $taxLines, 'taxCatalog' => array_column($tables['taxes'] ?? [], null, 'id'),
            'payments' => $payments, 'contactRoles' => $contactRoles, 'documentRows' => $documentRows,
            'deletedCategories' => self::deletedIds($tables['categories'] ?? []),
            'contactQualified' => [], 'docQualified' => [],
            'collide' => static fn(string $resource, string $value, string $id): bool
                => isset($known[$resource][$value]) || ($resource === 'documents' && isset($known['documents']["\0omitted"]))];
        $built = [];
        foreach ($plan as [$table, $resource, $row]) {
            $record = $this->record($label, $table, $resource, $row, $context, $cutoff, $report);
            $layouted = isset($record['fields']->layout);
            if ($resource === 'contacts' && $layouted) {
                $context['contactQualified'][(string)$row['id']] = true;
            }
            if (in_array($resource, ['bills', 'invoices'], true) && $layouted) {
                $context['docQualified'][(string)$row['id']] = $record['fields']->evidence->document ?? true;
            }
            $built[$resource][] = $this->encode($record);
        }
        return $built;
    }

    /** @return array<string,mixed> */
    private function record(string $label, string $table, string $resource, array $row, array $context,
        string $cutoff, array &$report): array {
        $cfg = DatabaseSchema::tables()[$table];
        $id = (string)$row['id'];
        $observed = [];
        $absent = [];
        foreach (array_keys($cfg['columns']) as $column) {
            $value = $row[$column] ?? null;
            if ($value !== null && str_starts_with($value, DatabaseSchema::LITERAL_MARKER)) {
                // The extractor escaped a genuine value that starts with NUL, so it cannot be confused with
                // an omission marker: restore it verbatim.
                $value = substr($value, strlen(DatabaseSchema::LITERAL_MARKER));
            } elseif ($value !== null
                && preg_match('/^\x00lfa-omitted:([0-9]{1,10}):([a-f0-9]{64})$/D', $value, $marker) === 1) {
                // The server withheld an over-long value and returned only its length and SHA-256.
                $absent[$column] = 'omitted_length_' . $marker[1] . '_sha256_' . $marker[2];
                continue;
            }
            if ($value === null) {
                $observed[$column] = null;
            } elseif (strlen($value) > 4096 || preg_match('//u', $value) !== 1) {
                // Never truncate: keep the length and digest as evidence of what was not carried.
                $absent[$column] = 'omitted_length_' . strlen($value) . '_sha256_' . hash('sha256', $value);
            } else {
                $observed[$column] = $value;
            }
        }
        $money = [];
        $shape = $this->unsupportedShape($table, $row, $context['cash']['legSet'] ?? [],
            ($context['cash']['annotated'] ?? false) === true);
        // The internal annotation is never source evidence: it must not reach observed fields or the version hash.
        unset($row[self::LEG_KEY], $row[self::PROOF_KEY], $row[self::PAIR_KEY]);
        foreach ($cfg['money'] as $column => $currencySource) {
            $text = $row[$column] ?? null;
            if ($text === null) {
                $absent[$column] = 'null';
                continue;
            }
            if ($shape !== null) {
                // Transfer legs, splits and child rows are not yet qualified as destination operations.
                // Preserve their raw amounts and the independently captured transfer relationship.
                $absent[$column] = $shape;
                ++$report['ambiguityCount'];
                if (count($report['ambiguities']) < self::MAX_AMBIGUITY_LIST) {
                    $report['ambiguities'][] = ['workspaceId' => $label, 'resource' => $resource, 'id' => $id,
                        'column' => $column, 'reason' => $shape];
                }
                continue;
            }
            $currency = $table === 'items' && isset($context['evidence']['catalogCurrency'])
                ? $context['evidence']['catalogCurrency'] : $this->currency($currencySource, $row, $context);
            $minor = $currency === null ? null : $this->minor($text);
            if ($minor === null) {
                // Not provably exact (or no currency evidence): kept as raw text, never emitted as money.
                $reason = $currency === null ? 'currency_unavailable' : 'ambiguous_amount';
                $absent[$column] = $reason;
                ++$report['ambiguityCount'];
                if (count($report['ambiguities']) < self::MAX_AMBIGUITY_LIST) {
                    $report['ambiguities'][] = ['workspaceId' => $label, 'resource' => $resource, 'id' => $id,
                        'column' => $column, 'reason' => $reason];
                }
                continue;
            }
            $money[] = ['role' => $column, 'minor' => $minor, 'currency' => $currency, 'scale' => 4];
        }
        $references = [];
        foreach ($cfg['refs'] as $column => [$target, $role, $type]) {
            $value = $row[$column] ?? null;
            if ($value === null || $value === '' || $value === '0') {
                continue;
            }
            $targetResource = match ($target) {
                'documents' => $context['docRes'][$value] ?? null,
                'document_items' => $context['lineRes'][$value] ?? null,
                default => DatabaseSchema::tables()[$target]['resource'],
            };
            if ($targetResource === null || !isset($context['ids'][$targetResource][$value])) {
                // Absent or in another company: not a reference of this workspace.
                $absent[$column] = 'unresolved_reference';
                ++$report['unresolvedReferences'];
                continue;
            }
            $references[] = ['workspaceId' => $label, 'resource' => $targetResource, 'id' => $value,
                'role' => $role, 'type' => $type];
        }
        $relationship = null;
        if (in_array($table, ['transfers', 'reconciliations'], true)) {
            $found = $context['cash'][$table][$id] ?? null;
            $relationship = $found ?? ['status' => 'unverified', 'reasons' => ['relationship_not_analyzed']];
            // A leg reference that did not resolve in this company must never read as a verified pair.
            if ($table === 'transfers' && (($absent['expense_transaction_id'] ?? null) === 'unresolved_reference'
                || ($absent['income_transaction_id'] ?? null) === 'unresolved_reference')) {
                $relationship['status'] = 'unverified';
            }
            if ($table === 'reconciliations' && $relationship['status'] === 'verified') {
                foreach ($relationship['members'] as $member) {
                    if (!isset($context['ids']['settlements'][$member])) {
                        $relationship['status'] = 'unverified';
                        $relationship['reasons'][] = 'member_unresolved';
                        break;
                    }
                }
                if ($relationship['status'] === 'verified' && count($references) + count($relationship['members']) > 32) {
                    // Never silently drop members: the core record carries at most 32 references.
                    $relationship['status'] = 'unverified';
                    $relationship['reasons'][] = 'membership_references_over_limit';
                    // The neutral record carries at most 32 references; the count and digest above stay as evidence.
                    $relationship['unresolved_dependency'] = 'neutral_reference_limit';
                }
                if ($relationship['status'] === 'verified') {
                    foreach ($relationship['members'] as $member) {
                        $references[] = ['workspaceId' => $label, 'resource' => 'settlements', 'id' => (string)$member,
                            'role' => 'member', 'type' => 'reference'];
                    }
                }
            }
            if ($table === 'reconciliations' && $relationship['status'] !== 'verified') {
                $relationship['members'] = [];
            }
            // The preview counts the FINAL status of the emitted record, after every downgrade above.
            $report['cashRelationships'][$label][$table][$relationship['status']]
                = ($report['cashRelationships'][$label][$table][$relationship['status']] ?? 0) + 1;
            // Evidence only: no amount, posting, balance or settlement is derived from a relationship.
            $relationship['authoritative'] = false;
            $relationship['destination_reference'] = 'unresolved';
        }
        if ($table === 'document_item_taxes') {
            // A line-tax row is only canonical evidence for its line when it names that line's own document.
            $lineDocument = $context['lineDoc'][(string)($row['document_item_id'] ?? '')] ?? null;
            if ($lineDocument !== null && $lineDocument !== (string)($row['document_id'] ?? '')) {
                $references = array_values(array_filter($references,
                    static fn(array $ref): bool => !in_array($ref['role'], ['document', 'document_item'], true)));
                $absent['document_item_id'] = 'document_mismatch';
                $absent['document_id'] = 'document_mismatch';
                ++$report['unresolvedReferences'];
            }
        }
        $enabled = array_key_exists('enabled', $cfg['columns']) ? ($row['enabled'] ?? null) : '1';
        if (!in_array($enabled, ['0', '1'], true)) {
            $this->fail('database_invalid_state');
        }
        $state = ($row['deleted_at'] ?? null) !== null ? 'deleted' : ($enabled === '0' ? 'archived' : 'active');
        // Master records soft-deleted at the source are imported as archived (inactive) history, never as live
        // data; the deletion stays explicit in fields.evidence.source_lifecycle and fields.observed.deleted_at.
        $sourceDeleted = $state === 'deleted' && (in_array($resource, self::ARCHIVED_WHEN_DELETED, true)
            || (in_array($resource, ['bill_lines', 'invoice_lines'], true)
                && isset($context['documentRows'][(string)($row['document_id'] ?? '')])
                && self::childOf($context['documentRows'][(string)$row['document_id']], $row)));
        if ($sourceDeleted) {
            $state = 'archived';
        }
        $createdAt = $this->instant($row['created_at'] ?? null, $cutoff);
        $updatedAt = $this->instant($row['updated_at'] ?? null, $cutoff);
        if ($createdAt !== null && $updatedAt !== null && $updatedAt < $createdAt) {
            $updatedAt = null;
        }
        foreach (['created_at' => $createdAt, 'updated_at' => $updatedAt] as $column => $value) {
            if ($value === null && ($row[$column] ?? null) !== null) {
                $absent[$column] = 'timestamp_unqualified';
            }
        }
        ksort($row, SORT_STRING);
        $storage = [];
        foreach ($cfg['columns'] as $column => $class) {
            if (isset($report['numericStorage'][$table . '.' . $column])) {
                $storage[$column] = $report['numericStorage'][$table . '.' . $column];
            }
        }
        // A stable identity is derived only for a genuinely absent (NULL or empty) source code/SKU. A present
        // value, valid or not, is never rewritten. The derived value is proven not to equal any source value
        // of the same company, otherwise the row is conservatively withheld.
        $derived = null;
        if ($resource === 'categories' || ($resource === 'items' && isset($context['evidence']['catalogCurrency'],
            $context['evidence']['catalogPrecision']))) {
            $derived = $this->derivedIdentity($label, $resource, $row, $context);
            $context['derived'] = $derived;
        } elseif (in_array($resource, ['bills', 'invoices'], true) && ($context['evidence'] ?? null) !== null) {
            // A present, valid original number that cannot be a native number gets a separate stable native
            // number; the original stays exact in source_number and fields.observed.
            $derived = $this->derivedNumber($label, $resource, $row, $context);
            $context['derived'] = $derived;
        }
        $qualified = $this->qualify($resource, $row, $references, $state, $context);
        $canonical = $qualified[0];
        $withheld = $qualified[1];
        $override = $qualified[2] ?? null;
        $usedDerived = $derived !== null && $canonical !== null && $derived['collision'] === false
            && ($canonical['code'] ?? $canonical['sku'] ?? $canonical['number'] ?? null) === $derived['value'];
        if ($derived !== null) {
            $key = $usedDerived ? 'derivedIdentities' : ($derived['collision'] ? 'derivedIdentityCollisions' : null);
            if ($key !== null) {
                $report[$key][$resource] = ($report[$key][$resource] ?? 0) + 1;
            }
        }
        if ($canonical === null && in_array($resource, ['accounts', 'items', 'bills', 'invoices', 'bill_lines', 'invoice_lines'], true)) {
            foreach ($withheld as $reason) {
                $report['withheldReasons'][$resource][$reason] = ($report['withheldReasons'][$resource][$reason] ?? 0) + 1;
            }
        }
        if ($override !== null) {
            // Positively qualified commercial record: exact layout money and references replace the raw-column
            // projection; the raw columns stay verbatim in fields.observed.
            $money = $override['money'];
            $references = $override['references'];
        }
        if ($canonical !== null && $resource === 'contacts') {
            // The pinned contact layout declares no references: a qualified contact carries none. The category
            // link stays verbatim in fields.observed.category_id, so nothing is lost.
            $references = array_values(array_filter($references,
                static fn(array $ref): bool => $ref['role'] !== 'category'));
        }
        $report['qualified'][$resource] = ($report['qualified'][$resource] ?? 0) + ($canonical === null ? 0 : 1);
        $fields = ['observed' => (object)$observed,
            'unmapped' => (object)['status' => 'none', 'fields' => (object)[]],
            'absent' => (object)$absent,
            'evidence' => (object)['table' => $table, 'protocol' => DatabaseSchema::PROTOCOL,
                'numeric_storage' => (object)$storage]];
        if ($relationship !== null) {
            $fields['relationship'] = (object)$relationship;
        }
        if ($canonical !== null) {
            if ($override !== null) {
                $key = match ($resource) {
                    'accounts' => 'account', 'items' => 'catalog', default => 'document',
                };
                $fields['evidence']->$key = (object)$override['evidence'];
            }
            // Positively qualified: canonical layout fields next to (never instead of) the raw evidence.
            if ($usedDerived) {
                $fields['evidence']->derived_identity = (object)['field' => $derived['column'],
                    'source_value' => $derived['source'], 'method' => 'sha256_workspace_resource_row_id',
                    'workspace' => $label, 'row_id' => $id, 'collision_checked' => true];
                if ($derived['column'] === 'document_number') {
                    $fields['evidence']->derived_identity->native_field = 'number';
                    $fields['evidence']->derived_identity->original_field = 'source_number';
                }
            }
            if ($sourceDeleted) {
                $fields['evidence']->source_lifecycle = (object)['state' => 'deleted',
                    'deleted_at' => $this->instant($row['deleted_at'] ?? null, $cutoff)];
            }
            $fields = $canonical + $fields;
        } elseif ($withheld !== []) {
            $fields['qualification'] = (object)['layout' => null, 'withheld' => $withheld];
        }
        $versionEvidence = ($override !== null || $usedDerived) && ($usedDerived || in_array($resource, ['accounts', 'items'], true)
            || isset($canonical['recorded_withholdings']) || isset($canonical['rounding_adjustment_minor'])
            || in_array('withheld', array_column($override['money'], 'role'), true))
            ? [$row, $canonical, $override] : $row;
        return ['id' => $id, 'version' => 'row-' . substr(hash('sha256', $table . '|' . serialize($versionEvidence)), 0, 32),
            'kind' => (str_starts_with($resource, 'other_') || $shape !== null) ? 'source_only' : $cfg['kind'],
            'state' => $state,
            'createdAt' => $createdAt, 'updatedAt' => $updatedAt,
            'money' => $money, 'references' => $references, 'artifacts' => [],
            'fields' => (object)$fields];
    }

    /**
     * Fallback reasons when a resource has no qualified evidence. No balance, currency, tax, payment or
     * discount amount is manufactured.
     */
    private const MISSING = [
        'accounts' => ['current_balance_not_in_source', 'balance_as_of_not_in_source'],
        'items' => ['unit_price_currency_not_in_source'],
        'bills' => ['subtotal_not_extracted', 'tax_not_extracted', 'paid_not_extracted', 'supplier_role_unmapped'],
        'bill_lines' => ['discount_amount_not_in_source', 'tax_evidence_not_extracted', 'bill_role_unmapped'],
        // The pinned layout also defines the sales side (invoices, invoice_lines) with the same evidence needs.
        'invoices' => ['subtotal_not_extracted', 'tax_not_extracted', 'paid_not_extracted', 'customer_role_unmapped'],
        'invoice_lines' => ['discount_amount_not_in_source', 'tax_evidence_not_extracted', 'invoice_role_unmapped'],
    ];

    /**
     * Contact roles proven by rows of the same company. Akaunting "employee" contacts are cooperative members
     * (decided 17/12): an employee whose normalized name equals exactly one other live, qualified customer or
     * vendor contact is that same person, so it is merged into it (kept as withheld evidence, its documents name
     * that contact, which takes both roles); otherwise an employee that is the counterparty of a live invoice
     * also sells and takes both roles. Nothing is inferred beyond the exact name and the source documents.
     *
     * @param iterable<array<string,mixed>> $contacts every contact row of the company
     * @param array<string,true> $invoiceParties contact ids that are the counterparty of a live invoice
     * @return array{alias:array<string,string>,kind:array<string,string>}
     */
    private function contactRoles(iterable $contacts, array $invoiceParties): array {
        $deleted = [];
        $rows = [];
        $byName = [];
        foreach ($contacts as $c) {
            if (!is_string($c['name'] ?? null)) continue;
            if (($c['deleted_at'] ?? null) !== null) {
                $deleted[(string)($c['id'] ?? '')] = $c;
                continue;
            }
            $id = (string)($c['id'] ?? '');
            $rows[$id] = $c;
            $byName[self::personName($c['name'])][] = $id;
        }
        $alias = [];
        $kind = [];
        foreach ($rows as $id => $c) {
            if (($c['type'] ?? null) !== 'employee') continue;
            $id = (string)$id;
            $same = array_values(array_filter($byName[self::personName($c['name'])] ?? [],
                fn(string $other): bool => $other !== $id
                    && in_array($rows[$other]['type'] ?? null, ['customer', 'vendor'], true)
                    && $this->qualify('contacts', $rows[$other], [], self::contactLifecycle($rows[$other]))[0] !== null));
            if (count($same) === 1) {
                $alias[$id] = (string)$same[0];
                $kind[(string)$same[0]] = 'both';
            } elseif (isset($invoiceParties[$id])) {
                $kind[$id] = 'both';
            }
        }
        // A contact deleted at the source that has exactly one live, qualified same-name contact of the same
        // type is the same person: its (archived) documents name that contact, no duplicate is created, and
        // the live contact is unchanged. Otherwise it is imported as its own archived contact.
        foreach ($deleted as $id => $c) {
            $id = (string)$id;
            $same = array_values(array_filter($byName[self::personName($c['name'])] ?? [],
                fn(string $other): bool => ($rows[$other]['type'] ?? null) === ($c['type'] ?? null)
                    && !isset($alias[$other])
                    && $this->qualify('contacts', $rows[$other], [], self::contactLifecycle($rows[$other]))[0] !== null));
            if (count($same) === 1) {
                $alias[$id] = (string)$same[0];
            }
        }
        return ['alias' => $alias, 'kind' => $kind];
    }

    /**
     * The company's contact roles for paged conversion, read once per snapshot (company label and cutoff) from
     * the same read-only source: every contact of the company and the documents of its employee contacts.
     *
     * @return array{alias:array<string,string>,kind:array<string,string>}
     */
    private function pageContactRoles(int $company, string $key, callable $lookup): array {
        if (isset($this->contactRoleCache[$key])) return $this->contactRoleCache[$key];
        $contacts = [];
        $employees = [];
        foreach ($lookup('contacts', 'company_id', [(string)$company]) as $row) {
            if (($row['company_id'] ?? null) !== (string)$company) $this->fail('database_scope_violation');
            $contacts[] = $row;
            if (($row['type'] ?? null) === 'employee' && ($row['deleted_at'] ?? null) === null) {
                $employees[] = (string)$row['id'];
            }
        }
        $parties = [];
        foreach (array_chunk($employees, DatabaseSchema::PAGE) as $part) {
            foreach ($lookup('documents', 'contact_id', $part) as $row) {
                if (($row['company_id'] ?? null) !== (string)$company) $this->fail('database_scope_violation');
                if (($row['type'] ?? null) === 'invoice' && ($row['deleted_at'] ?? null) === null) {
                    $parties[(string)$row['contact_id']] = true;
                }
            }
        }
        return $this->contactRoleCache[$key] = $this->contactRoles($contacts, $parties);
    }

    /** Exact person-name comparison: case and repeated or surrounding whitespace only. */
    private static function personName(string $name): string {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    /**
     * Whether a child row (item, item tax, total or transaction) is part of its document as imported: a live
     * document has only its live children; a document deleted at the source (archived history) has exactly the
     * children deleted together with it (see DELETED_WITH_DOCUMENT_SECONDS), never a live or older one.
     */
    private static function childOf(array $document, array $child): bool {
        $documentDeleted = $document['deleted_at'] ?? null;
        $childDeleted = $child['deleted_at'] ?? null;
        if ($documentDeleted === null) {
            return $childDeleted === null;
        }
        if (!is_string($documentDeleted) || !is_string($childDeleted)) {
            return false;
        }
        // Akaunting stores whole seconds; any other rendering fails closed (the child is not joined).
        $utc = new DateTimeZone('UTC');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $documentDeleted, $utc);
        $c = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $childDeleted, $utc);
        if ($d === false || $c === false) {
            return false;
        }
        $gap = $d->getTimestamp() - $c->getTimestamp();
        return $gap >= 0 && $gap <= self::DELETED_WITH_DOCUMENT_SECONDS;
    }

    /**
     * Explicit source lifecycle proof of a contact as imported: active, archived (disabled, or deleted at the
     * source and imported as archived history) or unknown (never inferred).
     */
    private static function contactLifecycle(array $row): string {
        if (($row['deleted_at'] ?? null) !== null) {
            return 'archived';
        }
        return match ($row['enabled'] ?? null) {
            '1' => 'active',
            '0' => 'archived',
            default => 'unknown',
        };
    }

    /**
     * A contact's lifecycle as a document party: as contactLifecycle(), except that a contact deleted at the
     * source is `deleted`. Only a document that is itself archived history may name such a contact (directly or
     * through a same-name merge); a live document naming it stays withheld, as before archived history existed.
     */
    private static function documentPartyLifecycle(array $row): string {
        return ($row['deleted_at'] ?? null) !== null ? 'deleted' : self::contactLifecycle($row);
    }

    /**
     * IDs (as strings) of the given source rows that were deleted at the source.
     *
     * @param iterable<array<string,mixed>> $rows
     * @return array<string,true>
     */
    private static function deletedIds(iterable $rows): array {
        $deleted = [];
        foreach ($rows as $row) {
            if (($row['deleted_at'] ?? null) !== null) $deleted[(string)($row['id'] ?? '')] = true;
        }
        return $deleted;
    }

    /**
     * Canonical NeutralRecordLayout fields for the resources whose required evidence the source can supply
     * (categories, contacts). Values are copied as-is: no trimming, case-folding or inference.
     *
     * @return array{0:?array<string,mixed>,1:list<string>} canonical fields (with `layout`) or null, and reasons
     */
    private function qualify(string $resource, array $row, array $references, string $state, array $context = []): array {
        if (in_array($resource, ['taxes', 'document_totals', 'document_item_taxes', 'item_taxes',
            'transfers', 'reconciliations', 'currencies', 'media'], true)) {
            return [null, ['auxiliary_source_evidence_only']];
        }
        if (in_array($resource, ['bills', 'invoices'], true)) {
            if (($context['evidence'] ?? null) !== null) {
                return $this->qualifyDocument($resource, $row, $references, $state, $context);
            }
            return [null, $this->documentReasons($resource, $row, $references, $context)];
        }
        if (in_array($resource, ['bill_lines', 'invoice_lines'], true) && ($context['evidence'] ?? null) !== null) {
            return $this->qualifyLine($resource, $row, $references, $state, $context);
        }
        if ($resource === 'accounts' && ($context['evidence'] ?? null) !== null) {
            return $this->qualifyAccount($row, $state, $context);
        }
        if ($resource === 'items' && isset($context['evidence']['catalogCurrency'], $context['evidence']['catalogPrecision'])) {
            return $this->qualifyItem($row, $state, $context['evidence'], $context['derived'] ?? null);
        }
        if (isset(self::MISSING[$resource])) {
            return [null, self::MISSING[$resource]];
        }
        if (!in_array($resource, ['categories', 'contacts'], true)) {
            return [null, []];
        }
        $layout = NeutralRecordLayout::forResource($resource);
        if ($layout === null || !in_array($state, $layout['states'], true)) {
            return [null, ['state_not_qualified']];
        }
        $text = static function (string $column) use ($row): ?string {
            $v = $row[$column] ?? null;
            return is_string($v) && $v !== '' ? $v : null;
        };
        $name = $this->canonicalText($row['name'] ?? null, 150);
        if ($name === null) {
            // Empty, over-long, non-UTF-8, control characters or surrounding whitespace: the core layout copies
            // values as-is, so a non-canonical name is withheld (the original stays in fields.observed).
            return [null, ['name_unqualified']];
        }
        if ($resource === 'categories') {
            $code = $text('code');
            $type = $text('type');
            $derived = $context['derived'] ?? null;
            if ($derived !== null && $derived['column'] === 'code') {
                if ($derived['collision']) {
                    return [null, ['derived_code_collision']];
                }
                $code = $derived['value'];
            }
            if ($code === null || preg_match('/^[A-Z0-9_-]{2,40}$/D', $code) !== 1) {
                return [null, ['code_unqualified']];
            }
            if (!in_array($type, ['income', 'expense'], true)) {
                return [null, ['category_kind_unsupported']];
            }
            $parent = $row['parent_id'] ?? null;
            $wantsParent = $parent !== null && $parent !== '' && $parent !== '0';
            foreach ($references as $ref) {
                if ($ref['role'] !== 'parent_category') {
                    return [null, ['reference_role_unsupported']];
                }
            }
            if ($wantsParent && count($references) !== 1) {
                return [null, ['unresolved_reference']];
            }
            // A category that still exists at the source never hangs under a parent deleted there: it stays
            // withheld, as before deleted categories were imported as archived history, so live output is unchanged.
            if ($wantsParent && ($row['deleted_at'] ?? null) === null
                && isset($context['deletedCategories'][(string)$parent])) {
                return [null, ['parent_category_deleted']];
            }
            $canonical = ['layout' => $layout['id'], 'code' => $code, 'name' => $name, 'category_kind' => $type];
            $color = self::categoryColor($row['color'] ?? null);
            if ($color !== null) {
                // Cosmetic: an unknown color shape is simply left out (the core default applies).
                $canonical['color'] = $color;
            }
            if (!$wantsParent) {
                // Cash-basis ledger posting (owner decision): every imported root category points at ONE revenue
                // or ONE expense ledger account, created by the operator before the import; children inherit it.
                $canonical['account_code'] = self::CATEGORY_ACCOUNT_CODES[$type];
            }
            return [$canonical, []];
        }
        // The source type is never inferred beyond this explicit map; the original value stays in fields.observed.
        // `employee` becomes the neutral `payee` kind (purchase-only; needs the core contact_kind=payee layout).
        $kind = ['customer' => 'customer', 'vendor' => 'vendor', 'employee' => 'payee'][$row['type'] ?? null] ?? null;
        if ($kind === null) {
            return [null, ['contact_kind_unsupported']];
        }
        $contactId = (string)($row['id'] ?? '');
        if (isset($context['contactRoles']['alias'][$contactId])) {
            // The same person as another contact: its documents name that contact (see contactRoles()).
            return [null, ['merged_into_same_name_contact']];
        }
        $kind = $context['contactRoles']['kind'][$contactId] ?? $kind;
        foreach ($references as $ref) {
            // A resolved category link is ordinary evidence (kept in fields.observed.category_id); only an
            // unexpected role keeps the contact withheld.
            if ($ref['role'] !== 'category') {
                return [null, ['reference_role_unsupported']];
            }
        }
        $canonical = ['layout' => $layout['id'], 'name' => $name, 'contact_kind' => $kind];
        $email = $text('email');
        if ($email !== null) {
            if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return [null, ['email_unqualified']];
            }
            $canonical['email'] = $email;
        }
        $tax = $text('tax_number');
        if ($tax !== null) {
            if (strlen($tax) > 40 || preg_match('~^[A-Za-z0-9./-]+$~D', $tax) !== 1) {
                return [null, ['tax_id_unqualified']];
            }
            $canonical['tax_id'] = $tax;
        }
        // Profile data only: the billing address never withholds a contact and takes no part in its identity
        // or in the same-name merge (contactRoles), so a contact qualifies exactly as before.
        return [$canonical + self::billingAddress($row, $context['evidence']['country'] ?? null), []];
    }

    /**
     * The neutral billing address of an Akaunting contact (address, city, state, zip_code, country). Each part
     * is carried only when it fits the contact layout; an unusable part is simply left out (the original stays
     * in fields.observed). The free-text address is one line: line-break runs become ", ", other Unicode
     * whitespace runs one space; over 255 characters it is split once at a separator into line1 and line2, and an address
     * that still does not fit is not carried. The country is the ISO code when the source has a valid one,
     * otherwise, only when another part is present, the declared company country (else BR).
     *
     * @return array<string,string>
     */
    private static function billingAddress(array $row, mixed $declaredCountry): array {
        $part = static function (string $column, int $max) use ($row): ?string {
            $v = $row[$column] ?? null;
            if (!is_string($v) || str_starts_with($v, DatabaseSchema::OMITTED_MARKER)) {
                return null;
            }
            if (str_starts_with($v, DatabaseSchema::LITERAL_MARKER)) {
                $v = substr($v, strlen(DatabaseSchema::LITERAL_MARKER));
            }
            if (preg_match('//u', $v) !== 1) {
                return null;
            }
            // Line-break runs become ", "; any other run of Unicode whitespace or separators one space.
            $v = preg_replace('/[\h\p{Z}]*(?:\r\n|\r|\n|\x{2028}|\x{2029})[\s\p{Z}]*/u', ', ', $v) ?? '';
            $v = preg_replace('/[\h\p{Z}]+/u', ' ', $v) ?? '';
            $v = preg_replace('/^[\s\p{Z},]+|[\s\p{Z},]+$/u', '', $v) ?? '';
            if ($v === '' || preg_match('/[\x00-\x1F\x7F]/', $v) === 1
                || preg_match('/[^\p{Z}\p{C}]/u', $v) !== 1 || mb_strlen($v) > $max) {
                return null;
            }
            return $v;
        };
        $out = [];
        $address = $part('address', 510);
        if ($address !== null) {
            if (mb_strlen($address) <= 255) {
                $out['billing_line1'] = $address;
            } else {
                // Split at the last space that keeps line1 within 255 characters (a hard cut otherwise).
                $head = mb_substr($address, 0, 256);
                $cut = (int)mb_strrpos($head, ' ');
                $cut = $cut > 0 ? $cut : 255;
                $line1 = rtrim(mb_substr($address, 0, $cut), ' ,');
                $line2 = trim(mb_substr($address, $cut), ' ,');
                if ($line1 !== '' && $line2 !== '' && mb_strlen($line1) <= 255 && mb_strlen($line2) <= 255) {
                    $out['billing_line1'] = $line1;
                    $out['billing_line2'] = $line2;
                }
            }
        }
        foreach (['city' => ['billing_city', 120], 'state' => ['billing_region', 120],
            'zip_code' => ['billing_postal_code', 32]] as $column => [$field, $max]) {
            $value = $part($column, $max);
            if ($value !== null) {
                $out[$field] = $value;
            }
        }
        $country = strtoupper($part('country', 2) ?? '');
        if (self::isoCountry($country)) {
            $out['billing_country'] = $country;
        } elseif ($out !== []) {
            $out['billing_country'] = is_string($declaredCountry) && self::isoCountry($declaredCountry)
                ? $declaredCountry : 'BR';
        }
        return $out;
    }

    /** ISO 3166-1 alpha-2 code the core contact profile accepts (an unknown code would withhold the contact). */
    private static function isoCountry(string $code): bool {
        return preg_match('/^[A-Z]{2}$/D', $code) === 1 && in_array($code, explode(' ', self::ISO_COUNTRIES), true);
    }

    /**
     * Row-specific reasons a bill/invoice cannot be offered under the pinned layout. Exact source subtotal and
     * tax totals (document_totals of the same document, one row per code, exact decimal text, valid document
     * currency) and a counterparty of the matching contact type are recognised; the layout still requires a
     * document country and an evidenced paid amount, which no observed column proves (contact_country belongs
     * to the counterparty, and settlements are not proof of settled amounts), so the record stays withheld.
     *
     * @return list<string>
     */
    private function documentReasons(string $resource, array $row, array $references, array $context): array {
        $reasons = [];
        $currency = $row['currency_code'] ?? null;
        if (!is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            $reasons[] = 'currency_unavailable';
        }
        $rows = array_values(array_filter($context['totals'][(string)($row['id'] ?? '')] ?? [],
            static fn(array $t): bool => ($t['type'] ?? null) === ($row['type'] ?? null)));
        foreach (['sub_total' => 'subtotal', 'tax' => 'tax'] as $code => $name) {
            $matching = array_values(array_filter($rows, static fn(array $t): bool => $t['code'] === $code));
            if ($matching === []) {
                $reasons[] = $name . '_not_in_source';
            } elseif (count($matching) > 1 || !is_string($matching[0]['amount']) || $this->minor($matching[0]['amount']) === null) {
                $reasons[] = $name . '_ambiguous';
            }
        }
        $expected = $resource === 'bills' ? 'vendor' : 'customer';
        $role = $resource === 'bills' ? 'supplier' : 'customer';
        $counterparty = null;
        foreach ($references as $ref) {
            if ($ref['role'] === 'contact') {
                $counterparty = $ref['id'];
            }
        }
        if ($counterparty === null || !in_array($context['contactType'][$counterparty] ?? null,
                $resource === 'bills' ? ['vendor', 'employee'] : [$expected], true)) {
            $reasons[] = $role . '_unproven';
        }
        $reasons[] = 'country_not_in_source';
        $reasons[] = 'paid_not_proven';
        return $reasons;
    }

    /**
     * Positive path for a simple bill/invoice, offered only with administrator-declared company evidence
     * (country/region, currency, precision). Every condition is proven by rows of the same company; any
     * doubt withholds the whole document with named reasons and keeps the raw columns:
     * - exact total (documents.amount), exactly one live `sub_total` and `total` row that agree, tax and
     *   discount proven zero (zero or absent rows, no line-tax rows, zero rates), no other total code;
     * - 1..20 live lines of exact supported whole quantity, with zero tax/discount and totals summing to the subtotal;
     * - a live, enabled, qualified counterparty of the matching contact type;
     * - paid is the exact sum of live, plain, same-currency payments of the opposite flow linked to the
     *   document and dated within the cutoff; the display status must not contradict it.
     * Amounts stored at scale 4 are carried at the declared precision only when no digit is lost.
     *
     * @return array{0:?array<string,mixed>,1:list<string>,2:?array<string,mixed>}
     */
    private function qualifyDocument(string $resource, array $row, array $references, string $state, array $context): array {
        $ev = $context['evidence'];
        $p = $ev['precision'];
        $id = (string)($row['id'] ?? '');
        $bill = $resource === 'bills';
        $layout = NeutralRecordLayout::forResource($resource);
        $why = [];
        // Archived: a document deleted at the source, imported as read-only history with its deletion instant.
        $archived = $state === 'archived';
        $deletedAt = $archived ? $this->instant($row['deleted_at'] ?? null, (string)$context['cutoff']) : null;
        if ($layout === null || !in_array($state, ['active', 'archived'], true) || ($archived && $deletedAt === null)) {
            $why[] = 'state_not_qualified';
        }
        if (($row['currency_code'] ?? null) !== $ev['currency']) {
            $why[] = 'currency_evidence_mismatch';
        }
        // The native invoice/bill mapper normalizes case and outer spaces.
        // Keep the original document_number under fields.observed; never
        // strip internal characters or invent a replacement identifier.
        $rawNumber = $row['document_number'] ?? null;
        $number = is_string($rawNumber) ? self::nativeNumber($rawNumber) : null;
        $sourceNumber = is_string($rawNumber) ? self::sourceNumber($rawNumber) : null;
        if ($number !== null && $sourceNumber === null && $rawNumber !== $number) {
            // A native-compatible number whose exact original (outer spaces / case) cannot be carried in
            // source_number (over 80 bytes) is refused, never silently reduced to the normalized form.
            $why[] = 'number_original_unrepresentable';
        }
        if ($number === null || $archived) {
            // Archived history always takes its derived number: Akaunting lets a live document reuse a deleted
            // number, and the original stays exact in source_number.
            $number = null;
            $derived = $context['derived'] ?? null;
            if ($sourceNumber === null || $derived === null || ($derived['column'] ?? null) !== 'document_number') {
                // Absent, corrupt, over-long, control-bearing or blank original: nothing is derived.
                $why[] = 'number_unqualified';
            } elseif ($derived['collision']) {
                $why[] = 'derived_number_collision';
            } else {
                $number = $derived['value'];
            }
        }
        $sourceStatus = $row['status'] ?? null;
        // A draft stays a native draft and a cancellation is cancelled natively; neither becomes an open
        // obligation. Unknown lifecycle states remain source evidence only.
        $status = match ($sourceStatus) {
            'open', 'partial', 'paid', 'draft', 'cancelled' => $sourceStatus,
            'received' => $bill ? 'open' : null,
            'sent' => $bill ? null : 'open',
            default => null,
        };
        if (!is_string($sourceStatus) || preg_match('/^[a-z0-9_ -]{1,32}$/D', $sourceStatus) !== 1) {
            $why[] = 'status_unqualified';
        } elseif ($status === null) {
            $why[] = 'status_not_importable';
        }
        $issue = $this->day($row['issued_at'] ?? null);
        $due = $this->day($row['due_at'] ?? null);
        if ($issue === null) {
            $why[] = 'issue_date_unqualified';
        } elseif ($issue > substr((string)$context['cutoff'], 0, 10)) {
            $why[] = 'issue_after_cutoff';
        }
        if ($due === null) {
            $why[] = 'due_date_unqualified';
        }
        $total = $this->scaled($row['amount'] ?? null, $p);
        if ($total === null) {
            $why[] = 'total_ambiguous';
        } elseif ($total === '0') {
            $why[] = 'total_not_positive';
        }
        $docDiscountRate = false;
        if (($row['discount_rate'] ?? null) !== null) {
            $zero = $this->zero((string)$row['discount_rate']);
            if ($zero === null) {
                $why[] = 'discount_ambiguous';
            } elseif (!$zero) {
                // Accepted only as the proven cent rounding discount below (owner decision 18/12).
                $docDiscountRate = true;
            }
        }
        $rows = $context['totals'][$id] ?? [];
        if (count($rows) > self::MAX_DOCUMENT_TOTAL_ROWS) $why[] = 'too_many_total_rows';
        $byCode = [];
        foreach ($rows as $t) {
            // A total row must carry the same document type as its document; otherwise it is another
            // document's evidence and the document is withheld (the raw rows stay preserved).
            if (($t['type'] ?? null) !== ($row['type'] ?? null)) {
                $why[] = 'total_type_conflict';
                continue;
            }
            if (!in_array($t['code'], ['sub_total', 'total', 'tax', 'discount', 'item_discount'], true)) {
                $why[] = 'total_code_unsupported';
                continue;
            }
            $byCode[$t['code']][] = $t['amount'];
        }
        $single = function (string $code, string $name) use ($byCode, $p, &$why): ?string {
            $found = $byCode[$code] ?? [];
            if ($found === []) {
                $why[] = $name . '_not_in_source';
                return null;
            }
            $value = count($found) === 1 ? $this->scaled($found[0], $p) : null;
            if ($value === null) {
                $why[] = $name . '_ambiguous';
            }
            return $value;
        };
        $subtotal = $single('sub_total', 'subtotal');
        $totalRow = $single('total', 'total_row');
        if ($total !== null && $totalRow !== null && $total !== $totalRow) {
            $why[] = 'total_mismatch';
        }
        $taxRowSum = 0;
        foreach ($byCode['tax'] ?? [] as $amount) {
            $value = is_string($amount) ? $this->scaled($amount, $p) : null;
            if ($value === null || (int)$value > NeutralRecordLayout::MAX_AMOUNT - $taxRowSum) {
                $why[] = 'tax_ambiguous';
            } else {
                $taxRowSum += (int)$value;
            }
        }
        // A rounding discount of at most MAX_CENT_DISCOUNT minor units is accepted only as proven below: the
        // line totals fall short of their gross by exactly that amount or not at all, and the document total
        // ignores it or deducts exactly one unit of it (then carried as the explicit adjustment line).
        $centDiscount = $this->centDiscount($rows, $p);
        if ($docDiscountRate && ($centDiscount ?? 0) === 0) {
            $why[] = 'discount_not_zero';
        }
        foreach (['discount' => 'discount', 'item_discount' => 'discount'] as $code => $name) {
            foreach ($byCode[$code] ?? [] as $amount) {
                $zero = is_string($amount) ? $this->zero($amount) : null;
                if ($zero === null) {
                    $why[] = $name . '_ambiguous';
                } elseif (!$zero && $centDiscount === null) {
                    $why[] = $name . '_not_zero';
                }
            }
        }
        $counterparty = null;
        foreach ($references as $ref) {
            if ($ref['role'] === 'contact' && $ref['resource'] === 'contacts') {
                $counterparty = $ref;
            }
        }
        // A merged employee's document names the same-name contact it was merged into (see contactRoles()).
        $sourceContact = null;
        // A contact deleted at the source is a party only of archived history (checked before any merge).
        $partyDeleted = $counterparty !== null
            && ($context['contactLifecycle'][$counterparty['id']] ?? null) === 'deleted';
        if ($counterparty !== null && isset($context['contactRoles']['alias'][$counterparty['id']])) {
            $sourceContact = $counterparty['id'];
            $counterparty['id'] = $context['contactRoles']['alias'][$counterparty['id']];
        }
        // Purchases: vendor or employee-as-payee; sales: customer; either one for a contact with both proven
        // roles. Active or archived (historical document; no new live authorization). Unknown lifecycle is never
        // proof; a contact deleted at the source is a party only of a document that is archived history too.
        $expected = $bill ? ['vendor', 'employee'] : ['customer'];
        $allowedState = $archived ? ['active', 'archived', 'deleted'] : ['active', 'archived'];
        if ($counterparty === null
            || ($partyDeleted && !$archived)
            || (!in_array($context['contactType'][$counterparty['id']] ?? null, $expected, true)
                && ($context['contactRoles']['kind'][$counterparty['id']] ?? null) !== 'both')
            || !in_array($context['contactLifecycle'][$counterparty['id']] ?? 'unknown', $allowedState, true)
            || !isset($context['contactQualified'][$counterparty['id']])) {
            $why[] = ($bill ? 'supplier' : 'customer') . '_unproven';
        }
        $lines = array_values(array_filter($context['lines'][$id] ?? [],
            static fn(array $l): bool => self::childOf($row, $l)));
        // The payments are read twice (the inclusive proof below, then the paid sum): keep them as a list.
        $documentPayments = $context['payments'][$id] ?? [];
        $documentPayments = is_array($documentPayments) ? $documentPayments : iterator_to_array($documentPayments, false);
        $inclusiveFromPayment = $bill || $status !== 'paid' || $subtotal === null || ($centDiscount ?? 0) !== 0
            || $total === null
            ? null : $this->inclusiveFromPayment($row, $lines, $documentPayments, (int)$subtotal, (int)$total, $p, $context);
        if ($inclusiveFromPayment !== null) {
            $context['inclusiveFromPayment'] = $inclusiveFromPayment['rows'];
        }
        $lineIds = [];
        $withheld = 0;
        $shortfall = 0;
        $matchedTaxes = [];
        if ($lines === []) {
            $why[] = 'lines_not_in_source';
        } elseif (count($lines) > self::MAX_DOCUMENT_LINES) {
            $why[] = 'too_many_lines';
        } else {
            $sum = 0;
            $lineOk = true;
            foreach ($lines as $line) {
                $e = $this->lineEvidence($line, $p, $context);
                if ($e['reasons'] !== []) {
                    $lineOk = false;
                    foreach ($e['reasons'] as $reason) {
                        $why[] = 'line_' . $reason;
                    }
                } else {
                    $sum += (int)$e['gross'];
                    $withheld += $e['withheld'];
                    $shortfall += $e['shortfall'];
                    foreach ($e['components'] as $component) {
                        if (isset($matchedTaxes[$component['source_id']])) $why[] = 'duplicate_tax_evidence';
                        $matchedTaxes[$component['source_id']] = true;
                    }
                    $lineIds[] = (string)$line['id'];
                }
            }
            if ($lineOk && $subtotal !== null && (string)$sum !== $subtotal) {
                $why[] = 'lines_subtotal_mismatch';
            }
            // The lines carry the proven rounding discount in full or not at all (the source also records it
            // without applying it to any line). A part of it is accepted only when the billed total deducts exactly
            // that part (proven below as the discount on the lines; the rest stays outside the total).
            $partialShortfall = $lineOk && $shortfall > 1 && $shortfall < ($centDiscount ?? 0);
            if ($lineOk && $shortfall !== 0 && $shortfall !== ($centDiscount ?? 0) && !$partialShortfall) {
                $why[] = 'discount_not_zero';
            }
        }
        $paid = 0;
        $paymentCount = 0;
        $paymentHash = hash_init('sha256');
        hash_update($paymentHash, '[');
        $paymentReasons = [];
        foreach ($documentPayments as $tx) {
            // Live payments of a live document; the payments deleted together with an archived document (a live
            // payment naming a deleted document still moved the account and stays a movement, not paid proof).
            if (!self::childOf($row, $tx)) {
                continue;
            }
            if ($this->unsupportedShape('transactions', $tx, $context['cash']['legSet'] ?? [],
                    ($context['cash']['annotated'] ?? false) === true) !== null
                || ($tx['type'] ?? null) !== ($bill ? 'expense' : 'income')) {
                $paymentReasons['paid_ambiguous'] = true;
                continue;
            }
            if (($tx['currency_code'] ?? null) !== $ev['currency']) {
                $paymentReasons['paid_currency_mismatch'] = true;
                continue;
            }
            $day = $this->day($tx['paid_at'] ?? null);
            // A source DATETIME on the cutoff day has no proven ordering against the UTC snapshot instant.
            if ($day === null || $day >= substr((string)$context['cutoff'], 0, 10)) {
                $paymentReasons['paid_date_unqualified'] = true;
                continue;
            }
            $amount = $this->scaled($tx['amount'] ?? null, $p);
            if ($amount === null) {
                $paymentReasons['paid_ambiguous'] = true;
                continue;
            }
            if ((int)$amount > PHP_INT_MAX - $paid) {
                $paymentReasons['paid_out_of_range'] = true;
                continue;
            }
            $paid += (int)$amount;
            hash_update($paymentHash, ($paymentCount === 0 ? '' : ',')
                . json_encode((string)$tx['id'], JSON_THROW_ON_ERROR));
            ++$paymentCount;
        }
        hash_update($paymentHash, ']');
        $paymentDigest = hash_final($paymentHash);
        $why = array_merge($why, array_keys($paymentReasons));
        // Exact independently recorded line-tax identities and document totals
        // must agree. A positive row is never reinterpreted as withholding
        // solely because a current catalog rule says so.
        $docTaxes = $context['taxDocs'][$id] ?? [];
        if (count($docTaxes) > self::MAX_DOCUMENT_TAX_ROWS
            || array_diff_key($docTaxes, $matchedTaxes) !== [] || array_diff_key($matchedTaxes, $docTaxes) !== []) {
            $why[] = 'tax_evidence_present';
        }
        // The document tax rows are rounded on their own: when the billed total proves the recorded components
        // exactly, a difference of one minor unit in the rows is that rounding (evidence keeps the row sum).
        $taxRowsRounded = $subtotal !== null && $total !== null && $withheld > 0
            && abs($taxRowSum - $withheld) === 1 && (int)$subtotal - $withheld === (int)$total;
        // The ISS the customer actually withheld, proven by the payment (owner decision 18/12, see
        // inclusiveFromPayment()): the billed total is what was received; the source rows stay in evidence.
        $inclusiveProven = $inclusiveFromPayment !== null && $paid === (int)$subtotal - $withheld;
        if ($inclusiveFromPayment !== null && !$inclusiveProven) {
            // The lines were read with the proven amount: never let them disagree with an unproven document.
            $why[] = 'tax_component_total_mismatch';
        }
        if ($inclusiveProven) {
            $sourceTotalBeforeInclusive = $total;
            $total = (string)$paid;
        }
        if (($taxRowSum !== $withheld && !$taxRowsRounded && !$inclusiveProven)
            || $withheld > NeutralRecordLayout::MAX_AMOUNT) {
            $why[] = 'tax_not_zero';
            $why[] = 'tax_component_total_mismatch';
        }
        // A paid sales invoice received in full gross, without the recorded withholding: the customer did not
        // withhold. It is imported without the withholding (owner decision 18/12); the source keeps it in evidence.
        $withholdingDropped = false;
        $sourceTotal = $total;
        if (!$bill && $status === 'paid' && $matchedTaxes !== [] && $withheld > 0 && $subtotal !== null
            && $total !== null && $paid === (int)$subtotal && $paid === (int)$total + $withheld
            && ($centDiscount ?? 0) === 0 && $shortfall === 0) {
            $withholdingDropped = true;
            $sourceWithheld = $withheld;
            $withheld = 0;
            $total = (string)$paid;
        }
        // A paid document whose billed total is one minor unit away from both the exact lines minus withholding
        // and the amount actually settled: the settled amount is the total (the source rounded it apart).
        if (!$withholdingDropped && $status === 'paid' && $subtotal !== null && $total !== null
            && ($centDiscount ?? 0) === 0 && $shortfall === 0 && $paid === (int)$subtotal - $withheld
            && abs((int)$total - $paid) === 1) {
            $total = (string)$paid;
        }
        // The source rounds its total apart from its lines: a residue of exactly one minor unit is carried as an
        // explicit adjustment line (approved 17/12), never absorbed silently; any larger difference withholds.
        $adjustment = 0;
        $discountInTotal = false;
        // The cent discount applied on the lines (each line short by its part) and deducted by the billed total:
        // the lines carry it as their discount (owner decision 18/12).
        // A single unit keeps its earlier shape (the explicit adjustment line below), so replays stay stable.
        $discountOnLines = ($centDiscount ?? 0) > 1 && $shortfall > 1 && $shortfall <= $centDiscount
            && $subtotal !== null && $total !== null && (int)$subtotal - $withheld - $shortfall === (int)$total
            ? $shortfall : 0;
        if (($partialShortfall ?? false) && $discountOnLines === 0) {
            $why[] = 'discount_not_zero';
        }
        if ($discountOnLines === 0 && $subtotal !== null && $total !== null
            && (int)$subtotal - $withheld !== (int)$total) {
            $residue = (int)$total - ((int)$subtotal - $withheld);
            // Never together with a cent discount proven outside the total: one cent is never explained twice.
            // With a recorded rounding discount the billed total may instead deduct one unit of it: that unit is
            // the same explicit adjustment line, and the discount is then recorded as inside the total.
            if (count($lines) < self::MAX_DOCUMENT_LINES
                && ((abs($residue) === 1 && ($centDiscount ?? 0) === 0)
                    || ($residue === -1 && ($centDiscount ?? 0) >= 1))) {
                $adjustment = $residue;
                $discountInTotal = ($centDiscount ?? 0) > 0;
            } else {
                $why[] = 'subtotal_total_mismatch';
            }
        }
        if ($matchedTaxes !== []) {
            foreach ($rows as $t) {
                if ($t['type'] !== ($row['type'] ?? null)) $why[] = 'total_document_type_mismatch';
            }
        }
        if ($paid > NeutralRecordLayout::MAX_AMOUNT) {
            $why[] = 'paid_out_of_range';
        } elseif ($total !== null && $paid > (int)$total && $status !== 'paid') {
            $why[] = 'paid_exceeds_total';
        } elseif ($total !== null && is_string($status)) {
            // Display status is never proof of settlement, but it must not contradict the proven amount.
            // An overpaid document settles its total (the excess stays cash, see historicalPayments()).
            if (($status === 'paid' && $paid < (int)$total)
                || (in_array($status, ['open', 'draft', 'cancelled'], true) && $paid !== 0)) {
                $why[] = 'status_contradicts_paid';
            } elseif ($status === 'partial' && ($paid === 0 || $paid === (int)$total)) {
                $why[] = 'status_contradicts_paid';
            }
        }
        if ($why !== [] || $layout === null || $subtotal === null || $total === null || $counterparty === null) {
            return [null, array_values(array_unique($why === [] ? ['state_not_qualified'] : $why)), null];
        }
        // Paid more than the total: the document is settled by its total and the excess is kept as standalone
        // cash against the clearing account (see historicalPayments()); the source sum stays in evidence.
        $sourcePaid = $paid;
        if ($paid > (int)$total) {
            $paid = (int)$total;
        }
        $canonical = ['layout' => $layout['id'], 'number' => $number, 'issue_on' => $issue, 'due_on' => $due,
            'status' => $status, 'country' => $ev['country']];
        if ($archived) {
            $canonical['source_deleted_at'] = $deletedAt;
        }
        if ($sourceNumber !== null && $sourceNumber !== $number) {
            // Exact original, distinct from the native number (normalized or derived). Equal text is not repeated.
            $canonical['source_number'] = $sourceNumber;
        }
        $notes = self::documentNotes($row['notes'] ?? null);
        if ($notes !== null) {
            $canonical['notes'] = $notes;
        }
        if ($ev['region'] !== '') {
            $canonical['region'] = $ev['region'];
        }
        if ($adjustment !== 0) {
            $canonical['rounding_adjustment_minor'] = $adjustment;
            $canonical['rounding_adjustment_description'] = self::ROUNDING_ADJUSTMENT_LABEL;
        }
        $money = [];
        // The neutral subtotal includes the adjustment line; the source subtotal stays in the evidence.
        $amounts = ['total' => $total, 'subtotal' => (string)((int)$subtotal + $adjustment - $discountOnLines),
            'tax' => '0', 'paid' => (string)$paid];
        if ($matchedTaxes !== [] && !$withholdingDropped) $amounts['withheld'] = (string)$withheld;
        foreach ($amounts as $role => $minor) {
            $money[] = ['role' => $role, 'minor' => $minor, 'currency' => $ev['currency'], 'scale' => $p];
        }
        $evidence = ['jurisdiction' => 'administrator_declared', 'currency' => $ev['currency'],
            'precision' => $p, 'lines' => $lineIds, 'payment_count' => $paymentCount,
            'payment_ids_sha256' => $paymentDigest];
        if ($sourceContact !== null) {
            $evidence['source_contact_id'] = $sourceContact;
        }
        if ($adjustment !== 0) {
            $evidence['source_subtotal_minor'] = $subtotal;
            $evidence['rounding_adjustment_minor'] = $adjustment;
        }
        // The recorded discount split exactly: the unit the billed total deducts (carried by the adjustment line)
        // and the rest, recorded by the source but absent from its document total, which is what was billed and paid.
        $inTotal = $discountInTotal ? -$adjustment : $discountOnLines;
        if ($inTotal > 0) {
            $evidence['source_discount_in_total_minor'] = $inTotal;
        }
        if ($discountOnLines > 0) {
            $evidence['source_discount_on_lines'] = true;
        }
        if ($taxRowsRounded && $taxRowSum !== $withheld) {
            $evidence['source_tax_rows_minor'] = $taxRowSum;
        }
        if ($inclusiveProven) {
            $evidence['inclusive_from_payment'] = array_map(static fn(string|int $taxRow, int $minor): array
                => ['tax_row_id' => (string)$taxRow, 'amount_minor' => $minor],
                array_keys($inclusiveFromPayment['rows']), array_values($inclusiveFromPayment['rows']));
            $evidence['source_inclusive_tax_minor'] = $inclusiveFromPayment['source'];
            $evidence['source_tax_rows_minor'] = $taxRowSum;
            $evidence['source_total_minor'] = (int)$sourceTotalBeforeInclusive;
        }
        if ($withholdingDropped) {
            $evidence['withholding_not_withheld'] = true;
            $evidence['source_withheld_minor'] = $sourceWithheld;
        }
        if ($sourceTotal !== $total && !$inclusiveProven) {
            $evidence['source_total_minor'] = (int)$sourceTotal;
        }
        if ($sourcePaid !== $paid) {
            $evidence['source_paid_minor'] = $sourcePaid;
            $evidence['overpaid_minor'] = $sourcePaid - $paid;
        }
        if (($centDiscount ?? 0) - $inTotal > 0) {
            $evidence['source_discount_outside_total_minor'] = $centDiscount - $inTotal;
        }
        // The source category (resolved in this company, parent or leaf) only classifies the document; the core
        // decides whether it can be carried and reports it otherwise, never withholding the document for it.
        // A live document never carries a category deleted at the source (it stays in fields.observed only), so
        // live output is the same as before deleted categories were imported as archived history.
        $categoryRefs = array_values(array_filter($references, static fn(array $ref): bool
            => $ref['role'] === 'category' && $ref['resource'] === 'categories'
                && ($archived || !isset($context['deletedCategories'][(string)$ref['id']]))));
        return [$canonical, [], ['money' => $money,
            'references' => [['workspaceId' => $counterparty['workspaceId'], 'resource' => 'contacts',
                'id' => $counterparty['id'], 'role' => $bill ? 'supplier' : 'customer', 'type' => 'reference'],
                ...$categoryRefs],
            'evidence' => $evidence]];
    }

    /**
     * A line of a qualified document: exact whole quantity, positive price, explicit tax evidence and no discount.
     *
     * @return array{0:?array<string,mixed>,1:list<string>,2:?array<string,mixed>}
     */
    private function qualifyLine(string $resource, array $row, array $references, string $state, array $context): array {
        $docId = (string)($row['document_id'] ?? '');
        $layout = NeutralRecordLayout::forResource($resource);
        if ($layout === null || !in_array($state, ['active', 'archived'], true)) {
            return [null, ['state_not_qualified'], null];
        }
        if (!isset($context['docQualified'][$docId])) {
            return [null, ['document_not_qualified'], null];
        }
        // Only a line that is part of its document as imported (see childOf()): a line left live under a
        // document deleted at the source, or deleted apart from it, never joins it.
        if (!self::childOf($context['documentRows'][$docId] ?? ['deleted_at' => false], $row)) {
            return [null, ['line_not_part_of_document'], null];
        }
        $ev = $context['evidence'];
        $qualifiedDoc = $context['docQualified'][$docId];
        $proven = is_object($qualifiedDoc) && is_array($qualifiedDoc->inclusive_from_payment ?? null)
            ? $qualifiedDoc->inclusive_from_payment : [];
        foreach ($proven as $entry) {
            $entry = (array)$entry;
            $context['inclusiveFromPayment'][(string)($entry['tax_row_id'] ?? '')] = (int)($entry['amount_minor'] ?? 0);
        }
        $e = $this->lineEvidence($row, $ev['precision'], $context);
        if ($e['reasons'] !== []) {
            return [null, $e['reasons'], null];
        }
        $parent = null;
        foreach ($references as $ref) {
            if ($ref['role'] === 'document' && $ref['type'] === 'parent') {
                $parent = $ref;
            }
        }
        if ($parent === null || $parent['id'] !== $docId) {
            return [null, ['document_unresolved'], null];
        }
        $money = [];
        $doc = $context['docQualified'][$docId];
        $doc = is_object($doc) ? $doc : (object)[];
        $discount = ($doc->source_discount_on_lines ?? false) === true ? (string)$e['shortfall'] : '0';
        foreach (['unit_price' => $e['price'], 'discount' => $discount] as $role => $minor) {
            $money[] = ['role' => $role, 'minor' => $minor, 'currency' => $ev['currency'], 'scale' => $ev['precision']];
        }
        $components = ($doc->withholding_not_withheld ?? false) === true ? [] : $e['components'];
        $canonical = ['layout' => $layout['id'], 'description' => $row['name'], 'quantity' => $e['quantity'],
            'tax_evidence' => $components === [] ? 'none' : 'recorded_withholding'];
        if ($components !== []) $canonical['recorded_withholdings'] = $components;
        return [$canonical, [],
            ['money' => $money,
                'references' => [['workspaceId' => $parent['workspaceId'], 'resource' => $parent['resource'],
                    'id' => $parent['id'], 'role' => $resource === 'bill_lines' ? 'bill' : 'invoice', 'type' => 'parent']],
                'evidence' => ['jurisdiction' => 'administrator_declared', 'currency' => $ev['currency'],
                    'precision' => $ev['precision'], 'lines' => [], 'payment_count' => 0,
                    'payment_ids_sha256' => hash('sha256', '[]')]
                    // Original source tax types, recorded only when one was read as withholding (inclusive).
                    + ($e['inclusive'] ? ['source_tax_types' => self::sortedKeys($e['sourceTypes'])] : [])]];
    }

    /** @return array{reasons:list<string>,price:?string,quantity:?string,gross:?string,components:array,withheld:int,shortfall:int,inclusive:bool,sourceTypes:array<string,bool>} */
    private function lineEvidence(array $line, int $p, array $context): array {
        $why = [];
        $name = $line['name'] ?? null;
        if ($this->canonicalText($name, 255) === null) {
            $why[] = 'description_unqualified';
        }
        $quantity = null;
        $rawQuantity = $line['quantity'] ?? null;
        // Match the native neutral import / TaxCalculator whole-quantity domain.
        // Preserve the exact observed source value; canonicalize only the proven integer.
        if (is_string($rawQuantity)
            && preg_match('/^(-?)([0-9]{1,12})(?:\.0{1,8})?$/D', $rawQuantity, $match) === 1
            && ($digits = ltrim($match[2], '0')) !== ''
            && strlen($digits) <= 6 && (int)$digits <= 100000) {
            $quantity = (int)($match[1] . $digits);
        } else {
            $why[] = 'quantity_unqualified';
        }
        $price = $this->scaled($line['price'] ?? null, $p);
        if ($price === null) {
            $why[] = 'price_ambiguous';
        } elseif ($price === '0') {
            $why[] = 'price_not_positive';
        }
        if (($line['discount_rate'] ?? null) !== null) {
            $zero = $this->zero((string)$line['discount_rate']);
            if ($zero === null) {
                $why[] = 'discount_ambiguous';
            } elseif (!$zero) {
                $why[] = 'discount_not_zero';
            }
        } elseif ($quantity !== null && $quantity < 0) {
            $why[] = 'discount_ambiguous';
        }
        $gross = null;
        if ($quantity !== null && $price !== null) {
            // The destination limits the whole gross, not merely the unit price.
            // Check before multiplication; never coerce an overflowing amount.
            if (strlen($price) > 13 || (int)$price > intdiv(NeutralRecordLayout::MAX_AMOUNT, abs($quantity))) {
                $why[] = 'gross_out_of_range';
            } else {
                $gross = (string)($quantity * (int)$price);
            }
        }
        $taxRows = $context['taxLines'][(string)($line['id'] ?? '')] ?? [];
        $components = [];
        $withheld = 0;
        $sourceTypes = [];
        $proven = false;
        if ($taxRows !== []) {
            if ($quantity === null || $quantity <= 0 || $gross === null || count($taxRows) > self::MAX_TAX_COMPONENTS) {
                $why[] = 'tax_evidence_present';
            } else {
                usort($taxRows, static fn(array $a, array $b): int => strcmp((string)$a['id'], (string)$b['id']));
                $seen = [];
                $parentResource = $context['docRes'][(string)($line['document_id'] ?? '')] ?? null;
                $type = match ($parentResource) {'bills' => 'bill', 'invoices' => 'invoice', default => null};
                foreach ($taxRows as $taxRow) {
                    $sourceId = (string)($taxRow['id'] ?? '');
                    $taxId = (string)($taxRow['tax_id'] ?? '');
                    $catalog = $context['taxCatalog'][$taxId] ?? null;
                    $label = $taxRow['name'] ?? null;
                    $rate = $this->scaled($taxRow['rate'] ?? null, 2);
                    $amount = $this->scaled($taxRow['amount'] ?? null, $p);
                    if ($type === null || !in_array($taxRow['type'] ?? null, [$type, $type . '-item'], true)
                        || ($taxRow['document_id'] ?? null) !== ($line['document_id'] ?? null)
                        || ($taxRow['document_item_id'] ?? null) !== ($line['id'] ?? null)
                        || ($taxRow['company_id'] ?? null) !== ($line['company_id'] ?? null)
                        || ($catalog['company_id'] ?? null) !== ($line['company_id'] ?? null)
                        // 'inclusive' is how the source recorded ISS withheld by the customer: its
                        // documents bill gross minus that amount, which the document proof requires
                        // exactly (owner decision 17/12). The source type is kept in the line evidence.
                        || !in_array($catalog['type'] ?? null, ['withholding', 'inclusive'], true)
                        || preg_match('/^[1-9][0-9]{0,19}$/D', $sourceId) !== 1 || isset($seen[$sourceId])
                        || preg_match('/^[1-9][0-9]{0,19}$/D', $taxId) !== 1
                        || !is_string($label) || trim($label) === '' || strlen($label) > 255
                        || preg_match('//u', $label) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $label) !== 0
                        || $rate === null || (int)$rate > 100000 || $amount === null
                        || (int)$amount > (int)$gross - $withheld) {
                        $why[] = 'tax_evidence_present';
                        break;
                    }
                    $seen[$sourceId] = true;
                    if (isset($context['inclusiveFromPayment'][$sourceId])) {
                        $amount = (string)$context['inclusiveFromPayment'][$sourceId];
                        $proven = true;
                    }
                    $withheld += (int)$amount;
                    $sourceTypes[$catalog['type']] = true;
                    $components[] = ['source_id' => $sourceId, 'tax_id' => $taxId,
                        'label' => $label, 'rate_bps' => (int)$rate, 'amount_minor' => (int)$amount];
                }
            }
        }
        $tax = $this->scaled($line['tax'] ?? null, $p, true);
        // The source line `tax` column is a cached sum rounded on its own. With explicit positive withholding rows
        // it may differ from their exact sum by one minor unit; the rows stay authoritative and the document tax
        // total must still equal them exactly. Without rows, or by more than one unit, it is never reinterpreted.
        $lineTax = null;
        if ($tax === null) {
            $why[] = 'tax_ambiguous';
        } elseif (abs((int)$tax) !== $withheld && !$proven) {
            if ($components !== [] && $withheld > 0 && abs(abs((int)$tax) - $withheld) === 1) {
                $lineTax = abs((int)$tax);
            } else {
                $why[] = 'tax_not_zero';
            }
        }
        $total = $this->scaled($line['total'] ?? null, $p, $quantity !== null && $quantity < 0);
        // The original line total can be recorded before or after retention.
        // The document proof independently verifies gross minus retention.
        // It may also fall short by part of the document's proven rounding discount (at most a few minor
        // units); the document then requires the shortfalls of all its lines to add up to that discount.
        // Only for a positive quantity: on a negative line a shortfall would move the total the other way.
        $allowance = $quantity !== null && $quantity > 0
            ? ($this->centDiscount($context['totals'][(string)($line['document_id'] ?? '')] ?? [], $p) ?? 0) : 0;
        $shortfall = $gross === null ? 0 : null;
        if ($total !== null && $gross !== null) {
            for ($s = 0; $s <= $allowance; ++$s) {
                $t = (int)$total + $s;
                if ($t === (int)$gross || ($components !== [] && ($t === (int)$gross - $withheld
                    || ($lineTax !== null && $t === (int)$gross - $lineTax)))) {
                    $shortfall = $s;
                    break;
                }
            }
        }
        if ($total === null || $shortfall === null) {
            $why[] = 'total_mismatch';
        }
        return ['reasons' => $why, 'price' => $why === [] ? $price : null,
            'quantity' => $why === [] ? (string)$quantity : null, 'gross' => $why === [] ? $gross : null,
            'components' => $why === [] ? $components : [], 'withheld' => $why === [] ? $withheld : 0,
            'shortfall' => $why === [] ? $shortfall : 0,
            'inclusive' => $why === [] && isset($sourceTypes['inclusive']), 'sourceTypes' => $sourceTypes];
    }

    /**
     * A paid sales invoice with one line whose single 'inclusive' tax row (the ISS the customer withholds, see
     * lineEvidence()) records an amount the payment contradicts: the line gross minus the other withholdings minus
     * the amount received is a positive amount below the recorded one. That proven amount is what the customer
     * withheld; the document is imported with it and with the received amount as its total (owner decision 18/12:
     * import it for reference without changing any balance, its payment is the cash already recorded).
     *
     * @return ?array{rows:array<string,int>,source:int}
     */
    private function inclusiveFromPayment(array $row, array $lines, array $payments, int $subtotal, int $sourceTotal,
        int $p, array $context): ?array {
        if (count($lines) !== 1) {
            return null;
        }
        $line = $lines[0];
        $gross = $this->scaled($line['price'] ?? null, $p);
        if ($gross === null || ($line['quantity'] ?? null) === null || $this->zero((string)$line['quantity']) !== false
            || (float)$line['quantity'] !== 1.0 || (int)$gross !== $subtotal
            || ($line['discount_rate'] ?? null) !== null && $this->zero((string)$line['discount_rate']) !== true) {
            return null;
        }
        $others = 0;
        $inclusive = null;
        foreach ($context['taxLines'][(string)($line['id'] ?? '')] ?? [] as $taxRow) {
            $type = $context['taxCatalog'][(string)($taxRow['tax_id'] ?? '')]['type'] ?? null;
            $amount = $this->scaled($taxRow['amount'] ?? null, $p);
            if ($amount === null || !in_array($type, ['withholding', 'inclusive'], true)) {
                return null;
            }
            if ($type === 'inclusive') {
                if ($inclusive !== null) {
                    return null;
                }
                $inclusive = [(string)$taxRow['id'], (int)$amount];
            } else {
                $others += (int)$amount;
            }
        }
        if ($inclusive === null) {
            return null;
        }
        $paid = 0;
        foreach ($payments as $tx) {
            if (!self::childOf($row, $tx)) {
                continue; // not a payment of this document as imported (see the paid sum in qualifyDocument())
            }
            if (($tx['type'] ?? null) !== 'income' || ($tx['currency_code'] ?? null) !== ($row['currency_code'] ?? null)) {
                return null;
            }
            $amount = $this->scaled($tx['amount'] ?? null, $p);
            if ($amount === null) {
                return null;
            }
            $paid += (int)$amount;
        }
        // Only where the recorded rows do not prove the billed total themselves: a consistent document keeps its
        // own reading (an overpayment there stays an overpayment, see historicalPayments()).
        if (abs($sourceTotal - ($subtotal - $others - $inclusive[1])) <= 1) {
            return null;
        }
        $proven = $subtotal - $others - $paid;
        if ($paid <= 0 || $proven <= 0 || $proven >= $inclusive[1]) {
            return null;
        }
        return ['rows' => [$inclusive[0] => $proven], 'source' => $inclusive[1]];
    }

    /**
     * Sum of a document's discount total rows when it is a proven-size rounding residue: every row a
     * non-negative exact amount and the sum at most MAX_CENT_DISCOUNT minor units. Null otherwise.
     */
    private function centDiscount(array $rows, int $p): ?int {
        $sum = 0;
        foreach ($rows as $t) {
            if (!in_array($t['code'] ?? null, ['discount', 'item_discount'], true)) {
                continue;
            }
            $value = is_string($t['amount'] ?? null) ? $this->scaled($t['amount'], $p) : null;
            if ($value === null || (int)$value < 0) {
                return null;
            }
            $sum += (int)$value;
            if ($sum > self::MAX_CENT_DISCOUNT) {
                return null;
            }
        }
        return $sum;
    }

    /** @return list<string> */
    private static function sortedKeys(array $set): array {
        $keys = array_map('strval', array_keys($set));
        sort($keys, SORT_STRING);
        return $keys;
    }

    private static function totalEvidence(array $row): array {
        return ['code' => $row['code'] ?? null, 'amount' => $row['amount'] ?? null,
            'type' => $row['type'] ?? null];
    }

    /**
     * Source-derived snapshot, not independent attestation. Only complete ordinary same-currency
     * movements qualify. Unverified conversion, splits, transfers and dates keep the account withheld.
     */
    private function qualifyAccount(array $row, string $state, array $context): array {
        $ev = $context['evidence'];
        $p = $ev['precision'];
        $currency = $row['currency_code'] ?? null;
        $layout = NeutralRecordLayout::forResource('accounts');
        $name = $row['name'] ?? null;
        $kind = $row['type'] ?? null;
        if ($layout === null || !in_array($state, $layout['states'], true)) {
            return [null, ['state_not_qualified']];
        }
        if ($this->canonicalText($name, 150) === null
            || !in_array($kind, ['bank', 'cash'], true)) {
            return [null, ['account_identity_unqualified']];
        }
        if ($currency !== $ev['currency']) {
            return [null, ['account_currency_precision_unverified']];
        }
        if (!($context['transactionsComplete'] ?? false)) {
            return [null, ['account_transactions_unavailable']];
        }
        $raw = $row['opening_balance'] ?? null;
        $negative = is_string($raw) && str_starts_with($raw, '-');
        $opening = $this->scaled($negative ? substr($raw, 1) : $raw, $p);
        if ($opening === null || (int)$opening > 9000000000000) {
            return [null, ['opening_balance_ambiguous']];
        }
        $opening = $negative && $opening !== '0' ? '-' . $opening : $opening;
        $balance = (int)$opening;
        $cutoff = substr($context['cutoff'], 0, 10);
        $transactionCount = 0;
        $legCount = 0;
        $transactionHash = hash_init('sha256');
        hash_update($transactionHash, '[');
        foreach ($context['accountTransactions'][(string)$row['id']] ?? [] as $tx) {
            if (($tx['deleted_at'] ?? null) !== null) {
                continue;
            }
            // A leg of a transfer proven complete and unique by CashRelationshipExtractor carries its direction;
            // it is counted once, in this account only, with the sign of its transfer column. Everything else
            // (quarantined, unproven, split, typed transfer without a pairing row) keeps the ordinary shape gate.
            $direction = $this->verifiedLegDirection($tx, $context);
            if (($direction === null && $this->unsupportedShape('transactions', $tx, $context['cash']['legSet'] ?? [],
                    ($context['cash']['annotated'] ?? false) === true) !== null)
                || ($tx['company_id'] ?? null) !== ($row['company_id'] ?? null)
                || ($tx['currency_code'] ?? null) !== $currency
                || preg_match('/^1(?:\.0{1,8})?$/D', (string)($tx['currency_rate'] ?? '')) !== 1) {
                return [null, ['account_transaction_unqualified']];
            }
            $day = $this->day($tx['paid_at'] ?? null);
            // A DATETIME on the UTC cutoff day does not prove its temporal ordering.
            if ($day === null || $day >= $cutoff) {
                return [null, ['account_transaction_date_unqualified']];
            }
            $minor = $this->scaled($tx['amount'] ?? null, $p);
            if ($minor === null || strlen($minor) > 15) {
                return [null, ['account_transaction_amount_ambiguous']];
            }
            $balance += (($direction ?? $tx['type']) === 'income' ? 1 : -1) * (int)$minor;
            if (abs($balance) > 9000000000000) {
                return [null, ['account_balance_out_of_range']];
            }
            if ($direction !== null) {
                ++$legCount;
            }
            hash_update($transactionHash, ($transactionCount === 0 ? '' : ',')
                . json_encode((string)$tx['id'], JSON_THROW_ON_ERROR));
            ++$transactionCount;
        }
        hash_update($transactionHash, ']');
        $transactionDigest = hash_final($transactionHash);
        $fields = ['layout' => $layout['id'], 'code' => 'AKA-' . $row['id'], 'name' => $name,
            'account_kind' => $kind, 'enabled' => $state === 'active', 'balance_as_of' => $cutoff];
        $number = $row['number'] ?? null;
        if (is_string($number) && preg_match('/^[A-Za-z0-9 ._\/-]{1,80}$/D', $number) === 1) {
            $fields['number'] = $number;
        }
        $bank = $row['bank_name'] ?? null;
        if ($this->canonicalText($bank, 150) !== null) {
            $fields['bank_name'] = $bank;
        }
        $money = [];
        foreach (['opening_balance' => $opening, 'current_balance' => (string)$balance] as $role => $minor) {
            $money[] = ['role' => $role, 'minor' => $minor, 'currency' => $currency, 'scale' => $p];
        }
        $evidence = [
            'method' => 'opening_plus_ordinary_income_minus_expense', 'source_attested' => false,
            'cutoff_day' => $cutoff, 'transaction_count' => $transactionCount,
            'transaction_ids_sha256' => $transactionDigest, 'precision' => $p,
            'code' => 'derived_source_identity'];
        if ($legCount > 0) {
            // Additive and only present when legs were counted: accounts without transfers are unchanged.
            // transaction_count already includes these legs (each counted once); this is the verified subset.
            $evidence['method'] = 'opening_plus_ordinary_income_minus_expense_plus_verified_transfer_legs';
            $evidence['verified_transfer_leg_count'] = $legCount;
        }
        return [$fields, [], ['money' => $money, 'references' => [], 'evidence' => $evidence]];
    }

    /**
     * Direction ('income' inflow / 'expense' outflow) of a leg proven by a complete, unique, same-currency
     * transfer pair, else null. Direct path: the whole-company proof. Streaming path: the per-batch proof
     * annotation, honoured only where convertPage() produced it.
     */
    private function verifiedLegDirection(array $tx, array $context): ?string {
        $direction = ($context['cash']['annotated'] ?? false) === true
            ? ($tx[self::PROOF_KEY] ?? null)
            : ($context['cash']['verifiedLegs'][(string)($tx['id'] ?? '')] ?? null);
        return in_array($direction, ['income', 'expense'], true) ? $direction : null;
    }

    /** The catalog currency is explicitly declared separately from the document currency. */
    private function qualifyItem(array $row, string $state, array $ev, ?array $derived = null): array {
        $layout = NeutralRecordLayout::forResource('items');
        $sku = $row['sku'] ?? null;
        $name = $row['name'] ?? null;
        $kind = $row['type'] ?? null;
        if ($layout === null || !in_array($state, $layout['states'], true)) {
            return [null, ['state_not_qualified']];
        }
        $skuDerived = false;
        if ($derived !== null && ($sku === null || $sku === '' || ($row['deleted_at'] ?? null) !== null)) {
            if ($derived['collision']) {
                return [null, ['derived_sku_collision']];
            }
            $sku = $derived['value'];
            $skuDerived = true;
        }
        if (!is_string($sku) || preg_match('/^[A-Z0-9._-]{1,48}$/D', $sku) !== 1
            || $this->canonicalText($name, 160) === null
            || !in_array($kind, ['product', 'service'], true)) {
            return [null, ['catalog_identity_unqualified']];
        }
        $p = $ev['catalogPrecision'];
        $currency = $ev['catalogCurrency'];
        $sale = $this->scaled($row['sale_price'] ?? null, $p);
        $rawPurchase = $row['purchase_price'] ?? null;
        $purchase = $this->scaled($rawPurchase, $p);
        if ($sale === null || (int)$sale > 9000000000000 || ($rawPurchase !== null && ($purchase === null || (int)$purchase > 9000000000000))) {
            return [null, ['catalog_price_ambiguous']];
        }
        $fields = ['layout' => $layout['id'], 'sku' => $sku, 'name' => $name,
            'item_kind' => $kind, 'enabled' => $state === 'active'];
        $desc = $row['description'] ?? null;
        if ($this->canonicalText($desc, 4000, true) !== null) {
            $fields['description'] = $desc;
        }
        $values = ['unit_price' => $sale, 'sale_price' => $sale];
        if ($purchase !== null) {
            $values['purchase_price'] = $purchase;
        }
        $money = [];
        foreach ($values as $role => $minor) {
            $money[] = ['role' => $role, 'minor' => $minor, 'currency' => $currency, 'scale' => $p];
        }
        return [$fields, [], ['money' => $money, 'references' => [], 'evidence' => [
            'currency' => 'administrator_declared_catalog_currency', 'precision' => $p,
            'unit_price' => 'source_sale_price'] + ($skuDerived ? ['sku' => 'derived_from_source_identity'] : [])]];
    }

    /**
     * Stable derived code/SKU for a genuinely absent (NULL or empty) source value, else null. The value is
     * derived only from the exact workspace label (instance and source company), resource and row id, and stays
     * in the neutral alphabet. `collision` is true unless a company-scoped, exact comparison proves that no
     * source row of the same company carries that value (and true whenever no such proof is available).
     *
     * @return ?array{column:string,value:string,source:string,collision:bool}
     */
    private function derivedIdentity(string $label, string $resource, array $row, array $context): ?array {
        $column = $resource === 'items' ? 'sku' : 'code';
        $raw = $row[$column] ?? null;
        if (!self::needsDerivedIdentity($resource, $row)) {
            return null;
        }
        $value = self::derivedValue($label, $resource, (string)$row['id']);
        $collide = $context['collide'] ?? null;
        $collision = !is_callable($collide) || $collide($resource, $value, (string)$row['id']) !== false;
        return ['column' => $column, 'value' => $value,
            'source' => $raw === null ? 'null' : ($raw === '' ? 'empty'
                : (($row['deleted_at'] ?? null) !== null ? 'source_deleted' : 'incompatible_native_key')),
            'collision' => $collision];
    }

    /**
     * True when the row needs a derived native key: a valid row id and either an absent (NULL/empty) code/SKU,
     * or, for an income/expense category only, a present code that is not a valid native key. A present valid
     * native key is never replaced, and the present source value itself is never rewritten (it stays verbatim
     * in fields.observed).
     */
    private static function needsDerivedIdentity(string $resource, array $row): bool {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', (string)($row['id'] ?? '')) !== 1) {
            return false;
        }
        $raw = $row[$resource === 'items' ? 'sku' : 'code'] ?? null;
        if ($raw === null || $raw === '' || ($row['deleted_at'] ?? null) !== null) {
            // A record deleted at the source is archived history: it always gets a derived key, so it can never
            // take (or share) a code/SKU that a live record uses; the original stays in fields.observed.
            return true;
        }
        return $resource === 'categories' && in_array($row['type'] ?? null, ['income', 'expense'], true)
            && (!is_string($raw) || preg_match('/^[A-Z0-9_-]{2,40}$/D', $raw) !== 1);
    }

    /** Deterministic neutral-alphabet identity of one source row within one exact workspace label. */
    private static function derivedValue(string $label, string $resource, string $id): string {
        $prefix = match ($resource) {'items' => 'AKI-', 'bills', 'invoices' => 'AKD-', default => 'AKC-'};
        return $prefix . strtoupper(substr(hash('sha256',
            'librefinance-akaunting-derived-v1|' . $resource . '|' . $label . '|' . $id), 0, 32));
    }

    /**
     * The native bill/invoice number exactly as the neutral layout accepts it: outer spaces trimmed, ASCII
     * upper-cased, 2..80 characters of the native alphabet. Null when the source text cannot be one.
     */
    private static function nativeNumber(string $raw): ?string {
        $number = strtoupper(trim($raw, ' '));
        return preg_match('~^[A-Z0-9_./: -]{2,80}$~D', $number) === 1 ? $number : null;
    }

    /**
     * The exact original document number as evidence for `source_number`: valid UTF-8, at most 80 bytes, no
     * control characters and at least one visible character. Null (refusal) otherwise; never trimmed or altered.
     */
    /**
     * The document's free-text notes as written, line breaks normalized to "\n" (tabs kept), for the neutral
     * `notes` field. The extractor sends notes whole up to MAX_NOTES_BYTES; observed evidence still keeps
     * values over 4096 bytes only as length and digest. Null when the source has none, when the server
     * withheld the value or when the text is not valid UTF-8, holds other control characters,
     * is blank or exceeds 10000 characters: notes are never truncated or rewritten.
     */
    private static function documentNotes(mixed $raw): ?string {
        if (!is_string($raw) || str_starts_with($raw, DatabaseSchema::OMITTED_MARKER)
            || strlen($raw) > DatabaseSchema::MAX_NOTES_BYTES) {
            return null;
        }
        if (str_starts_with($raw, DatabaseSchema::LITERAL_MARKER)) {
            $raw = substr($raw, strlen(DatabaseSchema::LITERAL_MARKER));
        }
        $text = str_replace(["\r\n", "\r"], "\n", $raw);
        if (preg_match('//u', $text) !== 1 || mb_strlen($text) > 10000
            || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $text) === 1
            || preg_match('/[^\p{Z}\p{C}]/u', $text) !== 1) {
            return null;
        }
        return $text;
    }

    private static function sourceNumber(string $raw): ?string {
        if ($raw === '' || strlen($raw) > 80 || preg_match('//u', $raw) !== 1
            || preg_match('/[\p{Cc}]/u', $raw) === 1 || preg_match('/[^\p{Z}\p{C}]/u', $raw) !== 1) {
            return null;
        }
        return $raw;
    }

    /**
     * Stable separate native number for a PRESENT, valid original number that cannot be a native number. Never
     * produced for an absent, corrupt, over-long or control-bearing original, nor for a natively qualified one.
     *
     * @return ?array{column:string,value:string,source:string,collision:bool}
     */
    private function derivedNumber(string $label, string $resource, array $row, array $context): ?array {
        $raw = $row['document_number'] ?? null;
        $id = (string)($row['id'] ?? '');
        $deleted = ($row['deleted_at'] ?? null) !== null;
        if (!is_string($raw) || self::sourceNumber($raw) === null || (self::nativeNumber($raw) !== null && !$deleted)
            || preg_match('/^[1-9][0-9]{0,19}$/D', $id) !== 1) {
            return null;
        }
        $value = self::derivedValue($label, $resource, $id);
        $collide = $context['collide'] ?? null;
        $collision = !is_callable($collide) || $collide('documents', $value, $id) !== false;
        return ['column' => 'document_number', 'value' => $value,
            'source' => $deleted ? 'source_deleted' : 'present_unsupported', 'collision' => $collision];
    }

    /**
     * Streaming proof that no document of this company (any type or state) already has the derived value as its
     * native number. Lookups are exact-after-normalization and batched per page; an over-long value that the
     * server omitted cannot be normalized, so it counts as a collision for every queried value.
     */
    private static function documentNumberCollides(callable $lookup, array $page, string $table, string $label,
        string $value, string $id, array &$owners): bool {
        $key = $label . '|documents';
        if (!isset($owners[$key]['queried'][$value])) {
            $values = [$value];
            if (!isset($owners[$key])) {
                $owners[$key] = ['queried' => [], 'owners' => []];
                if ($table === 'documents') {
                    foreach ($page as $r) {
                        $raw = $r['document_number'] ?? null;
                        $rid = (string)($r['id'] ?? '');
                        $res = ['bill' => 'bills', 'invoice' => 'invoices'][(string)($r['type'] ?? '')] ?? null;
                        if ($res !== null && is_string($raw) && self::sourceNumber($raw) !== null
                            && self::nativeNumber($raw) === null && preg_match('/^[1-9][0-9]{0,19}$/D', $rid) === 1) {
                            $values[] = self::derivedValue($label, $res, $rid);
                        }
                    }
                }
            }
            $values = array_values(array_unique($values));
            foreach ($values as $v) {
                $owners[$key]['queried'][$v] = true;
            }
            foreach ($lookup('documents', 'document_number', $values) as $found) {
                $raw = $found['document_number'] ?? null;
                $fid = (string)($found['id'] ?? '');
                if (!is_string($raw)) {
                    continue;
                }
                if (str_starts_with($raw, "\0lfa-omitted:")) {
                    foreach ($values as $v) {
                        $owners[$key]['owners'][$v][$fid] = true;
                    }
                    continue;
                }
                $native = self::nativeNumber($raw);
                if ($native !== null && in_array($native, $values, true)) {
                    $owners[$key]['owners'][$native][$fid] = true;
                }
            }
        }
        foreach (array_keys($owners[$key]['owners'][$value] ?? []) as $owner) {
            if ((string)$owner !== $id) {
                return true;
            }
        }
        return false;
    }

    /** True when the exact decimal text is zero, false when not, null when it is not provably exact. */
    private function zero(string $text): ?bool {
        $minor = $this->minor($text);
        return $minor === null ? null : $minor === '0';
    }

    /**
     * Non-negative exact minor units at the declared precision (0..4), or null when the text is not a provable
     * exact decimal, is negative, or would lose a digit at that precision.
     */
    private function scaled(?string $text, int $precision, bool $signed = false): ?string {
        if ($text === null) {
            return null;
        }
        $minor = $this->minor($text);
        if ($minor === null || (!$signed && str_starts_with($minor, '-'))) {
            return null;
        }
        $drop = 4 - $precision;
        if ($drop !== 0 && $minor !== '0') {
            if (strlen($minor) <= $drop || substr($minor, -$drop) !== str_repeat('0', $drop)) {
                return null;
            }
            $minor = substr($minor, 0, -$drop);
        }
        // Native money bound of the core layouts (NeutralRecordLayout::MAX_AMOUNT): a larger amount is never
        // emitted as a qualified money row, so the record is withheld instead of aborting the whole preview.
        return strlen($minor) > 13 || (int)$minor > NeutralRecordLayout::MAX_AMOUNT ? null : $minor;
    }

    /**
     * Text a core layout may copy as-is: non-empty, within the byte bound, valid UTF-8, no control characters
     * (unless multiline) and no leading or trailing whitespace. Never trims or rewrites; null means withhold.
     */
    private function canonicalText(mixed $value, int $max, bool $multiline = false): ?string {
        if (!is_string($value) || $value === '' || strlen($value) > $max || preg_match('//u', $value) !== 1
            || preg_match('/^[\s\p{Z}]|[\s\p{Z}]$/uD', $value) === 1
            || (!$multiline && preg_match('/\p{Cc}/u', $value) === 1)) {
            return null;
        }
        return $value;
    }

    /**
     * Description of a bank evidence line (movement or transfer leg), bounded to the core's 255 characters.
     * Canonical source text is copied as-is. An absent value gets the deterministic derived text. Other text
     * that is valid UTF-8 is normalized deterministically: control characters and runs of whitespace become
     * one space, the ends are trimmed and anything past 255 characters is cut to 254 plus an ellipsis. The
     * source says which rule applied; the full observed value always stays in the retained raw row. Invalid
     * UTF-8, non-strings and text left empty after normalization are withheld (null description).
     *
     * @return array{0:?string,1:?string} [description, description_source]
     */
    private function bankDescription(mixed $value, string $derived, string $derivedSource): array {
        if ($value === null || $value === '') {
            return [$derived, $derivedSource];
        }
        $canonical = $this->canonicalText($value, 255);
        if ($canonical !== null) {
            return [$canonical, 'source'];
        }
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            return [null, null];
        }
        $text = trim((string)preg_replace('/[\p{Cc}\s\p{Z}]+/u', ' ', $value), ' ');
        if ($text === '') {
            return [null, null];
        }
        if (mb_strlen($text, 'UTF-8') <= 255) {
            // Multibyte text within 255 characters but over 255 bytes is copied unchanged.
            return [$text, $text === $value ? 'source' : 'normalized_from_source'];
        }
        return [rtrim(mb_substr($text, 0, 254, 'UTF-8'), ' ') . '…', 'truncated_from_source'];
    }

    private function day(mixed $value): ?string {
        if (!is_string($value)
            || preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})(?: [0-9]{2}:[0-9]{2}:[0-9]{2})?$/D', $value, $m) !== 1
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return null;
        }
        return $m[1] . '-' . $m[2] . '-' . $m[3];
    }

    /**
     * Internal row annotation. It starts with NUL so it can never be a source column name, is stripped from every
     * incoming row before being set, is honoured only on the convertPage() path and is removed in record().
     */
    private const LEG_KEY = "\0lfa-transfer-leg";

    /**
     * Internal per-row proof annotation ('income' or 'expense') of a leg of a transfer verified complete and unique
     * by CashRelationshipExtractor. Same lifecycle as LEG_KEY; only set when a company is supplied (account pages).
     */
    private const PROOF_KEY = "\0lfa-verified-leg";

    /** Internal annotation next to PROOF_KEY: transfer id, reciprocal leg row and the two accounts of the proof. */
    private const PAIR_KEY = "\0lfa-verified-pair";

    /**
     * Stream the rows unchanged and in order, annotating each with whether any transfer of the same company
     * (deleted, unverified, duplicate or otherwise) names it as expense or income leg. Membership is looked up
     * per bounded batch of ids; only that batch is retained. With a company, legs of a verified transfer
     * additionally carry their proven direction.
     *
     * @return \Generator<int,array>
     */
    private function annotateLegs(iterable $rows, callable $lookup, ?int $company = null): \Generator {
        $batch = [];
        foreach ($rows as $row) {
            unset($row[self::LEG_KEY], $row[self::PROOF_KEY], $row[self::PAIR_KEY]);
            $batch[] = $row;
            if (count($batch) >= DatabaseSchema::PAGE) {
                yield from $this->annotateBatch($batch, $lookup, $company);
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield from $this->annotateBatch($batch, $lookup, $company);
        }
    }

    /** @return \Generator<int,array> */
    private function annotateBatch(array $batch, callable $lookup, ?int $company = null): \Generator {
        $want = [];
        foreach ($batch as $row) {
            $id = (string)($row['id'] ?? '');
            if (preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1) {
                $want[$id] = true;
            }
        }
        $legs = [];
        $ids = array_map('strval', array_keys($want));
        $columns = ['expense_transaction_id', 'income_transaction_id'];
        $kept = [];
        $claims = [];
        foreach ($columns as $column) {
            foreach (array_chunk($ids, DatabaseSchema::PAGE) as $part) {
                foreach ($lookup('transfers', $column, $part) as $transfer) {
                    foreach ($columns as $leg) {
                        $named = (string)($transfer[$leg] ?? '');
                        if (isset($want[$named])) {
                            $legs[$named] = true;
                        }
                    }
                    if ($company !== null) {
                        $this->keepBounded($company, $kept, $claims, $want, $transfer);
                    }
                }
            }
        }
        $proof = $company !== null && $legs !== [] ? $this->verifiedLegProof($company, $kept, $claims, $want, $lookup) : [];
        foreach ($batch as $row) {
            $id = (string)($row['id'] ?? '');
            $row[self::LEG_KEY] = isset($legs[$id]);
            if (isset($proof[$id])) {
                $row[self::PROOF_KEY] = $proof[$id]['direction'];
                $row[self::PAIR_KEY] = $proof[$id];
            }
            yield $row;
        }
    }

    /**
     * Company-scope check plus bounded retention of one transfer. A transfer is kept only while at least one of
     * its legs that is "tracked" (a batch leg, or later a counterpart of a kept transfer) still has fewer than two
     * kept claimants; two kept claimants already make a leg shared and every further claimant of that leg is
     * redundant, whichever counterpart it names. Retention is therefore at most two transfers per tracked leg
     * regardless of how many competing claimants exist or how many different counterparts they name.
     *
     * @param array<string,array<string,?string>> $kept transfer id => transfer
     * @param array<string,array<string,true>> $claims tracked leg id => kept transfer ids
     * @param array<string,true> $tracked
     */
    private function keepBounded(int $company, array &$kept, array &$claims, array $tracked, array $transfer): void {
        if (($transfer['company_id'] ?? null) !== (string)$company) {
            $this->fail('database_scope_violation');
        }
        $id = (string)($transfer['id'] ?? '');
        if (isset($kept[$id])) {
            return;
        }
        $legs = [(string)($transfer['expense_transaction_id'] ?? ''), (string)($transfer['income_transaction_id'] ?? '')];
        $adds = false;
        foreach ($legs as $leg) {
            if (isset($tracked[$leg]) && count($claims[$leg] ?? []) < 2) {
                $adds = true;
            }
        }
        if (!$adds) {
            return;
        }
        $kept[$id] = $transfer;
        foreach ($legs as $leg) {
            if (isset($tracked[$leg])) {
                $claims[$leg][$id] = true;
            }
        }
    }

    /**
     * Bounded, company-scoped proof for the legs of one batch: the already bounded transfers naming a batch leg
     * (at most two claimants per leg; two already make the leg shared), the bounded transfers naming their
     * counterparts, the counterpart legs and the accounts of all legs, judged by the same pure analyzer as the
     * whole-company path.
     *
     * @param array<string,array<string,?string>> $kept Bounded transfers of the batch legs (see keepBounded()).
     * @param array<string,array<string,true>> $claims
     * @param array<string,true> $want Batch transaction ids.
     * @return array<string,string> batch leg id => 'income'|'expense'
     */
    private function verifiedLegProof(int $company, array $kept, array $claims, array $want, callable $lookup): array {
        $columns = ['expense_transaction_id', 'income_transaction_id'];
        $valid = static fn(string $id): bool => preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1;
        $scoped = function (array $row) use ($company): array {
            if (($row['company_id'] ?? null) !== (string)$company) {
                $this->fail('database_scope_violation');
            }
            return $row;
        };
        $counterparts = [];
        foreach ($kept as $transfer) {
            foreach ($columns as $column) {
                $leg = (string)($transfer[$column] ?? '');
                if (!isset($want[$leg]) && $valid($leg)) {
                    $counterparts[$leg] = true;
                }
            }
        }
        $tracked = $want + $counterparts;
        foreach ($kept as $id => $transfer) {
            foreach ($columns as $column) {
                $leg = (string)($transfer[$column] ?? '');
                if (isset($counterparts[$leg])) {
                    $claims[$leg][(string)$id] = true;
                }
            }
        }
        foreach ($columns as $column) {
            foreach (array_chunk(array_map('strval', array_keys($counterparts)), DatabaseSchema::PAGE) as $part) {
                foreach ($lookup('transfers', $column, $part) as $transfer) {
                    $this->keepBounded($company, $kept, $claims, $tracked, $transfer);
                }
            }
        }
        $legIds = [];
        foreach ($kept as $transfer) {
            foreach ($columns as $column) {
                $leg = (string)($transfer[$column] ?? '');
                if ($valid($leg)) {
                    $legIds[$leg] = true;
                }
            }
        }
        $transactions = [];
        foreach (array_chunk(array_map('strval', array_keys($legIds)), DatabaseSchema::PAGE) as $part) {
            foreach ($lookup('transactions', 'id', $part) as $row) {
                if (!in_array((string)($row['id'] ?? ''), $part, true)) {
                    $this->fail('database_scope_violation');
                }
                $transactions[(string)$row['id']] = $scoped($row);
            }
        }
        $accountIds = [];
        foreach ($transactions as $row) {
            if ($valid((string)($row['account_id'] ?? ''))) {
                $accountIds[(string)$row['account_id']] = true;
            }
        }
        $accounts = [];
        foreach (array_chunk(array_map('strval', array_keys($accountIds)), DatabaseSchema::PAGE) as $part) {
            foreach ($lookup('accounts', 'id', $part) as $row) {
                if (!in_array((string)($row['id'] ?? ''), $part, true)) {
                    $this->fail('database_scope_violation');
                }
                $accounts[(string)$row['id']] = $scoped($row);
            }
        }
        $analysis = CashRelationshipExtractor::analyze(['transfers' => array_values($kept),
            'transactions' => array_values($transactions), 'accounts' => array_values($accounts)]);
        $proof = [];
        foreach ($analysis['transfers'] as $transferId => $transfer) {
            if (($transfer['status'] ?? null) !== 'verified' || ($transfer['distinct_currencies'] ?? true) !== false) {
                continue;
            }
            foreach (['expense' => 'income', 'income' => 'expense'] as $key => $other) {
                $leg = (string)$transfer[$key];
                if (isset($want[$leg])) {
                    // Direction plus the reciprocal leg and the rows already fetched for the proof (no extra read).
                    $peer = $transactions[(string)$transfer[$other]] ?? null;
                    $proof[$leg] = ['direction' => $key, 'transfer' => (string)$transferId, 'peer' => $peer,
                        'own_account' => $accounts[(string)($transactions[$leg]['account_id'] ?? '')] ?? null,
                        'peer_account' => $accounts[(string)($peer['account_id'] ?? '')] ?? null];
                }
            }
        }
        return $proof;
    }

    /**
     * Only plain `income`/`expense` transactions without parent or split are ordinary settlements.
     * Anything else (transfer legs, splits, children, unknown types) is unproven evidence.
     */
    private function unsupportedShape(string $table, array $row, array $provenLegs = [], bool $annotated = false): ?string {
        if ($table !== 'transactions') {
            return null;
        }
        // A plain income/expense row proven to be one leg of an explicit transfer is not an ordinary payment.
        // The streaming annotation is honoured only where convertPage() itself produced it.
        if (isset($provenLegs[(string)($row['id'] ?? '')]) || ($annotated && ($row[self::LEG_KEY] ?? null) === true)) {
            return 'unsupported_transfer_leg';
        }
        $type = $row['type'] ?? null;
        if (in_array($type, ['income-transfer', 'expense-transfer'], true)) {
            return 'unsupported_transfer_leg';
        }
        if (!in_array($type, ['income', 'expense'], true)) {
            return 'unsupported_transaction_type';
        }
        if (!in_array($row['parent_id'] ?? null, [null, '', '0'], true)
            || !in_array($row['split_id'] ?? null, [null, '', '0'], true)) {
            return 'unsupported_split_or_child';
        }
        return null;
    }

    private function currency(?string $source, array $row, array $context): ?string {
        if ($source === null) {
            return null;
        }
        $parts = explode(':', $source);
        $code = $parts[0] === 'col' ? ($row[$parts[1]] ?? null)
            : ($context['docCurrency'][(string)($row[$parts[1]] ?? '')] ?? null);
        return is_string($code) && preg_match('/^[A-Z]{3}$/D', $code) === 1 ? $code : null;
    }

    /** Exact minor units at scale 4 for a plain decimal text, or null when exactness is not provable. */
    private function minor(string $text): ?string {
        if (preg_match('/^(-?)(0|[1-9][0-9]*)(?:\.([0-9]{1,4}))?$/D', $text, $m) !== 1) {
            return null;
        }
        $fraction = $m[3] ?? '';
        if (strlen(ltrim($m[2] . $fraction, '0')) > 15) {
            return null;
        }
        $digits = ltrim($m[2] . str_pad($fraction, 4, '0'), '0');
        return $digits === '' ? '0' : $m[1] . $digits;
    }

    private function instant(?string $value, string $cutoff): ?string {
        if ($value === null) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $value) {
            return null;
        }
        $iso = $date->format('Y-m-d\TH:i:s\Z');
        return $iso <= $cutoff ? $iso : null;
    }

    private function encode(mixed $value): string {
        return json_encode($value, self::FLAGS);
    }

    private function fail(string $code): never {
        throw new DomainException($code);
    }
}
