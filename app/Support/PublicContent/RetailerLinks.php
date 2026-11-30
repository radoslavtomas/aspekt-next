<?php

namespace App\Support\PublicContent;

use App\Data\PublicContent\PublicLink;
use App\Support\RichContent\ContentPolicy;
use JsonException;
use stdClass;

/** A single strict decode of the evidenced legacy eshop_name/link repeater shape. */
final readonly class RetailerLinks
{
    public const MAX_LINKS = 32;

    /** @param list<PublicLink> $links */
    private function __construct(private array $links, private int $rejectedCount) {}

    public static function fromStored(?string $json, ContentPolicy $policy): self
    {
        if ($json === null || $json === '') {
            return new self([], 0);
        }
        if (strlen($json) > 65536) {
            return new self([], 1);
        }
        try {
            $items = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new self([], 1);
        }
        if (! is_array($items) || ! array_is_list($items) || count($items) > self::MAX_LINKS) {
            return new self([], 1);
        }
        $links = [];
        $rejected = 0;
        foreach ($items as $item) {
            if (! $item instanceof stdClass || ! is_string($item->eshop_name ?? null) || ! is_string($item->link ?? null)) {
                $rejected++;

                continue;
            }
            $link = PublicLink::editorial($item->eshop_name, $item->link, $policy);
            if ($link === null) {
                $rejected++;

                continue;
            }
            $links[] = $link;
        }

        return new self($links, $rejected);
    }

    /** @return list<PublicLink> */
    public function links(): array
    {
        return $this->links;
    }

    /** Private diagnostics, not transport. */
    public function rejectedCount(): int
    {
        return $this->rejectedCount;
    }
}
