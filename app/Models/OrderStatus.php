<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

final class OrderStatus extends DomainModel
{
    protected $table = 'order_statuses';

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'order_status_id', 'status');
    }
}
