<?php

namespace App\Providers;

use App\Http\Middleware\EnsureActiveStaff;
use App\Models\User;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User && request()->hasSession()) {
                session()->put('staff_auth_version', $event->user->staff_auth_version);
            }
        });
        if (! in_array(config('mail.default'), ['log', 'array'], true)) {
            throw new \LogicException('Outbound mail is disabled in this foundation.');
        }
        Livewire::addPersistentMiddleware([
            EnsureMultiFactorAuthenticationIsEnabled::class,
            EnsureActiveStaff::class,
        ]);
        Password::defaults(fn () => Password::min(14));
    }
}
