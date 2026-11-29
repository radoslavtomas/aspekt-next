<?php

namespace Tests\Feature\LegacyImportAssurance;

use App\Support\LegacyImport\DatabaseSource;
use App\Support\LegacyImport\ImportFailure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

class ConnectionBoundaryTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function unsafeConfigurations(): iterable
    {
        yield 'default source name' => ['default_source', 'explicit_uncached_connections_required'];
        yield 'default target name' => ['default_target', 'explicit_uncached_connections_required'];
        yield 'same connection name' => ['same_name', 'explicit_uncached_connections_required'];
        yield 'schema alias' => ['schema_alias', 'source_target_alias_ambiguity'];
        yield 'source URL' => ['url', 'ambiguous_connection_config'];
        yield 'read alias' => ['read', 'ambiguous_connection_config'];
        yield 'write alias' => ['write', 'ambiguous_connection_config'];
        yield 'socket override' => ['unix_socket', 'ambiguous_connection_config'];
        yield 'PDO options' => ['options', 'ambiguous_connection_config'];
        yield 'SQLite source' => ['sqlite', 'unsafe_connection_identity'];
        yield 'privileged principal' => ['root', 'unsafe_connection_identity'];
        yield 'hostname ambiguity' => ['hostname', 'unsafe_connection_identity'];
    }

    #[DataProvider('unsafeConfigurations')]
    public function test_real_database_source_and_cli_reject_unsafe_configuration_before_connection(string $mutation, string $classification): void
    {
        $sourceName = 'assurance_source';
        $targetName = 'assurance_target';
        $base = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'username' => 'synthetic_reader', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true, 'prefix' => ''];
        $source = [...$base, 'database' => 'aspekt_legacy_test'];
        $target = [...$base, 'database' => 'aspekt_test', 'username' => 'synthetic_writer'];
        $approval = [];
        foreach (['source' => $source, 'target' => $target] as $role => $configuration) {
            $approval[$role] = array_intersect_key($configuration, array_flip(['host', 'port', 'database', 'username'])) + ['server_hostname' => 'synthetic-engine', 'server_port' => '3306', 'principal' => $configuration['username'].'@%'];
        }
        switch ($mutation) {
            case 'default_source':
                $sourceName = config('database.default');
                break;
            case 'default_target':
                $targetName = config('database.default');
                break;
            case 'same_name':
                $targetName = $sourceName;
                break;
            case 'schema_alias':
                $source['database'] = $target['database'];
                $approval['source']['database'] = $target['database'];
                break;
            case 'sqlite':
                $source['driver'] = 'sqlite';
                break;
            case 'root':
                $source['username'] = 'root';
                break;
            case 'hostname':
                $source['host'] = 'localhost';
                break;
            default:
                $source[$mutation] = match ($mutation) {
                    'read', 'write' => ['host' => '127.0.0.2'],
                    'options' => [12 => true],
                    'url' => 'mysql://synthetic_reader@127.0.0.1/aspekt_legacy_test',
                    default => '/nonexistent-synthetic.sock',
                };
        }
        config(['database.connections.'.$sourceName => $source, 'database.connections.'.$targetName => $target]);
        config(['legacy_import.enabled' => true, 'legacy_import.hmac_key' => LegacyFixture::KEY, 'legacy_import.connections' => $approval]);
        DB::shouldReceive('connection')->never();
        try {
            new DatabaseSource($sourceName, $targetName, $approval);
            $this->fail('Unsafe source constructed a database connection.');
        } catch (ImportFailure $exception) {
            $this->assertSame('Legacy import blocked: '.$classification, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        $path = tempnam(sys_get_temp_dir(), 'aspekt-assurance-manifest-');
        try {
            chmod($path, 0600);
            file_put_contents($path, json_encode((new LegacyFixture)->manifestData(), JSON_THROW_ON_ERROR));
            $this->artisan('legacy:import', ['--source' => $sourceName, '--target' => $targetName, '--manifest' => $path])
                ->expectsOutputToContain('Legacy import blocked: '.$classification)
                ->assertFailed();
        } finally {
            unlink($path);
        }
    }
}
