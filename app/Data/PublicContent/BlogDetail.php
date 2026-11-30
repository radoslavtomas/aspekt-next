<?php

namespace App\Data\PublicContent;

use App\Support\PublicContent\ApprovedRecord;
use App\Support\PublicContent\ContentKind;

final readonly class BlogDetail extends EntityData
{
    public function __construct(ApprovedRecord $record)
    {
        parent::__construct($record, ContentKind::Blog, true);
    }
}
