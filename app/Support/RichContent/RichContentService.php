<?php

namespace App\Support\RichContent;

final class RichContentService
{
    /** Bump whenever transformation grammar/semantics change, including diagnostics. */
    public const RULES_VERSION = 'rcm-structural-v3';

    public function transform(string $table, string $column, ?string $html, ContentPolicy $policy): TransformationResult
    {
        return CanonicalHtml::transform($table, $column, $html, $policy);
    }
}
