<?php

namespace App\Filament\RichContent;

use App\Support\Media\MediaResolver;
use App\Support\Media\MediaStatus;
use App\Support\RichContent\ContentPolicy;
use Filament\Forms\Components\RichEditor\FileAttachmentProviders\Contracts\FileAttachmentProvider;
use Filament\Forms\Components\RichEditor\RichContentAttribute;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use LogicException;

final readonly class VerifiedAttachmentProvider implements FileAttachmentProvider
{
    /** @param list<string> $permittedIdentities Server-authorized identities for this field/record. */
    public function __construct(private ContentPolicy $policy, private array $permittedIdentities) {}

    public function attribute(RichContentAttribute $attribute): static
    {
        return $this;
    }

    public function getFileAttachmentUrl(mixed $file): ?string
    {
        if (! is_string($file) || ! in_array($file, $this->permittedIdentities, true)) {
            return null;
        }
        foreach ($this->policy->verifiedMedia as $media) {
            if ($media->identity !== $file) {
                continue;
            }
            $resolution = (new MediaResolver($this->policy))->resolveBatch([[
                'reference' => $media->key, 'purpose' => $media->purpose, 'identity' => $file,
            ]])[0];

            return $resolution->status === MediaStatus::VerifiedPublic ? $resolution->url : null;
        }

        return null;
    }

    public function saveUploadedFileAttachment(TemporaryUploadedFile $file): never
    {
        throw new LogicException('rich_content_uploads_disabled');
    }

    public function getDefaultFileAttachmentVisibility(): string
    {
        return 'private';
    }

    public function isExistingRecordRequiredToSaveNewFileAttachments(): bool
    {
        return false;
    }

    public function cleanUpFileAttachments(array $exceptIds): void
    {
        // Reusable evidence is not editor-owned storage. Never delete on detach.
    }
}
