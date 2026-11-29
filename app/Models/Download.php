<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class Download extends DomainModel
{
    protected $table = 'downloads';

    /** @return BelongsToMany<Book, $this> */
    public function books(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'book_download')->withPivot('id')->withTimestamps();
    }

    /** @return BelongsToMany<Blog, $this> */
    public function blogs(): BelongsToMany
    {
        return $this->belongsToMany(Blog::class, 'blog_download')->withPivot('id')->withTimestamps();
    }
}
