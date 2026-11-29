<?php

namespace Tests\Support;

use App\Support\LegacyImport\Canonical;
use App\Support\LegacyImport\Registry;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

final class LegacyDatabaseFixture
{
    public readonly LegacyFixture $fixture;

    /** @var array<string, mixed> */
    public readonly array $approval;

    private readonly Connection $writer;

    public function __construct(?LegacyFixture $fixture = null)
    {
        if (getenv('CI') !== 'true' || getenv('ASPEKT_TEST_ISOLATION') !== '1'
            || ! app()->environment('testing') || ! in_array(config('database.default'), ['mysql', 'mariadb'], true)
            || getenv('TEST_LEGACY_DB_HOST') !== '127.0.0.1' || getenv('TEST_LEGACY_DB_DATABASE') !== 'aspekt_legacy_test'
            || getenv('TEST_LEGACY_DB_USERNAME') !== 'aspekt_legacy_reader'
            || getenv('TEST_LEGACY_DB_WRITER_USERNAME') !== 'aspekt_legacy_writer'
            || getenv('TEST_LEGACY_DB_PORT') !== getenv('TEST_DB_PORT')
            || getenv('TEST_LEGACY_DB_CONNECTION') !== config('database.default')) {
            throw new \RuntimeException('Unsafe SQL source fixture configuration.');
        }
        $base = config('database.connections.'.config('database.default'));
        if ($base['database'] !== 'aspekt_test' || $base['host'] !== '127.0.0.1' || $base['username'] !== 'aspekt_test' || $base['url']) {
            throw new \RuntimeException('Unsafe target fixture configuration.');
        }
        $source = array_replace($base, [
            'database' => 'aspekt_legacy_test', 'username' => 'aspekt_legacy_reader',
            'password' => getenv('TEST_LEGACY_DB_PASSWORD'), 'url' => '', 'options' => [],
        ]);
        $writer = array_replace($source, [
            'username' => 'aspekt_legacy_writer', 'password' => getenv('TEST_LEGACY_DB_WRITER_PASSWORD'),
        ]);
        config([
            'database.connections.legacy_source' => $source,
            'database.connections.legacy_target' => $base,
            'database.connections.legacy_fixture_writer' => $writer,
        ]);
        foreach (['legacy_source', 'legacy_target', 'legacy_fixture_writer'] as $name) {
            DB::purge($name);
        }
        $this->writer = DB::connection('legacy_fixture_writer');
        $this->writer->statement("SET SESSION time_zone = '+00:00'");
        $identity = $this->writer->selectOne('SELECT @@hostname AS hostname, @@port AS port');
        $this->approval = [
            'source' => [
                'host' => '127.0.0.1', 'port' => (string) $source['port'], 'database' => 'aspekt_legacy_test', 'username' => 'aspekt_legacy_reader',
                'server_hostname' => $identity->hostname, 'server_port' => (string) $identity->port,
                'principal' => 'aspekt_legacy_reader@%',
            ],
            'target' => [
                'host' => '127.0.0.1', 'port' => (string) $base['port'], 'database' => 'aspekt_test', 'username' => 'aspekt_test',
                'server_hostname' => $identity->hostname, 'server_port' => (string) $identity->port,
                'principal' => 'aspekt_test@%',
            ],
        ];
        $this->fixture = $fixture ?? new LegacyFixture;
        $schema = $this->writer->getSchemaBuilder();
        foreach (Registry::tables() as $table) {
            // Only this fixed synthetic source schema is ever rebuilt; never the operational source.
            $schema->dropIfExists($table);
            $schema->create($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->charset = 'utf8mb4';
                $blueprint->collation = 'utf8mb4_unicode_ci';
                $blueprint->id();
                foreach (array_diff(Registry::sourceColumns($table), ['id']) as $column) {
                    match (true) {
                        Registry::isInteger($column) => $blueprint->bigInteger($column)->nullable(),
                        Registry::isBoolean($column) => $blueprint->boolean($column)->nullable(),
                        in_array($column, ['created_at', 'updated_at'], true) => $blueprint->timestamp($column)->nullable(),
                        $column === 'publish_at' => $blueprint->dateTime($column)->nullable(),
                        in_array($column, ['date_start', 'date_end'], true) => $blueprint->date($column)->nullable(),
                        in_array($column, ['time_start', 'time_end'], true) => $blueprint->time($column)->nullable(),
                        default => $blueprint->longText($column)->nullable(),
                    };
                }
            });
            foreach ($this->fixture->data[$table] as $row) {
                $this->writer->table($table)->insert($row);
            }
            $next = $this->fixture->manifestData()['high_water'][$table];
            $this->writer->statement("ALTER TABLE `{$table}` AUTO_INCREMENT = {$next}");
        }
    }

    /** @return array<string, mixed> */
    public function manifestData(): array
    {
        return $this->fixture->manifestData();
    }

    public function privateManifest(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'aspekt-synthetic-manifest-');
        chmod($path, 0600);
        file_put_contents($path, Canonical::encode($this->manifestData()));

        return $path;
    }

    public function close(): void
    {
        foreach (['legacy_source', 'legacy_target', 'legacy_fixture_writer'] as $name) {
            DB::purge($name);
        }
    }
}
