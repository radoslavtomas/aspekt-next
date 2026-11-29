<?php

namespace App\Support\LegacyImport;

use Illuminate\Database\Connection;

final class Importer
{
    public function __construct(
        private readonly Connection $target,
        private readonly string $hmacKey,
        private readonly RichContentTransformer $content,
        private readonly ?\Closure $failure = null,
    ) {
        if (strlen($hmacKey) < 32) {
            throw new ImportFailure('private_hmac_key_required');
        }
        $target->disableQueryLog();
    }

    /** Read-only reconciliation. No checkpoints, exceptions or run records are written.
     * @return array<string, mixed>
     */
    public function inspect(Source $source, Manifest $manifest): array
    {
        try {
            $plan = $this->prepare($source, $manifest);

            return $this->report($plan);
        } catch (ImportFailure $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw new ImportFailure('preflight_failed');
        }
    }

    public function run(Source $source, Manifest $manifest, ?int $resumeRunId = null): int
    {
        $locked = false;
        $runId = null;
        try {
            $this->sourceBoundary($source);
            if ($this->target->getDriverName() !== 'sqlite') {
                if ($this->target->transactionLevel() !== 0) {
                    throw new ImportFailure('ddl_requires_no_outer_transaction');
                }
                $locked = (int) $this->target->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$this->lockName()])->acquired === 1;
                if (! $locked) {
                    throw new ImportFailure('writer_already_active');
                }
            }
            $plan = $this->prepare($source, $manifest);
            $previous = $this->target->table('legacy_import_runs')->where('source_namespace', $manifest->data['namespace'])->first();
            $this->assertExecution($source, $locked);
            if ($previous && $previous->status === 'completed') {
                if ($resumeRunId !== null && $resumeRunId !== (int) $previous->id) {
                    throw new ImportFailure('resume_identity');
                }

                return (int) $previous->id;
            }
            if ($previous) {
                if ($resumeRunId !== (int) $previous->id) {
                    throw new ImportFailure('explicit_stale_resume_required');
                }
                $runId = (int) $previous->id;
            } else {
                if ($resumeRunId !== null) {
                    throw new ImportFailure('resume_identity');
                }
                $runId = $this->target->table('legacy_import_runs')->insertGetId([
                    'source_namespace' => $manifest->data['namespace'],
                    'active_namespace' => $manifest->data['namespace'],
                    'snapshot_digest' => $manifest->data['snapshot_digest'],
                    'policy_digest' => $plan['policy_digest'],
                    'inventory_digest' => $plan['inventory_digest'],
                    'committed_digest' => $this->digest(['checkpoints' => [], 'maps' => [], 'exceptions' => []]),
                    'policy_version' => Registry::VERSION,
                    'schema_version' => Registry::SCHEMA,
                    'session_timezone' => '+00:00',
                    'approval_ref' => $manifest->data['approval_ref'],
                    'status' => 'running', 'stage' => 'dml',
                    'checkpoints' => '{}', 'counts' => '{}',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->target->table('legacy_import_runs')->where('id', $runId)->update(['status' => 'running']);
            foreach (Registry::tables() as $table) {
                if (in_array($table, ['orders', 'order_items', 'order_comments'], true)) {
                    continue;
                }
                foreach (array_chunk(array_keys($plan['source'][$table]), 100) as $ids) {
                    $this->assertExecution($source, $locked);
                    $this->target->transaction(function () use ($plan, $manifest, $runId, $table, $ids, $source, $locked): void {
                        foreach ($ids as $id) {
                            $this->persist($plan, $manifest, $runId, $table, $id);
                        }
                        $this->checkpoint($runId, $table, $ids[array_key_last($ids)]);
                        $this->assertExecution($source, $locked);
                    });
                    $this->inject('after_batch_commit', $table, $ids[array_key_last($ids)]);
                }
            }
            foreach ($plan['source']['orders'] as $id => $order) {
                $this->assertExecution($source, $locked);
                $this->target->transaction(function () use ($plan, $manifest, $runId, $id, $source, $locked): void {
                    $this->persist($plan, $manifest, $runId, 'orders', $id);
                    foreach (['order_items', 'order_comments'] as $table) {
                        foreach ($plan['source'][$table] as $childId => $child) {
                            if ($child['order_id'] === $id) {
                                $this->persist($plan, $manifest, $runId, $table, $childId);
                            }
                        }
                    }
                    $this->checkpoint($runId, 'orders', $id);
                    $this->inject('before_aggregate_commit', 'orders', $id);
                    $this->assertExecution($source, $locked);
                });
            }
            $this->assertExecution($source, $locked);
            $this->target->table('legacy_import_runs')->where('id', $runId)->update(['stage' => 'sequences']);
            $this->inject('before_sequences', '', 0);
            // DDL is intentionally separate from DML. Repeating AUTO_INCREMENT is idempotent.
            foreach (Registry::tables() as $table) {
                $this->assertExecution($source, $locked);
                $next = max(Canonical::integer($manifest->data['high_water'][$table]), Canonical::integer($this->target->table($table)->max('id') ?? 0) + 1);
                if ($this->target->getDriverName() === 'sqlite') {
                    if ($this->target->table('sqlite_sequence')->where('name', $table)->exists()) {
                        $this->target->table('sqlite_sequence')->where('name', $table)->update(['seq' => $next - 1]);
                    } else {
                        $this->target->table('sqlite_sequence')->insert(['name' => $table, 'seq' => $next - 1]);
                    }
                } else {
                    $this->target->statement("ALTER TABLE `{$table}` AUTO_INCREMENT = {$next}");
                }
                $this->inject('after_sequence_ddl', $table, 0);
                $this->assertExecution($source, $locked);
                $this->checkpoint($runId, 'sequence:'.$table, $next);
            }
            $this->assertExecution($source, $locked);
            $this->target->table('legacy_import_runs')->where('id', $runId)->update([
                'status' => 'completed', 'stage' => 'reconciled', 'active_namespace' => null,
                'counts' => Canonical::encode($this->report($plan)), 'updated_at' => now(),
            ]);

            return $runId;
        } catch (\Throwable $failure) {
            if ($runId !== null) {
                try {
                    if ($locked) {
                        $this->assertWriterLock();
                    }
                    $this->target->table('legacy_import_runs')->where('id', $runId)->update(['status' => 'interrupted', 'updated_at' => now()]);
                } catch (\Throwable) {
                    // Never log a driver exception, SQL bindings or a model payload.
                }
            }
            if ($failure instanceof ImportFailure) {
                throw $failure;
            }
            throw new ImportFailure('execution_failed');
        } finally {
            if ($locked) {
                try {
                    $this->target->selectOne('SELECT RELEASE_LOCK(?) AS released', [$this->lockName()]);
                } catch (\Throwable) {
                    // A lost connection releases its server lock; never expose driver details.
                }
            }
        }
    }

    private function lockName(): string
    {
        return 'legacy-import:'.substr(hash('sha256', $this->target->getDatabaseName()), 0, 48);
    }

    private function assertExecution(Source $source, bool $locked): void
    {
        if ($source instanceof DatabaseSource) {
            $source->assertLive();
        }
        if ($locked) {
            $this->assertWriterLock();
        }
    }

    private function assertWriterLock(): void
    {
        $lock = $this->target->selectOne('SELECT IS_USED_LOCK(?) AS owner, CONNECTION_ID() AS current_session', [$this->lockName()]);
        if ($lock->owner === null || (string) $lock->owner !== (string) $lock->current_session) {
            throw new ImportFailure('writer_lock_session_lost');
        }
    }

    private function sourceBoundary(Source $source): void
    {
        if ($source instanceof DatabaseSource) {
            $source->assertTarget($this->target);

            return;
        }
        if (! app()->environment('testing') || getenv('ASPEKT_TEST_ISOLATION') !== '1'
            || ! in_array($this->target->getDatabaseName(), [':memory:', 'aspekt_test'], true)) {
            throw new ImportFailure('synthetic_source_test_only');
        }
    }

    /** @return array<string, mixed> */
    private function prepare(Source $source, Manifest $manifest): array
    {
        $this->sourceBoundary($source);
        if ($source instanceof DatabaseSource) {
            $source->verifyTimezone($manifest);
        }
        $m = $manifest->data;
        if ($this->content->version() === 'unapproved' || $this->content->version() !== $m['transformer_version']) {
            throw new ImportFailure('rich_content_adapter_unapproved');
        }
        $rows = [];
        foreach (Registry::tables() as $table) {
            $rows[$table] = [];
            foreach ($source->rows($table) as $raw) {
                $row = Canonical::row($table, $raw);
                $id = $row['id'];
                if (isset($rows[$table][$id]) || $id === PHP_INT_MAX) {
                    throw new ImportFailure('source_identity_collision');
                }
                $rows[$table][$id] = $row;
            }
            ksort($rows[$table], SORT_NUMERIC);
            if (Canonical::integer($m['high_water'][$table]) <= ($rows[$table] ? max(array_keys($rows[$table])) : 0)) {
                throw new ImportFailure('high_water_below_retained_id');
            }
        }
        if ($source instanceof DatabaseSource && $this->digest($source->highWater()) !== $this->digest(array_map(Canonical::integer(...), $m['high_water']))) {
            throw new ImportFailure('source_high_water_changed');
        }
        $inventory = $this->digest($rows);
        if (! hash_equals($m['inventory_hmac'], $inventory)) {
            throw new ImportFailure('source_inventory_changed');
        }
        $policy = $this->digest($manifest->policy());
        foreach ($this->target->table('legacy_import_runs')->get() as $run) {
            if ($run->source_namespace !== $m['namespace'] || $run->policy_digest !== $policy || $run->inventory_digest !== $inventory
                || $run->snapshot_digest !== $m['snapshot_digest'] || $run->schema_version !== Registry::SCHEMA
                || $run->policy_version !== Registry::VERSION || $run->approval_ref !== $m['approval_ref']
                || $run->session_timezone !== '+00:00') {
                throw new ImportFailure('source_or_policy_drift');
            }
            $checkpoints = json_decode($run->checkpoints, true, 512, JSON_THROW_ON_ERROR);
            if ($run->committed_digest !== $this->controlDigest((int) $run->id, $checkpoints)) {
                throw new ImportFailure('committed_control_ledger_drift');
            }
            if ($run->status === 'completed') {
                foreach (Registry::tables() as $table) {
                    $count = $this->target->table('legacy_import_maps')->where('last_run_id', $run->id)->where('source_table', $table)->count();
                    if ($count !== count($rows[$table])) {
                        throw new ImportFailure('completed_source_coverage_missing');
                    }
                }
            }
        }
        if (array_diff(array_keys($rows['navigations']), array_keys($m['navigation_keys'])) || array_diff(array_keys($m['navigation_keys']), array_keys($rows['navigations']))) {
            throw new ImportFailure('navigation_manifest_incomplete');
        }
        foreach (['page_keys' => 'pages', 'book_dates' => 'books'] as $policyKey => $table) {
            if (array_diff(array_keys($m[$policyKey]), array_keys($rows[$table]))) {
                throw new ImportFailure('unused_resolution_binding');
            }
        }
        foreach ($m['slug_resolutions'] as $table => $resolutions) {
            if (array_diff(array_keys($resolutions), array_keys($rows[$table]))) {
                throw new ImportFailure('unused_resolution_binding');
            }
        }
        foreach ($m['authors'] as $targetId) {
            if (! $this->target->table('users')->where('id', $targetId)->exists()) {
                throw new ImportFailure('approved_author_missing');
            }
        }
        $targets = [];
        $exceptions = [];
        foreach ($rows as $table => $tableRows) {
            $targets[$table] = [];
            foreach ($tableRows as $id => $row) {
                $orphan = false;
                foreach (Registry::foreignKeys($table) as $column => $parent) {
                    if ($row[$column] !== null && ! isset($rows[$parent][$row[$column]])) {
                        $orphan = true;
                    }
                }
                if ($orphan) {
                    if (! Registry::isPivot($table) || ! isset($m['exceptions'][$table][$id])) {
                        throw new ImportFailure('unapproved_orphan');
                    }
                    $exceptions[$table][$id] = $m['exceptions'][$table][$id];
                    $targets[$table][$id] = null;

                    continue;
                }
                if (isset($m['exceptions'][$table][$id])) {
                    throw new ImportFailure('exception_not_an_orphan');
                }
                if (array_key_exists('user_id', $row)) {
                    $row['legacy_user_id'] = $row['user_id'];
                    $row['user_id'] = $m['authors'][$row['user_id']] ?? null;
                }
                if ($table === 'navigations') {
                    $row['section_key'] = $m['navigation_keys'][$id];
                }
                if ($table === 'pages') {
                    $row['page_key'] = $m['page_keys'][$id] ?? null;
                }
                if ($table === 'books') {
                    $row['published_at'] = $m['book_dates'][$id] ?? null;
                    if ($row['published'] && $row['published_at'] === null) {
                        if ($m['book_date_policy'] !== 'created_at' || $row['created_at'] === null) {
                            throw new ImportFailure('book_publication_approval_required');
                        }
                        $row['published_at'] = $row['created_at'];
                    }
                }
                if ($table === 'settings' && ! isset($m['settings_keys'][$row['key']])) {
                    throw new ImportFailure('setting_classification_required');
                }
                if ($table === 'blogs' && $row['published'] && $row['publish_at'] === null) {
                    throw new ImportFailure('published_blog_schedule_missing');
                }
                if ($table === 'order_items') {
                    if ($row['book_id'] === null) {
                        throw new ImportFailure('historical_book_provenance_required');
                    }
                    $row['legacy_book_id'] = $row['book_id'];
                    $row['book_id'] = isset($rows['books'][$row['book_id']]) ? $row['book_id'] : null;
                }
                if ($table === 'orders') {
                    if (! $m['pii_policy']['retain_host']) {
                        $row['host'] = null;
                    }
                    if (! array_filter($rows['order_statuses'], fn ($status) => $status['status'] === $row['order_status_id'])) {
                        throw new ImportFailure('order_status_reference');
                    }
                }
                if (isset($m['slug_resolutions'][$table][$id])) {
                    $row['slug'] = $m['slug_resolutions'][$table][$id];
                }
                foreach (Registry::richFields($table) as $column) {
                    if ($row[$column] !== null && $row[$column] !== '') {
                        $row[$column] = $this->content->transform($table, $column, $row[$column]);
                    }
                }
                $targets[$table][$id] = Canonical::row($table, $row, true);
            }
        }
        foreach ($m['exceptions'] as $table => $resolutions) {
            if (array_diff(array_keys($resolutions), array_keys($exceptions[$table] ?? []))) {
                throw new ImportFailure('unused_exception_approval');
            }
        }
        $this->validateKeys($rows, $targets, $manifest);
        $this->validateTotals($rows);
        $this->validateTarget($rows, $targets, $manifest);
        if ($source instanceof DatabaseSource) {
            $source->assertLive();
        }

        return ['source' => $rows, 'target' => $targets, 'exceptions' => $exceptions, 'inventory_digest' => $inventory, 'policy_digest' => $policy];
    }

    /** @param array<string, mixed> $rows
     * @param  array<string, mixed>  $targets
     */
    private function validateKeys(array $rows, array $targets, Manifest $manifest): void
    {
        foreach (['books', 'blogs', 'events', 'people'] as $table) {
            $original = [];
            $final = [];
            foreach ($rows[$table] as $id => $row) {
                if ($row['slug'] !== null) {
                    $scope = $table === 'blogs' ? $row['blog_type_id'].':' : '';
                    $original[$scope.$this->weight($row['slug'])][] = $id;
                }
                $target = $targets[$table][$id];
                if ($target['slug'] !== null) {
                    $scope = $table === 'blogs' ? $target['blog_type_id'].':' : '';
                    $key = $scope.$this->weight($target['slug']);
                    if (isset($final[$key])) {
                        throw new ImportFailure('unresolved_slug_collision');
                    }
                    $final[$key] = true;
                }
            }
            foreach ($original as $ids) {
                if (count($ids) > 1 && array_diff($ids, array_keys($manifest->data['slug_resolutions'][$table] ?? []))) {
                    throw new ImportFailure('per_record_slug_approval_required');
                }
            }
        }
        foreach ($targets as $table => $tableRows) {
            $seen = [];
            foreach ($tableRows as $row) {
                if ($row === null) {
                    continue;
                }
                $keys = match ($table) {
                    'navigations' => [[$row['section_key']]],
                    'pages' => $row['page_key'] === null ? [] : [[$row['page_key']]],
                    'settings', 'translations' => [[$row['key']]],
                    'order_statuses' => [[$row['status']]],
                    'order_countries' => [[$row['country_iso_code_2']], [$row['country_iso_code_3']]],
                    'categories' => [[$row['navigation_id'], $row['url']]],
                    default => Registry::isPivot($table) ? [array_map(fn ($field) => $row[$field], array_keys(Registry::foreignKeys($table)))] : [],
                };
                foreach ($keys as $i => $parts) {
                    $key = $i.':'.Canonical::encode(array_map(fn ($v) => is_string($v) ? $this->weight($v) : $v, $parts));
                    if (isset($seen[$key])) {
                        throw new ImportFailure('unique_key_collision');
                    }
                    $seen[$key] = true;
                }
            }
        }
    }

    private function weight(string $value): string
    {
        if ($this->target->getDriverName() === 'sqlite') {
            return mb_strtolower($value);
        }

        return $this->target->selectOne('SELECT HEX(WEIGHT_STRING(CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci)) AS weight', [$value])->weight;
    }

    /** @param array<string, mixed> $rows */
    private function validateTotals(array $rows): void
    {
        $totals = [];
        foreach ($rows['order_items'] as $line) {
            if ($line['price'] === null || $line['qty'] === null || $line['price'] > intdiv(PHP_INT_MAX, $line['qty'])) {
                throw new ImportFailure('money_overflow');
            }
            $amount = $line['price'] * $line['qty'];
            $total = $totals[$line['order_id']] ?? 0;
            if ($total > PHP_INT_MAX - $amount) {
                throw new ImportFailure('money_overflow');
            }
            $totals[$line['order_id']] = $total + $amount;
        }
        foreach ($rows['orders'] as $id => $order) {
            if (! isset($totals[$id]) || $totals[$id] !== $order['order_total']) {
                throw new ImportFailure('order_subtotal_mismatch');
            }
        }
    }

    /** @param array<string, mixed> $rows
     * @param  array<string, mixed>  $targets
     */
    private function validateTarget(array $rows, array $targets, Manifest $manifest): void
    {
        $mapped = [];
        foreach ($this->target->table('legacy_import_maps')->get() as $map) {
            $table = $map->source_table;
            $id = Canonical::integer($map->source_key);
            if ($map->source_namespace !== $manifest->data['namespace'] || ! isset($rows[$table][$id]) || $map->source_digest !== $this->digest($rows[$table][$id])) {
                throw new ImportFailure('mapped_source_drift');
            }
            if ($map->disposition === 'quarantine') {
                if ($targets[$table][$id] !== null || $map->target_table !== null || $map->target_key !== null) {
                    throw new ImportFailure('disposition_drift');
                }
                $exception = $this->target->table('legacy_import_exceptions')->where('run_id', $map->last_run_id)->where('source_table', $table)->where('source_key', (string) $id)->first();
                $approval = $manifest->data['exceptions'][$table][$id] ?? null;
                if (! $exception || ! $approval || $exception->disposition !== 'quarantine'
                    || $exception->reason !== 'missing_pivot_endpoint' || $exception->approval_ref !== $approval['approval_ref']) {
                    throw new ImportFailure('exception_ledger_drift');
                }

                continue;
            }
            if ($map->target_table !== $table || (int) $map->target_key !== $id || $targets[$table][$id] === null) {
                throw new ImportFailure('mapping_drift');
            }
            $target = $this->target->table($table)->where('id', $id)->first(Registry::targetColumns($table));
            if (! $target || $map->target_digest !== $this->digest(Canonical::row($table, (array) $target, true))
                || $map->target_digest !== $this->digest($targets[$table][$id])) {
                throw new ImportFailure('target_drift');
            }
            $mapped[$table][$id] = true;
        }
        foreach (Registry::tables() as $table) {
            foreach ($this->target->table($table)->select('id')->get() as $row) {
                if (! isset($mapped[$table][$row->id])) {
                    throw new ImportFailure('unexpected_target_domain_rows');
                }
            }
        }
    }

    /** @param array<string, mixed> $plan */
    private function persist(array $plan, Manifest $manifest, int $runId, string $table, int $id): void
    {
        if ($this->target->table('legacy_import_maps')->where('source_namespace', $manifest->data['namespace'])->where('source_table', $table)->where('source_key', (string) $id)->exists()) {
            return;
        }
        $row = $plan['target'][$table][$id];
        $targetDigest = null;
        if ($row !== null) {
            $stored = $row;
            if ($table === 'books' && $stored['eshop_links'] !== null) {
                $stored['eshop_links'] = Canonical::encode($stored['eshop_links']);
            }
            $this->target->table($table)->insert($stored);
            $actual = $this->target->table($table)->where('id', $id)->first(Registry::targetColumns($table));
            $targetDigest = $this->digest(Canonical::row($table, (array) $actual, true));
            if ($targetDigest !== $this->digest($row)) {
                throw new ImportFailure('target_storage_changed_value');
            }
        } else {
            $this->target->table('legacy_import_exceptions')->insert([
                'run_id' => $runId, 'source_table' => $table, 'source_key' => (string) $id,
                'reason' => 'missing_pivot_endpoint', 'disposition' => 'quarantine',
                'approval_ref' => $plan['exceptions'][$table][$id]['approval_ref'],
            ]);
        }
        $this->target->table('legacy_import_maps')->insert([
            'source_namespace' => $manifest->data['namespace'], 'source_table' => $table, 'source_key' => (string) $id,
            'target_table' => $row === null ? null : $table, 'target_key' => $row === null ? null : $id,
            'source_digest' => $this->digest($plan['source'][$table][$id]), 'target_digest' => $targetDigest,
            'disposition' => $row === null ? 'quarantine' : 'imported', 'last_run_id' => $runId,
        ]);
        $this->inject('after_row', $table, $id);
    }

    private function checkpoint(int $runId, string $stage, int $id): void
    {
        $run = $this->target->table('legacy_import_runs')->where('id', $runId)->lockForUpdate()->first();
        $checkpoints = json_decode($run->checkpoints, true, 512, JSON_THROW_ON_ERROR);
        $checkpoints[$stage] = $id;
        $counts = $this->target->table('legacy_import_maps')->where('last_run_id', $runId)->count();
        $this->target->table('legacy_import_runs')->where('id', $runId)->update([
            'checkpoints' => Canonical::encode($checkpoints), 'counts' => Canonical::encode(['mapped' => $counts]),
            'committed_digest' => $this->controlDigest($runId, $checkpoints), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $checkpoints */
    private function controlDigest(int $runId, array $checkpoints): string
    {
        $maps = [];
        foreach ($this->target->table('legacy_import_maps')->where('last_run_id', $runId)->orderBy('source_table')->orderBy('source_key')->get() as $map) {
            $data = (array) $map;
            foreach (['id', 'target_key', 'last_run_id'] as $key) {
                $data[$key] = $data[$key] === null ? null : Canonical::integer($data[$key]);
            }
            $maps[] = $data;
        }
        $exceptions = [];
        foreach ($this->target->table('legacy_import_exceptions')->where('run_id', $runId)->orderBy('source_table')->orderBy('source_key')->get() as $exception) {
            $data = (array) $exception;
            foreach (['id', 'run_id'] as $key) {
                $data[$key] = Canonical::integer($data[$key]);
            }
            $exceptions[] = $data;
        }

        return $this->digest(['checkpoints' => $checkpoints, 'maps' => $maps, 'exceptions' => $exceptions]);
    }

    private function inject(string $stage, string $table, int $id): void
    {
        if ($this->failure !== null) {
            ($this->failure)($stage, $table, $id);
        }
    }

    private function digest(mixed $value): string
    {
        return hash_hmac('sha256', Canonical::encode($value), $this->hmacKey);
    }

    /** @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function report(array $plan): array
    {
        $report = ['source' => [], 'canonical' => [], 'quarantine' => []];
        foreach (Registry::tables() as $table) {
            $report['source'][$table] = count($plan['source'][$table]);
            $report['quarantine'][$table] = count($plan['exceptions'][$table] ?? []);
            $report['canonical'][$table] = $report['source'][$table] - $report['quarantine'][$table];
        }

        return $report;
    }
}
