<?php

namespace Tests\Feature\Domain;

use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

class LegacyImporterTest extends TestCase
{
    use DatabaseMigrations;

    private function importer(LegacyFixture $source, ?\Closure $failure = null): Importer
    {
        return new Importer(DB::connection(), LegacyFixture::KEY, $source, $failure);
    }

    public function test_inspect_writes_absolutely_nothing(): void
    {
        $source = new LegacyFixture;
        $report = $this->importer($source)->inspect($source, $source->manifest());
        $this->assertSame(1, $report['source']['orders']);
        foreach (['legacy_import_runs', 'legacy_import_maps', 'legacy_import_exceptions', 'orders', 'books'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }

    public function test_success_and_repeat_preserve_history_without_side_effects(): void
    {
        $source = new LegacyFixture;
        $importer = $this->importer($source);
        $run = $importer->run($source, $source->manifest());
        $this->assertSame($run, $importer->run($source, $source->manifest()));
        $this->assertSame(1, DB::table('legacy_import_runs')->count());
        $this->assertSame(7, DB::table('legacy_import_maps')->count());
        $book = DB::table('books')->first();
        $this->assertSame('', $book->language);
        $this->assertSame(0, $book->aspekt_price);
        $this->assertNull($book->common_price);
        $this->assertNull($book->user_id);
        $this->assertSame(-7, $book->legacy_user_id);
        $this->assertSame('2020-01-02 03:04:05', $book->published_at);
        $line = DB::table('order_items')->first();
        $this->assertNull($line->book_id);
        $this->assertSame(999, $line->legacy_book_id);
        $this->assertSame(1, DB::table('orders')->value('product_count'));
        $this->assertNull(DB::table('orders')->value('postage'));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('users')->count());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_order_aggregate_failure_rolls_back_all_children_and_checkpoint_then_resumes(): void
    {
        $source = new LegacyFixture;
        $fail = static function (string $stage, string $table): void {
            if ($stage === 'after_row' && $table === 'order_items') {
                throw new \RuntimeException('synthetic injected failure');
            }
        };
        try {
            $this->importer($source, $fail)->run($source, $source->manifest());
            $this->fail('Failure injection did not run.');
        } catch (ImportFailure) {
            $this->assertSame(0, DB::table('orders')->count());
            $this->assertSame(0, DB::table('order_items')->count());
            $this->assertSame(0, DB::table('order_comments')->count());
            $this->assertSame(4, DB::table('legacy_import_maps')->count());
        }
        $id = DB::table('legacy_import_runs')->value('id');
        $this->importer($source)->run($source, $source->manifest(), $id);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(7, DB::table('legacy_import_maps')->count());
    }

    public function test_deleted_source_rows_are_drift_even_when_snapshot_label_lies(): void
    {
        $source = new LegacyFixture;
        $manifest = $source->manifest();
        $importer = $this->importer($source);
        $importer->run($source, $manifest);
        unset($source->data['order_comments'][61]);
        $this->expectException(ImportFailure::class);
        $importer->run($source, $manifest);
    }

    public function test_policy_change_is_not_a_new_import_identity(): void
    {
        $source = new LegacyFixture;
        $importer = $this->importer($source);
        $importer->run($source, $source->manifest());
        $changed = $source->manifestData();
        $changed['navigation_keys'][4] = 'changed';
        $this->expectException(ImportFailure::class);
        $importer->run($source, new Manifest($changed));
    }

    public function test_target_edit_blocks_before_new_writes(): void
    {
        $source = new LegacyFixture;
        $importer = $this->importer($source);
        $importer->run($source, $source->manifest());
        DB::table('order_items')->update(['title' => 'changed']);
        $this->expectException(ImportFailure::class);
        $importer->run($source, $source->manifest());
    }

    public function test_deleting_both_committed_leaf_and_map_is_not_a_successful_repeat(): void
    {
        $source = new LegacyFixture;
        $importer = $this->importer($source);
        $importer->run($source, $source->manifest());
        DB::table('order_comments')->delete();
        DB::table('legacy_import_maps')->where('source_table', 'order_comments')->delete();
        $this->expectException(ImportFailure::class);
        $importer->run($source, $source->manifest());
    }

    public function test_partial_run_control_deletion_is_drift_not_silent_reimport(): void
    {
        $source = new LegacyFixture;
        try {
            $this->importer($source, static function (string $stage, string $table): void {
                if ($stage === 'after_row' && $table === 'orders') {
                    throw new \RuntimeException('synthetic');
                }
            })->run($source, $source->manifest());
        } catch (ImportFailure) {
            // Four independent records are committed; the whole order is rolled back.
        }
        DB::table('books')->delete();
        DB::table('legacy_import_maps')->where('source_table', 'books')->delete();
        $id = DB::table('legacy_import_runs')->value('id');
        $this->expectException(ImportFailure::class);
        $this->importer($source)->run($source, $source->manifest(), $id);
    }

    public function test_orphans_need_individual_approved_quarantine(): void
    {
        $source = new LegacyFixture;
        $source->add('book_file', ['id' => 9, 'book_id' => 999, 'file_id' => 999]);
        $manifest = $source->manifestData();
        try {
            $this->importer($source)->inspect($source, new Manifest($manifest));
            $this->fail('Unapproved orphan accepted.');
        } catch (ImportFailure) {
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
        }
        $manifest['exceptions'] = ['book_file' => [9 => ['disposition' => 'quarantine', 'approval_ref' => 'fixture-orphan-9']]];
        $this->importer($source)->run($source, new Manifest($manifest));
        $this->assertSame(0, DB::table('book_file')->count());
        $this->assertSame(1, DB::table('legacy_import_exceptions')->count());
        $this->assertSame('quarantine', DB::table('legacy_import_maps')->where('source_table', 'book_file')->value('disposition'));
    }
}
