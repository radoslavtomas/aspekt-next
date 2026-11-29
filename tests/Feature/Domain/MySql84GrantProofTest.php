<?php

namespace Tests\Feature\Domain;

use App\Support\LegacyImport\ConnectionGuard;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\MySql84GrantProof;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MySql84GrantProofTest extends TestCase
{
    private const ACCOUNT = '`fixture_reader`@`%`';

    private const USAGE = 'GRANT USAGE ON *.* TO '.self::ACCOUNT;

    private const SELECT = 'GRANT SELECT ON `fixture\\_source`.* TO '.self::ACCOUNT;

    public function test_only_actual_verified_mysql_84_community_profile_supports_grant_inspection(): void
    {
        $this->assertTrue(MySql84GrantProof::supports('8.4.13', 'MySQL Community Server - GPL'));
        foreach ([
            ['11.4.14-MariaDB-ubu2404', 'Ubuntu 24.04'],
            ['8.4.13-MariaDB', 'MySQL Community Server - GPL'],
            ['8.4.13', 'MariaDB Server'],
            ['8.0.40', 'MySQL Community Server - GPL'],
            ['9.1.0', 'MySQL Community Server - GPL'],
            ['8.4.13', 'Unreviewed fork'],
        ] as [$version, $comment]) {
            $this->assertFalse(MySql84GrantProof::supports($version, $comment));
        }
    }

    public function test_complete_narrow_source_and_target_grants_are_accepted(): void
    {
        MySql84GrantProof::verify([self::USAGE, self::SELECT], 'fixture_source', 'fixture_reader@%', true);
        $target = 'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER ON `fixture\\_source`.* TO '.self::ACCOUNT;
        MySql84GrantProof::verify([self::USAGE, $target], 'fixture_source', 'fixture_reader@%', false);
        $this->assertTrue(true);
    }

    /** @return array<string, array{string, string, bool, bool}> */
    public static function profiles(): array
    {
        return [
            'MySQL 8.4 reviewed profile' => ['8.4.13', 'MySQL Community Server - GPL', true, true],
            'MariaDB never SHOW GRANTS' => ['11.4.14-MariaDB-ubu2404', 'Ubuntu 24.04', true, false],
            'unreviewed fork never SHOW GRANTS' => ['8.4.13', 'Unreviewed fork', false, false],
            'MariaDB compatibility string never SHOW GRANTS' => ['5.5.5-11.4.14-MariaDB', 'MySQL Community Server - GPL', false, false],
        ];
    }

    #[DataProvider('profiles')]
    public function test_actual_profile_not_driver_label_controls_privilege_queries(string $version, string $comment, bool $supported, bool $showGrants): void
    {
        $queries = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('selectOne')->willReturnCallback(static function (string $sql) use (&$queries, $version, $comment): ?object {
            $queries[] = $sql;
            if (str_contains($sql, 'DATABASE()')) {
                return (object) ['db' => 'fixture_source', 'principal' => 'fixture_reader@%', 'hostname' => 'fixture', 'port' => 3306, 'server_version' => $version, 'server_comment' => $comment, 'sql_mode' => 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'];
            }
            if (str_contains($sql, 'CURRENT_ROLE()')) {
                return (object) ['active_role' => null];
            }
            if (str_contains($sql, 'COUNT(*)')) {
                return (object) ['total' => 0];
            }
            if (str_contains($sql, 'information_schema.ROUTINES')) {
                return null;
            }
            throw new \LogicException('Unexpected synthetic metadata query.');
        });
        $connection->method('select')->willReturnCallback(static function (string $sql) use (&$queries, $showGrants): array {
            $queries[] = $sql;
            if (str_contains($sql, 'USER_PRIVILEGES')) {
                return [(object) ['PRIVILEGE_TYPE' => 'USAGE', 'IS_GRANTABLE' => 'NO']];
            }
            if (str_contains($sql, 'SCHEMA_PRIVILEGES')) {
                return [(object) ['TABLE_SCHEMA' => 'fixture\\_source', 'PRIVILEGE_TYPE' => 'SELECT', 'IS_GRANTABLE' => 'NO']];
            }
            if ($sql === 'SHOW GRANTS' && $showGrants) {
                return [(object) ['grant' => self::USAGE], (object) ['grant' => self::SELECT]];
            }
            throw new \LogicException('Unsupported server must never execute grant-output inspection.');
        });
        $approval = ['database' => 'fixture_source', 'principal' => 'fixture_reader@%', 'server_hostname' => 'fixture', 'server_port' => '3306'];
        try {
            (new ConnectionGuard)->effective($connection, $approval, true);
            $this->assertTrue($supported);
        } catch (ImportFailure $failure) {
            $this->assertFalse($supported);
            $this->assertStringContainsString('unsupported_server_privilege_profile', $failure->getMessage());
        }
        $this->assertSame($showGrants, in_array('SHOW GRANTS', $queries, true));
        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('SHOW CREATE USER', $sql);
            $this->assertStringNotContainsString('mysql.user', $sql);
            $this->assertStringNotContainsString('ROUTINE_DEFINITION', $sql);
            $this->assertStringNotContainsString('DEFINER', $sql);
        }
    }

    /** @return array<string, array{list<string>}> */
    public static function unsafeGrants(): array
    {
        return [
            'custom execute procedure' => [[self::USAGE, self::SELECT, 'GRANT EXECUTE ON PROCEDURE `outside`.`probe` TO '.self::ACCOUNT]],
            'sys execute is not exempt' => [[self::USAGE, self::SELECT, 'GRANT EXECUTE ON FUNCTION `sys`.`list_add` TO '.self::ACCOUNT]],
            'alter routine' => [[self::USAGE, self::SELECT, 'GRANT ALTER ROUTINE ON PROCEDURE `outside`.`probe` TO '.self::ACCOUNT]],
            'inactive or mandatory role' => [[self::USAGE, self::SELECT, 'GRANT `extra_role`@`%` TO '.self::ACCOUNT]],
            'proxy' => [[self::USAGE, self::SELECT, "GRANT PROXY ON ''@'' TO ".self::ACCOUNT]],
            'global privilege' => [['GRANT SELECT ON *.* TO '.self::ACCOUNT, self::SELECT]],
            'grant option' => [[self::USAGE, self::SELECT.' WITH GRANT OPTION']],
            'unescaped schema wildcard' => [[self::USAGE, 'GRANT SELECT ON `fixture_source`.* TO '.self::ACCOUNT]],
            'doubled schema escape is not equivalent' => [[self::USAGE, 'GRANT SELECT ON `fixture\\\\_source`.* TO '.self::ACCOUNT]],
            'wrong schema' => [[self::USAGE, 'GRANT SELECT ON `another`.* TO '.self::ACCOUNT]],
            'wrong principal' => [[self::USAGE, 'GRANT SELECT ON `fixture\\_source`.* TO `another`@`%`']],
            'source insert privilege' => [[self::USAGE, 'GRANT SELECT, INSERT ON `fixture\\_source`.* TO '.self::ACCOUNT]],
            'unknown account properties' => [[self::USAGE.' IDENTIFIED BY synthetic-sentinel', self::SELECT]],
            'partial revocation' => [[self::USAGE, self::SELECT, 'REVOKE SELECT ON `other`.* FROM '.self::ACCOUNT]],
            'missing proof' => [[]],
            'incomplete proof' => [[self::USAGE]],
            'duplicate proof' => [[self::USAGE, self::SELECT, self::SELECT]],
        ];
    }

    #[DataProvider('unsafeGrants')]
    public function test_unknown_or_broad_statement_shapes_fail_without_echoing_grant_values(array $grants): void
    {
        try {
            MySql84GrantProof::verify($grants, 'fixture_source', 'fixture_reader@%', true);
            $this->fail('Unsupported privilege proof was accepted.');
        } catch (ImportFailure $failure) {
            $this->assertStringNotContainsString('synthetic-sentinel', $failure->getMessage());
            $this->assertNull($failure->getPrevious());
        }
    }
}
