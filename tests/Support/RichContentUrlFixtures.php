<?php

namespace Tests\Support;

use App\Support\Media\StoragePath;
use App\Support\PublicContent\UrlPolicy;

/** Synthetic cases only. PHP is authoritative; clients consume the generated JSON expectations. */
final class RichContentUrlFixtures
{
    public static function encoded(): string
    {
        $policy = new UrlPolicy;
        $cases = [];
        foreach ([
            'http://editorial.invalid/article?a=b&c=d', 'https://editorial.invalid/article',
            'mailto:editor@example.invalid', 'tel:+421123456', '#chapter', '/books/title', 'books/title',
            'javascript:alert(1)', 'data:text/html,test', '//remote.invalid/a', '\\remote.invalid/a',
            'https://user:pass@remote.invalid/a', 'https://remote.invalid:bad/a', 'https://remote.invalid/%0a',
            '/%2e%2e/private', '%252f%252fremote.invalid', '/storage/document.pdf', 'storage/document.pdf',
            '/%73torage/document.pdf', '/storage%2fdocument.pdf', '/%2573torage/document.pdf',
            'https://old.example.invalid/storage/document.pdf', 'https://OLD.EXAMPLE.INVALID/storage/document.pdf',
            'https://editorial.invalid/storage/document.pdf', '/storage/covers/Žena%20kniha.jpg',
            'covers/Žena kniha.jpg', '/storage/a%2fb.jpg', '/private/file.pdf', 'unsafe.svg',
            'https://www.youtube.com/embed/abcdefghijk', 'https://www.youtube.com/watch?v=abcdefghijk',
            'https://youtu.be/abcdefghijk', 'https://www.youtube.com.evil.invalid/embed/abcdefghijk',
            'http://www.youtube.com/embed/abcdefghijk', 'https://www.youtube.com/embed/abcdefghijk?autoplay=1',
            'https://player.vimeo.com/video/12345', 'https://vimeo.com/12345',
        ] as $input) {
            $origins = ['https://old.example.invalid'];
            $embed = $policy->embed($input);
            $cases[] = [
                'input' => $input, 'storageOrigins' => $origins,
                'link' => $policy->link($input)->url,
                'publicLink' => $policy->publicLink($input, $origins)->url,
                'internalRoute' => $policy->internalRoute($input)->url,
                'storageReference' => StoragePath::isReference($input, $origins),
                'storageKey' => StoragePath::normalize($input, $origins),
                'embed' => $embed === null ? null : ['provider' => $embed->provider, 'id' => $embed->id, 'url' => $embed->url()],
            ];
        }

        return json_encode(['schema' => 'rcm-url-fixtures-v1', 'cases' => $cases],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }
}
