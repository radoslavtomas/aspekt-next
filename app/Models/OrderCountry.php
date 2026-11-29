<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

final class OrderCountry extends DomainModel
{
    protected $table = 'order_countries';

    /** @return HasMany<Order, $this> */
    public function deliveryOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'delivery_country');
    }

    /** @return HasMany<Order, $this> */
    public function billingOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'billing_country');
    }
}
