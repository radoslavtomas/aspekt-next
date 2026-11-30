<?php

namespace App\Support\PublicContent;

use App\Data\PublicContent\EntityData;
use App\Support\RichContent\DoesNotSerialize;

/** Internal outcome. A future HTTP adapter must conceal nonpublic distinctions. */
final readonly class Resolution implements \JsonSerializable
{
    use DoesNotSerialize;

    public function __construct(
        public ResolutionStatus $status,
        public ?EntityData $content = null,
        public ?string $redirect = null,
        public ?string $component = null,
    ) {}
}
