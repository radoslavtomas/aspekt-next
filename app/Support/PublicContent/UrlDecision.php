<?php

namespace App\Support\PublicContent;

final readonly class UrlDecision
{
    public function __construct(public ?string $url, public ?string $reason = null) {}
}
