<?php

namespace Tests\Feature\LegacyImportAssurance;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MemoryMigrationRehearsalTest extends TestCase
{
    public function test_domain_rollback_and_reapply_leave_foundation_rows_untouched_in_memory_only(): void
    {
        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Destructive migration rehearsal is authorized only for disposable SQLite memory.');
        }

        try {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $user = User::factory()->create(['email' => 'migration-rehearsal@example.test']);
            $before = (array) DB::table('users')->where('id', $user->id)->first();
            DB::table('cache')->insert(['key' => 'synthetic-rehearsal', 'value' => 'unchanged', 'expiration' => 2147483647]);
            $paths = [
                database_path('migrations/2026_11_29_000001_create_domain_tables.php'),
                database_path('migrations/2026_11_29_000002_create_legacy_import_control_tables.php'),
            ];
            $migrations = array_map(fn (string $path) => require $path, $paths);
            foreach (array_reverse($migrations) as $migration) {
                $migration->down();
            }
            foreach (['books', 'orders', 'order_items', 'legacy_import_maps'] as $table) {
                $this->assertFalse(Schema::hasTable($table));
            }
            $this->assertSame($before, (array) DB::table('users')->where('id', $user->id)->first());
            $this->assertSame('unchanged', DB::table('cache')->where('key', 'synthetic-rehearsal')->value('value'));
            foreach ($migrations as $migration) {
                $migration->up();
            }
            foreach (['books', 'orders', 'order_items', 'legacy_import_maps'] as $table) {
                $this->assertTrue(Schema::hasTable($table));
                $this->assertSame(0, DB::table($table)->count());
            }
            $this->assertSame($before, (array) DB::table('users')->where('id', $user->id)->first());
        } finally {
            // This test deliberately owns a separate in-memory connection lifecycle.
            RefreshDatabaseState::$migrated = false;
            DB::purge();
        }
    }
}
