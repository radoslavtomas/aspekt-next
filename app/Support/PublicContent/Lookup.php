<?php

namespace App\Support\PublicContent;

use App\Enums\Locale;

final readonly class Lookup
{
    /** @param list<string> $languages Explicit content-language selection, not a fallback order. */
    public function __construct(
        public ContentKind $kind,
        public string $sectionKey,
        public string $slug,
        public Locale $locale,
        public array $languages,
        public CategorySelection $category,
        public ?int $personType = null,
    ) {
        if (! preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $sectionKey) || ! self::validSlug($slug)
            || $languages === [] || count($languages) !== count(array_unique($languages))
            || array_diff($languages, ['', 'sk', 'en']) !== []) {
            throw new \InvalidArgumentException('invalid_lookup');
        }
    }

    public static function validSlug(string $slug): bool
    {
        return $slug !== '' && strlen($slug) <= 255 && mb_check_encoding($slug, 'UTF-8')
            && ! preg_match('/[\\x00-\\x20\\x7f\\/\\\\\\\\?#%<>"]/u', $slug) && ! in_array($slug, ['.', '..'], true);
    }

    public function withSlug(string $slug): self
    {
        return new self($this->kind, $this->sectionKey, $slug, $this->locale, $this->languages, $this->category, $this->personType);
    }
}
