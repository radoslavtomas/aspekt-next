<?php

namespace App\Data\PublicContent;

use App\Support\RichContent\RenderSafeHtml;

final readonly class RichValue
{
    public function __construct(private RenderSafeHtml $rendered) {}

    /** @return array{html: string, policy: string} */
    public function toArray(): array
    {
        return $this->rendered->publicValue();
    }
}
