<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Akaunting Importer

Optional Akaunting historical data importer for LibreFinance.

**Not for production activation.** The read-only `akaunting` provider (profile `akaunting-3.3.2-public-rest-json`) is registered through `RegisterImportSourcesEvent`; it does no network access, takes no credentials and has no destination write authority.

## Provenance

`AkauntingRestExportSource` and `AkauntingRestBundleConverter` are extracted (AGPL-3.0-or-later, LibreCode Coop and contributors) from LibreFinance core `LibreCodeCoop/librefinance` (code origin revision recorded as `0efde43292d6efd0c98a3fcc415ea947962715c6`; not re-verified against the pinned core below), changing only namespace, descriptor (`appId` is `librefinance_akaunting`) and owner. Source ID `akaunting`, profile and origin identities are unchanged. Unit tests and the synthetic fixture were mirrored from core.

Compatibility target: public contracts (`ImportSourceInterface`, `RegisterImportSourcesEvent`, `ImportSourceRegistry`, `DiscoverySource`, `DiscoveryPage`, `SourceSystem`) and the legacy adapter as pinned at core `5a501c0187ce9f2e0d7366d105cdc1cecb3989e1`. The profile's page and identity contracts are documented in `docs/SOURCE-DISCOVERY.md` of that core revision, not in this app.

## Switchover prerequisite

While the legacy core adapter is installed, both claim `akaunting`, so core marks every claimant `duplicate` and refuses it (fail closed). Do not activate this app in production, and do not remove the legacy adapter, until equivalence and replay tests pass on an installed instance. Removal of the legacy adapter is a separate core change.

### Intentional differences from the legacy adapter

A passing equivalence check does not mean every bundle the legacy adapter opened will still open:

- **Repeated JSON member names** (including a name repeated in its Unicode-escaped spelling, compared after unescaping) are rejected by `AkauntingRestExportSource::fromJson`. The legacy adapter keeps only the last value, so a page repeating `data` with a final `[]` and no reported total was accepted as an empty page; core reports such a rejection as `invalid_import_bundle`. The installed check lists a repeated-member bundle as an expected difference (legacy accepts, extension rejects), so a passing equivalence check does not imply that ambiguous bundles previously accepted by core will still open.
- **Decoded preserved containers** passed to `AkauntingRestBundleConverter::convert()` are limited to 64 entries or members before copying, matching the text scan used by `convertJson()`.

Fiscal facts beyond the observed profile (invoice, tax, transfer and reconciliation layouts with rows) remain unverified and are never reported as empty.

## Installed check

From `custom_apps/librefinance_akaunting/tests`: `php integration.php enabled`, then, after the coordinator disables the app on a disposable instance, `php integration.php disabled`. It prints `ALL CHECKS PASSED: N` only if all pass and never changes enablement.

## Architecture

Discover and normalize authorized Akaunting exports. Preserve the existing source ID, format and durable origin identities. Core owns all destination permissions, mapping, validation and writes. Remove the legacy adapter only after the separately installed replacement passes equivalence and replay tests.

[LibreFinance core](https://github.com/LibreCodeCoop/librefinance) remains independently installable. Initial target: Nextcloud 36, PHP 8.3–8.5, following the current core. App ID: librefinance_akaunting.

Run composer lint and reuse lint. Installed Nextcloud integration tests against a pinned core are mandatory before enabling a provider. Licensed under AGPL-3.0-or-later.
