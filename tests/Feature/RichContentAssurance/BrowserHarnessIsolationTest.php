<?php

namespace Tests\Feature\RichContentAssurance;

use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Support\RichContentBrowserHarness;
use Tests\TestCase;

final class BrowserHarnessIsolationTest extends TestCase
{
    public function test_application_boot_does_not_register_any_assurance_fixture_route(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString('_assurance', $route->uri());
        }
        foreach (['editor', 'render', 'csp-control'] as $path) {
            $this->get('/_assurance/rich-content/'.$path)->assertNotFound();
        }
    }

    public function test_browser_harness_refuses_registration_without_the_mandatory_isolation_marker(): void
    {
        $original = getenv('ASPEKT_TEST_ISOLATION');
        try {
            putenv('ASPEKT_TEST_ISOLATION=0');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('rich_content_browser_test_only');
            RichContentBrowserHarness::registerRoutes();
        } finally {
            putenv('ASPEKT_TEST_ISOLATION='.$original);
        }
    }

    public function test_real_livewire_save_persists_canonical_state_for_a_new_component_request(): void
    {
        $this->withoutVite();
        $first = Livewire::test(RichContentBrowserHarness::class);
        $first->set('data.body', ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'attrs' => ['onclick' => 'synthetic()'], 'content' => [
                ['type' => 'text', 'text' => 'Persisted independent assurance'],
            ]],
        ]])->call('save')->assertHasNoErrors();
        $this->assertSame('<p>Persisted independent assurance</p>', session('rich_content_assurance.html'));
        $this->assertSame(1, session('rich_content_assurance.revision'));
        $second = Livewire::test(RichContentBrowserHarness::class);
        $this->assertStringContainsString('Persisted independent assurance', json_encode($second->get('data'), JSON_THROW_ON_ERROR));
        $second->call('save')->assertHasNoErrors();
        $this->assertSame('<p>Persisted independent assurance</p>', session('rich_content_assurance.html'));
        $this->assertSame(2, session('rich_content_assurance.revision'));
    }

    public function test_real_signed_http_livewire_update_can_save_the_persisted_fixture(): void
    {
        $this->withoutVite();
        RichContentBrowserHarness::registerRoutes();
        $this->withoutExceptionHandling();
        $html = $this->get('/_assurance/rich-content/editor')->assertOk()->getContent();
        preg_match('/wire:snapshot="([^"]+)"/', $html, $match);
        $this->assertArrayHasKey(1, $match);
        $snapshot = html_entity_decode($match[1], ENT_QUOTES);
        Livewire::flushState();
        $this->postJson(route('default-livewire.update'), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'save', 'params' => []]],
        ]]], ['X-Livewire' => ''])->assertOk();
        $this->assertSame(1, session('rich_content_assurance.revision'));
    }
}
