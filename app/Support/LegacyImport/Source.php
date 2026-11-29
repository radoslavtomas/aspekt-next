<?php

namespace App\Support\LegacyImport;

interface Source
{
    /** @return iterable<array<string, mixed>> */
    public function rows(string $table): iterable;
}
