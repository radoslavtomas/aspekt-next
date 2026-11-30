<?php

namespace App\Filament\RichContent;

use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\RichContentRejected;
use App\Support\RichContent\RichContentService;
use Tiptap\Editor;

final readonly class EditorContent
{
    public function __construct(
        private string $table,
        private string $column,
        private ContentPolicy $policy,
    ) {}

    public function persist(mixed $state): ?string
    {
        if (is_array($state)) {
            $state = (new EditorDocument($this->policy))->project($state);
        }
        if ($state !== null && ! is_string($state)) {
            throw new RichContentRejected('editor_state_invalid');
        }

        return (new RichContentService)->transform($this->table, $this->column, $state, $this->policy)->canonical?->toHtml();
    }

    /** @return array<string, mixed> */
    public function hydrate(mixed $state): array
    {
        $safe = $this->persist($state);

        // Only canonical HTML reaches Tiptap. There is no raw JSON trust shortcut.
        return (new Editor(['extensions' => (new CanonicalEditorPlugin)->getTipTapPhpExtensions()]))
            ->setContent($safe === null || $safe === '' ? '<p></p>' : $safe)->getDocument();
    }

    /** @return ?array{html: string, policy: string} */
    public function preview(mixed $state): ?array
    {
        return (new RichContentService)->transform($this->table, $this->column, $this->persist($state), $this->policy)->rendered?->publicValue();
    }
}
