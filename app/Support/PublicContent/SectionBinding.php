<?php

namespace App\Support\PublicContent;

final readonly class SectionBinding
{
    /** @param list<string> $pageKeys */
    public function __construct(
        public string $sectionKey,
        public ContentKind $kind,
        public string $basePath,
        public ?string $navigationId = null,
        public array $pageKeys = [],
    ) {
        if (! preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $sectionKey)
            || ! preg_match('~^/[a-z][a-z0-9/-]*$~D', $basePath)
            || str_ends_with($basePath, '/') || str_contains($basePath, '//')
            || (new UrlPolicy)->internalRoute($basePath)->url === null
            || ($kind === ContentKind::Blog && $navigationId === null)) {
            throw new \InvalidArgumentException('invalid_section_binding');
        }
        if ($navigationId !== null) {
            Decimal::value($navigationId, true);
        }
        foreach ($pageKeys as $key) {
            if (! Lookup::validSlug($key)) {
                throw new \InvalidArgumentException('invalid_page_binding');
            }
        }
    }

    public function url(?string $slug): ?string
    {
        return $slug !== null && Lookup::validSlug($slug) ? $this->basePath.'/'.rawurlencode($slug) : null;
    }
}
