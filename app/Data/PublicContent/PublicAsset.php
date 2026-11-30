<?php

namespace App\Data\PublicContent;

use App\Support\Media\MediaResolution;
use App\Support\Media\MediaStatus;
use App\Support\PublicContent\Decimal;

final readonly class PublicAsset
{
    private function __construct(private MediaResolution $resolution, private string $kind, private ?string $name) {}

    public static function verified(MediaResolution $resolution, string $kind, ?string $name = null): ?self
    {
        if ($resolution->status !== MediaStatus::VerifiedPublic || $resolution->media === null || $resolution->url === null) {
            return null;
        }
        if (! in_array($kind, ['file', 'download', 'image'], true)
            || ($kind === 'image' && $resolution->media->purpose !== 'image')
            || ($kind === 'file' && ! str_starts_with($resolution->media->identity, 'files:'))
            || ($kind === 'download' && ! str_starts_with($resolution->media->identity, 'downloads:'))) {
            throw new \InvalidArgumentException('invalid_asset_kind');
        }

        return new self($resolution, $kind, $name);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $asset = $this->resolution->media ?? throw new \LogicException('missing_verified_media');
        $data = ['id' => Decimal::value(explode(':', $asset->identity)[1], true), 'kind' => $this->kind,
            'url' => $this->resolution->url, 'name' => $this->name, 'mime' => $asset->detectedMime,
            'bytes' => $asset->bytes, 'width' => $asset->width, 'height' => $asset->height, 'alt' => $asset->alternativeText];
        ContractSchema::assert('PublicAsset', $data);

        return $data;
    }
}
