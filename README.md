<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Akaunting Importer

Optional Akaunting historical data importer for LibreFinance.

**Not for production activation.** The read-only `akaunting` provider (profile `akaunting-3.3.2-public-rest-json`) is registered through `RegisterImportSourcesEvent`; it does no network access, takes no credentials and has no destination write authority.

## Direct MySQL source (issue #8)

An administrator-only settings panel can read supported Akaunting records from a MySQL database through a dedicated SELECT-only account and produce the existing neutral bundle for core's import review. The registered REST provider is unchanged and partial. See [docs/DATABASE-IMPORT.md](docs/DATABASE-IMPORT.md) for prerequisites, privileges, monetary-precision evidence and limits. Lab test: `php tests/import/mysql-integration.php`.

## Provenance

`AkauntingRestExportSource` and `AkauntingRestBundleConverter` are extracted (AGPL-3.0-or-later, LibreCode Coop and contributors) from LibreFinance core `LibreCodeCoop/librefinance` (code origin revision recorded as `0efde43292d6efd0c98a3fcc415ea947962715c6`; not re-verified against the pinned core below), changing only namespace, descriptor (`appId` is `librefinance_akaunting`) and owner. Source ID `akaunting`, profile and origin identities are unchanged. Unit tests and the synthetic fixture were mirrored from core.

Compatibility target: public contracts (`ImportSourceInterface`, `RegisterImportSourcesEvent`, `ImportSourceRegistry`, `DiscoverySource`, `DiscoveryPage`, `SourceSystem`) and the legacy adapter as pinned at core `5a501c0187ce9f2e0d7366d105cdc1cecb3989e1`. The profile's page and identity contracts are documented in `docs/SOURCE-DISCOVERY.md` of that core revision, not in this app.

## Switchover prerequisite

While the legacy core adapter is installed, both claim `akaunting`, so core marks every claimant `duplicate` and refuses it (fail closed). Do not activate this app in production, and do not remove the legacy adapter, until equivalence and replay tests pass on an installed instance. Removal of the legacy adapter is a separate core change.

### Intentional differences from the legacy adapter

A passing equivalence check does not mean every bundle the legacy adapter opened will still open:

- **Repeated JSON member names** (including a name repeated in its Unicode-escaped spelling, compared after unescaping) are rejected by `AkauntingRestExportSource::fromJson`. The legacy adapter keeps only the last value, so a page repeating `data` with a final `[]` and no reported total was accepted as an empty page; core reports such a rejection as `invalid_import_bundle`. The installed check lists a repeated-member bundle as an expected difference (legacy accepts, extension rejects), so a passing equivalence check does not imply that ambiguous bundles previously accepted by core will still open.
- **Decoded preserved containers** passed to `AkauntingRestBundleConverter::convert()` are limited to 64 entries or members before copying, matching the text scan used by `convertJson()`.

For the REST profile, fiscal facts beyond the observed profile (tax, transfer and reconciliation layouts with rows) remain unverified and are never reported as empty. The direct database importer reads transfers and reconciliations as source-only, non-authoritative evidence (see `docs/DATABASE-IMPORT.md`).

## Sales invoices (issue #4)

Qualified against Akaunting tag `3.3.2` (revision `99c9c22799ae637c1ded44139301b23494fd99ab`: `Api/Document/Documents`, `Resources/Document/Document`, `Resources/Document/DocumentItem`, `Models/Document/Document`, `Models/Document/DocumentItem`) plus a schema-only (names and types, no values) read-only observation of two nonempty invoices. The live deployed version is **not** established by that observation.

Supported (profile `akaunting-3.3.2-public-rest-json`, unchanged): invoice rows with `type` = `invoice`, `id`, `company_id`, `contact_id`, `category_id`, `amount` (money), `currency_code`, `currency_rate`, `status`, `issued_at`, `due_at`, `document_number`, and nested `items.data` lines (`id`, `company_id`, `document_id`, `item_id`, `price`, `total`, `name`). Lines are exposed as the derived `invoice_lines` resource with stable identities `<instance>:<company>:invoice_lines:<id>`; an invoice collection is exactly as complete as its page chain (null cursor to explicit null `next`, matching `total`).

Preserved as unmapped evidence, never interpreted: `status`, `item_taxes.data`, `totals.data` (taxes, discounts, subtotals), embedded `transactions.data` (payment-status evidence), and every unknown field. Not in the observed resources and therefore absent, not zero: line `quantity`, `discount_rate`. Invoice-linked income transactions (`document_id` on an `income` row) remain `unsupported`: settlement semantics are unproven and no settlement is invented. No destination write is created.

Money must be an exact decimal string or integer, with caller-supplied currency and scale evidence (`money.<instance>.invoices` / `invoice_lines`); JSON floats are rejected because upstream casts `amount`, `price` and `total` to double, so decimals are not proven exact once parsed. Other invoice layouts (any `type` other than `invoice`) stay `unsupported`; a missing invoice collection stays `unavailable`; an empty one keeps the legacy `empty` result.

**Unresolved:** an operational export still needs the original lossless JSON (decimal lexemes) and complete page evidence; the observation had none, and complete paginated retrieval is not demonstrated. Core acceptance of the neutral `invoices`/`invoice_lines` records by `BundleValidator` at the pinned core is verified only by the installed tests, not here.

## Installed check

From `custom_apps/librefinance_akaunting/tests`: `php integration.php enabled`, then, after the coordinator disables the app on a disposable instance, `php integration.php disabled`. It prints `ALL CHECKS PASSED: N` only if all pass and never changes enablement.

## Architecture

Discover and normalize authorized Akaunting exports. Preserve the existing source ID, format and durable origin identities. Core owns all destination permissions, mapping, validation and writes. Remove the legacy adapter only after the separately installed replacement passes equivalence and replay tests.

[LibreFinance core](https://github.com/LibreCodeCoop/librefinance) remains independently installable. Compatibility target: Nextcloud 35 and 36, PHP 8.3–8.5, following the core. Compatibility is validated against the installed core, not just the manifest. App ID: librefinance_akaunting.

Run composer lint and reuse lint. Installed Nextcloud integration tests against a pinned core are mandatory before enabling a provider. Licensed under AGPL-3.0-or-later.
