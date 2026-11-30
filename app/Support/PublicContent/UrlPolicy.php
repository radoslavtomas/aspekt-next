<?php

namespace App\Support\PublicContent;

use App\Support\Media\StoragePath;
use App\Support\RichContent\EmbedDescriptor;

/** No network, redirects, origin inference or storage semantics in editorial links. */
final readonly class UrlPolicy
{
    public const VERSION = 'url-v2';

    /** Editorial public transport cannot grant public-media authorization.
     * @param  list<string>  $storageOrigins
     */
    public function publicLink(string $url, array $storageOrigins = []): UrlDecision
    {
        return StoragePath::isReference($url, $storageOrigins)
            ? new UrlDecision(null, 'media_evidence_required') : $this->link($url);
    }

    public function link(string $url): UrlDecision
    {
        if ($url === '' || strlen($url) > 2048 || ! mb_check_encoding($url, 'UTF-8')) {
            return new UrlDecision(null, 'unsafe_url');
        }
        $decoded = $url;
        for ($i = 0; $i < 4; $i++) {
            if (preg_match('/[\x00-\x20\x7f\\\\<>"]/u', $decoded) || str_starts_with($decoded, '//')) {
                return new UrlDecision(null, 'unsafe_url');
            }
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }
        if ($i === 4 || preg_match('/[\x00-\x20\x7f\\\\<>"]/u', $decoded) || str_starts_with($decoded, '//')) {
            return new UrlDecision(null, 'unsafe_url');
        }
        $parts = parse_url($url);
        $decodedParts = parse_url($decoded);
        if ($parts === false || $decodedParts === false || isset($parts['user']) || isset($parts['pass'])
            || isset($decodedParts['user']) || isset($decodedParts['pass'])
            || ($parts['scheme'] ?? null) !== ($decodedParts['scheme'] ?? null)
            || ($parts['host'] ?? null) !== ($decodedParts['host'] ?? null)) {
            return new UrlDecision(null, 'unsafe_url');
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if (in_array($scheme, ['http', 'https'], true)) {
            $host = $parts['host'] ?? '';
            if ($host === '' || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|\[[0-9a-f:]+\])$/iD', $host)
                || str_contains($host, '..') || (isset($parts['port']) && ! in_array($parts['port'], [80, 443], true))) {
                return new UrlDecision(null, 'unsafe_url');
            }
        } elseif ($scheme === 'mailto') {
            if (! preg_match('/^mailto:[^?@:\s]+@[^?@:\s]+\.[^?@:\s]+$/iD', $url)) {
                return new UrlDecision(null, 'unsafe_url');
            }
        } elseif ($scheme === 'tel') {
            if (! preg_match('/^tel:\+?[0-9().-]{3,40}$/D', $url)) {
                return new UrlDecision(null, 'unsafe_url');
            }
        } elseif ($scheme !== '' || isset($parts['host']) || str_contains(explode('/', $decoded)[0], ':')) {
            return new UrlDecision(null, 'unsafe_url');
        }
        foreach (explode('/', $decodedParts['path'] ?? '') as $segment) {
            if (in_array($segment, ['.', '..'], true)) {
                return new UrlDecision(null, 'unsafe_url');
            }
        }

        return new UrlDecision($url);
    }

    public function internalRoute(string $url): UrlDecision
    {
        $decision = $this->publicLink($url);

        return $decision->url !== null && str_starts_with($url, '/') && ! str_starts_with($url, '//')
            ? $decision : new UrlDecision(null, 'unsafe_internal_route');
    }

    public function embed(string $url): ?EmbedDescriptor
    {
        if ($this->link($url)->url === null) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['fragment'])) {
            return null;
        }
        $host = $parts['host'] ?? '';
        $path = $parts['path'] ?? '';
        if (in_array($host, ['www.youtube.com', 'youtube.com', 'www.youtube-nocookie.com'], true)
            && ! isset($parts['query']) && preg_match('~^/embed/([A-Za-z0-9_-]{11})$~D', $path, $match)) {
            return new EmbedDescriptor('youtube', $match[1]);
        }
        if (in_array($host, ['www.youtube.com', 'youtube.com'], true) && $path === '/watch'
            && preg_match('/^v=([A-Za-z0-9_-]{11})$/D', $parts['query'] ?? '', $match)) {
            return new EmbedDescriptor('youtube', $match[1]);
        }
        if ($host === 'youtu.be' && ! isset($parts['query']) && preg_match('~^/([A-Za-z0-9_-]{11})$~D', $path, $match)) {
            return new EmbedDescriptor('youtube', $match[1]);
        }
        if (! isset($parts['query']) && (($host === 'player.vimeo.com' && preg_match('~^/video/([1-9][0-9]{0,11})$~D', $path, $match))
            || ($host === 'vimeo.com' && preg_match('~^/([1-9][0-9]{0,11})$~D', $path, $match)))) {
            return new EmbedDescriptor('vimeo', $match[1]);
        }

        return null;
    }
}
