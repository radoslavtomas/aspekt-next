<?php

namespace Tests\Feature\Domain;

use App\Support\LegacyImport\Registry;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DomainSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_domain_and_private_control_tables_exist(): void
    {
        $this->assertCount(22, Registry::tables());
        foreach ([...Registry::tables(), 'legacy_import_runs', 'legacy_import_maps', 'legacy_import_exceptions'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertTrue(Schema::hasColumns('order_items', ['book_id', 'legacy_book_id']));
        $this->assertTrue(Schema::hasColumns('events', ['date_start', 'date_end', 'time_start', 'time_end']));
    }

    public function test_assets_may_share_paths_and_countries_keep_external_ids(): void
    {
        foreach ([11, 12] as $id) {
            DB::table('files')->insert(['id' => $id, 'filename' => 'synthetic', 'filepath' => '/storage/same', 'filemime' => 'text/plain', 'filesize' => 0]);
        }
        DB::table('order_countries')->insert(['id' => 703, 'country_name_sk' => 'Test', 'country_name_en' => 'Test', 'country_iso_code_2' => 'SK', 'country_iso_code_3' => 'SVK']);
        $this->assertSame(2, DB::table('files')->count());
        $this->assertSame(703, DB::table('order_countries')->value('id'));
    }

    public function test_money_check_rejects_negative_cents(): void
    {
        $this->expectException(QueryException::class);
        DB::table('books')->insert(['title' => 'Synthetic', 'aspekt_price' => -1]);
    }

    public function test_live_book_delete_does_not_delete_immutable_order_snapshot(): void
    {
        DB::table('order_countries')->insert(['id' => 703, 'country_name_sk' => 'Test', 'country_name_en' => 'Test', 'country_iso_code_2' => 'SK', 'country_iso_code_3' => 'SVK']);
        DB::table('order_statuses')->insert(['id' => 7, 'status' => 'archived', 'description' => 'Synthetic']);
        DB::table('books')->insert(['id' => 5, 'title' => 'Synthetic']);
        DB::table('orders')->insert(['id' => 1, 'order_status_id' => 'archived', 'order_total' => 123, 'product_count' => 1]);
        DB::table('order_items')->insert(['id' => 1, 'order_id' => 1, 'book_id' => 5, 'legacy_book_id' => 5, 'title' => 'Original', 'price' => 123, 'qty' => 1]);
        DB::table('books')->where('id', 5)->delete();
        $line = DB::table('order_items')->first();
        $this->assertNull($line->book_id);
        $this->assertSame(5, $line->legacy_book_id);
        $this->assertSame('Original', $line->title);
        $this->expectException(QueryException::class);
        DB::table('orders')->where('id', 1)->delete();
    }
}
