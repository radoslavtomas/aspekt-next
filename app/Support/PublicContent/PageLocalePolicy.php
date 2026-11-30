<?php

namespace App\Support\PublicContent;

use App\Data\PublicContent\PageDetail;
use App\Enums\Locale;

/** Deliberately separate from lookup language filtering: exact column selection, no fallback. */
final readonly class PageLocalePolicy
{
    public function __construct(private Locale $locale) {}

    public function select(PageDetail $page): PageLanguageSelection
    {
        $data = $page->toArray();
        $suffix = $this->locale === Locale::Slovak ? 'Sk' : 'En';

        return new PageLanguageSelection($data['name'.$suffix], $data['body'.$suffix]);
    }
}
