<?php

namespace App\Support\RichContent;

final class RichContentRejected extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Rich content rejected: '.$reason);
    }
}
