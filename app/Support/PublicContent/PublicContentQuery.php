<?php

namespace App\Support\PublicContent;

use App\Data\PublicContent\EntityData;
use App\Support\RichContent\ContentPolicy;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/** Read-only primitives. No service provider, route or operational binding is installed. */
final readonly class PublicContentQuery
{
    public function __construct(
        private ConnectionInterface $database,
        private TargetRegistry $targets,
        private ContentPolicy $contentPolicy,
        private DateTimeImmutable $now,
    ) {
        if ($now->getOffset() !== 0) {
            throw new \InvalidArgumentException('explicit_utc_clock_required');
        }
    }

    public function detail(Lookup $lookup): Resolution
    {
        $policy = $this->contentPolicy->withRenderLocale($lookup->locale);

        return ApprovedRecord::resolve($this->database, $this->targets, $lookup, $policy, $this->now);
    }

    /** @return list<EntityData> */
    public function listing(Lookup $lookup, int $limit): array
    {
        $policy = $this->contentPolicy->withRenderLocale($lookup->locale);

        return ApprovedRecord::listing($this->database, $this->targets, $lookup, $policy, $this->now, $limit);
    }
}
