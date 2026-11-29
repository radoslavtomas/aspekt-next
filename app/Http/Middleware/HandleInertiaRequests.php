<?php

namespace App\Http\Middleware;

use App\Data\ShellProps;
use App\Enums\Locale;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        return [...parent::share($request), ...(new ShellProps(Locale::from(app()->getLocale())))->toArray()];
    }
}
