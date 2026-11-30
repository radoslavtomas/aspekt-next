<?php

namespace App\Support\Media;

use App\Support\RichContent\DoesNotSerialize;

/** Trusted caller-supplied verification evidence, NOT a verifier of legacy metadata. */
final readonly class VerifiedMedia implements \JsonSerializable
{
    use DoesNotSerialize;

    public const FORMATS = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4',
    ];

    public function __construct(
        public string $identity,
        public string $key,
        public string $purpose,
        public string $detectedMime,
        public string $extension,
        public string $bytes,
        public ?int $width = null,
        public ?int $height = null,
        public ?string $alternativeText = null,
    ) {
        if (! preg_match('/^(files|downloads):[1-9][0-9]{0,19}$/D', $identity)
            || StoragePath::normalize($key) !== $key || strtolower(pathinfo($key, PATHINFO_EXTENSION)) !== $extension
            || (self::FORMATS[$extension] ?? null) !== $detectedMime
            || ! in_array($purpose, ['image', 'download', 'audio', 'video'], true)
            || ($purpose === 'image' && ! str_starts_with($detectedMime, 'image/'))
            || ($purpose === 'audio' && $detectedMime !== 'audio/mpeg')
            || ($purpose === 'video' && $detectedMime !== 'video/mp4')
            || ! preg_match('/^(?:0|[1-9][0-9]{0,19})$/D', $bytes)
            || ($bytes === '0' && ! ($purpose === 'download' && $detectedMime === 'text/plain' && $extension === 'txt'))
            || (strlen($bytes) === 20 && strcmp($bytes, '18446744073709551615') > 0)
            || ($width !== null && ($width < 1 || $width > 16000))
            || ($height !== null && ($height < 1 || $height > 16000))
            || ($alternativeText !== null && (! mb_check_encoding($alternativeText, 'UTF-8') || strlen($alternativeText) > 1000))) {
            throw new \InvalidArgumentException('invalid_media_evidence');
        }
    }
}
