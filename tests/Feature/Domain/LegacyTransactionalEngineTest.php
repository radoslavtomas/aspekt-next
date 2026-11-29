<?php

namespace Tests\Feature\Domain;

use App\Support\LegacyImport\DatabaseSource;
use App\Support\LegacyImport\ImportFailure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyDatabaseFixture;
use Tests\TestCase;

class LegacyTransactionalEngineTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') === 'sqlite' || ! getenv('TEST_LEGACY_DB_WRITER_PASSWORD')) {
            $this->markTestSkipped('Transactional source/target profiles require the guarded disposable engine fixture.');
        }
    }

    /** @return array<string, array{string}> */
    public static function roles(): array
    {
        return ['source' => ['source'], 'target' => ['target']];
    }

    #[DataProvider('roles')]
    public function test_myisam_source_or_target_blocks_before_domain_selects_and_claims(string $role): void
    {
        $database = new LegacyDatabaseFixture;
        $writer = DB::connection($role === 'source' ? 'legacy_fixture_writer' : 'legacy_target');
        $table = $role === 'source' ? 'books' : 'settings';
        $domainSelects = [];
        $source = null;
        $changedWidth = false;
        $changedEngine = false;
        try {
            if ($role === 'target') {
                // Empty synthetic table only: MyISAM cannot index all 255 utf8mb4 characters.
                $this->assertSame(0, $writer->table('settings')->count());
                $writer->statement('ALTER TABLE `settings` MODIFY `key` VARCHAR(191) NOT NULL');
                $changedWidth = true;
            }
            $writer->statement("ALTER TABLE `{$table}` ENGINE = MyISAM");
            $changedEngine = true;
            DB::listen(static function (QueryExecuted $event) use (&$domainSelects): void {
                if (in_array($event->connectionName, ['legacy_source', 'legacy_target'], true)
                    && preg_match('/\bfrom\s+`(?:books|settings)`/i', $event->sql)) {
                    $domainSelects[] = $event->sql;
                }
            });
            try {
                $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
                $this->fail('Nontransactional domain table accepted.');
            } catch (ImportFailure $failure) {
                $this->assertStringContainsString('transactional_base_tables_required', $failure->getMessage());
            }
            $this->assertSame([], $domainSelects);
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
            $this->assertSame(0, DB::table('legacy_import_maps')->count());
        } finally {
            try {
                $source?->close();
                if ($changedEngine) {
                    $writer->statement("ALTER TABLE `{$table}` ENGINE = InnoDB");
                }
                if ($changedWidth) {
                    $writer->statement('ALTER TABLE `settings` MODIFY `key` VARCHAR(255) NOT NULL');
                }
            } finally {
                $database->close();
            }
        }
    }

    #[DataProvider('roles')]
    public function test_actual_nonstrict_session_blocks_even_when_configuration_says_strict(string $role): void
    {
        $database = new LegacyDatabaseFixture;
        $name = $role === 'source' ? 'legacy_source' : 'legacy_target';
        $this->assertTrue(config('database.connections.'.$name.'.strict'));
        DB::connection($name)->statement("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
        $source = null;
        try {
            try {
                $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
                $this->fail('Nonstrict physical session accepted.');
            } catch (ImportFailure $failure) {
                $this->assertStringContainsString('strict_sql_mode_required', $failure->getMessage());
            }
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
            $this->assertSame(0, DB::table('legacy_import_maps')->count());
        } finally {
            $source?->close();
            // Dispose instead of issuing cleanup SQL through a potentially invalid session.
            $database->close();
        }
    }
}
