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
**list companies** (identities only, no names or domains), preview, download bundle, **remove credential**,
remove connection. All routes are administrator-only and require the CSRF request token.

## What is read

Only explicit columns, always filtered by `company_id` (companies: by `id`), with keyset paging on the primary
key (500 rows per page), of: `accounts`, `categories`, `items`, `contacts`, `documents`, `document_items`,
`transactions`. Every value is read as text (`CAST(col AS CHAR)`).

Mapping to neutral resources: `accounts`, `categories`, `items`, `contacts`, `bills`/`bill_lines` (documents of
type `bill`), `invoices`/`invoice_lines` (type `invoice`), `other_documents`/`other_document_lines` (any other
document type, kind `source_only`), `settlements` (from `transactions`). Record IDs are the native IDs and the
workspace is `<instance>:<company>`, the same origin identities as the REST converter. No `fields.layout` is
claimed: all records are evidence for core's review and mapping, not pre-qualified for the normalized importer.

Not extracted, reported as unavailable (never as empty): `taxes`, `item_taxes`, `document_item_taxes`,
`document_totals`, `transfers`, `reconciliations`, `media` (attachments), `currencies`, `settings`.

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

Over-long (>4096 bytes) or non-UTF-8 text is omitted with its length and SHA-256, never truncated. Dangling or
cross-company references are not linked (`unresolved_reference`). The core limits (10,000 records, 256 chunks,
16 MiB) fail the run with `database_bundle_limit` instead of truncating; authorize fewer companies per bundle.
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
- Taxes, document totals, transfers, reconciliations and attachments are not extracted.
- Only a MySQL 8 server with InnoDB is qualified.
