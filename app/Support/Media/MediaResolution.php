<?php

namespace App\Support\Media;

use App\Support\RichContent\DoesNotSerialize;

final readonly class MediaResolution implements \JsonSerializable
{
    use DoesNotSerialize;

    public function __construct(
        public MediaStatus $status,
        public ?string $url = null,
        public ?VerifiedMedia $media = null,
    ) {
        if ($status === MediaStatus::VerifiedPublic) {
            if ($media === null || $url !== '/storage/'.StoragePath::encode($media->key)) {
                throw new \InvalidArgumentException('invalid_public_media_resolution');
            }
        } elseif ($url !== null || $media !== null) {
            throw new \InvalidArgumentException('unavailable_media_has_no_url');
        }
    }

    /** No key, disk, private identity or signed URL crosses this boundary.
     * @return array{url: string, format: string, bytes: string, width: ?int, height: ?int, alt: ?string}|null
     */
    public function publicValue(): ?array
    {
        if ($this->status !== MediaStatus::VerifiedPublic || $this->url === null || $this->media === null) {
            return null;
        }

        return ['url' => $this->url, 'format' => $this->media->detectedMime, 'bytes' => $this->media->bytes,
            'width' => $this->media->width, 'height' => $this->media->height, 'alt' => $this->media->alternativeText];
    }
}
