<?php

namespace App\Support\PublicContent;

/** Internal selected view, intentionally not part of the frozen transport inventory. */
final readonly class PageLanguageSelection
{
    /** @param array{html:string,policy:string}|null $body */
    public function __construct(private ?string $name, private ?array $body) {}

    public function name(): ?string
    {
        return $this->name;
    }

    /** @return array{html:string,policy:string}|null */
    public function body(): ?array
    {
        return $this->body;
    }
}
