<?php

namespace Tests\Feature\LegacyImportAssurance;

use App\Support\LegacyImport\ConnectionGuard;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\MySql84GrantProof;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GrantProfileAssuranceTest extends TestCase
{
    private const DATABASE = 'source_fixture_imports';

    private const PRINCIPAL = 'reader_fixture@%';

    private const ACCOUNT = '`reader_fixture`@`%`';

    /** @return array{string, string} */
    private static function proof(): array
    {
        // Build exact runtime bytes independently of the production parser's PHP literals.
        $schema = implode(chr(92).'_', explode('_', self::DATABASE));

        return ['GRANT USAGE ON *.* TO '.self::ACCOUNT, 'GRANT SELECT ON `'.$schema.'`.* TO '.self::ACCOUNT];
    }

    public function test_each_literal_schema_underscore_requires_one_runtime_backslash_and_recipient_stays_unescaped(): void
    {
        [$usage, $select] = self::proof();
        $this->assertSame(2, substr_count($select, chr(92)));
        $this->assertStringNotContainsString(chr(92), $usage);
        foreach ([[$usage, $select], [$select, $usage]] as $proof) {
            MySql84GrantProof::verify($proof, self::DATABASE, self::PRINCIPAL, true);
            $this->addToAssertionCount(1);
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function malformedProofs(): iterable
    {
        [$usage, $select] = self::proof();
        $slash = chr(92);
        yield 'zero schema escape bytes' => [[$usage, str_replace($slash.'_', '_', $select)]];
        yield 'two schema escape bytes' => [[$usage, str_replace($slash.'_', $slash.$slash.'_', $select)]];
        yield 'only first underscore escaped' => [[$usage, str_replace('fixture'.$slash.'_', 'fixture_', $select)]];
        yield 'recipient underscore escaped' => [[$usage, str_replace('reader_fixture', 'reader'.$slash.'_fixture', $select)]];
        yield 'different recipient host' => [[$usage, str_replace('@`%`', '@`localhost`', $select)]];
        yield 'newline trailing statement' => [[$usage, $select."\n"]];
        yield 'trailing semicolon' => [[$usage, $select.';']];
        yield 'trailing comment' => [[$usage, $select.' /* synthetic-private-marker */']];
        yield 'embedded NUL' => [[$usage, $select."\0"]];
        yield 'two grants in one result' => [[$usage, $select.'; '.$usage]];
        yield 'grant option' => [[$usage, $select.' WITH GRANT OPTION']];
        yield 'admin option' => [[$usage, $select.' WITH ADMIN OPTION']];
        yield 'missing usage' => [[$select]];
        yield 'duplicate usage' => [[$usage, $usage, $select]];
        yield 'duplicate schema privilege' => [[$usage, str_replace('GRANT SELECT ON', 'GRANT SELECT, SELECT ON', $select)]];
        yield 'duplicate schema proof' => [[$usage, $select, $select]];
        yield 'unknown privilege' => [[$usage, str_replace('GRANT SELECT ON', 'GRANT SELECT, EXECUTE ON', $select)]];
        yield 'all privileges' => [[$usage, str_replace('GRANT SELECT ON', 'GRANT ALL PRIVILEGES ON', $select)]];
        yield 'table scope' => [[$usage, str_replace('`.* TO', '`.`books` TO', $select)]];
        yield 'column scope' => [[$usage, str_replace('GRANT SELECT ON', 'GRANT SELECT (`title`) ON', $select)]];
        yield 'custom procedure execute' => [[$usage, $select, 'GRANT EXECUTE ON PROCEDURE `outside`.`probe` TO '.self::ACCOUNT]];
        yield 'sys function execute is not exempt' => [[$usage, $select, 'GRANT EXECUTE ON FUNCTION `sys`.`list_add` TO '.self::ACCOUNT]];
        yield 'custom routine alter' => [[$usage, $select, 'GRANT ALTER ROUTINE ON PROCEDURE `outside`.`probe` TO '.self::ACCOUNT]];
        yield 'mandatory role' => [[$usage, $select, 'GRANT `mandatory_fixture_role`@`%` TO '.self::ACCOUNT]];
        yield 'inactive role' => [[$usage, $select, 'GRANT `inactive_fixture_role`@`%` TO '.self::ACCOUNT]];
        yield 'proxy scope' => [[$usage, $select, "GRANT PROXY ON 'fixture'@'%' TO ".self::ACCOUNT]];
        yield 'account property suffix' => [[$usage.' IDENTIFIED BY synthetic-private-marker', $select]];
        yield 'partial revoke' => [[$usage, $select, 'REVOKE SELECT ON `outside`.* FROM '.self::ACCOUNT]];
    }

    #[DataProvider('malformedProofs')]
    public function test_grant_parser_rejects_exact_scope_and_shape_deviations_without_echoing_rows(array $proof): void
    {
        try {
            MySql84GrantProof::verify($proof, self::DATABASE, self::PRINCIPAL, true);
            $this->fail('Ambiguous/broader grant proof was accepted.');
        } catch (ImportFailure $failure) {
            $this->assertMatchesRegularExpression('/^Legacy import blocked: [a-z_]+$/D', $failure->getMessage());
            $this->assertStringNotContainsString('synthetic-private-marker', $failure->getMessage());
            $this->assertNull($failure->getPrevious());
        }
    }

    /** @return iterable<string, array{string, string, string, bool, bool, bool}> */
    public static function profiles(): iterable
    {
        yield 'reviewed MySQL mislabeled Maria driver' => ['8.4.13', 'MySQL Community Server - GPL', 'mariadb', true, true, false];
        yield 'reviewed Maria mislabeled MySQL driver' => ['11.4.14-MariaDB-ubu2404', 'Ubuntu 24.04', 'mysql', true, false, false];
        yield 'Maria custom visible routine unsupported' => ['11.4.14-MariaDB-ubu2404', 'Ubuntu 24.04', 'mysql', false, false, true];
        yield 'old MySQL' => ['8.0.40', 'MySQL Community Server - GPL', 'mysql', false, false, false];
        yield 'future MySQL' => ['9.1.0', 'MySQL Community Server - GPL', 'mysql', false, false, false];
        yield 'unreviewed 8.4 fork' => ['8.4.13', 'Unreviewed fork', 'mysql', false, false, false];
        yield 'commercial suffix unreviewed' => ['8.4.13-commercial', 'MySQL Community Server - GPL', 'mysql', false, false, false];
        yield 'comment trailing bytes' => ['8.4.13', "MySQL Community Server - GPL\n", 'mysql', false, false, false];
        yield 'Maria version with MySQL comment' => ['8.4.13-MariaDB', 'MySQL Community Server - GPL', 'mysql', false, false, false];
        yield 'compatibility-prefixed Maria' => ['5.5.5-11.4.14-MariaDB', 'MySQL Community Server - GPL', 'mysql', false, false, false];
    }

    #[DataProvider('profiles')]
    public function test_actual_server_profile_controls_safe_queries_not_driver_or_visible_system_routines(string $version, string $comment, string $driver, bool $accepted, bool $showGrants, bool $visibleRoutine): void
    {
        $queries = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('getDriverName')->willReturn($driver);
        $record = function (string $sql) use (&$queries): void {
            $queries[] = $sql;
            foreach (['SHOW CREATE', 'mysql.user', 'mysql.global_priv', 'mysql.procs_priv', 'ROUTINE_DEFINITION', 'DEFINER', 'authentication_string', 'IDENTIFIED'] as $forbidden) {
                $this->assertStringNotContainsString(strtolower($forbidden), strtolower($sql), 'Privilege checks may not query credential-bearing metadata.');
            }
        };
        $connection->method('selectOne')->willReturnCallback(static function (string $sql) use ($record, $version, $comment, $visibleRoutine): ?object {
            $record($sql);
            if (str_contains($sql, 'DATABASE()')) {
                return (object) ['db' => self::DATABASE, 'principal' => self::PRINCIPAL, 'hostname' => 'synthetic', 'port' => 3306, 'server_version' => $version, 'server_comment' => $comment, 'sql_mode' => 'STRICT_TRANS_TABLES'];
            }
            if (str_contains($sql, 'CURRENT_ROLE()')) {
                return (object) ['active_role' => 'NONE'];
            }
            if (str_contains($sql, 'COUNT(*)')) {
                return (object) ['total' => 0];
            }
            if (str_contains($sql, 'information_schema.ROUTINES')) {
                return $visibleRoutine ? (object) ['ROUTINE_SCHEMA' => 'outside', 'ROUTINE_NAME' => 'probe'] : null;
            }
            throw new \LogicException('Unexpected metadata query in independent dispatch test.');
        });
        $connection->method('select')->willReturnCallback(static function (string $sql) use ($record, $showGrants): array {
            $record($sql);
            if (stripos($sql, 'SHOW') === 0) {
                if (! $showGrants || $sql !== 'SHOW GRANTS') {
                    throw new \LogicException('MariaDB/unknown server attempted unreviewed SHOW output.');
                }

                return array_map(fn (string $grant) => (object) ['grant' => $grant], self::proof());
            }
            if (str_contains($sql, 'USER_PRIVILEGES')) {
                return [(object) ['PRIVILEGE_TYPE' => 'USAGE', 'IS_GRANTABLE' => 'NO']];
            }
            if (str_contains($sql, 'SCHEMA_PRIVILEGES')) {
                return [(object) ['TABLE_SCHEMA' => implode(chr(92).'_', explode('_', self::DATABASE)), 'PRIVILEGE_TYPE' => 'SELECT', 'IS_GRANTABLE' => 'NO']];
            }
            throw new \LogicException('Unexpected privilege scope query in independent dispatch test.');
        });
        $approval = ['database' => self::DATABASE, 'principal' => self::PRINCIPAL, 'server_hostname' => 'synthetic', 'server_port' => '3306'];
        $actualAccepted = false;
        try {
            (new ConnectionGuard)->effective($connection, $approval, true);
            $actualAccepted = true;
        } catch (ImportFailure $failure) {
            $this->assertNull($failure->getPrevious());
            $this->assertStringNotContainsString(self::PRINCIPAL, $failure->getMessage());
        }
        $this->assertSame($accepted, $actualAccepted);
        $this->assertSame($showGrants ? 1 : 0, count(array_filter($queries, fn (string $query): bool => str_starts_with(strtoupper($query), 'SHOW'))));
    }
}
