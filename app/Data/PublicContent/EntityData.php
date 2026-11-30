<?php

namespace App\Data\PublicContent;

use App\Support\PublicContent\ApprovedRecord;
use App\Support\PublicContent\ContentKind;
use JsonSerializable;

/** DTO construction requires a query-issued capability, never a row/model/array. */
abstract readonly class EntityData implements JsonSerializable
{
    /** @var array<string, mixed> */
    private array $data;

    protected function __construct(ApprovedRecord $record, ContentKind $kind, bool $detail)
    {
        $this->data = $record->project($kind, $detail);
        ContractSchema::assert($kind->contract().($detail ? 'Detail' : 'List'), $this->data);
    }

    /** @return array<string, mixed> */
    final public function toArray(): array
    {
        return $this->data;
    }

    /** @return array<string, mixed> */
    final public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
