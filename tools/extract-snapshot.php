#!/usr/bin/env php
<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Offline, read-only extraction of an Akaunting 3.3.2 SQLite snapshot.
 *
 * php tools/extract-snapshot.php --snapshot=FILE --companies=1,2 --cutoff=2026-01-01T00:00:00Z
 *     --source-version=3.3.2 [--max-rows=100000]
 *
 * Writes one JSON document to stdout and nothing else anywhere. No network, no credentials,
 * no Nextcloud. Exit codes: 0 ok, 2 usage/parameter error, 3 snapshot rejected.
 */

use OCA\LibreFinanceAkaunting\Import\Snapshot\AkauntingSnapshotExtractor;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$dir = dirname(__DIR__) . '/lib/Import/Snapshot/';
foreach (['SnapshotSchema', 'SnapshotManifest', 'SnapshotReader', 'AkauntingSnapshotExtractor'] as $f) {
    require_once $dir . $f . '.php';
}

$fail = static function (int $code, string $kind, string $message): never {
    fwrite(STDERR, json_encode(['error' => $kind, 'message' => $message], JSON_UNESCAPED_SLASHES) . "\n");
    exit($code);
};

if (!extension_loaded('sqlite3')) {
    $fail(3, 'unsupported_environment', 'PHP sqlite3 extension required');
}
$opts = getopt('', ['snapshot:', 'companies:', 'cutoff:', 'source-version:', 'max-rows:']);
foreach (['snapshot', 'companies', 'cutoff', 'source-version'] as $required) {
    if (!isset($opts[$required]) || !is_string($opts[$required]) || $opts[$required] === '') {
        $fail(2, 'usage', "--$required is required (single value)");
    }
}
$max = $opts['max-rows'] ?? (string)AkauntingSnapshotExtractor::DEFAULT_MAX_ROWS;
if (!is_string($max) || preg_match('/^[1-9][0-9]{0,6}$/', $max) !== 1) {
    $fail(2, 'usage', '--max-rows must be a positive integer');
}

try {
    $doc = (new AkauntingSnapshotExtractor())->extract(
        $opts['snapshot'],
        explode(',', $opts['companies']),
        $opts['cutoff'],
        $opts['source-version'],
        (int)$max,
    );
} catch (InvalidArgumentException $e) {
    $fail(2, 'parameter_rejected', $e->getMessage());
} catch (Throwable $e) {
    $fail(3, 'snapshot_rejected', $e->getMessage());
}
$json = AkauntingSnapshotExtractor::toJson($doc);
$len = strlen($json);
for ($off = 0; $off < $len;) {
    $n = @fwrite(STDOUT, substr($json, $off));
    if ($n === false || $n === 0) {
        $fail(3, 'output_failed', 'stdout write failed or made no progress; the export is incomplete');
    }
    $off += $n;
}
if (!@fflush(STDOUT)) {
    $fail(3, 'output_failed', 'stdout flush failed; the export is incomplete');
}
