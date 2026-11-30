<?php

namespace App\Support\RichContent;

use App\Support\LegacyImport\Registry;

final class FieldProfiles
{
    public const VERSION = 'profiles-v1';

    public static function compact(string $table, string $column): bool
    {
        if (! in_array($column, Registry::richFields($table), true)) {
            throw new RichContentRejected('unsupported_field');
        }

        return $table === 'translations' || $column === 'teaser';
    }
}
