<?php

namespace App\Support\Media;

final class StoragePath
{
    public const VERSION = 'storage-v2';

    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'pdf', 'txt', 'mp3', 'mp4'];

    /** Classify only: decoding never authorizes or repairs an ambiguous storage key.
     * @param  list<string>  $origins
     */
    public static function isReference(string $reference, array $origins = []): bool
    {
        if (strlen($reference) > 4096) {
            return true;
        }
        for ($i = 0; $i < 5; $i++) {
            $parts = parse_url($reference);
            if ($parts !== false) {
                $path = ltrim($parts['path'] ?? '', '/');
                if ($path === 'storage' || str_starts_with($path, 'storage/')) {
                    if (! isset($parts['scheme']) && ! isset($parts['host'])) {
                        return true;
                    }
                    foreach ($origins as $origin) {
                        $allowed = parse_url($origin);
                        if ($allowed !== false && strtolower($parts['host'] ?? '') === strtolower($allowed['host'] ?? '')
                            && strtolower($parts['scheme'] ?? '') === strtolower($allowed['scheme'] ?? '')) {
                            return true;
                        }
                    }
                }
            }
            $decoded = rawurldecode($reference);
            if ($decoded === $reference) {
                break;
            }
            $reference = $decoded;
        }

        return false;
    }

    /** @param list<string> $origins Exact explicitly approved old origins; never wildcard hosts. */
    public static function normalize(string $reference, array $origins = []): ?string
    {
        if ($reference === '' || strlen($reference) > 1024 || ! mb_check_encoding($reference, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f-\x9f\\\\?#]/u', $reference) || str_starts_with($reference, '//')) {
            return null;
        }
        if (str_contains($reference, '://')) {
            $matched = false;
            foreach ($origins as $origin) {
                if (str_starts_with($reference, $origin.'/storage/')) {
                    $reference = substr($reference, strlen($origin));
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                return null;
            }
        }
        if (str_contains($reference, ':')) {
            return null;
        }
        $reference = str_starts_with($reference, '/storage/') ? substr($reference, 9) : ltrim($reference, '/');
        $segments = explode('/', $reference);
        if (count($segments) > 16) {
            return null;
        }
        $normalized = [];
        foreach ($segments as $segment) {
            $decoded = rawurldecode($segment);
            // Encoded separators/dots and nested encodings are rejected, not "fixed".
            if ($decoded === '' || strlen($decoded) > 180 || ! mb_check_encoding($decoded, 'UTF-8')
                || trim($decoded) === '' || preg_match('/[\x00-\x1f\x7f-\x9f\\\\\/%:?#]/u', $decoded)
                || in_array($decoded, ['.', '..'], true) || str_starts_with($decoded, '.')) {
                return null;
            }
            $normalized[] = $decoded;
        }
        if (in_array(strtolower($normalized[0]), ['private', 'app', 'framework', 'logs', 'vendor', 'bootstrap', 'storage'], true)) {
            return null;
        }
        $name = $normalized[array_key_last($normalized)];
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($extension, self::EXTENSIONS, true)
            || preg_match('/\.(?:php[0-9]?|phtml|phar|html?|svg|js|exe|sh)(?:\.|$)/i', $name)) {
            return null;
        }

        return implode('/', $normalized);
    }

    public static function encode(string $key): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $key)));
    }
}
