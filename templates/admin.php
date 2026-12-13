<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** @var array{connection:?array<string,mixed>} $_ */
$c = $_['connection'] ?? null;
$v = static fn(string $key, string $default = ''): string => $c !== null ? (string)($c[$key] ?? $default) : $default;
$companies = $c !== null ? implode(',', array_map('strval', $c['companies'] ?? [])) : '';
$evidence = $c !== null ? implode("\n", array_map(static function (array $e): string {
    $parts = [(string)$e['company'], (string)$e['country'], (string)$e['currency'], (string)$e['precision']];
    if (isset($e['catalogCurrency'], $e['catalogPrecision'])) {
        array_push($parts, (string)($e['region'] ?? ''), (string)$e['catalogCurrency'], (string)$e['catalogPrecision']);
    } elseif (($e['region'] ?? '') !== '') {
        $parts[] = (string)$e['region'];
    }
    return implode(':', $parts);
}, (array)($c['evidence'] ?? []))) : '';
?>
<div id="librefinance-akaunting-db" class="section">
    <h2>Akaunting direct MySQL import</h2>
    <p>
        Read-only extraction from a dedicated <strong>SELECT-only</strong> MySQL account. The result is a neutral
        bundle you supply to the existing LibreFinance import review; nothing is written to the source or to
        LibreFinance by this panel. Network hosts require verified TLS (system CA setting); a 127.x.x.x host is only the end of a tunnel you
        configure and protect outside Nextcloud. The password is stored
        as a sensitive value and is never shown again.
    </p>
    <?php /* method=post and a disabled submit button: without the script nothing can submit, and a native
             submission could never put the password in a URL. Network endpoints need verified TLS; a
             127.x.x.x host is only the local end of an externally configured tunnel. */ ?>
    <form id="lfa-form" method="post" action="#" autocomplete="off">
        <p><label>Host (no <code>localhost</code>) <input name="host" type="text" value="<?php p($v('host')); ?>" required></label></p>
        <p><label>Port <input name="port" type="number" min="1" max="65535" value="<?php p($v('port', '3306')); ?>" required></label></p>
        <p><label>Database <input name="database" type="text" value="<?php p($v('database')); ?>" required></label></p>
        <p><label>Username <input name="username" type="text" value="<?php p($v('username')); ?>" required></label></p>
        <p><label>Password <input name="password" type="password" value="" autocomplete="new-password"
            placeholder="<?php p($c !== null && !empty($c['hasPassword']) ? 'stored; leave empty to keep' : ''); ?>"></label></p>
        <p><label>Table prefix (optional) <input name="prefix" type="text" value="<?php p($v('prefix')); ?>"></label></p>
        <p><label>Source instance ID (stable, not secret) <input name="instanceId" type="text" value="<?php p($v('instanceId')); ?>" required></label></p>
        <p><label>Authorized company IDs (comma separated) <input name="companies" type="text" value="<?php p($companies); ?>" required></label></p>
        <p><label>Financial evidence, one line per company: <code>company:COUNTRY:CURRENCY:precision[:REGION[:CATALOG_CURRENCY:catalogPrecision]]</code>
            (e.g. <code>1:BR:BRL:2::BRL:2</code>). Declare catalog currency only after verifying the source price currency.
            The document currency and precision also qualify matching account currencies; no missing fact is defaulted.
            <textarea name="evidence" rows="3" cols="40"><?php p($evidence); ?></textarea></label></p>
        <p>
            <button type="submit" class="primary" data-lfa-submit disabled>Save</button>
            <button type="button" data-lfa="test">Test connection</button>
            <button type="button" data-lfa="companies">List companies</button>
            <button type="button" data-lfa="inventory">Inventory source size</button>
            <button type="button" data-lfa="preview">Preview</button>
            <button type="button" data-lfa="export">Download neutral bundle</button>
            <button type="button" data-lfa="remove-password">Remove credential</button>
            <button type="button" data-lfa="remove-all">Remove connection</button>
        </p>
    </form>
    <pre id="lfa-output" aria-live="polite"></pre>
</div>
