<?php

namespace App\Support\LegacyImport;

final class UnapprovedRichContent implements RichContentTransformer
{
    public function version(): string
    {
        return 'unapproved';
    }

    public function transform(string $table, string $column, string $value): string
    {
        throw new ImportFailure('rich_content_adapter_unapproved');
    }
}
