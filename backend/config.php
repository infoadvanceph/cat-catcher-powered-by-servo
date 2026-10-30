<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
// Defaults for a local XAMPP installation. For an online server set the
// FINDERPAWS_DB_* environment variables or change these values once.
return [
    'host' => getenv('FINDERPAWS_DB_HOST') ?: '127.0.0.1',
    'port' => (int)(getenv('FINDERPAWS_DB_PORT') ?: 3306),
    'database' => getenv('FINDERPAWS_DB_NAME') ?: 'finderpaws_system_v2',
    'username' => getenv('FINDERPAWS_DB_USER') ?: 'root',
    'password' => getenv('FINDERPAWS_DB_PASSWORD') !== false ? getenv('FINDERPAWS_DB_PASSWORD') : '',
    'charset' => 'utf8mb4',
];
