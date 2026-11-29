<?php

namespace App\Console\Commands;

use App\Support\LegacyImport\DatabaseSource;
use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use App\Support\LegacyImport\RichContentTransformer;
use App\Support\LegacyImport\UnapprovedRichContent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class LegacyImport extends Command
{
    protected $signature = 'legacy:import
        {--source= : Explicit approved read-only connection name}
        {--target= : Explicit approved target connection name}
        {--manifest= : Private approved JSON manifest file}
        {--dry-run : Explicit nonwriting inspection (the default)}
        {--write : Apply approved rows; never migrates or restores SQL}
        {--confirm= : Exact operator approval reference}
        {--approved-snapshot= : Exact approved snapshot reference}
        {--approved-policy= : Exact approved policy version}
        {--approved-retention= : Exact approved retention reference}
        {--resume= : Explicit interrupted run ID}
        {--approve-stale-resume : Confirm the previous writer has stopped}';

    protected $description = 'Private, default-read-only legacy database inspection/import (runtime approvals required)';

    public function handle(): int
    {
        $source = null;
        try {
            if (! app()->runningInConsole() || config('legacy_import.enabled') !== true || app()->configurationIsCached()
                || (app()->environment('production') && config('legacy_import.allow_production') !== true)) {
                throw new ImportFailure('runtime_disabled');
            }
            if ($this->option('write') && $this->option('dry-run')) {
                throw new ImportFailure('conflicting_modes');
            }
            $sourceName = $this->option('source');
            $targetName = $this->option('target');
            if (! is_string($sourceName) || ! is_string($targetName)
                || ! preg_match('/^[a-z][a-z0-9_]{1,49}$/D', $sourceName) || ! preg_match('/^[a-z][a-z0-9_]{1,49}$/D', $targetName)) {
                throw new ImportFailure('explicit_connections_required');
            }
            $manifest = $this->manifest();
            $resume = null;
            if ($this->option('resume') !== null) {
                $resume = filter_var($this->option('resume'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($resume === false || ! $this->option('write') || ! $this->option('approve-stale-resume')) {
                    throw new ImportFailure('explicit_stale_resume_required');
                }
            } elseif ($this->option('approve-stale-resume')) {
                throw new ImportFailure('resume_identity');
            }
            if ($this->option('write')) {
                if (config('legacy_import.write_enabled') !== true
                    || $this->option('confirm') !== $manifest->data['approval_ref']
                    || $this->option('approved-snapshot') !== $manifest->data['snapshot_approval_ref']
                    || $this->option('approved-policy') !== $manifest->data['policy_version']
                    || $this->option('approved-retention') !== $manifest->data['pii_policy']['approval_ref']) {
                    throw new ImportFailure('write_approvals_required');
                }
            }
            $key = config('legacy_import.hmac_key');
            if (! is_string($key) || strlen($key) < 32) {
                throw new ImportFailure('private_hmac_key_required');
            }
            // No testing/SQLite/array-source override exists in this command.
            $source = new DatabaseSource($sourceName, $targetName, config('legacy_import.connections', []));
            $content = app()->bound(RichContentTransformer::class) ? app(RichContentTransformer::class) : new UnapprovedRichContent;
            $importer = new Importer(DB::connection($targetName), $key, $content);
            if ($this->option('write')) {
                $id = $importer->run($source, $manifest, $resume);
                $this->info('Import reconciled. Private run ID: '.$id);
            } else {
                $report = $importer->inspect($source, $manifest);
                $this->info('Read-only inspection. No target rows or metadata were written.');
                foreach ($report['source'] as $table => $count) {
                    $this->line($table.': source='.$count.' canonical='.$report['canonical'][$table].' quarantine='.$report['quarantine'][$table]);
                }
            }

            return self::SUCCESS;
        } catch (ImportFailure $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('Legacy import blocked: invalid_input_or_execution_failed');

            return self::FAILURE;
        } finally {
            if ($source !== null) {
                try {
                    $source->close();
                } catch (\Throwable) {
                    // Never report raw database diagnostics.
                }
            }
        }
    }

    private function manifest(): Manifest
    {
        $path = $this->option('manifest');
        if (! is_string($path) || is_link($path) || ! is_file($path) || ! is_readable($path)
            || filesize($path) > 1048576 || (fileperms($path) & 0077) !== 0
            || (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid())) {
            throw new ImportFailure('private_manifest_required');
        }
        try {
            $data = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new ImportFailure('manifest_json');
        }
        if (! is_array($data) || array_is_list($data)) {
            throw new ImportFailure('manifest_object');
        }

        return new Manifest($data);
    }
}
