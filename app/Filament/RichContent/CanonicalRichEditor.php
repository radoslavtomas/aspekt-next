<?php

namespace App\Filament\RichContent;

use App\Support\RichContent\ContentPolicy;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\FileAttachmentProviders\Contracts\FileAttachmentProvider;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use LogicException;
use Tiptap\Editor;

/**
 * Opt-in only; no production resource is registered by this adapter.
 * Configure with forContent(table, column, policy) before adding to a schema.
 */
final class CanonicalRichEditor extends RichEditor
{
    private ?EditorContent $canonicalContent = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fileAttachments(false)
            ->customBlocks([])
            ->mergeTags([])
            ->mentions([])
            ->json(false)
            ->resizableImages(false)
            ->linkProtocols(['http', 'https', 'mailto', 'tel'])
            ->plugins([new CanonicalEditorPlugin])
            ->toolbarButtons([
                ['bold', 'italic', 'underline', 'strike', 'subscript', 'superscript', 'link'],
                ['h2', 'h3', 'blockquote', 'codeBlock'],
                ['bulletList', 'orderedList'],
                ['undo', 'redo'],
            ]);

        // Replace native attachment-saving callbacks; even forged requests must
        // not resolve a disk URL, temporary URL, upload, cleanup or custom block.
        $this->beforeStateDehydrated(function (): void {
            $state = $this->getRawState();
            $this->rawState($state === null || $state === '' ? $state : $this->contentBoundary()->hydrate($state));
        });
        $this->saveRelationshipsUsing(static function (): void {});
    }

    public function forContent(string $table, string $column, ContentPolicy $policy): static
    {
        $this->canonicalContent = new EditorContent($table, $column, $policy);

        return $this;
    }

    private function contentBoundary(): EditorContent
    {
        return $this->canonicalContent ?? throw new LogicException('rich_content_field_unconfigured');
    }

    public function getDefaultStateCasts(): array
    {
        return [new CanonicalStateCast($this->contentBoundary())];
    }

    public function getTipTapEditor(): Editor
    {
        return new Editor(['extensions' => (new CanonicalEditorPlugin)->getTipTapPhpExtensions()]);
    }

    public function getFileAttachmentProvider(): ?FileAttachmentProvider
    {
        return null;
    }

    public function getFileAttachmentUrl(mixed $file): ?string
    {
        return null;
    }

    public function hasFileAttachments(?bool $default = null): bool
    {
        return false;
    }

    public function getUploadedFileAttachmentTemporaryUrl(TemporaryUploadedFile|string|null $attachment = null): ?string
    {
        return null;
    }

    public function saveUploadedFileAttachmentAndGetUrl(): ?string
    {
        return null;
    }

    public function saveUploadedFileAttachment(TemporaryUploadedFile $file): mixed
    {
        return null;
    }

    public function getDefaultActions(): array
    {
        return array_values(array_filter(
            parent::getDefaultActions(),
            static fn ($action): bool => $action->getName() === 'link',
        ));
    }

    public function callAfterStateUpdated(bool $shouldBubbleToParents = true): static
    {
        $state = $this->getRawState();
        $this->rawState($state === null || $state === '' ? $state : $this->contentBoundary()->hydrate($state));

        return parent::callAfterStateUpdated($shouldBubbleToParents);
    }

    public function getStateToDehydrate(mixed $state): array
    {
        // Do not inherit Filament's empty-string-to-null conversion.
        return [$this->getStatePath() => $this->contentBoundary()->persist($state)];
    }

    public function toEmbeddedHtml(): string
    {
        // Recheck Livewire's actual state on every render, not just form fill.
        $state = $this->getRawState();
        $this->rawState($state === null || $state === '' ? $state : $this->contentBoundary()->hydrate($state));

        return parent::toEmbeddedHtml();
    }
}
