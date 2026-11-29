<?php

namespace Tests\Feature\LegacyImportAssurance;

use App\Support\LegacyImport\DatabaseSource;
use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyDatabaseFixture;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

class SqlAdapterAssuranceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') === 'sqlite' || ! getenv('TEST_LEGACY_DB_WRITER_PASSWORD')) {
            $this->markTestSkipped('Requires parent-provisioned disposable SQL source/target fixtures; never uses a local engine.');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function sourceSchemaMutations(): iterable
    {
        yield 'extra unallowlisted field' => ['ALTER TABLE books ADD COLUMN password_sentinel TEXT NULL', 'source_schema_contract'];
        yield 'missing nullable field' => ['ALTER TABLE books DROP COLUMN pages', 'source_schema_contract'];
        yield 'money stored as string' => ['ALTER TABLE books MODIFY COLUMN aspekt_price VARCHAR(255) NULL', 'source_type_contract'];
        yield 'flag stored as bigint' => ['ALTER TABLE books MODIFY COLUMN home_page BIGINT NULL', 'source_type_contract'];
        yield 'event date stored as datetime' => ['ALTER TABLE events MODIFY COLUMN date_start DATETIME NULL', 'source_type_contract'];
    }

    #[DataProvider('sourceSchemaMutations')]
    public function test_actual_source_schema_drift_rejects_even_when_existing_values_are_canonicalizable(string $sql, string $classification): void
    {
        $database = new LegacyDatabaseFixture;
        $source = null;
        try {
            DB::connection('legacy_fixture_writer')->statement($sql);
            $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
            $importer = new Importer(DB::connection('legacy_target'), LegacyFixture::KEY, $database->fixture);
            $this->blocked(fn () => $importer->inspect($source, new Manifest($database->manifestData())), $classification);
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
            $this->assertSame(0, DB::table('legacy_import_maps')->count());
            $this->assertSame(0, DB::table('books')->count());
        } finally {
            $source?->close();
            $database->close();
        }
    }

    public function test_source_snapshot_is_consistent_after_an_independent_synthetic_writer_commits(): void
    {
        $database = new LegacyDatabaseFixture;
        $source = null;
        try {
            $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
            $manifest = new Manifest($database->manifestData());
            $source->verifyTimezone($manifest);
            $before = iterator_to_array($source->rows('books'));
            DB::connection('legacy_fixture_writer')->table('books')->where('id', 5)->update(['title' => 'Committed after reader snapshot']);
            $this->assertSame($before, iterator_to_array($source->rows('books')), 'Repeated reads may not mix two source snapshots.');
            $importer = new Importer(DB::connection('legacy_target'), LegacyFixture::KEY, $database->fixture);
            $this->assertSame(1, $importer->inspect($source, $manifest)['canonical']['books']);
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
            $source->close();
            $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
            $this->blocked(fn () => $importer->inspect($source, $manifest), 'source_inventory_changed');
            $this->assertSame('Committed after reader snapshot', DB::connection('legacy_fixture_writer')->table('books')->where('id', 5)->value('title'));
        } finally {
            $source?->close();
            $database->close();
        }
    }

    public function test_two_real_target_sessions_cannot_claim_the_same_import_while_first_writer_is_active(): void
    {
        $database = new LegacyDatabaseFixture;
        $firstSource = null;
        $secondSource = null;
        $aliases = ['assurance_competitor_source', 'assurance_competitor_target'];
        try {
            config([
                'database.connections.'.$aliases[0] => config('database.connections.legacy_source'),
                'database.connections.'.$aliases[1] => config('database.connections.legacy_target'),
            ]);
            foreach ($aliases as $alias) {
                DB::purge($alias);
            }
            $firstSource = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
            $secondSource = new DatabaseSource($aliases[0], $aliases[1], $database->approval);
            $firstTarget = DB::connection('legacy_target');
            $secondTarget = DB::connection($aliases[1]);
            $this->assertNotSame($firstTarget->getPdo(), $secondTarget->getPdo(), 'Contention requires independent server sessions.');
            $manifest = new Manifest($database->manifestData());
            $competitor = new Importer($secondTarget, LegacyFixture::KEY, $database->fixture);
            $attempted = false;
            $probe = function (string $stage) use (&$attempted, $competitor, $secondSource, $manifest): void {
                if ($stage === 'after_row' && ! $attempted) {
                    $attempted = true;
                    $this->blocked(fn () => $competitor->run($secondSource, $manifest), 'writer_already_active');
                }
            };
            $runId = (new Importer($firstTarget, LegacyFixture::KEY, $database->fixture, $probe))->run($firstSource, $manifest);
            $this->assertTrue($attempted, 'Second writer must actually contend during the first transaction.');
            $secondSource->close();
            // Start a fresh source snapshot after the winner commits; no stale reader state.
            $secondSource = new DatabaseSource($aliases[0], $aliases[1], $database->approval);
            $this->assertSame($runId, $competitor->run($secondSource, $manifest), 'Writer lock must be released after success.');
            $this->assertSame(1, DB::table('legacy_import_runs')->count());
            $this->assertSame(7, DB::table('legacy_import_maps')->count());
            $this->assertSame(1, DB::table('orders')->count());
        } finally {
            $secondSource?->close();
            $firstSource?->close();
            foreach ($aliases as $alias) {
                DB::purge($alias);
            }
            $database->close();
        }
    }

    public function test_import_preserves_timestamp_instant_and_datetime_wall_time_at_utc_day_boundary(): void
    {
        $fixture = new LegacyFixture;
        $fixture->data['books'][5]['created_at'] = '2020-01-02 00:10:11';
        $database = new LegacyDatabaseFixture($fixture);
        $source = null;
        try {
            DB::connection('legacy_source')->statement("SET SESSION time_zone = '+13:00'");
            DB::connection('legacy_target')->statement("SET SESSION time_zone = '-08:00'");
            $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
            $target = DB::connection('legacy_target');
            $importer = new Importer($target, LegacyFixture::KEY, $fixture);
            $importer->run($source, new Manifest($database->manifestData()));
            $utc = $target->table('books')->where('id', 5)->first();
            $this->assertSame('2020-01-02 00:10:11', $utc->created_at);
            $this->assertSame('2020-01-02 00:10:11', $utc->published_at);
            $this->assertSame('+00:00', $target->table('legacy_import_runs')->value('session_timezone'));
            $target->statement("SET SESSION time_zone = '-08:00'");
            $shifted = $target->table('books')->where('id', 5)->first();
            $this->assertSame('2020-01-01 16:10:11', $shifted->created_at, 'TIMESTAMP must represent the same instant after a session-zone change.');
            $this->assertSame('2020-01-02 00:10:11', $shifted->published_at, 'DATETIME publication evidence must retain its approved wall time.');
            $this->blocked(fn () => $importer->inspect($source, new Manifest($database->manifestData())), 'sql_session_timezone_drift');
        } finally {
            if ($source !== null) {
                DB::connection('legacy_target')->statement("SET SESSION time_zone = '+00:00'");
                $source->close();
            }
            $database->close();
        }
    }

    private function blocked(callable $operation, string $classification): void
    {
        try {
            $operation();
            $this->fail('Expected classified SQL safety rejection: '.$classification);
        } catch (ImportFailure $failure) {
            $this->assertSame('Legacy import blocked: '.$classification, $failure->getMessage());
            $this->assertNull($failure->getPrevious());
        }
    }
}
