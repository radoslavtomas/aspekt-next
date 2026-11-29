<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $value = $request->session()->get('locale');
        $locale = is_string($value) ? Locale::tryFrom($value) : null;
        app()->setLocale(($locale ?? Locale::Slovak)->value);

        return $next($request);
    }
}
