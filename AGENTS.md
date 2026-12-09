<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Contributor guidance

Discover and normalize authorized Akaunting exports. Preserve the existing source ID, format and durable origin identities. Core owns all destination permissions, mapping, validation and writes. Remove the legacy adapter only after the separately installed replacement passes equivalence and replay tests.

- Optional native Nextcloud app; public OCP and LibreFinance contracts only.
- No customer data, credentials or real financial operations in fixtures, logs or CI.
- Deny unauthorized, disabled or incompatible operations. Never write directly to core tables.
- Test installed Nextcloud with a pinned core and relevant SQLite, MariaDB and PostgreSQL paths.
- Signed incremental DCO commits; no automatic squash; follow approved issue scope and independent review.
- Record actual CI evidence in artifacts, not repeated checkpoint commits. Preserve SPDX and upstream license notices.
