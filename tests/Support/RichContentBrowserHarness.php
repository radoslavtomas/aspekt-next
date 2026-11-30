<?php

namespace Tests\Support;

use App\Enums\Locale;
use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\RichContentRejected;
use App\Support\RichContent\RichContentService;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Livewire\Livewire;

/**
 * Test-only HTTP fixture. Loaded solely by scripts/browser-router.php after
 * mandatory bootstrap. Session files are worktree-local and contain only these
 * fixed synthetic fixtures, never an application database or staff identity.
 */
final class RichContentBrowserHarness extends RichContentEditorHarness
{
    private const SESSION = 'rich_content_assurance';

    public static function registerRoutes(): void
    {
        if (getenv('ASPEKT_TEST_ISOLATION') !== '1' || ! app()->environment('testing')) {
            throw new \RuntimeException('rich_content_browser_test_only');
        }
        // Test-only bounded failure diagnostics, never raw parser/driver messages.
        app(ExceptionHandler::class)->renderable(static function (\Throwable $failure) {
            if (! request()->is('_assurance/*', 'livewire-*/update')) {
                return null;
            }

            return response()->json([
                'assuranceFailure' => class_basename($failure),
                'reason' => $failure instanceof RichContentRejected ? $failure->reason : 'unclassified',
            ], 500);
        });
        Livewire::component('assurance.rich-content-editor', self::class);
        Route::middleware('web')->group(function (): void {
            Route::get('/_assurance/rich-content/editor', static function () {
                return Blade::render(<<<'BLADE'
                    <!doctype html>
                    <html lang="{{ app()->getLocale() }}">
                    <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
                    <title>Synthetic real editor assurance</title>
                    @filamentStyles
                    @livewireStyles
                    @vite('resources/css/filament/admin/theme.css')
                    </head>
                    <body>
                    <main><h1>Synthetic real editor</h1>@livewire('assurance.rich-content-editor')</main>
                    @filamentScripts
                    @livewireScripts
                    </body></html>
                    BLADE);
            });
            Route::get('/_assurance/rich-content/render', static function () {
                $stored = self::stored();
                $result = (new RichContentService)->transform('pages', 'body_sk', $stored, new ContentPolicy(renderLocale: Locale::from(app()->getLocale())));

                return Inertia::render('__Assurance/RichContent', [
                    'value' => $result->rendered->publicValue(),
                    'revision' => session(self::SESSION.'.revision', 0),
                ]);
            });
            Route::get('/_assurance/rich-content/csp-control', static function () {
                return response('<!doctype html><html><head><title>Synthetic execution negative control</title></head><body><script>window.assuranceScriptCanary=1</script><button onclick="window.assuranceEventCanary=1">Execute synthetic canary</button></body></html>');
            });
        });
    }

    public function mount(?string $fixture = null): void
    {
        parent::mount(self::stored());
    }

    public function save(): void
    {
        parent::save();
        session()->put(self::SESSION.'.html', $this->saved);
        session()->increment(self::SESSION.'.revision');
    }

    public function reopen(): void
    {
        $this->saved = self::stored();
        parent::reopen();
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div id="assurance-editor">
                <form wire:submit="save">
                    {{ $this->form }}
                    <button type="submit">Save synthetic</button>
                    <button type="button" wire:click="reopen">Reload persisted content</button>
                </form>
                <p role="status">Saved revision {{ session('rich_content_assurance.revision', 0) }}</p>
                <a href="/_assurance/rich-content/render">Render persisted content</a>
                <x-filament-actions::modals />
            </div>
            BLADE;
    }

    private static function stored(): string
    {
        if (! session()->has(self::SESSION.'.html')) {
            $case = request()->query('case');
            $case = is_string($case) ? $case : '';
            $payloads = [
                'mutation-math' => '<math><mtext><table><mglyph><style><!--</style><img title="--><img src=https://attacker.invalid/math onerror=window.assurancePayloadExecuted=1>">',
                'mutation-noscript' => '<noscript><p title="</noscript><img src=https://attacker.invalid/noscript onerror=window.assurancePayloadExecuted=1>">',
                'mutation-table' => '<table><a href="java&#x09;script:window.assurancePayloadExecuted=1"><tr><td onfocus="window.assurancePayloadExecuted=1" tabindex="0">Synthetic table survivor</table>',
                'mutation-css' => '<p style="background:u\\72l(https://attacker.invalid/css);position:fixed;inset:0;z-index:9999">Synthetic CSS survivor</p>',
                'mutation-embed' => '<div data-rc-embed="youtube" data-rc-id="abcdefghijk"><a href="https://www.youtube.com/watch?v=abcdefghijk"><img src="https://attacker.invalid/embed" onerror="window.assurancePayloadExecuted=1"></a></div>',
                'mutation-storage' => '<a href="/%2573torage/document.pdf">Synthetic unverified download</a>',
            ];
            $source = isset($payloads[$case]) ? '<p>Independent mutation survivor</p>'.$payloads[$case] : self::fixture();
            // The fixed hostile case simulates an old/direct database edit:
            // read boundaries must sanitize it; no raw value enters public props.
            $html = $case === 'hostile' || isset($payloads[$case])
                ? $source
                : (new RichContentService)->transform('pages', 'body_sk', $source, new ContentPolicy)->canonical->toHtml();
            session()->put(self::SESSION.'.html', $html);
            session()->put(self::SESSION.'.revision', 0);
        }

        return session(self::SESSION.'.html');
    }

    private static function fixture(): string
    {
        return '<h2 id="chapter">Synthetic chapter</h2><p>Žena &amp; text <strong>retained bold</strong></p>'
            .'<pre>'.str_repeat("\n", 10).'synthetic code</pre>'
            .'<div class="filament-tiptap-grid" type="asymetric-left-thirds"><div class="filament-tiptap-grid__column"><p>Grid one</p></div><div class="filament-tiptap-grid__column"><p>Grid two</p></div></div>'
            .'<details><summary>Synthetic disclosure</summary><div data-type="detailsContent"><p>Disclosure content</p></div></details>'
            .'<ul data-type="taskList"><li data-type="taskItem" data-checked="true"><p>Completed synthetic task</p></li><li data-type="taskItem" data-checked="false"><p>Pending synthetic task</p></li></ul>'
            .'<table><caption>Synthetic table</caption><thead><tr><th scope="col">Column one</th><th scope="col">Column two</th></tr></thead><tbody><tr><td>Cell one</td><td>Cell two</td></tr></tbody></table>'
            .'<p><a href="#chapter">Jump to chapter</a><a href="https://editorial.invalid/source" target="_blank">Editorial source</a></p>'
            .'<div data-youtube-video><iframe src="https://www.youtube.com/embed/abcdefghijk"></iframe></div>'
            .'<iframe src="https://player.vimeo.com/video/123456"></iframe>'
            .'<p><img src="unverified.jpg" data-id="777" alt="Supplied unavailable image"></p>'
            .'<script>window.assurancePayloadExecuted=1</script><p onclick="window.assurancePayloadExecuted=2">Safe survivor</p>'
            .'<img src="https://attacker.invalid/tracker.jpg" onerror="window.assurancePayloadExecuted=3" alt="Remote unavailable">'
            .'<svg onload="window.assurancePayloadExecuted=4"><script>window.assurancePayloadExecuted=5</script></svg>';
    }
}
