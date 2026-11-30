<?php

namespace App\Data\PublicContent;

use App\Support\PublicContent\UrlPolicy;
use App\Support\RichContent\ContentPolicy;

final readonly class PublicLink
{
    private function __construct(private string $label, private string $url) {}

    public static function editorial(string $label, string $url, ContentPolicy $policy): ?self
    {
        return trim($label) !== '' && mb_check_encoding($label, 'UTF-8') && (new UrlPolicy)->publicLink($url, $policy->storageOrigins)->url !== null
            ? new self($label, $url) : null;
    }

    /** @return array{label: string, url: string, external: bool} */
    public function toArray(): array
    {
        return ['label' => $this->label, 'url' => $this->url, 'external' => in_array(strtolower(parse_url($this->url, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true)];
    }
}
