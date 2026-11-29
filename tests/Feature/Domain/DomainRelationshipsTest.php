<?php

namespace Tests\Feature\Domain;

use App\Models\Book;
use App\Models\Order;
use App\Models\OrderCountry;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Support\LegacyImport\Importer;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

class DomainRelationshipsTest extends TestCase
{
    use DatabaseMigrations;

    public function test_historical_order_relationship_directions_and_string_status_are_correct(): void
    {
        $source = new LegacyFixture;
        (new Importer(DB::connection(), LegacyFixture::KEY, $source))->run($source, $source->manifest());
        $order = Order::findOrFail(31);
        $this->assertCount(1, $order->items);
        $this->assertCount(1, $order->comments);
        $this->assertSame(31, $order->items->first()->order->id);
        $this->assertNull($order->items->first()->book);
        $this->assertSame(999, $order->items->first()->legacy_book_id);
        $this->assertSame('archived', $order->status->status);
        $this->assertSame(7, $order->status->id);
        $this->assertSame(703, $order->deliveryCountry->id);
        $this->assertCount(1, OrderStatus::findOrFail(7)->orders);
        $this->assertCount(1, OrderCountry::findOrFail(703)->billingOrders);
        $this->assertCount(0, Book::findOrFail(5)->orderItems);
        $this->assertSame([], $order->load('items', 'comments')->toArray());
        $this->assertSame([], OrderItem::findOrFail(51)->toArray());
    }
}
