<?php

namespace App\Support\Media;

use App\Support\RichContent\ContentPolicy;

final readonly class MediaResolver
{
    public function __construct(private ContentPolicy $policy) {}

    /** Pure batch operation. Duplicate references/identities are retained; no filesystem or network calls.
     * @param  list<array{reference: string, purpose: string, identity: ?string}>  $references
     * @return list<MediaResolution>
     */
    public function resolveBatch(array $references): array
    {
        $resolved = [];
        foreach ($references as $reference) {
            $key = StoragePath::normalize($reference['reference'], $this->policy->storageOrigins);
            if ($key === null) {
                $resolved[] = new MediaResolution(MediaStatus::Unsafe);

                continue;
            }
            if (! in_array($reference['purpose'], ['image', 'download', 'audio', 'video'], true)) {
                $resolved[] = new MediaResolution(MediaStatus::Unsupported);

                continue;
            }
            $matches = array_values(array_filter($this->policy->verifiedMedia, static fn (VerifiedMedia $asset): bool => $asset->key === $key
                && $asset->purpose === $reference['purpose'] && ($reference['identity'] === null || $asset->identity === $reference['identity'])));
            if (count($matches) !== 1) {
                $resolved[] = new MediaResolution(in_array($key, $this->policy->missingKeys, true) ? MediaStatus::Missing : MediaStatus::Unverified);

                continue;
            }
            $asset = $matches[0];
            $resolved[] = new MediaResolution(MediaStatus::VerifiedPublic, '/storage/'.StoragePath::encode($asset->key), $asset);
        }

        return $resolved;
    }
}
