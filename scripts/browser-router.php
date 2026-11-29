<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require dirname(__DIR__).'/tests/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$public = dirname(__DIR__).'/public';
$file = realpath($public.$path);
if ($file && str_starts_with($file, $public.'/') && is_file($file)) {
    $extension = pathinfo($file, PATHINFO_EXTENSION);
    $mime = ['css' => 'text/css', 'js' => 'application/javascript', 'woff2' => 'font/woff2', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'][$extension] ?? null;
    if ($mime !== null) {
        header('Content-Type: '.$mime);
        readfile($file);

        return;
    }
}
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$sessions = $app->storagePath('framework/testing-browser-sessions');
if (! is_dir($sessions)) {
    mkdir($sessions, 0700, true);
}
config([
    'session.driver' => 'file', 'session.files' => $sessions,
    'inertia.ssr.enabled' => true, 'inertia.ssr.throw_on_error' => true,
    'inertia.ssr.url' => 'http://127.0.0.1:13714', 'inertia.devtools.enabled' => false,
]);
$app->handleRequest(Request::capture());
