<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Akaunting SQLite snapshot extraction (issue #8)

A complementary, **offline** source export for historical commercial documents (invoices and bills) whose REST representation omits fields or cannot establish exact monetary evidence. It is a distinct format, `akaunting-sqlite-snapshot-v1`. The REST profile `akaunting-3.3.2-public-rest-json`, its provider, converter and routes are unchanged; nothing here is consumed by them. A later, separate neutral converter may read this format.

## Qualified schema (SQLite only)

Exactly one layout is qualified: the document tables of Akaunting **3.3.2** (revision `99c9c22799ae637c1ded44139301b23494fd99ab`) as produced by the pinned migrations (`core_v2`, `core_v307`, `core_v3015`, `core_v3017`, `core_v3112`, `core_v3115`, `core_v3122`, `core_v324`) in an isolated in-memory SQLite 3.46.1 database. Observed physical types (`PRAGMA table_info`) are encoded in `lib/Import/Snapshot/SnapshotSchema.php`: ids and references `INTEGER`; text `varchar`/`TEXT`; timestamps `datetime`; every money, quantity, rate and discount column `float` (SQLite REAL affinity).

This is schema evidence only. It does **not** establish the schema deployed at LibreCode, and nothing was queried from any real installation. MariaDB/MySQL/PostgreSQL are unsupported: each needs its own disposable-snapshot qualification (physical types, storage semantics, read-only opening) before use. The database does not record the Akaunting version, so `--source-version=3.3.2` is an operator declaration that is only cross-checked by the physical layout.

Every required column must be an ordinary physical column: a required column that is a VIRTUAL or STORED generated column (`PRAGMA table_xinfo` `hidden` ≠ 0) is rejected, because its value is computed rather than stored evidence. Any missing table or column, or a different declared type, NOT NULL or primary-key flag, rejects the snapshot (`unsupported_schema`). Extra columns, including VIRTUAL and STORED generated columns (discovered with `PRAGMA table_xinfo`, SQLite 3.26+), are tolerated, listed by name in the output, and never read, except that an extra column that is part of the primary key (a composite key such as `(id, extra)`, which makes `id` non-unique) is rejected as `unsupported_schema`.

## Prerequisites

PHP 8.3–8.5 with the `sqlite3` extension (no `mbstring` needed; UTF-8 checks use PCRE); a UTF-8 encoded database (other `PRAGMA encoding` values are rejected); TEXT and BLOB cells are read as raw bytes (hex round trip), so embedded NULs and invalid UTF-8 are preserved or reported, never truncated; rows with zero or negative primary keys are traversed like any other; a closed, consistent, local copy of the database (no `-wal`, `-shm` or `-journal` sibling, rollback-journal header, passing `PRAGMA quick_check`). The file is opened with `SQLITE3_OPEN_READONLY` (engine-enforced) plus `PRAGMA query_only`; its SHA-256 and size/mtime are re-checked afterwards, and a change aborts the run. Symlinks, URIs, `:memory:` and non-files are refused. Never point it at a live database.

## Usage

```
php tools/extract-snapshot.php --snapshot=FILE --companies=1,2 \
    --cutoff=2026-01-01T00:00:00Z --source-version=3.3.2 [--max-rows=100000]
```

One JSON document goes to stdout; nothing is written anywhere else. No network, credentials, Nextcloud or core access. Exit codes: `0` ok, `2` parameter error, `3` snapshot rejected (errors as JSON on stderr).

- `--companies`: required, nonempty allowlist (1–64 positive ids; deduplicated and sorted). Each id must be a canonical decimal (no sign, leading zero, whitespace or suffix; at most 18 digits) that survives a native-integer round trip, so on a 32-bit PHP anything above 2147483647 is rejected rather than saturated into another company. Rejection happens before the snapshot is opened. Every query is bound to one allowlisted `company_id`; other tenants are never selected. A company with no rows reports zero counts, which is not proof that the company exists.
- `--cutoff`: required, exactly `YYYY-MM-DDTHH:MM:SS` followed by `Z` or `+HH:MM`/`-HH:MM`, normalised to UTC. Fractional seconds are not accepted, and calendar- or clock-invalid values (such as `2026-02-30`) are rejected with exit 2 rather than rolled over.
- Output is written completely or the run exits 3 (`output_failed`); a failed or zero-progress stdout write never exits 0.
- Traversal: tables in fixed order, per company, keyset pages ordered by primary key; total rows read are bounded by `--max-rows` (exceeding it fails, output is never truncated). Table and column names are fixed constants; no caller SQL.

## Output

`format`, `sourceVersion`, `cutoff`, `semantics`, `companyAllowlist`, `source` (SHA-256, size, SQLite version, observed physical schema, extra columns), `limits`, `data.companies.<id>.{documents,lines,itemTaxes,totals}` and `manifest` (per company and collection: counts read/emitted/excluded/deleted, anomaly counts, numeric storage classes, first/last id, `idsSha256`, `rowsSha256`; plus `contentSha256` over all data). There is no generation timestamp, so repeated runs over the same file are byte-identical.

Extracted columns are an allowlist: document identity, number, type, status, `issued_at`/`due_at`, `amount`, currency code and rate, category/contact/parent ids, discount type and rate, timestamps; line quantity, price, tax, discount, total, item/category ids, name; item-tax tax id, name, amount, rate; totals code, name, amount, sort order. Contact name/email/phone/address/tax number, notes, footer, titles, descriptions, SKUs, `created_by`/`created_from` and all other tables are never read.

## Evidence rules

- **Money and numbers**: every numeric cell is an object with `class` (`real`, `integer`, `text`, `blob`, `null`), the original `repr`, for reals the exact IEEE-754 bytes (`ieee754`) and `decimalPlaces`, and `status: unverified` (always, including NULL cells, which have `class: null`, `repr: null` and reason `null_in_numeric_column`). `repr` is the shortest text that round-trips the stored double; it does **not** prove the original decimal scale. Non-numeric text in a float column and NULLs are reported as such, never converted. Currency conversion, rounding, totals recomputation and defaults are never done. Tax `rate` may have been backfilled from current rates by migration.
- **Cutoff**: filters on `created_at` only. A row with NULL or unparseable `created_at` is kept and flagged. `updated_at`/`deleted_at` after the cutoff are flagged; values are the snapshot's state, not a reconstruction at the cutoff. Datetimes have no zone and UTC is an unverified assumption.
- **Deleted/archived**: rows with `deleted_at` are emitted with it. Other document types are counted as `excludedUnsupportedType` and skipped.
- **Relationships**: ids are preserved. Each row carries sorted `anomalies`, e.g. `document_not_extracted`, `document_company_mismatch`, `document_type_mismatch`, `parent_deleted_child_active`, `line_not_extracted`, `line_document_mismatch`, `parent_not_extracted`, `parent_company_mismatch`, `parent_self_reference`, `created_at_missing`, `*_after_cutoff`, `non_integer_<column>`. A reference to a document outside the extracted set is reported without reading that document.

## Verification

`tests/import/fixtures/akaunting-snapshot-v1.php` builds a synthetic multi-company SQLite snapshot (own hand-written DDL, invented data) with invoices, bills, discounts, fractional quantities, tax components, deleted and late rows, cross-company/foreign references, text money and an empty company. `tests/php/Unit/Import/Snapshot/AkauntingSnapshotExtractorTest.php` and the snapshot section of `tests/integration.php` compare output with hand-listed counts, ids, relationships and values, and check repeatable hashes, unchanged source, no created files, tenant isolation, absence of sensitive markers, schema rejection and CLI parity. No live data is used.

## Limits

Single SQLite 3.3.2 layout; no other engine or version; no neutral conversion; no proof of original decimal values; no historical reconstruction at the cutoff.
