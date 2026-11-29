<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

final class Navigation extends DomainModel
{
    protected $table = 'navigations';

    /** @return HasMany<Category, $this> */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    /** @return HasMany<Blog, $this> */
    public function blogs(): HasMany
    {
        return $this->hasMany(Blog::class, 'blog_type_id');
    }
}
