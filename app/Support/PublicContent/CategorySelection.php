<?php

namespace App\Support\PublicContent;

final readonly class CategorySelection
{
    private function __construct(public ?string $id) {}

    public static function unrestricted(): self
    {
        return new self(null);
    }

    public static function memberOf(string $id): self
    {
        return new self(Decimal::value($id, true));
    }
}
