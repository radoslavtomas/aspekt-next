<?php

namespace App\Support\LegacyImport;

final class ImportFailure extends \RuntimeException
{
    public function __construct(string $classification)
    {
        // Only code-owned classifications belong here; never chain a driver exception.
        parent::__construct('Legacy import blocked: '.$classification);
    }
}
