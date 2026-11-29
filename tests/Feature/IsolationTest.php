<?php

namespace Tests\Feature;

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\Process\Process;
use Tests\Support\BrowserIsolation;
use Tests\TestCase;

class IsolationTest extends TestCase
{
    public function test_hostile_inherited_configuration_cannot_select_another_app_or_database(): void
    {
        $process = new Process([PHP_BINARY, base_path('scripts/isolation-probe.php')], base_path(), [
            'APP_ENV' => 'production', 'APP_BASE_PATH' => '/nonexistent/synthetic-app',
            'LARAVEL_STORAGE_PATH' => '/nonexistent/synthetic-storage',
            'VIEW_COMPILED_PATH' => '/nonexistent/synthetic-views',
            'APP_ROUTES_CACHE' => '/nonexistent/synthetic-routes',
            'APP_SERVICES_CACHE' => '/nonexistent/synthetic-services',
            'APP_PACKAGES_CACHE' => '/nonexistent/synthetic-packages',
            'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'not_a_test_database',
            'DB_HOST' => 'outbound.invalid', 'DB_URL' => 'mysql://synthetic@outbound.invalid/not_test',
            'DB_SOCKET' => '/nonexistent/synthetic.sock', 'TEST_DB_CONNECTION' => 'sqlite',
        ]);
        $process->mustRun();
        $this->assertSame('isolated', trim($process->getOutput()));
    }

    public function test_inherited_config_cache_is_rejected_before_boot(): void
    {
        $process = new Process([PHP_BINARY, base_path('scripts/isolation-probe.php')], base_path(), [
            'APP_CONFIG_CACHE' => '/nonexistent/synthetic-config.php',
        ]);
        $process->run();
        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('Tests refuse cached configuration', $process->getErrorOutput().$process->getOutput());
    }

    public function test_browser_mode_overrides_hot_ssr_and_blocks_non_loopback_egress(): void
    {
        config(['inertia.ssr.hot_url' => 'https://outbound.invalid']);
        Vite::useHotFile(__FILE__);
        BrowserIsolation::configure();
        $this->assertFalse(Vite::isRunningHot());
        $this->assertNull(config('inertia.ssr.hot_url'));
        $this->assertSame('http://127.0.0.1:13714', config('inertia.ssr.url'));
        $this->expectException(StrayRequestException::class);
        Http::get('https://outbound.invalid');
    }

    public function test_default_feature_network_is_blocked(): void
    {
        $this->expectException(StrayRequestException::class);
        Http::post('https://outbound.invalid', ['synthetic' => true]);
    }
}
