<?php

namespace App\Support\PublicContent;

/** A same-scope slug alias, never a caller/database-supplied redirect URL. */
final readonly class ContentAlias
{
    public function __construct(public ContentKind $kind, public string $sectionKey, public string $from, public string $to)
    {
        if (! Lookup::validSlug($from) || ! Lookup::validSlug($to) || $from === $to) {
            throw new \InvalidArgumentException('invalid_content_alias');
        }
    }
}
