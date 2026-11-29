<?php

use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__).'/tests/bootstrap.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$root = dirname(__DIR__);
if (! $app->environment('testing') || $app->basePath() !== $root
    || $app->storagePath() !== $root.'/storage'
    || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== ':memory:'
    || config('database.connections.sqlite.url')
    || config('database.connections.mysql.unix_socket') !== ''
    || config('view.compiled') !== $root.'/storage/framework/views') {
    throw new RuntimeException('Isolation probe failed.');
}
echo 'isolated';
