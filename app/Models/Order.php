<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Order extends DomainModel
{
    protected $table = 'orders';

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<OrderComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(OrderComment::class);
    }

    /** @return BelongsTo<OrderStatus, $this> */
    public function status(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'order_status_id', 'status');
    }

    /** @return BelongsTo<OrderCountry, $this> */
    public function deliveryCountry(): BelongsTo
    {
        return $this->belongsTo(OrderCountry::class, 'delivery_country');
    }

    /** @return BelongsTo<OrderCountry, $this> */
    public function billingCountry(): BelongsTo
    {
        return $this->belongsTo(OrderCountry::class, 'billing_country');
    }
}
