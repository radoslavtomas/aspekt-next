<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

final class Page extends DomainModel
{
    protected $table = 'pages';

    /** @return HasMany<Category, $this> */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }
}
