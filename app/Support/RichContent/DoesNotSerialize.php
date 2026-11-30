<?php

namespace App\Support\RichContent;

/** Private boundary helpers are never a public-props contract. */
trait DoesNotSerialize
{
    /** @return array{} */
    public function jsonSerialize(): array
    {
        return [];
    }
}
