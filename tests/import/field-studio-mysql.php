<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Optional Field Studio custom-field module against an actual MySQL source (synthetic fixture only): absent, it
 * changes nothing; present, its definitions and values are streamed as custom-field records next to unchanged
 * records; partly present, it is reported unavailable and never read. Called by mysql-integration.php after the
 * base fixture is loaded; the module tables are always dropped again.
 */

use OCA\LibreFinanceAkaunting\Import\Database\AkauntingDatabaseExtractor;
use OCA\LibreFinanceAkaunting\Import\Database\DatabaseSchema;
use OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter;

return static function (PDO $root, PDO $reader, string $prefix, array $fixture, callable $check): void {
    $fieldStudio = $fixture['fieldStudio']($prefix);
    $custom = ['custom_field_definitions', 'custom_field_values'];
    $streamOf = static function () use ($reader, $prefix): array {
        $records = [];
        $begun = null;
        $result = (new AkauntingDatabaseBundleConverter())->stream(new AkauntingDatabaseExtractor($reader, $prefix),
            [1], 'akaunting-test', [],
            static function (string $cutoff, array $storage, array $unavailable, array $extensions = [])
                use (&$begun): void {
                $begun = ['unavailable' => $unavailable, 'extensions' => $extensions];
            },
            static function (int $company, string $resource, array $page) use (&$records): void {
                foreach ($page as $record) {
                    $records[$resource][] = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                }
            });
        return [$records, $begun, $result];
    };
    foreach ($fieldStudio['drop'] as $sql) {
        $root->exec($sql);
    }
    [$without, $withoutBegun, $withoutResult] = $streamOf();
    $check('field studio absent: no extension, no custom-field record, receipt without extensions',
        $withoutBegun === ['unavailable' => DatabaseSchema::UNAVAILABLE, 'extensions' => []]
        && array_intersect_key($without, array_flip($custom)) === []
        && !array_key_exists('extensions', $withoutResult['source'])
        && !array_key_exists('fieldStudio', $withoutResult['report']));
    try {
        foreach ($fieldStudio['ddl'] as $sql) {
            $root->exec($sql);
        }
        foreach ($fieldStudio['seed'] as [$sql, $params]) {
            $root->prepare($sql)->execute($params);
        }
        [$with, $withBegun, $withResult] = $streamOf();
        $fields = static function (string $resource) use ($with): array {
            $out = [];
            foreach ($with[$resource] ?? [] as $json) {
                $record = json_decode($json, true);
                $out[$record['id']] = $record['fields'];
                unset($out[$record['id']]['evidence']);
            }
            return $out;
        };
        $definitions = $fields('custom_field_definitions');
        $values = $fields('custom_field_values');
        $check('field studio present: every other record is byte-identical to the stream without it',
            array_diff_key($with, array_flip($custom)) === $without
            && $withBegun['extensions'] === [DatabaseSchema::FIELD_STUDIO]
            && $withBegun['unavailable'] === DatabaseSchema::UNAVAILABLE);
        $check('field studio definitions: one per entity kind and key, closest core type, deleted skipped',
            array_keys($definitions) === [1, 2, 3, 4, 5, 6]
            && array_column($definitions, 'entity_kind') === ['invoice', 'bill', 'journal', 'invoice', 'bill', 'invoice']
            && array_column($definitions, 'field_type') === ['text', 'text', 'text', 'number', 'boolean', 'select']
            && $definitions[6]['options'] === ['Synthetic automatic', 'Synthetic include', 'Synthetic ignore']
            && array_unique(array_column($definitions, 'required')) === [false]);
        // The only transaction of the fixture is a transfer leg: its value is dropped, never sent.
        $check('field studio values: exact typed text for known records only, the rest dropped and counted',
            array_keys($values) === [1, 2, 3, 4, 5]
            && array_column($values, 'value') === ['2026-03', '30', 'Synthetic include', '2026-03', 'true']
            && array_column($values, 'entity_id') === ['2', '2', '2', '1', '1']
            && $withResult['report']['fieldStudio'] === ['definitions' => 6, 'values' => 5, 'dropped' => [
                'definition_deleted' => 1, 'value_entity_transfer' => 1, 'value_definition_withheld' => 1,
                'value_entity_unknown' => 1, 'value_invalid' => 1, 'value_empty' => 1]]
            && $withResult['source']['extensions'] === [DatabaseSchema::FIELD_STUDIO => [1 => [
                DatabaseSchema::FIELD_STUDIO_DEFINITIONS => 7, DatabaseSchema::FIELD_STUDIO_VALUES => 10]]]
            && $withResult['source']['counts'] === $withoutResult['source']['counts']
            && $withResult['report']['records'] === $withoutResult['report']['records']);
        [$again] = $streamOf();
        $check('field studio stream replays byte-identically', $again === $with);
        $root->exec('DROP TABLE `' . $prefix . DatabaseSchema::FIELD_STUDIO_VALUES . '`');
        [$partial, $partialBegun] = $streamOf();
        $check('field studio partly present: reported unavailable and never read',
            $partial === $without && $partialBegun['extensions'] === []
            && $partialBegun['unavailable'] === [...DatabaseSchema::UNAVAILABLE, DatabaseSchema::FIELD_STUDIO]);
    } finally {
        foreach ($fieldStudio['drop'] as $sql) {
            $root->exec($sql);
        }
    }
};
