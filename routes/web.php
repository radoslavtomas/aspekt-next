<?php

use App\Enums\Locale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Foundation');
})->name('home');

Route::match(['get', 'post'], '/language/{language}', function (Request $request, string $language) {
    abort_unless(Locale::tryFrom($language), 404);
    $request->session()->put('locale', $language);

    // The foundation has one public destination; never trust Referer for redirects.
    return redirect('/');
})->name('language');
