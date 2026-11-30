<?php

namespace App\Support\RichContent;

use App\Support\Media\MediaResolution;

final readonly class TransformationResult implements \JsonSerializable
{
    use DoesNotSerialize;

    /** @param list<ReviewIssue> $issues
     * @param  list<array{reference: string, purpose: string, identity: ?string}>  $assets
     * @param  list<EmbedDescriptor>  $embeds
     * @param  list<MediaResolution>  $media
     */
    public function __construct(
        public ?CanonicalHtml $canonical,
        public ?RenderSafeHtml $rendered,
        public array $issues,
        public array $assets,
        public array $embeds,
        public string $fingerprint,
        public array $media = [],
    ) {}
}
