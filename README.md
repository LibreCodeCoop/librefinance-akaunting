<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Akaunting Importer

Optional Akaunting historical data importer for LibreFinance.

**Development bootstrap:** no provider registered, no import or synchronization, not for production.

## Architecture

Discover and normalize authorized Akaunting exports. Preserve the existing source ID, format and durable origin identities. Core owns all destination permissions, mapping, validation and writes. Remove the legacy adapter only after the separately installed replacement passes equivalence and replay tests.

[LibreFinance core](https://github.com/LibreCodeCoop/librefinance) remains independently installable. Initial target: Nextcloud 36, PHP 8.3–8.5, following the current core. App ID: librefinance_akaunting.

Run composer lint and reuse lint. Installed Nextcloud integration tests against a pinned core are mandatory before enabling a provider. Licensed under AGPL-3.0-or-later.
