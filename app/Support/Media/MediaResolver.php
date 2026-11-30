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
        if ($references === []) {
            return [];
        }
        if (count($references) > $this->policy->maxNodes) {
            throw new \InvalidArgumentException('media_reference_limit');
        }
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
            $asset = $this->policy->verifiedReference($key, $reference['purpose'], $reference['identity']);
            if ($asset === null) {
                $resolved[] = new MediaResolution($this->policy->isMissing($key) ? MediaStatus::Missing : MediaStatus::Unverified);

                continue;
            }
            $resolved[] = new MediaResolution(MediaStatus::VerifiedPublic, '/storage/'.StoragePath::encode($asset->key), $asset);
        }

        return $resolved;
    }
}
