<?php

namespace App\Data\PublicContent;

use App\Support\PublicContent\ApprovedTaxonomy;

final readonly class Category implements \JsonSerializable
{
    /** @var array<string, mixed> */
    private array $data;

    public function __construct(ApprovedTaxonomy $approved, int $index)
    {
        $this->data = $approved->category($index);
        ContractSchema::assert('Category', $this->data);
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
