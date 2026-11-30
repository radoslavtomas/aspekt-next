<?php

namespace App\Support\PublicContent;

use App\Data\PublicContent\PageDetail;
use App\Enums\Locale;

/** Internal selected view, intentionally not part of the frozen transport inventory. */
final readonly class PageLanguageSelection
{
    /** @param array{html:string,policy:string}|null $body */
    private function __construct(private ?string $name, private ?array $body) {}

    public static function fromPage(PageDetail $page, Locale $locale): self
    {
        $data = $page->toArray();
        $suffix = $locale === Locale::Slovak ? 'Sk' : 'En';

        return new self($data['name'.$suffix], $data['body'.$suffix]);
    }

    public function name(): ?string
    {
        return $this->name;
    }

    /** @return array{html:string,policy:string}|null */
    public function body(): ?array
    {
        return $this->body;
    }
}
