<?php

namespace App\Data\PublicContent;

use App\Support\PublicContent\ApprovedRecord;
use App\Support\PublicContent\ContentKind;

final readonly class EventList extends EntityData
{
    public function __construct(ApprovedRecord $record)
    {
        parent::__construct($record, ContentKind::Event, false);
    }
}
