<?php

namespace Tests\Feature\Domain;

use App\Support\LegacyImport\DatabaseSource;
use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use App\Support\LegacyImport\RichContentTransformer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\LegacyDatabaseFixture;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

class LegacyDatabaseSourceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') === 'sqlite' || ! getenv('TEST_LEGACY_DB_WRITER_PASSWORD')) {
            $this->markTestSkipped('SQL source adapter requires the separate guarded disposable-engine source fixture.');
        }
    }

    public function test_sql_session_timezones_are_pinned_before_timestamp_reads_and_datetime_derivation(): void
    {
        $fixture = new LegacyFixture;
        $fixture->data['books'][5]['created_at'] = '2020-01-02 00:30:45';
        $database = new LegacyDatabaseFixture($fixture);
        try {
            DB::connection('legacy_source')->statement("SET SESSION time_zone = '+09:00'");
            DB::connection('legacy_target')->statement("SET SESSION time_zone = '-07:00'");
            $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
            $manifest = new Manifest($database->manifestData());
            $source->verifyTimezone($manifest);
            $row = iterator_to_array($source->rows('books'))[0];
            $this->assertSame('2020-01-02 00:30:45', $row['created_at']);
            $this->assertSame('+00:00', DB::connection('legacy_target')->selectOne('SELECT @@session.time_zone AS zone')->zone);
            $importer = new Importer(DB::connection('legacy_target'), LegacyFixture::KEY, $fixture);
            $this->assertSame(1, $importer->inspect($source, $manifest)['canonical']['books']);
            DB::connection('legacy_target')->statement("SET SESSION time_zone = '-07:00'");
            try {
                $importer->inspect($source, $manifest);
                $this->fail('Changed SQL session timezone accepted.');
            } catch (ImportFailure $failure) {
                $this->assertStringContainsString('sql_session_timezone_drift', $failure->getMessage());
                $this->assertSame(0, DB::table('legacy_import_runs')->count());
            }
            $source->close();
        } finally {
            $database->close();
        }
    }

    public function test_actual_readonly_sql_source_and_default_cli_dry_run_then_approved_repeat(): void
    {
        $database = new LegacyDatabaseFixture;
        $path = $database->privateManifest();
        try {
            config([
                'legacy_import.enabled' => true, 'legacy_import.write_enabled' => true,
                'legacy_import.hmac_key' => LegacyFixture::KEY,
                'legacy_import.connections' => $database->approval,
            ]);
            $this->app->instance(RichContentTransformer::class, $database->fixture);
            $args = ['--source' => 'legacy_source', '--target' => 'legacy_target', '--manifest' => $path];
            $this->artisan('legacy:import', $args)->expectsOutputToContain('Read-only inspection')->assertSuccessful();
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
            $this->assertSame(0, DB::table('books')->count());
            $this->artisan('legacy:import', [...$args, '--write' => true])->expectsOutputToContain('write_approvals_required')->assertFailed();
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
            $m = $database->manifestData();
            $write = [...$args, '--write' => true, '--confirm' => $m['approval_ref'], '--approved-snapshot' => $m['snapshot_approval_ref'], '--approved-policy' => $m['policy_version'], '--approved-retention' => $m['pii_policy']['approval_ref']];
            $this->artisan('legacy:import', $write)->assertSuccessful();
            $this->artisan('legacy:import', $write)->assertSuccessful();
            $this->assertSame(1, DB::table('legacy_import_runs')->count());
            $this->assertSame(1, DB::table('orders')->count());
            $this->assertSame(7, DB::table('legacy_import_maps')->count());
            $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
            $report = (new Importer(DB::connection('legacy_target'), LegacyFixture::KEY, $database->fixture))->inspect($source, new Manifest($m));
            $this->assertSame(1, $report['source']['order_items']);
            $source->close();
            $this->assertSame(1, count(iterator_to_array(DB::connection('legacy_source')->table('books')->cursor())));
            try {
                DB::connection('legacy_source')->table('books')->update(['title' => 'must fail']);
                $this->fail('Read-only principal permitted a write.');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        } finally {
            unlink($path);
            $database->close();
        }
    }
}
