<?php

namespace App\Data\PublicContent;

use App\Support\PublicContent\ApprovedTaxonomy;

final readonly class Navigation implements \JsonSerializable
{
    /** @var array<string, mixed> */
    private array $data;

    public function __construct(ApprovedTaxonomy $approved)
    {
        $this->data = $approved->navigation();
        ContractSchema::assert('Navigation', $this->data);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
