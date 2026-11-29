<?php

return [
    // These are deliberate runtime gates, not deployment or protected-data authorization.
    'enabled' => false,
    'write_enabled' => false,
    'allow_production' => false,
    'hmac_key' => env('LEGACY_IMPORT_HMAC_KEY'),
    // Exact source/target host, port, database, username, server_hostname,
    // server_port and CURRENT_USER principal must be independently approved.
    'connections' => [],
];
