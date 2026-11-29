<?php

namespace Tests\Feature\LegacyImportAssurance;

use App\Models\User;
use App\Support\LegacyImport\Canonical;
use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use App\Support\LegacyImport\Registry;
use App\Support\LegacyImport\UnapprovedRichContent;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

class ImporterAdversarialTest extends TestCase
{
    use DatabaseMigrations;

    public function test_full_22_group_fixture_inspects_without_any_target_writes_then_imports_without_auth_or_queue_changes(): void
    {
        $fixture = $this->fullFixture();
        User::factory()->create(['email' => 'fixture@example.invalid']);
        DB::table('cache')->insert(['key' => 'synthetic-import-sentinel', 'value' => 'unchanged', 'expiration' => 2147483647]);
        $before = $this->snapshot();
        $unexpectedSql = [];
        $observing = true;
        DB::listen(static function ($query) use (&$unexpectedSql, &$observing): void {
            if ($observing && ! preg_match('/^\s*(SELECT|SHOW|PRAGMA)\b/i', $query->sql)) {
                $unexpectedSql[] = $query->sql;
            }
        });
        $report = $this->importer($fixture)->inspect($fixture, $this->manifest($fixture));
        $observing = false;
        $this->assertSame([], $unexpectedSql, 'Dry-run must issue no write SQL, even writes rolled back before the final snapshot.');
        $this->assertSame($before, $this->snapshot(), 'Inspection must not write any domain, control, auth or infrastructure table.');
        foreach (Registry::tables() as $table) {
            $this->assertGreaterThanOrEqual(1, $report['canonical'][$table], $table);
        }
        $this->importer($fixture)->run($fixture, $this->manifest($fixture));
        foreach (Registry::tables() as $table) {
            $this->assertSame(count($fixture->data[$table]), DB::table($table)->count(), $table);
        }
        $after = $this->snapshot();
        foreach (array_diff(array_keys($before), [...Registry::tables(), 'legacy_import_runs', 'legacy_import_maps', 'legacy_import_exceptions']) as $table) {
            $this->assertSame($before[$table], $after[$table], $table.' must remain untouched');
        }
        $this->assertNull(DB::table('books')->value('user_id'), 'Matching synthetic email is not authorization to merge identities.');
        $this->assertSame(-7, DB::table('books')->value('legacy_user_id'));
        $this->assertNull(DB::table('events')->value('home_page'));
        $this->assertNull(DB::table('books')->value('pages'));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    /** @return iterable<string, array{string, string}> */
    public static function lateFailures(): iterable
    {
        yield 'second item' => ['after_row', 'order_items'];
        yield 'last comment' => ['after_row', 'order_comments'];
        yield 'aggregate checkpoint' => ['before_aggregate_commit', 'orders'];
    }

    #[DataProvider('lateFailures')]
    public function test_late_failure_rolls_back_header_all_children_maps_and_checkpoint_then_explicit_resume_is_idempotent(string $stageToFail, string $tableToFail): void
    {
        $fixture = $this->fullFixture();
        $manifest = $this->manifest($fixture);
        $injected = false;
        $fail = static function (string $stage, string $table, int $id) use ($stageToFail, $tableToFail, &$injected): void {
            if ($stage === $stageToFail && $table === $tableToFail && ($table !== 'order_items' || $id === 52)) {
                $injected = true;
                throw new \RuntimeException('synthetic-private@example.invalid SQL binding sentinel');
            }
        };
        $this->blocked(fn () => $this->importer($fixture, $fail)->run($fixture, $manifest), 'execution_failed');
        $this->assertTrue($injected);
        foreach (['orders', 'order_items', 'order_comments'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
            $this->assertSame(0, DB::table('legacy_import_maps')->where('source_table', $table)->count(), $table.' maps');
        }
        $run = DB::table('legacy_import_runs')->first();
        $this->assertSame('interrupted', $run->status);
        $this->assertArrayNotHasKey('orders', json_decode($run->checkpoints, true, flags: JSON_THROW_ON_ERROR));
        $this->blocked(fn () => $this->importer($fixture)->run($fixture, $manifest), 'explicit_stale_resume_required');
        $this->assertSame($run->id, $this->importer($fixture)->run($fixture, $manifest, $run->id));
        $this->assertSame(2, DB::table('order_items')->count());
        $this->assertSame(2, DB::table('order_comments')->count());
        $before = $this->snapshot();
        $this->assertSame($run->id, $this->importer($fixture)->run($fixture, $manifest));
        $this->assertSame($before, $this->snapshot(), 'Completed retry must not rewrite timestamps, maps or checkpoints.');
        $this->blocked(fn () => $this->importer($fixture)->run($fixture, $manifest, $run->id + 1), 'resume_identity');
    }

    public function test_both_missing_endpoints_and_duplicate_orphan_pairs_count_each_source_row_once(): void
    {
        $fixture = $this->fullFixture();
        foreach ([90, 91] as $id) {
            $fixture->add('book_category', ['id' => $id, 'book_id' => 999, 'category_id' => 999]);
        }
        $data = $this->manifestData($fixture);
        foreach ([90, 91] as $id) {
            $data['exceptions']['book_category'][$id] = ['disposition' => 'quarantine', 'approval_ref' => 'synthetic-orphan-'.$id];
        }
        $report = $this->importer($fixture)->inspect($fixture, new Manifest($data));
        $this->assertSame(3, $report['source']['book_category']);
        $this->assertSame(2, $report['quarantine']['book_category']);
        $this->assertSame(1, $report['canonical']['book_category']);
        $this->importer($fixture)->run($fixture, new Manifest($data));
        $this->assertSame(1, DB::table('book_category')->count());
        $this->assertSame(2, DB::table('legacy_import_exceptions')->count());
        $this->assertSame(3, DB::table('legacy_import_maps')->where('source_table', 'book_category')->count());
    }

    public function test_unknown_existing_target_id_aborts_without_control_or_domain_collateral(): void
    {
        $fixture = new LegacyFixture;
        DB::table('books')->insert(['id' => 777, 'title' => 'Unowned synthetic target']);
        $before = $this->snapshot();
        $this->blocked(fn () => $this->importer($fixture)->run($fixture, $this->manifest($fixture)), 'unexpected_target_domain_rows');
        $this->assertSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function missingApprovals(): iterable
    {
        yield 'snapshot' => ['snapshot_approval_ref', ''];
        yield 'operator' => ['approval_ref', ''];
        yield 'content' => ['transformer_approval_ref', ''];
        yield 'slug' => ['slug_approval_ref', ''];
        yield 'unknown timezone' => ['timezone', ''];
        yield 'unsupported conversion' => ['export_timezone', 'Europe/Bratislava'];
    }

    #[DataProvider('missingApprovals')]
    public function test_apply_does_not_invent_missing_source_approval_or_timezone(string $field, mixed $value): void
    {
        $fixture = new LegacyFixture;
        $data = $this->manifestData($fixture);
        $data[$field] = $value;
        $before = $this->snapshot();
        try {
            $this->importer($fixture)->run($fixture, new Manifest($data));
            $this->fail('Missing source/timezone approval was invented.');
        } catch (ImportFailure $failure) {
            $this->assertNull($failure->getPrevious());
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_approved_synthetic_adapter_still_rejects_unsafe_html_before_writes(): void
    {
        $fixture = new LegacyFixture;
        $fixture->data['books'][5]['body'] = '<script>syntheticPrivateSentinel()</script>';
        $before = $this->snapshot();
        $this->blocked(fn () => $this->importer($fixture)->run($fixture, $this->manifest($fixture)), 'synthetic_html_rejected');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_new_snapshot_or_namespace_cannot_bypass_existing_map_ownership(): void
    {
        $fixture = new LegacyFixture;
        $this->importer($fixture)->run($fixture, $this->manifest($fixture));
        $before = $this->snapshot();
        foreach (['snapshot_digest' => hash('sha256', 'second-synthetic-snapshot'), 'namespace' => 'different-source'] as $field => $value) {
            $data = $this->manifestData($fixture);
            $data[$field] = $value;
            $this->blocked(fn () => $this->importer($fixture)->run($fixture, new Manifest($data)), 'source_or_policy_drift');
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_unapproved_html_adapter_blocks_before_any_writes(): void
    {
        $fixture = new LegacyFixture;
        $before = $this->snapshot();
        $importer = new Importer(DB::connection(), LegacyFixture::KEY, new UnapprovedRichContent);
        $this->blocked(fn () => $importer->run($fixture, $this->manifest($fixture)), 'rich_content_adapter_unapproved');
        $this->assertSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{string, string, mixed, string}> */
    public static function invalidValues(): iterable
    {
        yield 'bool identity' => ['books', 'id', true, 'integer_contract'];
        yield 'bool cents' => ['books', 'aspekt_price', false, 'integer_contract'];
        yield 'fractional cents' => ['books', 'aspekt_price', 1.5, 'integer_contract'];
        yield 'numeric decimal string' => ['books', 'aspekt_price', '1.00', 'integer_contract'];
        yield 'signed overflow' => ['books', 'aspekt_price', '9223372036854775808', 'integer_overflow'];
        yield 'invalid calendar' => ['books', 'created_at', '2025-02-30 12:00:00', 'date_contract'];
        yield 'guessed timezone' => ['books', 'created_at', '2025-01-01T12:00:00Z', 'date_contract'];
        yield 'negative cents' => ['books', 'aspekt_price', -1, 'negative_amount'];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_source_scalar_fails_before_inventory_or_target_writes(string $table, string $column, mixed $value, string $classification): void
    {
        $fixture = new LegacyFixture;
        $manifest = $this->manifest($fixture);
        $fixture->data[$table][5][$column] = $value;
        $before = $this->snapshot();
        $this->blocked(fn () => $this->importer($fixture)->run($fixture, $manifest), $classification);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_integer_and_string_integer_rows_and_nested_json_key_order_have_identical_hmac_input(): void
    {
        $fixture = new LegacyFixture;
        $first = $fixture->data['books'][5];
        $second = $first;
        foreach (['id', 'user_id', 'aspekt_price', 'featured', 'home_page', 'published', 'is_product', 'is_ebook'] as $column) {
            $second[$column] = (string) $second[$column];
        }
        $first['eshop_links'] = '[{"z":2,"a":{"y":1,"b":0}},{"url":"second"}]';
        $second['eshop_links'] = '[{"a":{"b":0,"y":1},"z":2},{"url":"second"}]';
        $one = Canonical::encode(Canonical::row('books', $first));
        $two = Canonical::encode(Canonical::row('books', $second));
        $this->assertSame($one, $two);
        $this->assertSame(hash_hmac('sha256', $one, LegacyFixture::KEY), hash_hmac('sha256', $two, LegacyFixture::KEY));
        $second['eshop_links'] = '[{"url":"second"},{"a":{"b":0,"y":1},"z":2}]';
        $this->assertNotSame($one, Canonical::encode(Canonical::row('books', $second)), 'JSON list order must not be sorted away.');
    }

    private function manifest(LegacyFixture $fixture): Manifest
    {
        return new Manifest($this->manifestData($fixture));
    }

    private function manifestData(LegacyFixture $fixture): array
    {
        $data = $fixture->manifestData();
        if ($fixture->data['settings']) {
            $data['settings_keys'] = ['synthetic' => 'restricted'];
        }

        return $data;
    }

    private function fullFixture(): LegacyFixture
    {
        $f = new LegacyFixture;
        $f->add('pages', ['id' => 10, 'name_sk' => 'Synthetic', 'name_en' => null, 'body_sk' => 'Synthetic body', 'body_en' => null]);
        foreach (['files', 'downloads'] as $table) {
            $f->add($table, ['id' => 2, 'filename' => 'Synthetic', 'filepath' => '/storage/synthetic-shared', 'filemime' => 'text/plain', 'filesize' => 4294967297]);
        }
        $f->add('settings', ['id' => 1, 'key' => 'synthetic', 'value' => 'Synthetic', 'active' => 0]);
        $f->add('translations', ['id' => 1, 'key' => 'synthetic', 'sk' => '', 'en' => 'Synthetic', 'active' => 0]);
        $f->add('blogs', ['id' => 6, 'blog_type_id' => 4, 'title' => 'Synthetic blog', 'body' => '', 'featured' => 0, 'home_page' => 0, 'published' => 1, 'language' => '', 'publish_at' => '2025-02-03 04:05:06']);
        $f->add('events', ['id' => 7, 'title' => 'Synthetic event', 'body' => '', 'featured' => 0, 'home_page' => null, 'published' => 0, 'language' => 'sk', 'time_start' => '13:14:15']);
        $f->add('people', ['id' => 8, 'type_id' => 1, 'title' => 'Synthetic person', 'teaser' => '', 'body' => '', 'published' => 0, 'language' => '']);
        $f->add('categories', ['id' => 3, 'page_id' => 10, 'navigation_id' => 4, 'is_dynamic' => 0, 'name_sk' => 'Synthetic', 'name_en' => '', 'url' => 'synthetic', 'active' => 1, 'position' => -1]);
        foreach (['book' => 5, 'blog' => 6] as $owner => $id) {
            foreach (['category' => 3, 'file' => 2, 'download' => 2] as $related => $endpoint) {
                $f->add($owner.'_'.$related, ['id' => 1, $owner.'_id' => $id, $related.'_id' => $endpoint]);
            }
        }
        $f->add('order_items', ['id' => 52, 'order_id' => 31, 'book_id' => 5, 'price' => 0, 'title' => 'Second historical line', 'qty' => 3]);
        $f->add('order_comments', ['id' => 62, 'order_id' => 31, 'comment' => 'Second synthetic comment']);

        return $f;
    }

    private function importer(LegacyFixture $source, ?\Closure $failure = null): Importer
    {
        return new Importer(DB::connection(), LegacyFixture::KEY, $source, $failure);
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (SchemaHelper::tables() as $table) {
            $snapshot[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $snapshot;
    }

    private function blocked(callable $operation, string $classification): void
    {
        try {
            $operation();
            $this->fail('Expected fail-closed rejection: '.$classification);
        } catch (ImportFailure $exception) {
            $this->assertSame('Legacy import blocked: '.$classification, $exception->getMessage());
            $this->assertNull($exception->getPrevious(), 'Raw driver errors/bindings must never be chained.');
        }
    }
}

final class SchemaHelper
{
    /** @return list<string> */
    public static function tables(): array
    {
        return ['users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations', ...Registry::tables(), 'legacy_import_runs', 'legacy_import_maps', 'legacy_import_exceptions'];
    }
}
