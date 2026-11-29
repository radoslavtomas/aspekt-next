<?php

namespace App\Support\LegacyImport;

interface RichContentTransformer
{
    public function version(): string;

    /** This must be an independently approved structural sanitizer/media/URL adapter. */
    public function transform(string $table, string $column, string $value): string;
}
