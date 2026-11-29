<?php

namespace Tests\Feature\Domain;

use App\Support\LegacyImport\ConnectionGuard;
use App\Support\LegacyImport\ImportFailure;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegacyTransactionalProfileTest extends TestCase
{
    public function test_base_table_innodb_metadata_is_accepted(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabaseName')->willReturn('fixture_schema');
        $connection->method('select')->willReturn([(object) ['table_name' => 'books', 'table_type' => 'BASE TABLE', 'engine' => 'InnoDB']]);
        (new ConnectionGuard)->transactionalTables($connection, ['books']);
        $this->assertTrue(true);
    }

    /** @return array<string, array{array<int, array<string, mixed>>}> */
    public static function unsupportedTables(): array
    {
        return [
            'missing table' => [[]],
            'MyISAM table' => [[['table_name' => 'books', 'table_type' => 'BASE TABLE', 'engine' => 'MyISAM']]],
            'view' => [[['table_name' => 'books', 'table_type' => 'VIEW', 'engine' => null]]],
            'view pretending engine' => [[['table_name' => 'books', 'table_type' => 'VIEW', 'engine' => 'InnoDB']]],
            'wrong table' => [[['table_name' => 'other', 'table_type' => 'BASE TABLE', 'engine' => 'InnoDB']]],
            'duplicate metadata' => [[['table_name' => 'books', 'table_type' => 'BASE TABLE', 'engine' => 'InnoDB'], ['table_name' => 'books', 'table_type' => 'BASE TABLE', 'engine' => 'InnoDB']]],
        ];
    }

    #[DataProvider('unsupportedTables')]
    public function test_nontransactional_or_ambiguous_metadata_is_rejected(array $rows): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabaseName')->willReturn('fixture_schema');
        $connection->method('select')->willReturn(array_map(static fn (array $row): object => (object) $row, $rows));
        $this->expectException(ImportFailure::class);
        (new ConnectionGuard)->transactionalTables($connection, ['books']);
    }

    public function test_only_actual_strict_session_modes_are_accepted(): void
    {
        foreach (['STRICT_TRANS_TABLES', 'NO_ENGINE_SUBSTITUTION,STRICT_ALL_TABLES', 'STRICT_TRANS_TABLES,NO_ZERO_DATE'] as $mode) {
            ConnectionGuard::requireStrictMode($mode);
        }
        foreach (['', 'NO_ENGINE_SUBSTITUTION', 'NOT_STRICT_TRANS_TABLES', null] as $mode) {
            try {
                ConnectionGuard::requireStrictMode($mode);
                $this->fail('Nonstrict actual mode accepted.');
            } catch (ImportFailure $failure) {
                $this->assertStringContainsString('strict_sql_mode_required', $failure->getMessage());
            }
        }
    }
}
