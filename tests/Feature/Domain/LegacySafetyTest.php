<?php

namespace Tests\Feature\Domain;

use App\Models\User;
use App\Support\LegacyImport\Canonical;
use App\Support\LegacyImport\ConnectionGuard;
use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use App\Support\LegacyImport\UnapprovedRichContent;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

class LegacySafetyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_verified_author_mapping_preserves_every_synthetic_auth_field_and_emits_no_model_events(): void
    {
        $user = User::factory()->create();
        $before = (array) DB::table('users')->where('id', $user->id)->first();
        $source = new LegacyFixture;
        $data = $source->manifestData();
        $data['authors'] = [-7 => $user->id];
        $data['approved_author_ids'] = [$user->id];
        Event::listen('eloquent.*', static function (): never {
            throw new \RuntimeException('Importer must not invoke model/business hooks.');
        });
        $importer = new Importer(DB::connection(), LegacyFixture::KEY, $source);
        $manifest = new Manifest($data);
        $id = $importer->run($source, $manifest);
        $this->assertSame($id, $importer->run($source, $manifest));
        $this->assertSame($before, (array) DB::table('users')->where('id', $user->id)->first());
        $this->assertSame($user->id, DB::table('books')->value('user_id'));
        $this->assertSame(-7, DB::table('books')->value('legacy_user_id'));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_default_cli_is_disabled_without_connecting_to_any_source(): void
    {
        $this->artisan('legacy:import')->expectsOutputToContain('runtime_disabled')->assertFailed();
        $this->assertSame(0, DB::table('legacy_import_runs')->count());
    }

    public function test_non_database_cli_has_no_sqlite_or_testing_bypass(): void
    {
        $source = new LegacyFixture;
        $path = tempnam(sys_get_temp_dir(), 'aspekt-synthetic-');
        chmod($path, 0600);
        file_put_contents($path, Canonical::encode($source->manifestData()));
        try {
            config(['legacy_import.enabled' => true, 'legacy_import.hmac_key' => LegacyFixture::KEY]);
            $this->artisan('legacy:import', ['--source' => 'sqlite', '--target' => 'sqlite', '--manifest' => $path])
                ->expectsOutputToContain('explicit_uncached_connections_required')->assertFailed();
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
        } finally {
            unlink($path);
        }
    }

    public function test_unapproved_content_adapter_is_a_hard_gate_not_a_passthrough(): void
    {
        $source = new LegacyFixture;
        $importer = new Importer(DB::connection(), LegacyFixture::KEY, new UnapprovedRichContent);
        $this->expectException(ImportFailure::class);
        $importer->run($source, $source->manifest());
    }

    /** @return array<string, array{string, string, mixed}> */
    public static function badValues(): array
    {
        return [
            'bool money' => ['order_items', 'price', true],
            'bool identity' => ['books', 'id', true],
            'float money' => ['order_items', 'price', 1.5],
            'negative money' => ['order_items', 'price', -1],
            'zero qty' => ['order_items', 'qty', 0],
            'negative pages' => ['books', 'pages', -1],
            'unknown column' => ['books', 'password', 'synthetic-sensitive-sentinel'],
            'invalid json' => ['books', 'eshop_links', '{'],
            'lossy json number' => ['books', 'eshop_links', '[9223372036854775808]'],
            'invalid date' => ['books', 'created_at', '2020-02-31 00:00:00'],
            'null status' => ['orders', 'order_status_id', null],
        ];
    }

    #[DataProvider('badValues')]
    public function test_unknown_or_invalid_values_fail_safely_before_writes(string $table, string $column, mixed $value): void
    {
        $source = new LegacyFixture;
        $id = array_key_first($source->data[$table]);
        $source->data[$table][$id][$column] = $value;
        try {
            $importer = new Importer(DB::connection(), LegacyFixture::KEY, $source);
            $importer->run($source, $source->manifest());
            $this->fail('Invalid source was accepted.');
        } catch (ImportFailure $failure) {
            $this->assertStringNotContainsString('synthetic-sensitive-sentinel', $failure->getMessage());
            $this->assertNull($failure->getPrevious());
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
            $this->assertSame(0, DB::table('books')->count());
        }
    }

    public function test_multiplication_and_subtotal_addition_are_checked_before_php_float_overflow(): void
    {
        foreach (['multiply', 'sum'] as $operation) {
            $source = new LegacyFixture;
            $source->data['order_items'][51]['price'] = PHP_INT_MAX;
            $source->data['order_items'][51]['qty'] = $operation === 'multiply' ? 2 : 1;
            if ($operation === 'sum') {
                $row = $source->data['order_items'][51];
                $row['id'] = 52;
                $source->data['order_items'][52] = $row;
            }
            try {
                (new Importer(DB::connection(), LegacyFixture::KEY, $source))->inspect($source, $source->manifest());
                $this->fail('Overflow was accepted.');
            } catch (ImportFailure $failure) {
                $this->assertStringContainsString('money_overflow', $failure->getMessage());
                $this->assertSame(0, DB::table('legacy_import_runs')->count());
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function ledgerMutations(): array
    {
        return ['delete exception' => ['exception-delete'], 'edit exception' => ['exception-edit'], 'delete map' => ['map-delete']];
    }

    #[DataProvider('ledgerMutations')]
    public function test_quarantine_control_evidence_is_immutable_and_complete(string $mutation): void
    {
        $source = new LegacyFixture;
        $source->add('book_file', ['id' => 9, 'book_id' => 999, 'file_id' => 999]);
        $data = $source->manifestData();
        $data['exceptions'] = ['book_file' => [9 => ['disposition' => 'quarantine', 'approval_ref' => 'fixture-9']]];
        $manifest = new Manifest($data);
        $importer = new Importer(DB::connection(), LegacyFixture::KEY, $source);
        $importer->run($source, $manifest);
        match ($mutation) {
            'exception-delete' => DB::table('legacy_import_exceptions')->delete(),
            'exception-edit' => DB::table('legacy_import_exceptions')->update(['approval_ref' => 'tampered']),
            'map-delete' => DB::table('legacy_import_maps')->where('source_table', 'book_file')->delete(),
        };
        $this->expectException(ImportFailure::class);
        $importer->inspect($source, $manifest);
    }

    public function test_sequence_ddl_failure_can_resume_without_duplicate_rows(): void
    {
        $source = new LegacyFixture;
        $failed = false;
        $importer = new Importer(DB::connection(), LegacyFixture::KEY, $source, static function (string $stage) use (&$failed): void {
            if ($stage === 'after_sequence_ddl' && ! $failed) {
                $failed = true;
                throw new \RuntimeException('synthetic DDL interruption');
            }
        });
        try {
            $importer->run($source, $source->manifest());
            $this->fail('Failure not injected.');
        } catch (ImportFailure) {
            $this->assertSame(7, DB::table('legacy_import_maps')->count());
            $this->assertSame('sequences', DB::table('legacy_import_runs')->value('stage'));
        }
        $id = DB::table('legacy_import_runs')->value('id');
        $importer->run($source, $source->manifest(), $id);
        $this->assertSame(7, DB::table('legacy_import_maps')->count());
        $next = DB::table('books')->insertGetId(['title' => 'New native record']);
        $this->assertGreaterThanOrEqual($source->manifestData()['high_water']['books'], $next);
    }

    public function test_collisions_require_every_source_record_to_have_an_explicit_resolution(): void
    {
        $source = new LegacyFixture;
        $row = $source->data['books'][5];
        $row['id'] = 6;
        $row['slug'] = 'SYNTHETIC';
        $source->data['books'][6] = $row;
        $data = $source->manifestData();
        $importer = new Importer(DB::connection(), LegacyFixture::KEY, $source);
        try {
            $importer->inspect($source, new Manifest($data));
            $this->fail('Slug collision accepted.');
        } catch (ImportFailure) {
            $this->assertSame(0, DB::table('books')->count());
        }
        $data['slug_resolutions'] = ['books' => [5 => 'synthetic', 6 => 'synthetic-archive']];
        $importer->run($source, new Manifest($data));
        $this->assertSame('synthetic-archive', DB::table('books')->where('id', 6)->value('slug'));
    }

    public function test_unsafe_connection_configuration_is_rejected_before_querying(): void
    {
        $safe = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '33999', 'database' => 'source_fixture', 'username' => 'reader_fixture', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true];
        $target = [...$safe, 'database' => 'target_fixture', 'username' => 'writer_fixture'];
        $approval = ['source' => [...array_intersect_key($safe, array_flip(['host', 'port', 'database', 'username'])), 'server_hostname' => 'fixture', 'server_port' => '3306', 'principal' => 'reader_fixture@%'],
            'target' => [...array_intersect_key($target, array_flip(['host', 'port', 'database', 'username'])), 'server_hostname' => 'fixture', 'server_port' => '3306', 'principal' => 'writer_fixture@%']];
        $guard = new ConnectionGuard;
        $guard->configurations('source_fixture', $safe, 'target_fixture', $target, $approval);
        foreach (['source', 'target'] as $role) {
            $remoteApproval = $approval;
            $remoteApproval[$role]['host'] = '192.0.2.20';
            $remoteSource = $role === 'source' ? [...$safe, 'host' => '192.0.2.20'] : $safe;
            $remoteTarget = $role === 'target' ? [...$target, 'host' => '192.0.2.20'] : $target;
            try {
                $guard->configurations('source_fixture', $remoteSource, 'target_fixture', $remoteTarget, $remoteApproval);
                $this->fail('Explicit allowlist must not bypass the unimplemented remote TLS transport.');
            } catch (ImportFailure $failure) {
                $this->assertStringContainsString('unsafe_connection_identity', $failure->getMessage());
            }
        }
        foreach ([['url' => 'synthetic-secret-sentinel'], ['driver' => 'sqlite'], ['username' => 'root'], ['host' => 'localhost'], ['host' => '192.0.2.20'], ['read' => ['host' => '127.0.0.2']], ['direct' => ['host' => '127.0.0.2']], ['database' => 'target_fixture'], ['timezone' => '+01:00'], ['modes' => ['NO_ENGINE_SUBSTITUTION']], ['engine' => 'MyISAM']] as $unsafe) {
            try {
                $guard->configurations('source_fixture', array_replace($safe, $unsafe), 'target_fixture', $target, $approval);
                $this->fail('Unsafe connection accepted.');
            } catch (ImportFailure $failure) {
                $this->assertStringNotContainsString('synthetic-secret-sentinel', $failure->getMessage());
            }
        }
    }
}
