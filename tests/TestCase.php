<?php

namespace Tests;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    public function actingAs(Authenticatable $user, $guard = null)
    {
        parent::actingAs($user, $guard);
        if ($user instanceof User) {
            session()->put('staff_auth_version', $user->staff_auth_version);
        }

        return $this;
    }

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        if (! $app->environment('testing') || $app->configurationIsCached()
            || config('cache.default') !== 'array' || config('session.driver') !== 'array'
            || config('mail.default') !== 'array' || config('queue.default') !== 'sync'
            || config('database.connections.'.config('database.default').'.url')) {
            throw new \RuntimeException('Unsafe test configuration.');
        }
        $database = config('database.connections.'.config('database.default').'.database');
        if (! in_array($database, [':memory:', 'aspekt_test'], true)) {
            throw new \RuntimeException('Unsafe test database.');
        }
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('local');
        Storage::fake('public');

        return $app;
    }
}
