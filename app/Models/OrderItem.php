<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OrderItem extends DomainModel
{
    protected $table = 'order_items';

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Book, $this> */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}
