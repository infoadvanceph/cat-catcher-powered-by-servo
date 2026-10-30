<?php
declare(strict_types=1);

// Safe, non-destructive schema setup. NO old JSON import and NO default accounts.
// FIRST_TIME_SETUP.ps1 creates a first admin ONLY after blank schema initialization.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/database.php';
$stage = 'Loading database configuration';
$config = [];
try {
    $config = require __DIR__ . '/config.php';
    $name = (string)$config['database'];
    echo 'Target: ' . $config['host'] . ':' . (int)$config['port'] . ' / ' . $name . PHP_EOL;
    $stage = 'Connecting to MySQL/MariaDB';
    $server = finderPawsConnection($config, false);
    $stage = 'Creating or opening database ' . $name;
    $server->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $stage = 'Connecting to database ' . $name;
    $pdo = finderPawsConnection($config);
    $stage = 'Reading schema.sql';
    $schema = file_get_contents(__DIR__ . '/schema.sql');
    if ($schema === false) throw new RuntimeException('Missing schema.sql.');
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $schema) as $index => $statement) {
        if (trim($statement) === '') continue;
        $stage = 'Applying schema statement ' . ($index + 1);
        if (preg_match('/CREATE TABLE IF NOT EXISTS\s+([A-Za-z0-9_]+)/i', $statement, $matches)) {
            $stage .= ' (table ' . $matches[1] . ')';
        }
        $pdo->exec($statement);
    }
    $stage = 'Reading app_state initialization status';
    $state = $pdo->query('SELECT initialized FROM app_state WHERE singleton=1')->fetchColumn();
    echo "FinderPaws schema is present. Existing records were NOT changed.\n";
    echo $state ? "Existing database initialized; no import performed.\n"
                : "New database schema ready; no admin account created.\n";
    echo "Next: follow README_FIRST_INSTALL.txt and run FIRST_TIME_SETUP.ps1 for your first administrator.\n";
} catch (Throwable $error) {
    // This file is CLI-only. Reveal the setup cause locally, without credentials
    // or a stack trace; web API errors remain unchanged.
    $detail = $error->getMessage();
    foreach ([(string)($config['password'] ?? ''), (string)(getenv('FINDERPAWS_DB_PASSWORD') ?: '')] as $secret) {
        if ($secret !== '') $detail = str_replace($secret, '[REDACTED]', $detail);
    }
    fwrite(STDERR, 'Database setup failed at: ' . $stage . PHP_EOL);
    fwrite(STDERR, 'Cause: ' . $detail . PHP_EOL);
    $driverCode = $error instanceof PDOException ? (int)($error->errorInfo[1] ?? 0) : 0;
    if ($driverCode !== 0) fwrite(STDERR, 'Database error code: ' . $driverCode . PHP_EOL);
    if (in_array($driverCode, [2002, 2003], true)) {
        fwrite(STDERR, "Check that your existing MariaDB/MySQL server is running on the target host and port.\n");
    } elseif (in_array($driverCode, [1044, 1045], true)) {
        fwrite(STDERR, "Check the database username/password and privileges in backend/config.php or FINDERPAWS_DB_* environment settings.\n");
    } elseif ($driverCode === 1932) {
        fwrite(STDERR, "The server cannot open the named table in its storage engine. Keep the database files intact; inspect the MariaDB error log.\n");
    }
    fwrite(STDERR, "Setup stopped. No administrator was created by this script.\n");
    exit(1);
}
