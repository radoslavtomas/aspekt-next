<?php

namespace App\Filament\RichContent;

use Filament\Schemas\Components\StateCasts\Contracts\StateCast;

final readonly class CanonicalStateCast implements StateCast
{
    public function __construct(private EditorContent $content) {}

    public function get(mixed $state): ?string
    {
        return $this->content->persist($state);
    }

    public function set(mixed $state): mixed
    {
        // Filament casts run before persisted HTML is exposed to the browser.
        return $state === null || $state === '' ? $state : $this->content->hydrate($state);
    }
}
