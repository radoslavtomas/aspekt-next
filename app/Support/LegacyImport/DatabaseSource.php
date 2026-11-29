<?php

namespace App\Support\LegacyImport;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

final class DatabaseSource implements Source
{
    private readonly Connection $source;

    private readonly Connection $target;

    private readonly SessionFence $sourceSession;

    private readonly SessionFence $targetSession;

    private bool $open = false;

    /** @param array<string, mixed> $approval */
    public function __construct(string $sourceName, string $targetName, array $approval)
    {
        $guard = new ConnectionGuard;
        $sourceConfig = config('database.connections.'.$sourceName);
        $targetConfig = config('database.connections.'.$targetName);
        if (! is_array($sourceConfig) || ! is_array($targetConfig)) {
            throw new ImportFailure('named_connections_required');
        }
        $guard->configurations($sourceName, $sourceConfig, $targetName, $targetConfig, $approval);
        try {
            $this->source = DB::connection($sourceName);
            $this->target = DB::connection($targetName);
            $guard->configurations($sourceName, $this->source->getConfig(), $targetName, $this->target->getConfig(), $approval);
            $this->sourceSession = new SessionFence($this->source);
            $this->targetSession = new SessionFence($this->target);
            $guard->effective($this->source, $approval['source'], true);
            $guard->effective($this->target, $approval['target'], false);
            $guard->transactionalTables($this->source, Registry::tables());
            $guard->transactionalTables($this->target, [...Registry::tables(), 'legacy_import_runs', 'legacy_import_maps', 'legacy_import_exceptions']);
            $this->source->statement("SET SESSION time_zone = '+00:00'");
            $this->target->statement("SET SESSION time_zone = '+00:00'");
            $this->sourceSession->assertLive();
            $this->targetSession->assertLive();
            // Enforce a consistent read-only snapshot as well as SELECT-only source grants.
            $this->source->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->source->statement('SET SESSION TRANSACTION READ ONLY');
            $this->source->beginTransaction();
            $this->open = true;
        } catch (ImportFailure $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw new ImportFailure('source_connection_failed');
        }
    }

    public function verifyTimezone(Manifest $manifest): void
    {
        if ($manifest->data['timezone'] !== 'UTC' || $manifest->data['export_timezone'] !== 'UTC') {
            throw new ImportFailure('timezone_conversion_adapter_required');
        }
        $this->assertLive();
    }

    public function assertLive(): void
    {
        $this->sourceSession->assertLive();
        $this->targetSession->assertLive();
        if (! $this->open || $this->source->transactionLevel() !== 1 || ! $this->source->getPdo()->inTransaction()) {
            throw new ImportFailure('source_snapshot_session_lost');
        }
    }

    public function assertTarget(Connection $target): void
    {
        if (! $this->open || $target !== $this->target) {
            throw new ImportFailure('unapproved_target_connection');
        }
        $this->sourceSession->assertCurrent();
        $this->targetSession->assertCurrent();
    }

    public function rows(string $table): iterable
    {
        $columns = Registry::sourceColumns($table);
        try {
            $definitions = $this->source->getSchemaBuilder()->getColumns($table);
            $actual = array_column($definitions, 'name');
            if (array_diff($actual, $columns) || array_diff($columns, $actual)) {
                throw new ImportFailure('source_schema_contract');
            }
            foreach ($definitions as $definition) {
                $column = $definition['name'];
                $types = match (true) {
                    Registry::isInteger($column) => ['bigint', 'int', 'integer', 'smallint', 'mediumint'],
                    Registry::isBoolean($column) => ['tinyint', 'boolean', 'bool'],
                    in_array($column, ['created_at', 'updated_at', 'publish_at'], true) => ['timestamp', 'datetime'],
                    in_array($column, ['date_start', 'date_end'], true) => ['date'],
                    in_array($column, ['time_start', 'time_end'], true) => ['time'],
                    $column === 'eshop_links' => ['json', 'longtext'],
                    default => ['varchar', 'char', 'text', 'mediumtext', 'longtext'],
                };
                if (! in_array(strtolower($definition['type_name']), $types, true)) {
                    throw new ImportFailure('source_type_contract');
                }
            }
            foreach ($this->source->table($table)->select($columns)->orderBy('id')->cursor() as $row) {
                yield (array) $row;
            }
        } catch (ImportFailure $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw new ImportFailure('source_read_failed');
        }
    }

    /** @return array<string, int> */
    public function highWater(): array
    {
        $result = [];
        foreach (Registry::tables() as $table) {
            $row = $this->source->selectOne('SELECT AUTO_INCREMENT AS next_id FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$this->source->getDatabaseName(), $table]);
            if (! $row || $row->next_id === null) {
                throw new ImportFailure('source_sequence_missing');
            }
            $result[$table] = Canonical::integer($row->next_id);
        }

        return $result;
    }

    public function close(): void
    {
        if ($this->open) {
            $this->source->rollBack();
            $this->open = false;
        }
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (\Throwable) {
            // No driver diagnostics or connection credentials leave this boundary.
        }
    }
}
