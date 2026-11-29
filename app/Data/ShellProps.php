<?php

namespace App\Data;

use App\Enums\Locale;

final readonly class ShellProps
{
    public function __construct(public Locale $locale) {}

    /** @return array{title: string, status: string, description: string, skip: string, language: string} */
    public function copy(): array
    {
        return $this->locale === Locale::Slovak
            ? ['title' => 'ASPEKT', 'status' => 'Základ pripravovanej stránky', 'description' => 'Technický základ novej stránky. Obsah a obchod zatiaľ nie sú dostupné.', 'skip' => 'Preskočiť na obsah', 'language' => 'Jazyk']
            : ['title' => 'ASPEKT', 'status' => 'Foundation preview', 'description' => 'Technical foundation of the new site. Content and shop are not available yet.', 'skip' => 'Skip to content', 'language' => 'Language'];
    }

    /** @return array{locale: string, shell: array{title: string, status: string, description: string, skip: string, language: string}} */
    public function toArray(): array
    {
        return ['locale' => $this->locale->value, 'shell' => $this->copy()];
    }
}
