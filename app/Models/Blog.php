<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class Blog extends DomainModel
{
    protected $table = 'blogs';

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Navigation, $this> */
    public function navigation(): BelongsTo
    {
        return $this->belongsTo(Navigation::class, 'blog_type_id');
    }

    /** @return BelongsToMany<Category, $this> */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'blog_category')->withPivot('id')->withTimestamps();
    }

    /** @return BelongsToMany<File, $this> */
    public function files(): BelongsToMany
    {
        return $this->belongsToMany(File::class, 'blog_file')->withPivot('id')->withTimestamps();
    }

    /** @return BelongsToMany<Download, $this> */
    public function downloads(): BelongsToMany
    {
        return $this->belongsToMany(Download::class, 'blog_download')->withPivot('id')->withTimestamps();
    }
}
