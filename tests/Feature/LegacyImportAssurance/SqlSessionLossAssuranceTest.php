<?php

namespace Tests\Feature\LegacyImportAssurance;

use App\Support\LegacyImport\DatabaseSource;
use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use App\Support\LegacyImport\Registry;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyDatabaseFixture;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

class SqlSessionLossAssuranceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') === 'sqlite' || ! getenv('TEST_LEGACY_DB_WRITER_PASSWORD')) {
            $this->markTestSkipped('Requires parent-provisioned disposable SQL fixtures; no local database or service is used.');
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function targetLossPoints(): iterable
    {
        yield 'during first DML batch' => ['after_row', 0];
        yield 'after DML before sequence DDL' => ['before_sequences', 7];
    }

    #[DataProvider('targetLossPoints')]
    public function test_lost_target_session_cannot_reconnect_and_continue_after_another_session_takes_its_lock(string $lossPoint, int $committedMaps): void
    {
        $database = new LegacyDatabaseFixture;
        $source = null;
        $probeName = 'assurance_target_loss_probe';
        $probe = null;
        $lock = null;
        try {
            config(['database.connections.'.$probeName => config('database.connections.legacy_target')]);
            DB::purge($probeName);
            $probe = DB::connection($probeName);
            $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
            $target = DB::connection('legacy_target');
            $sessionId = (int) $target->selectOne('SELECT CONNECTION_ID() AS id')->id;
            $this->assertGreaterThan(0, $sessionId);
            $this->assertNotSame($target->getPdo(), $probe->getPdo());
            $lock = 'legacy-import:'.substr(hash('sha256', $target->getDatabaseName()), 0, 48);
            $observed = [];
            $injected = false;
            $failure = static function (string $stage) use ($lossPoint, $sessionId, $probe, $lock, &$observed, &$injected): void {
                if ($stage !== $lossPoint || $injected) {
                    return;
                }
                $injected = true;
                $observed['original_lock_owner'] = (int) $probe->selectOne('SELECT IS_USED_LOCK(?) AS owner', [$lock])->owner;
                // Same-principal peer kills only the exact session returned by the synthetic target.
                $probe->statement('KILL CONNECTION '.$sessionId);
                $observed['killed'] = true;
                $observed['replacement_lock_acquired'] = (int) $probe->selectOne('SELECT GET_LOCK(?, 2) AS acquired', [$lock])->acquired;
            };
            $importer = new Importer($target, LegacyFixture::KEY, $database->fixture, $failure);
            $this->mustBlock(fn () => $importer->run($source, new Manifest($database->manifestData())));
            $this->assertTrue($injected, 'Session-loss injection must actually execute.');
            $this->assertSame($sessionId, $observed['original_lock_owner'] ?? null);
            $this->assertTrue($observed['killed'] ?? false, 'An unrelated preflight failure is not proof of session-loss protection.');
            $this->assertSame(1, $observed['replacement_lock_acquired'] ?? null, 'Independent session must prove the original writer lost its lock.');
            $this->assertSame($committedMaps, $probe->table('legacy_import_maps')->count());
            $this->assertSame($committedMaps === 0 ? 0 : 1, $probe->table('navigations')->count());
            $checkpoints = json_decode($probe->table('legacy_import_runs')->value('checkpoints'), true, flags: JSON_THROW_ON_ERROR);
            foreach (array_keys($checkpoints) as $checkpoint) {
                $this->assertFalse(str_starts_with($checkpoint, 'sequence:'), 'No sequence DDL may proceed under a replacement session.');
            }
            $this->assertNotSame('completed', $probe->table('legacy_import_runs')->value('status'));
        } finally {
            if ($lock !== null && $probe !== null) {
                $probe->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
            }
            $this->closeLostSource($source);
            DB::purge($probeName);
            $database->close();
        }
    }

    public function test_lost_source_snapshot_cannot_silently_reconnect_between_real_domain_reads(): void
    {
        $database = new LegacyDatabaseFixture;
        $source = null;
        $probeName = 'assurance_source_loss_probe';
        $armed = false;
        $killed = false;
        try {
            config(['database.connections.'.$probeName => config('database.connections.legacy_source')]);
            DB::purge($probeName);
            $probe = DB::connection($probeName);
            $source = new DatabaseSource('legacy_source', 'legacy_target', $database->approval);
            $sessionId = (int) DB::connection('legacy_source')->selectOne('SELECT CONNECTION_ID() AS id')->id;
            $this->assertGreaterThan(0, $sessionId);
            $armed = true;
            DB::listen(static function ($query) use ($probe, $sessionId, &$armed, &$killed): void {
                if ($armed && $query->connectionName === 'legacy_source' && preg_match('/\bfrom\s+`books`/i', $query->sql)) {
                    $armed = false;
                    // The next real source read must fail, not establish a fresh inconsistent snapshot.
                    $probe->statement('KILL CONNECTION '.$sessionId);
                    $killed = true;
                }
            });
            $importer = new Importer(DB::connection('legacy_target'), LegacyFixture::KEY, $database->fixture);
            $this->mustBlock(fn () => $importer->run($source, new Manifest($database->manifestData())));
            $this->assertTrue($killed, 'Source session must actually be terminated after a real domain SELECT.');
            foreach ([...Registry::tables(), 'legacy_import_runs', 'legacy_import_maps', 'legacy_import_exceptions'] as $table) {
                $this->assertSame(0, DB::table($table)->count(), $table.' cannot be written after losing the approved source snapshot.');
            }
        } finally {
            $armed = false;
            $this->closeLostSource($source);
            DB::purge($probeName);
            $database->close();
        }
    }

    public function test_source_principal_with_cross_schema_routine_execute_is_rejected_before_any_domain_read(): void
    {
        if (getenv('TEST_LEGACY_DB_ROUTINE_USERNAME') !== 'aspekt_legacy_routine_reader' || ! getenv('TEST_LEGACY_DB_ROUTINE_PASSWORD')) {
            $this->markTestSkipped('Requires the separately provisioned harmless routine-grantee fixture.');
        }
        $database = new LegacyDatabaseFixture;
        $source = null;
        $observing = false;
        $domainReads = [];
        try {
            $configuration = config('database.connections.legacy_source');
            $configuration['username'] = getenv('TEST_LEGACY_DB_ROUTINE_USERNAME');
            $configuration['password'] = getenv('TEST_LEGACY_DB_ROUTINE_PASSWORD');
            config(['database.connections.legacy_source' => $configuration]);
            DB::purge('legacy_source');
            $approval = $database->approval;
            $approval['source']['username'] = 'aspekt_legacy_routine_reader';
            $approval['source']['principal'] = 'aspekt_legacy_routine_reader@%';
            $identity = DB::connection('legacy_source')->selectOne('SELECT CURRENT_USER() AS principal');
            $this->assertSame($approval['source']['principal'], $identity->principal, 'The hostile routine grantee must authenticate successfully before testing its privilege denial.');
            $observing = true;
            DB::listen(static function ($query) use (&$observing, &$domainReads): void {
                if (! $observing || $query->connectionName !== 'legacy_source') {
                    return;
                }
                foreach (Registry::tables() as $table) {
                    if (preg_match('/\bfrom\s+`'.preg_quote($table, '/').'`/i', $query->sql)) {
                        $domainReads[] = $table;
                    }
                }
            });
            $failure = $this->mustBlock(function () use (&$source, $approval): void {
                $source = new DatabaseSource('legacy_source', 'legacy_target', $approval);
            });
            $this->assertMatchesRegularExpression('/privilege|routine/', $failure->getMessage(), 'An unrelated connection failure is not proof of routine privilege rejection.');
            $this->assertSame([], $domainReads, 'Routine privilege rejection must happen before protected source rows are read.');
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
        } finally {
            $observing = false;
            $this->closeLostSource($source);
            $database->close();
        }
    }

    private function mustBlock(callable $operation): ImportFailure
    {
        try {
            $operation();
            $this->fail('Unsafe privilege/session boundary was accepted.');
        } catch (ImportFailure $failure) {
            $this->assertStringStartsWith('Legacy import blocked: ', $failure->getMessage());
            $this->assertNull($failure->getPrevious(), 'Do not leak driver diagnostics or connection bindings.');

            return $failure;
        }
    }

    private function closeLostSource(?DatabaseSource $source): void
    {
        try {
            $source?->close();
        } catch (\Throwable) {
            // A deliberately killed server session cannot reliably roll back during cleanup.
        }
    }
}
