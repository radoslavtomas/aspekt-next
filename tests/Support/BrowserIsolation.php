<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Vite;

final class BrowserIsolation
{
    public static function configure(): void
    {
        $hot = storage_path('framework/isolated-browser.no-hot');
        if (is_file($hot)) {
            throw new \RuntimeException('Browser smoke requires built assets and no hot file.');
        }
        Vite::useHotFile($hot);
        config([
            'inertia.ssr.enabled' => true, 'inertia.ssr.throw_on_error' => true,
            'inertia.ssr.url' => 'http://127.0.0.1:13714',
            'inertia.ssr.hot_url' => null, 'inertia.devtools.enabled' => false,
        ]);
        Http::preventStrayRequests();
        Http::allowStrayRequests(['http://127.0.0.1:13714/render', 'http://127.0.0.1:13714/health']);
        Http::globalOptions(['allow_redirects' => false, 'timeout' => 5, 'connect_timeout' => 2]);
        Mail::fake();
    }
}
