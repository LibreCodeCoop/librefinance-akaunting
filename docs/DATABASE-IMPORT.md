<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Direct Akaunting MySQL import

An administrator can generate the existing neutral bundle (`librefinance.interchange.v1`, source system
`akaunting`) straight from an Akaunting MySQL database, without a dump, REST export or export module. The
result is a downloadable JSON document `{manifest, chunks, artifacts}` (exact byte strings) that is supplied to
LibreFinance core's existing import review, mapping and confirmation. This app never writes to LibreFinance and
never writes to the source. The offline REST provider (`akaunting-3.3.2-public-rest-json`) is unchanged.

## Prerequisites

- A MySQL server reachable from the Nextcloud server. A private tunnel, if needed, is set up **outside**
  Nextcloud by the administrator; the app has no SSH, URL, DSN, socket or file option, and `localhost` is
  refused (it would select a local socket) — use an explicit address.
- **Transport protection is enforced.** A non-loopback host must be reached over TLS with server certificate
  verification: set the system config value `librefinance_akaunting_db_ca_file` (in `config.php`, not the
  form) to a readable CA bundle file; the connection is refused with `source_tls_unavailable` otherwise, and
  with `source_tls_required` if the session turns out not to be encrypted. A host in `127.0.0.0/8` is accepted
  without TLS only as the local end of a tunnel you configure and protect yourself; the app cannot verify
  that a tunnel exists and never automates one.
- Saving replaces the whole connection as one revisioned sensitive record. A blank password is kept only
  when host, port, database and username are unchanged; any other change needs the password again. The
  preview returns the connection `revision`, and the export is refused (`revision_mismatch`) unless it
  names the revision that was previewed. Over-long text values are never transferred (the server returns
  only their length and SHA-256), extraction fails with `database_bundle_limit` above 8,388,608 buffered
  bytes, and the final envelope must also fit core's 8,388,608-byte bundle limit (as stated by the pinned
  handoff; not read from core here). `created_at`/`updated_at` must be `TIMESTAMP` columns (a `DATETIME`
  has no stated zone and is rejected), and tables with a composite primary key are rejected.
- **CA preflight** (before enabling a non-loopback host): the file named by `librefinance_akaunting_db_ca_file`
  must be an absolute path readable by the web server user, contain the PEM CA that signed the MySQL server
  certificate, and the certificate must match the host name you enter. The lab runner
  `tests/import/mysql-integration.php` stops with `BLOCKED` (exit 2) when `LF_AKAUNTING_SOURCE_CA_FILE` is unset or
  unreadable; in the app, **test connection** reports `source_tls_unavailable` / `source_tls_required` without
  echoing any value. No certificate or CA is stored in this repository.
- PHP `pdo_mysql`, MySQL 8.0 or newer, InnoDB tables (needed for the consistent snapshot). MariaDB is not
  qualified.
- A **dedicated SELECT-only** account:

  ```sql
  CREATE USER 'lf_reader'@'<nextcloud host>' IDENTIFIED BY '<generated secret>';
  GRANT SELECT ON `<database>`.* TO 'lf_reader'@'<nextcloud host>';
  ```

  No other privilege is needed or wanted. The extractor additionally runs only `SELECT`, in one
  `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY` that is always rolled back. (Narrower grants on the
  extracted tables listed below also work; `settings` is never read.)
- The administrator chooses the source instance ID (a stable, non-secret label such as `acme-prod`; it is part of
  every record origin, so never change it between imports of the same source) and the authorized company IDs.

## Build

Run `make build` before packaging or installing from a source checkout. The
admin asset is generated from `src/admin.js`; do not commit `js/` output.
No JavaScript package installation or runtime Node service is required.

## Configuration

Administration settings → LibreFinance → *Akaunting direct MySQL import*. Fields: host, port, database,
username, password, optional table prefix, instance ID, authorized company IDs. Values are validated field by
field; the password is stored with `IAppConfig::setValueString(..., sensitive: true)`, is never returned by any
route or form (leave the field empty to keep it) and is never logged. Buttons: save, **test connection**,
**list companies** (identities only, no names or domains), **inventory source size**, preview, download bundle, **remove credential**,
remove connection. All routes are administrator-only and require the CSRF request token.

## What is read

Only explicit columns, always filtered by `company_id` (companies: by `id`), with keyset paging on the primary
key (100 rows per page), of: `accounts`, `categories`, `items`, `contacts`, `documents`, `document_items`,
`transactions`, `taxes`, `document_totals`, `document_item_taxes`, `item_taxes`, `transfers`,
`reconciliations`, `currencies`, `media`. A reader with table-level grants must therefore hold SELECT on all of
these tables and on `companies`; without any one of them qualification fails closed
(`database_schema_mismatch`). Every value is read as text (`CAST(col AS CHAR)`).

Mapping to neutral resources: `accounts`, `categories`, `items`, `contacts`, `bills`/`bill_lines` (documents of
type `bill`), `invoices`/`invoice_lines` (type `invoice`), `other_documents`/`other_document_lines` (any other
document type, kind `source_only`), `settlements` (from `transactions`). Record IDs are the native IDs and the
workspace is `<instance>:<company>`, the same origin identities as the REST converter. `fields.layout`
(pinned `NeutralRecordLayout`) and canonical fields are set **only** when required evidence is present and already
canonical: categories (upper-case code, type `income`/`expense`, state active/archived, no unresolved parent) and
contacts (type `customer`/`vendor`, valid optional email/tax id, no extra references). Raw evidence stays under
`fields.observed`. Accounts and items qualify only with the source evidence described below; unsupported records
carry `fields.qualification.withheld` reasons and stay evidence for core's review. Settlements and
other documents have no layout. Whether core's installed mapping accepts the extra evidence keys beside the
canonical fields is verified only by the installed lab, not offline.

### Bills and invoices (declared document evidence)

The source proves neither a document's legal country nor its currency precision (`contacts.country` belongs to the
counterparty), so the administrator declares them per authorized company, one line per company in the settings
panel: `company:COUNTRY:CURRENCY:precision[:REGION]`, e.g. `1:BR:BRL:2`. They are nonsecret, validated
(`COUNTRY` two upper-case letters, `CURRENCY` three, precision 0–4), stored with the connection and never
defaulted. Without a line for a company its bills, invoices and lines stay withheld
(`country_not_in_source`).

With declared evidence, the **untaxed baseline** for offering a bill or invoice and its lines under the
pinned layouts requires all of the following
(otherwise the whole document and its lines are withheld with named reasons in
`fields.qualification.withheld` and the report's `withheldReasons`, and the raw columns stay in
`fields.observed`):

- active (not deleted), document currency equals the declared currency, canonical status (status
  `cancelled` is not offered), valid issue and due dates, issue date not after the extraction cutoff;
- number: a number the native ASCII uppercase and outer-space normalization accepts is used as `number` and is
  never rewritten (the exact original is added as `source_number` only when it differs). A PRESENT original
  that is valid evidence (UTF-8, at most 80 bytes, no control characters, a visible character) but cannot be a
  native number gets a separate stable `number` `AKD-<32 hex>` (SHA-256 of instance:company, resource and row id),
  the exact original in `source_number` and `fields.evidence.derived_identity` provenance. Collision proof: no
  document of the same company (any type or state, normalized as the native mapper does; a server-omitted
  over-long value counts as a collision) may already own that number, else the document is withheld with
  `derived_number_collision`. Absent, corrupt, control-bearing, blank or over-long originals are refused
  (`number_unqualified`) and nothing is derived. Streaming uses
  `lookup('documents','document_number',<derived values>)`, matched on `UPPER(TRIM(...))` and re-normalized in PHP;
- exact total at the declared precision (no digit lost: `30.0050` at precision 2 is ambiguous), positive;
- exactly one live `sub_total` row and one live `total` row that agree with the document amount and each other;
  tax and discount proven zero (zero or absent rows, zero rates, no line-tax rows); any other total code withholds;
- 1–20 live lines of positive whole quantity (up to 100,000), exact positive unit price, zero tax and discount,
  line total equal to quantity × unit price within the native amount limit, and line totals summing to the subtotal;
- a live, enabled counterparty of the matching type (vendor for bills, customer for invoices) that itself qualifies;
- `paid` is the exact sum of live, plain (no transfer, split or child), same-currency payments of the matching flow
  (`expense` for bills, `income` for invoices) linked to the document and dated within the cutoff. The display
  status is not proof: `paid` requires paid = total and `partial` requires 0 < paid < total; paid above total
  withholds.

The [signed-line and recorded withholding exceptions](#signed-lines-and-recorded-withholding) can also
qualify. A proven negative adjustment reduces the subtotal, and proven withholding can make the net
total lower than that subtotal. Unproven tax treatment, fractional quantities, discounted lines and
foreign-currency documents remain withheld.

### Accounts and catalog prices

Accounts require a declared currency/precision matching the source account currency. Their balance snapshot is
opening balance plus live ordinary income minus live ordinary expense, from the complete company transaction
snapshot. Splits, transfer shapes, currency conversion, ambiguous amounts and same-day/future or invalid dates
withhold the account. The UTC cutoff day, transaction count and hash of the contributing identities are recorded.
The destination account code is derived from the source identity (AKA-<id>), not presumed to be a bank number.
The snapshot is diagnostic source evidence, not independent attestation or a posted ledger balance.

Catalog currency and precision are declared independently of the document currency. The settings line may append
a catalog currency and precision after the region (an empty region is allowed), for example
1:BR:BRL:2::BRL:2. Both are required together; absent declarations never default. A product or service with an
explicit canonical SKU and exact nonnegative sale price uses that price as the unit price; an available purchase
price must also be exact. Overprecision or unsupported records stay withheld. No currency conversion is applied.
Original row values remain available for review. The installed mapping must still pass review, explicit
confirmation, application and idempotent replay before any claim of supported migration.

### Derived category code and item SKU (provenance and limits)

A category `code` or item `sku` that is genuinely absent in the source (`NULL` or empty) receives a derived value
`AKC-`/`AKI-` plus the first 32 upper-case hex characters of
`SHA-256("librefinance-akaunting-derived-v1|<resource>|<instance>:<company>|<row id>")`. The value is a
LibreFinance-derived identity, not a source value: the raw absence stays in `fields.observed`, and the record
carries `fields.evidence.derived_identity` (`source_value` `null`/`empty`, method `sha256_workspace_resource_row_id`,
workspace, row id, `collision_checked`). A present valid native key is never replaced, and no present value is ever
rewritten. For an `income`/`expense` category only, a present `code` that is not a valid native key (`[A-Z0-9_-]{2,40}`,
e.g. spaces, punctuation, too short) receives the same derived key with `source_value` `incompatible_native_key`;
the original text stays verbatim in `fields.observed.code`. Items and categories of any other type are not derived
for a present value. The identity is exact
per instance label, company and row id, so it is deterministic across whole and staged conversion and replays.

Collision proof: the derived value must equal no code/SKU of any row (live, archived or deleted) of the same
company, compared byte-for-byte. The whole conversion compares against the complete company tables; the staged
conversion performs one exact, company-scoped read per page and resource (at most 10 derived values), not per
row. Another company's identical value is not a collision. A collision withholds the row
(`derived_code_collision` / `derived_sku_collision`) and is counted in `derivedIdentityCollisions`; a failing
lookup fails the page closed.

Limits: the schema qualification proves no index on `code`/`sku`, so the staged lookup is a company-scoped,
primary-key-paged scan (indexed only by `company_id`, as in the synthetic fixture). It is bounded in memory and in
rows returned, but its time is proportional to the company's row count for every page that contains a derived
row; there is no unindexed per-row query, yet no sub-linear guarantee. The proof covers the snapshot in which it is
read; a later source code equal to a derived value is not detected.

The three auxiliary tax and document-total resources are carried as source-only records with scoped
references, raw values and numeric storage evidence. They do not establish canonical tax, subtotal,
discount or payment semantics and cannot be applied as financial records on their own.

Item tax assignments, transfer legs, reconciliation rows, currency/rate definitions and media metadata
are captured with native IDs and scoped references as source-only evidence. Reconciliation membership
is kept as raw text and is only turned into member references when verified (see below); transfer legs are
not reconstructed as destination transfers. Attachment paths
are metadata, not authorization to access files. Neither attachment bytes nor attachment associations
are verified by this extractor. These are explicitly unavailable (never empty), as are settings,
which may contain secrets.

### Transfers, reconciliations and payments (issue #5)

`transfers` and `reconciliations` are read through the same connection and consistent snapshot as every other
table, as **source-only, non-authoritative evidence**: no money row, no posting, no balance and no destination
journal reference is produced (`authoritative: false`, `destination_reference: unresolved`).

- A transfer is `verified` only when an explicit `transfers` row names two distinct, live legs of the same company
  (`expense`/`expense-transfer` out, `income`/`income-transfer` in), on two different existing accounts, with exact
  amounts and a currency equal to each account's, no document, parent or split, and each leg used by exactly one
  transfer row. With one currency the amounts must be equal; with two currencies no conversion is inferred.
  Amount alone never pairs rows.
- Verified legs are excluded from ordinary payment counts and account totals. Legs named by any transfer row that
  does not verify (shared, deleted, unresolved, cross-company, contradictory) are quarantined: they are reported
  as `quarantinedLegs`, never counted as ordinary payments, kept as raw text only, and make the account total
  `complete: false`.
- A reconciliation is `verified` only when its `transactions` text is a JSON list of positive ids (at most 32) or
  the selection object `income_<id>` / `expense_<id>` (a non-empty value other than `false` means selected; the
  value is never an identifier), and every member is a live transaction of the same account with a matching
  direction, with an ordered period, a reconciled flag for closed records, and no member claimed by another live
  reconciliation. Anything else is reported with a reason code and never guessed.
- A selection with more than 32 members cannot be represented by the neutral record (32 references): it stays
  `unverified` with `unresolved_dependency: neutral_reference_limit`, keeping only the member count and digest.
  Values over 4096 bytes are replaced by a length and SHA-256 marker and reported as omitted membership.
- Transfer leg references use the roles `expense_leg` and `income_leg`; a leg that does not resolve inside the
  company is omitted and marked `unresolved_reference`.
- The staged (OCC) capture applies the same analyzer within each company's read-only snapshot. Explicit
  reconciliation claims can conflict across accounts; unreadable membership affects only the reconciliation's
  own account. With PDO SQLite, staged capture indexes claims once per company in a temporary database.
  Without that driver, it streams the same claims for each conversion page, retaining only evidence relevant to
  that page. A transaction named by any `transfers` row is quarantined from ordinary payments exactly as in the
  direct path. A reconciliation with more than 32 members is never verified and reports
  `member_proof_over_limit` for members it did not look up. Staged capture never authorizes an apply.

## Schema qualification

Observed schema (names and types only): `docs` below is summarized from the sanitized column metadata of MySQL
9.5.0 (`akaunting-direct-mysql-schema-v1`). Before any row is read the app requires, for every extracted table
and `companies`, each selected column with an accepted type (for example ids `int [unsigned]`, flags
`tinyint(1)`, timestamps `timestamp`/`datetime`, money `double(15,4)`, `double(15,8)`, `double`), an `id`
primary key and the InnoDB engine. Any difference rejects the whole extraction with
`database_schema_mismatch` and the list of `table.column:reason` names.

## Monetary precision

Akaunting stores amounts as binary `DOUBLE`, so decimal intent is **not proven by the schema**. The app keeps
the server's textual rendering of every amount under `fields.observed`, and emits a money row (scale 4, minor
units) only when the text is a plain decimal with at most 4 fractional and 15 significant digits **and** a
three-letter currency exists in the row or its parent document. Otherwise no money row is emitted, the value is
listed under `fields.absent` (`ambiguous_amount` or `currency_unavailable`) and counted in
`report.ambiguityCount`. Item prices have no currency in the row and are therefore preserved as text only.
Non-money numbers (quantity, rates) are preserved as text. Timestamps use a UTC session; `datetime` columns
(issue/due/paid dates) are preserved as raw text because their zone is not recorded.

## Limits and honesty

Inventory source size reads the selected companies in pages of at most 100 rows within one consistent
read-only transaction, keeping only counters. It has no whole-source row or byte cap and returns counts by
company/table, total selected records, transferred value bytes and cutoff, without record values or apply
authorization. It reports `exceeds_input_limits` when the source is definitely too large for a single
legacy bundle, otherwise `requires_preview` (the encoded bundle can be larger than the input values).
A failed/interrupted scan returns no completed inventory. Connection and request timeouts still apply.

Over-long (>4096 bytes) or non-UTF-8 text is omitted with its length and SHA-256, never truncated. Dangling or
cross-company references are not linked (`unresolved_reference`). The existing single-envelope collector and
core v1 import transport still reject oversized bundles instead of truncating. The core validator caps each
bundle at 10,000 records, 256 chunks and 16 MiB, and the import API caps the JSON envelope at 8 MiB.
The new streaming reader does not remove those transport limits. Do not label pages as complete collections:
full large-source import requires staged conversion and cross-page reference verification in core. Inventory
is not financial equivalence, and `requires_preview` is not a guarantee that the envelope fits.
`complete` means complete relative to the declared resources above; the bundle is never attested and never
authorizes an apply.

## Tests

- PHPUnit (offline, no Nextcloud, no MySQL): `tests/php/Unit/Import/Database/*`,
  `tests/php/Unit/Import/Interchange/AkauntingDatabaseBundleConverterTest.php`.
- Installed lab, synthetic MySQL fixture service and synthetic actors: `php tests/import/mysql-integration.php`
  (see the header of that file for the required environment) and `php tests/integration.php enabled|disabled`.

## Known gaps

- The LibreFinance settings section ID (`librefinance`) and the way core's import UI accepts a bundle file are
  not visible in the pinned public handoff and are unverified here.
- Native application of auxiliary tax assignments, transfers, reconciliation records and currency definitions is
  not established by source capture. Attachment bytes and associations require a separate verified capture.
  Taxes, document totals, transfers and reconciliations are extracted only as source-only evidence (see above),
  never as postings.
- The `income_<id>` / `expense_<id>` reconciliation selection grammar and the plain-leg transfer shape come from
  an independent read-only observation of Akaunting 3.3.3 and are otherwise unverified.
- Only a MySQL 8 server with InnoDB is qualified.

## Large database: staged OCC workflow

With the core staged-migration contract v1 installed, the same saved direct
database connection can be used without building or uploading an envelope.
Run OCC as the Nextcloud server's operating-system user. Choose an enabled
Nextcloud administrator who has the destination workspace's import capabilities.
To review the configuration without running preview, sign in as a Nextcloud administrator and send
`GET /index.php/apps/librefinance_akaunting/connection` (relative to the Nextcloud installation, using
the authenticated session and its `requesttoken` header). Check the endpoint, instance ID and selected company
in the returned `connection` object, then use its `connection.revision` value for `--revision`.
This endpoint reads the saved settings without scanning the source or returning the password.
The command reads the endpoint and credential from one stored revision and never accepts a password
on the command line.

Example (synthetic identifiers; replace them with the authorized values):

    php occ librefinance:akaunting:stage capture admin 123 --company=1 --revision=REVIEWED_REVISION
    php occ librefinance:akaunting:stage status admin 123 --capture=CAPTURE_ID
    php occ librefinance:akaunting:stage verify admin 123 --capture=CAPTURE_ID

Repeat verify while state is verifying. A source interruption requires a new
capture; verification and subsequent application resume over the same sealed
capture. Inspect the binding evidence, then deliberately confirm its exact
digest:

    php occ librefinance:akaunting:stage evidence admin 123 --capture=CAPTURE_ID
    php occ librefinance:akaunting:stage bind admin 123 --capture=CAPTURE_ID --evidence=DIGEST --confirmed
    php occ librefinance:akaunting:stage retain admin 123 --capture=CAPTURE_ID --chain=VERIFIED_CHAIN_SHA256 --confirmed

Retention promotes the same verified capture in place. It is required before
native application and includes every captured active, archived and deleted
record, not just qualified mappings. Obtain the chain digest from status.
No deleted record becomes an active payable, receivable or cash operation.

Review resources in dependency order (accounts, contacts, categories, items,
tax_rules when captured, bills, invoices). Each successful review yields
mappingHash, mapped/withheld counts, diagnostics, and nextAfter. A mapped
page must be planned and explicitly confirmed with its exact native plan
hash. For example:

    php occ librefinance:akaunting:stage review admin 123 --capture=CAPTURE_ID --resource=contacts --after=0
    php occ librefinance:akaunting:stage plan admin 123 --capture=CAPTURE_ID --resource=contacts --after=0 --mapping=MAPPING_HASH
    php occ librefinance:akaunting:stage apply admin 123 --capture=CAPTURE_ID --resource=contacts --after=0 --mapping=MAPPING_HASH --plan=PLAN_HASH --confirmed

Follow nextAfter until null; do not apply pages with no mapping. The native
origin evidence protects exact replay. If a plan is blocked, resolve the
specific evidence conflict; do not silently skip it for a cutover claim.
Use status to recover the capture receipt; keep private plan and review
output on the authorized server. Only incomplete or unretained captures can
be removed with discard --confirmed. Retained captures reject ordinary
stage cleanup. The core audit command lists and reads retained evidence even
after the source connector is disabled:

    php occ librefinance:migration:history list auditor 123
    php occ librefinance:migration:history read auditor 123 --capture=CAPTURE_ID --resource=bills

Use the returned nextAfter for continuation. Workspace audit.read access is
required; outputs contain private historical data and must stay in an
authorized location.

This workflow covers the qualified native catalog/commercial mappings.
Historical movements, reconciliation, unsupported tax layouts, attachments
and other uncovered source collections remain explicit gaps, not an
attestation of financial equivalence. It does not activate bank/fiscal
integrations or make payments.

### Signed lines and recorded withholding

A historical negative whole-quantity line is qualified only if its positive unit
price, recorded signed total and explicit zero tax/discount agree exactly.
The signed line participates in the complete document subtotal; it is never
converted to a positive line, a payment or a new credit note.

Historical withholding is qualified only when every live line component joins
the same company and document, the source tax type and exact recorded amount
are supported, the line summary matches its components, and the independent
source subtotal minus retention equals the document's exact net total. Source
rates are retained as evidence; the current catalog rate is never substituted.
Other tax combinations, ambiguous tax/discount amounts and incomplete
component identities remain explicitly withheld.
