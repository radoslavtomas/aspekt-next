<?php

use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';

// Narrow baseline check; not a substitute for independent secret scanning.
$process = new Process(['git', 'ls-files', '-z'], dirname(__DIR__));
$process->mustRun();
$failed = false;
foreach (array_filter(explode("\0", $process->getOutput())) as $file) {
    $path = dirname(__DIR__).'/'.$file;
    if (! is_file($path)) {
        continue;
    }
    $forbiddenFile = (str_starts_with(basename($file), '.env') && basename($file) !== '.env.example')
        || str_ends_with($file, '.sql');
    $contents = file_get_contents($path);
    $patterns = [
        '/-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----/',
        '/\bAKIA[A-Z0-9]{16}\b/',
        '/\bgh[pousr]_[A-Za-z0-9]{30,}\b/',
        '/APP_KEY=base64:[A-Za-z0-9+\/=]{32,}/',
    ];
    if ($forbiddenFile || array_any($patterns, fn (string $pattern): bool => preg_match($pattern, $contents) === 1)) {
        fwrite(STDERR, "Review possible secret/source artifact: $file\n");
        $failed = true;
    }
}
exit($failed ? 1 : 0);
