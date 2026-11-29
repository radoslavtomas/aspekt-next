<?php

namespace Tests\Feature\LegacyImportAssurance;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NativeSchemaAssuranceTest extends TestCase
{
    use RefreshDatabase;

    public function test_nullable_translation_pages_partial_event_times_and_blank_language_survive(): void
    {
        DB::table('pages')->insert(['id' => 1, 'name_sk' => 'Synthetic', 'name_en' => null, 'body_sk' => '', 'body_en' => null]);
        DB::table('books')->insert(['id' => 1, 'title' => 'Synthetic', 'pages' => null, 'aspekt_price' => null, 'common_price' => 0, 'language' => '']);
        DB::table('events')->insert(['id' => 1, 'title' => 'Synthetic', 'body' => '', 'home_page' => null, 'date_start' => null, 'time_start' => '12:34:56', 'date_end' => null, 'time_end' => '23:45:01']);

        $page = DB::table('pages')->first();
        $book = DB::table('books')->first();
        $event = DB::table('events')->first();
        $this->assertNull($page->name_en);
        $this->assertNull($page->body_en);
        $this->assertNull($book->pages);
        $this->assertNull($book->aspekt_price);
        $this->assertSame(0, $book->common_price);
        $this->assertSame('', $book->language);
        $this->assertNull($event->home_page);
        $this->assertNull($event->date_start);
        $this->assertNull($event->date_end);
        $this->assertSame('12:34:56', $event->time_start);
        $this->assertSame('23:45:01', $event->time_end);
    }

    public function test_book_publication_storage_is_datetime_and_retains_time_of_day(): void
    {
        $column = collect(Schema::getColumns('books'))->firstWhere('name', 'published_at');
        $this->assertContains(strtolower($column['type_name']), ['datetime', 'timestamp'], 'Publication fallback must not silently truncate the approved creation time.');
        DB::table('books')->insert(['id' => 1, 'title' => 'Synthetic', 'published_at' => '2025-03-17 18:29:43']);
        $this->assertSame('2025-03-17 18:29:43', DB::table('books')->value('published_at'));
    }

    public function test_bigint_cents_are_not_32_bit_or_repriced_and_checks_apply_to_updates(): void
    {
        $this->order();
        $cents = 4294967297;
        DB::table('books')->insert(['id' => 1, 'title' => 'Synthetic', 'aspekt_price' => $cents, 'common_price' => $cents + 1]);
        DB::table('orders')->where('id', 1)->update(['order_total' => $cents, 'postage' => 0]);
        DB::table('order_items')->insert(['id' => 1, 'order_id' => 1, 'book_id' => 1, 'legacy_book_id' => 1, 'title' => 'Snapshot', 'price' => $cents, 'qty' => 1]);
        $this->assertSame($cents, DB::table('books')->value('aspekt_price'));
        $this->assertSame($cents, DB::table('orders')->value('order_total'));
        $this->assertSame($cents, DB::table('order_items')->value('price'));

        foreach ([['books', 'aspekt_price', -1], ['books', 'common_price', -1], ['books', 'pages', 0], ['orders', 'order_total', -1], ['orders', 'postage', -1], ['orders', 'product_count', -1], ['order_items', 'price', -1], ['order_items', 'qty', 0]] as [$table, $column, $value]) {
            $this->rejected(fn () => DB::table($table)->where('id', 1)->update([$column => $value]));
        }
        $this->assertSame($cents, DB::table('order_items')->value('price'));
        $this->assertSame(1, DB::table('order_items')->value('qty'));
    }

    public function test_status_foreign_key_uses_exact_code_not_numeric_primary_identity(): void
    {
        $this->order();
        DB::table('order_statuses')->insert(['id' => 9, 'status' => '9-ready', 'description' => 'Synthetic']);
        DB::table('orders')->where('id', 1)->update(['order_status_id' => '9-ready']);
        $this->assertSame('9-ready', DB::table('orders')->value('order_status_id'));
        foreach (['9', 'missing-code'] as $code) {
            $this->rejected(fn () => DB::table('orders')->where('id', 1)->update(['order_status_id' => $code]));
        }
        $this->rejected(fn () => DB::table('order_statuses')->where('id', 9)->delete());
        $this->rejected(fn () => DB::table('order_countries')->where('id', 703)->delete());
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function pivots(): iterable
    {
        foreach (['book', 'blog'] as $owner) {
            foreach (['category' => 'categories', 'file' => 'files', 'download' => 'downloads'] as $related => $parent) {
                yield $owner.'_'.$related => [$owner, $related, $parent, $owner.'_'.$related];
            }
        }
    }

    #[DataProvider('pivots')]
    public function test_each_pivot_enforces_pair_both_endpoints_and_reverse_delete_integrity(string $owner, string $related, string $parent, string $pivot): void
    {
        $this->navigation();
        DB::table('books')->insert(['id' => 1, 'title' => 'Synthetic']);
        DB::table('blogs')->insert(['id' => 1, 'blog_type_id' => 1, 'title' => 'Synthetic', 'body' => '']);
        DB::table('categories')->insert(['id' => 1, 'navigation_id' => 1, 'is_dynamic' => 1, 'name_sk' => 'Synthetic', 'name_en' => '', 'url' => 'synthetic', 'position' => -1]);
        foreach (['files', 'downloads'] as $asset) {
            DB::table($asset)->insert(['id' => 1, 'filename' => 'Synthetic', 'filepath' => '/storage/synthetic', 'filemime' => 'text/plain', 'filesize' => 0]);
        }
        $endpoints = [$owner.'_id' => 1, $related.'_id' => 1];
        DB::table($pivot)->insert(['id' => 1, ...$endpoints]);
        $this->assertSame(1, DB::table($pivot)->count(), 'Baseline must be valid before testing constraint failures.');
        $this->rejected(fn () => DB::table($pivot)->insert(['id' => 2, ...$endpoints]));
        $this->rejected(fn () => DB::table($pivot)->insert(['id' => 3, ...$endpoints, $owner.'_id' => 999]));
        $this->rejected(fn () => DB::table($pivot)->insert(['id' => 4, ...$endpoints, $related.'_id' => 999]));
        $this->rejected(fn () => DB::table($parent)->where('id', 1)->delete());
        $this->assertSame(1, DB::table($parent)->count());
        $reverse = array_filter(Schema::getIndexes($pivot), fn (array $index): bool => $index['columns'] === [$related.'_id', $owner.'_id']);
        $this->assertNotEmpty($reverse, 'Reverse relationship lookup must have its own index.');
        DB::table($owner.'s')->where('id', 1)->delete();
        $this->assertSame(0, DB::table($pivot)->count());
        $this->assertSame(1, DB::table($parent)->count(), 'Owner deletion must not delete the reusable related entity.');
    }

    public function test_duplicate_paths_preserve_distinct_file_and_download_identities(): void
    {
        foreach (['files', 'downloads'] as $table) {
            foreach ([1, 2] as $id) {
                DB::table($table)->insert(['id' => $id, 'filename' => 'Synthetic '.$id, 'filepath' => '/storage/shared', 'filemime' => 'text/plain', 'filesize' => $id]);
            }
            $this->assertSame([1, 2], DB::table($table)->orderBy('id')->pluck('id')->all());
        }
    }

    public function test_live_book_deletion_preserves_every_historical_value_and_comment(): void
    {
        $this->order();
        DB::table('books')->insert(['id' => 5, 'title' => 'Current title', 'aspekt_price' => 999]);
        DB::table('order_items')->insert(['id' => 1, 'order_id' => 1, 'book_id' => 5, 'legacy_book_id' => 7005, 'title' => 'Historical title', 'price' => 123, 'qty' => 3, 'created_at' => '2020-01-02 03:04:05']);
        DB::table('order_comments')->insert(['id' => 1, 'order_id' => 1, 'comment' => 'Synthetic history']);
        $before = (array) DB::table('order_items')->first();
        DB::table('books')->where('id', 5)->delete();
        $this->assertSame([...$before, 'book_id' => null], (array) DB::table('order_items')->first());
        $this->assertSame('Synthetic history', DB::table('order_comments')->value('comment'));
        $this->rejected(fn () => DB::table('orders')->where('id', 1)->delete());
        DB::table('order_items')->where('id', 1)->delete();
        $this->rejected(fn () => DB::table('orders')->where('id', 1)->delete());
        $this->assertSame(1, DB::table('orders')->count(), 'Comments independently restrict parent deletion.');
    }

    private function navigation(): void
    {
        DB::table('navigations')->insert(['id' => 1, 'section_key' => 'synthetic', 'name_sk' => 'Synthetic', 'name_en' => '', 'component' => '', 'route' => '', 'position' => -1]);
    }

    private function order(): void
    {
        DB::table('order_countries')->insert(['id' => 703, 'country_name_sk' => 'Synthetic', 'country_name_en' => 'Synthetic', 'country_iso_code_2' => 'SK', 'country_iso_code_3' => 'SVK']);
        DB::table('order_statuses')->insert(['id' => 7, 'status' => 'archived', 'description' => 'Synthetic']);
        DB::table('orders')->insert(['id' => 1, 'order_status_id' => 'archived', 'order_total' => 369, 'product_count' => 1, 'postage' => null]);
    }

    private function rejected(callable $operation): void
    {
        try {
            DB::transaction($operation);
            $this->fail('The database accepted a forbidden relational mutation.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
