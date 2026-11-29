<?php

require dirname(__DIR__).'/tests/bootstrap.php';
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/vendor/bin/phpunit').' '.implode(' ', array_map(escapeshellarg(...), array_slice($argv, 1))), $status);
exit($status);
