<?php

namespace App\Support\RichContent;

use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\RichContentTransformer;

/** Synthetic injection only; never registered or selected by the operational command. */
final readonly class SyntheticImportTransformer implements RichContentTransformer
{
    public function __construct(private ContentPolicy $policy) {}

    public function version(): string
    {
        return $this->policy->fingerprint();
    }

    public function transform(string $table, string $column, string $value): string
    {
        if (! app()->environment('testing') || getenv('ASPEKT_TEST_ISOLATION') !== '1') {
            throw new ImportFailure('synthetic_content_adapter_test_only');
        }
        try {
            return (new RichContentService)->transform($table, $column, $value, $this->policy)->canonical?->toHtml()
                ?? throw new ImportFailure('unexpected_null_content');
        } catch (RichContentRejected $failure) {
            throw new ImportFailure('rich_content_'.$failure->reason);
        }
    }
}
