<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Service;

use DomainException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\PublicAPI\StagedMigrationApi;
use OCA\LibreFinanceAkaunting\Import\Database\AkauntingDatabaseExtractor;
use OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter;

/**
 * Direct producer for the core capture store. The explicit source-company to
 * destination-space mapping is checked by core's workspace capability gate
 * before any record is read. A failed scan never produces a sealed capture.
 * No destination mappings, financial facts or external writes are made here.
 */
final class AkauntingStagedCaptureService {
    private const PAGE_BYTES = 1048576;
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;

    public function __construct(
        private StagedMigrationApi $staging,
        private AkauntingDatabaseBundleConverter $converter = new AkauntingDatabaseBundleConverter(),
    ) {}

    /** @param array<int,int> $destinations Explicit company ID => authorized destination workspace. */
    public function capture(AkauntingDatabaseExtractor $source, string $instanceId, array $destinations, array $evidence): array {
        if ($destinations === []) throw new DomainException('database_company_scope_invalid');
        foreach ($destinations as $company => $space) {
            if (!is_int($company) || $company < 1 || !is_int($space) || $space < 1) {
                throw new DomainException('database_company_scope_invalid');
            }
        }
        ksort($destinations, SORT_NUMERIC);
        foreach ($destinations as $space) {
            $this->staging->requireCaptureAccess($space);
        }
        $runs = [];
        try {
            $result = $this->converter->stream($source, array_keys($destinations), $instanceId, $evidence,
                function (string $cutoff, array $storage, array $unavailable, array $extensions = [])
                    use ($destinations, $instanceId, &$runs): void {
                    foreach ($destinations as $company => $space) {
                        $runs[$company] = $this->staging->start($space, 'akaunting', $instanceId,
                            $instanceId . ':' . $company, $cutoff, $this->converter->stagedResources($extensions),
                            $unavailable);
                    }
                },
                function (int $company, string $resource, array $records) use (&$runs, $destinations): void {
                    $space = $destinations[$company];
                    $part = [];
                    foreach ($records as $record) {
                        $candidate = [...$part, $record];
                        $bytes = $this->encodeChunk($runs[$company], $resource, $candidate);
                        if (strlen($bytes) > self::PAGE_BYTES && $part !== []) {
                            $runs[$company] = $this->append($space, $runs[$company], $resource, $part);
                            $part = [];
                            $bytes = $this->encodeChunk($runs[$company], $resource, [$record]);
                        }
                        if (strlen($bytes) > self::PAGE_BYTES) throw new DomainException('database_record_too_large');
                        $part[] = $record;
                    }
                    if ($part !== []) $runs[$company] = $this->append($space, $runs[$company], $resource, $part);
                });
            // Only after the entire read-only snapshot has finished may any
            // capture advance to cross-page verification.
            foreach ($runs as $company => $run) {
                // Raw source rows and derived rows are reconciled independently: raw converted counts must equal
                // the source receipt, and the staged total must equal raw plus derived. No conflation.
                $counts = $result['report']['companies'][$company];
                $derived = $result['report']['derived'][$company] ?? [];
                if (array_sum($counts) !== array_sum($result['source']['counts'][$company])
                    || $run['rowCount'] !== array_sum($counts) + array_sum($derived)) {
                    throw new DomainException('database_conversion_count_mismatch');
                }
            }
            foreach ($runs as $company => $run) {
                // Staged resource totals: raw per-resource counts unchanged, derived projections additional.
                $staged = $result['report']['companies'][$company] + ($result['report']['derived'][$company] ?? []);
                $runs[$company] = $this->staging->finishCapture($destinations[$company], $run['id'],
                    $run['nextPage'], $run['chainSha256'], $staged);
            }
            return ['captures' => $runs, 'report' => $result['report'], 'source' => $result['source'],
                'applyAuthorized' => false];
        } catch (\Throwable $e) {
            // A partially staged capture is fenced before its private rows
            // are discarded. Cleanup is bounded and may be resumed by owner.
            // Do not replace the causal error with a cleanup exception.
            foreach ($runs as $company => $run) {
                try {
                    $this->staging->discardNext($destinations[$company], $run['id']);
                } catch (\Throwable) {
                    // No capture is returned to the caller. Core state and
                    // owner-scoped cleanup remain available for recovery.
                }
            }
            throw $e;
        }
    }

    private function encodeChunk(array $run, string $resource, array $records): string {
        return json_encode(['format' => BundleValidator::CHUNK_FORMAT,
            'id' => 'page-' . $run['nextPage'], 'workspaceId' => $run['source']['workspaceId'],
            'resource' => $resource, 'records' => $records], self::FLAGS);
    }

    private function append(int $space, array $run, string $resource, array $records): array {
        $bytes = $this->encodeChunk($run, $resource, $records);
        $descriptor = ['id' => 'page-' . $run['nextPage'], 'workspaceId' => $run['source']['workspaceId'],
            'resource' => $resource, 'count' => count($records), 'bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes)];
        return $this->staging->append($space, $run['id'], $run['nextPage'], $descriptor, $bytes);
    }
}
