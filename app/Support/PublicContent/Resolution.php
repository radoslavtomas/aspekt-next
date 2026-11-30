<?php

namespace App\Support\PublicContent;

use App\Data\PublicContent\EntityData;

/** Internal outcome. A future HTTP adapter must conceal nonpublic distinctions. */
final readonly class Resolution
{
    public function __construct(
        public ResolutionStatus $status,
        public ?EntityData $content = null,
        public ?string $redirect = null,
        public ?string $component = null,
    ) {}
}
