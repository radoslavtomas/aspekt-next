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
        return PageLanguageSelection::fromPage($page, $this->locale);
    }
}
