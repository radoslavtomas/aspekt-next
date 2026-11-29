<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OrderComment extends DomainModel
{
    protected $table = 'order_comments';

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
