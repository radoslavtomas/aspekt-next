<?php

namespace App\Support\Media;

final readonly class MediaResolution
{
    public function __construct(
        public MediaStatus $status,
        public ?string $url = null,
        public ?VerifiedMedia $media = null,
    ) {}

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
