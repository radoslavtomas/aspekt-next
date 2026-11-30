<?php

namespace App\Support\PublicContent;

use App\Data\PublicContent\Navigation;
use App\Enums\Locale;
use Illuminate\Database\ConnectionInterface;

final readonly class TaxonomyQuery
{
    public function __construct(private ConnectionInterface $database, private TargetRegistry $targets) {}

    public function navigation(ContentKind $kind, string $section, Locale $locale): ?Navigation
    {
        return ApprovedTaxonomy::resolve($this->database, $this->targets, $kind, $section, $locale);
    }
}
