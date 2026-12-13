<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Tests\Unit\Import\Database;

use InvalidArgumentException;
use OCA\LibreFinanceAkaunting\Service\DatabaseConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseConnectionTest extends TestCase {
    /** @return array<string,mixed> */
    private static function input(array $override = []): array {
        return $override + ['host' => 'source.invalid', 'port' => '3306', 'database' => 'synthetic_db',
            'username' => 'reader', 'prefix' => 'ak_', 'companies' => ['2', 1, '2'], 'instanceId' => 'synthetic-alpha'];
    }

    public function testValidInputIsNormalized(): void {
        $c = DatabaseConnection::validate(self::input());
        $this->assertSame(3306, $c['port']);
        $this->assertSame([1, 2], $c['companies']);
        $this->assertSame('mysql:host=source.invalid;port=3306;dbname=synthetic_db;charset=utf8mb4', DatabaseConnection::dsn($c));
    }

    public function testCompanyRangeMatchesTheUnsignedIdsTheListingCanShow(): void {
        // companies.id is INT UNSIGNED: an ID above the signed 32-bit limit is listed, so it must be savable.
        $c = DatabaseConnection::validate(self::input(['companies' => ['2147483648', '4294967295']]));
        $this->assertSame([2147483648, 4294967295], $c['companies']);
        $this->expectExceptionMessage('invalid_companies');
        DatabaseConnection::validate(self::input(['companies' => ['4294967296']]));
    }

    #[DataProvider('invalid')]
    public function testInvalidFieldsAreRejectedWithStableCode(string $field, mixed $value, string $code): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($code);
        DatabaseConnection::validate(self::input([$field => $value]));
    }

    /** @return iterable<string,array{string,mixed,string}> */
    public static function invalid(): iterable {
        yield 'dsn injection in host' => ['host', 'a;dbname=other', 'invalid_host'];
        yield 'socket host' => ['host', 'localhost', 'invalid_host'];
        yield 'path host' => ['host', '/var/run/mysqld.sock', 'invalid_host'];
        yield 'url host' => ['host', 'mysql://user@host', 'invalid_host'];
        yield 'port zero' => ['port', 0, 'invalid_port'];
        yield 'port range' => ['port', '70000', 'invalid_port'];
        yield 'database with sql' => ['database', 'db`; DROP', 'invalid_database'];
        yield 'username with space' => ['username', 'a b', 'invalid_username'];
        yield 'prefix with dot' => ['prefix', 'a.b', 'invalid_prefix'];
        yield 'instance with colon' => ['instanceId', 'a:b', 'invalid_instance_id'];
        yield 'no companies' => ['companies', [], 'invalid_companies'];
        yield 'company zero' => ['companies', [0], 'invalid_companies'];
        yield 'company non numeric' => ['companies', ['1 OR 1=1'], 'invalid_companies'];
    }

    public function testNetworkEndpointRequiresVerifiedTlsAndLoopbackIsTheOnlyTunnelEnd(): void {
        $ca = tempnam(sys_get_temp_dir(), 'lfa-ca');
        try {
            $caOption = defined('Pdo\\Mysql::ATTR_SSL_CA') ? constant('Pdo\\Mysql::ATTR_SSL_CA') : constant('PDO::MYSQL_ATTR_SSL_CA');
            $verifyOption = defined('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') ? constant('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') : constant('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT');
            $this->assertSame([$caOption => $ca, $verifyOption => true],
                DatabaseConnection::transportOptions(['host' => 'source.invalid'], $ca));
            foreach ([null, '', $ca . '.missing'] as $bad) {
                try {
                    DatabaseConnection::transportOptions(['host' => 'source.invalid'], $bad);
                    $this->fail('plaintext network endpoint accepted');
                } catch (\DomainException $e) {
                    $this->assertSame('source_tls_unavailable', $e->getMessage());
                }
            }
            $this->assertSame([], DatabaseConnection::transportOptions(['host' => '127.0.0.1'], null));
            $this->assertFalse(DatabaseConnection::isLoopback('127.0.0.1.example.invalid'));
            $this->assertFalse(DatabaseConnection::isLoopback('10.0.0.1'));
        } finally {
            @unlink((string)$ca);
        }
    }

    public function testPasswordRulesAndRedaction(): void {
        $this->assertTrue(DatabaseConnection::validPassword('synthetic-secret'));
        $this->assertFalse(DatabaseConnection::validPassword(''));
        $this->assertFalse(DatabaseConnection::validPassword("a\0b"));
        $this->assertFalse(DatabaseConnection::validPassword(str_repeat('x', 257)));
        $text = DatabaseConnection::redact('failed with synthetic-secret here', 'synthetic-secret');
        $this->assertStringNotContainsString('synthetic-secret', $text);
        $this->assertSame('unchanged', DatabaseConnection::redact('unchanged', ''));
    }

    public function testEvidenceIsOptionalNormalizedAndNeverDefaulted(): void {
        $this->assertArrayNotHasKey('evidence', DatabaseConnection::validate(self::input()));
        $c = DatabaseConnection::validate(self::input(['evidence' => [
            ['company' => '2', 'country' => 'BR', 'currency' => 'BRL', 'precision' => '2', 'region' => 'SP'],
            ['company' => 1, 'country' => 'PT', 'currency' => 'EUR', 'precision' => 2],
        ]]));
        $this->assertSame([
            ['company' => 1, 'country' => 'PT', 'region' => '', 'currency' => 'EUR', 'precision' => 2],
            ['company' => 2, 'country' => 'BR', 'region' => 'SP', 'currency' => 'BRL', 'precision' => 2],
        ], $c['evidence']);
    }

    public function testCatalogCurrencyIsAnIndependentOptionalDeclaration(): void {
        $c = DatabaseConnection::validate(self::input(['evidence' => [[
            'company' => 1, 'country' => 'BR', 'currency' => 'BRL', 'precision' => 2,
            'catalogCurrency' => 'EUR', 'catalogPrecision' => '2',
        ]]]));
        $this->assertSame('EUR', $c['evidence'][0]['catalogCurrency']);
        $this->assertSame(2, $c['evidence'][0]['catalogPrecision']);
        $this->assertSame('BRL', $c['evidence'][0]['currency']);
    }

    #[DataProvider('invalidEvidence')]
    public function testInvalidEvidenceIsRejectedWithStableCode(array $evidence): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_evidence');
        DatabaseConnection::validate(self::input(['evidence' => $evidence]));
    }

    /** @return iterable<string,array{array<int,mixed>}> */
    public static function invalidEvidence(): iterable {
        $ok = ['company' => 1, 'country' => 'BR', 'currency' => 'BRL', 'precision' => 2];
        yield 'company outside the authorized scope' => [[['company' => 3] + $ok]];
        yield 'duplicate company' => [[$ok, $ok]];
        yield 'lowercase country' => [[['country' => 'br'] + $ok]];
        yield 'three letter country' => [[['country' => 'BRA'] + $ok]];
        yield 'bad currency' => [[['currency' => 'brl'] + $ok]];
        yield 'precision above storage scale' => [[['precision' => 5] + $ok]];
        yield 'negative precision' => [[['precision' => -1] + $ok]];
        yield 'unknown key' => [[$ok + ['sql' => 'x']]];
        yield 'catalog currency without precision' => [[$ok + ['catalogCurrency' => 'BRL']]];
        yield 'catalog precision without currency' => [[$ok + ['catalogPrecision' => 2]]];
        yield 'catalog invalid precision' => [[$ok + ['catalogCurrency' => 'BRL', 'catalogPrecision' => 5]]];
        yield 'not a list' => [['a' => $ok]];
        yield 'bad region' => [[['region' => 'sp;'] + $ok]];
    }
}
