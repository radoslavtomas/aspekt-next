<?php

// Runs before Laravel boots or RefreshDatabase can connect.
$root = dirname(__DIR__);
if (is_file($root.'/bootstrap/cache/config.php') || getenv('APP_CONFIG_CACHE')) {
    throw new RuntimeException('Tests refuse cached configuration. Remove it in this worktree first.');
}
$engine = getenv('TEST_DB_CONNECTION') ?: 'sqlite';
if (! in_array($engine, ['sqlite', 'mysql', 'mariadb'], true)) {
    throw new RuntimeException('Unsupported isolated test engine.');
}
if ($engine !== 'sqlite' && getenv('CI') !== 'true') {
    throw new RuntimeException('Server database tests are restricted to disposable CI services.');
}
$port = getenv('TEST_DB_PORT') ?: '3306';
if (! preg_match('/^[0-9]{4,5}$/D', $port) || (int) $port < 1024 || (int) $port > 65535) {
    throw new RuntimeException('Invalid isolated test database port.');
}
$values = [
    'APP_BASE_PATH' => $root, 'LARAVEL_STORAGE_PATH' => $root.'/storage',
    'VIEW_COMPILED_PATH' => $root.'/storage/framework/views',
    'APP_ROUTES_CACHE' => $root.'/bootstrap/cache/routes-testing.php',
    'APP_SERVICES_CACHE' => $root.'/bootstrap/cache/services.php',
    'APP_PACKAGES_CACHE' => $root.'/bootstrap/cache/packages.php',
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false',
    'ASPEKT_TEST_ISOLATION' => '1',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('t', 32)),
    'APP_URL' => 'http://127.0.0.1', 'APP_LOCALE' => 'sk',
    'DB_CONNECTION' => $engine, 'DB_URL' => '',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => $port, 'DB_SOCKET' => '',
    'DB_DATABASE' => $engine === 'sqlite' ? ':memory:' : 'aspekt_test',
    'DB_USERNAME' => 'aspekt_test', 'DB_PASSWORD' => getenv('TEST_DB_PASSWORD') ?: '',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array',
    'QUEUE_CONNECTION' => 'sync', 'FILESYSTEM_DISK' => 'local',
    'INERTIA_SSR_ENABLED' => 'false', 'BCRYPT_ROUNDS' => '4',
    'LOG_CHANNEL' => 'null', 'SESSION_DOMAIN' => '',
];
foreach ($values as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require $root.'/vendor/autoload.php';
