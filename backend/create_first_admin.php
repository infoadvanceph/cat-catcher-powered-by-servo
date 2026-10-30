<?php
declare(strict_types=1);
/**
 * Strictly one-time administrator provisioning for a completely new local database.
 * Only callable from the CLI, never HTTP; credentials are read on STDIN, not argv.
 * This script cannot reset accounts or operate on a previously initialized app.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/default_avatar.php';

function setupFail(string $message): never {
    fwrite(STDERR, "First-time setup stopped: {$message}\n");
    exit(1);
}

if (($argv[1] ?? '') !== '--initialize-blank-finderpaws') {
    setupFail('Run FIRST_TIME_SETUP.ps1 rather than opening this script in a browser.');
}

$raw = stream_get_contents(STDIN, 4096);
$values = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($values)) setupFail('Missing administrator setup input.');
$username = trim((string)($values['username'] ?? ''));
$name = trim((string)($values['name'] ?? ''));
$email = strtolower(trim((string)($values['email'] ?? '')));
$password = (string)($values['password'] ?? '');
unset($raw, $values);

if (!preg_match('/^[A-Za-z0-9_.-]{3,20}$/D', $username)) setupFail('Username must be 3-20 letters, numbers, dots, dashes or underscores.');
$nameLength = preg_match_all('/./us', $name);
if ($name === '' || $nameLength === false || $nameLength > 50) setupFail('Name must contain 1-50 characters.');
if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[^\x21-\x7e]/', $email)) {
    setupFail('A valid accessible email address is required.');
}
$passLength = preg_match_all('/./us', $password);
if ($passLength === false || $passLength < 10 || strlen($password) > 72) {
    setupFail('Password must contain at least 10 characters and at most 72 UTF-8 bytes.');
}

$config = require __DIR__ . '/config.php';
if (!in_array((string)$config['host'], ['localhost', '127.0.0.1'], true)
    || (string)$config['database'] !== 'finderpaws_system_v2'
    || (int)$config['port'] !== 3306) {
    setupFail('This initializer works only with local finderpaws_system_v2 on port 3306.');
}

$pdo = null;
try {
    $pdo = finderPawsConnection($config);
    $pdo->beginTransaction();
    $state = $pdo->query('SELECT schema_version,initialized FROM app_state WHERE singleton=1 FOR UPDATE')->fetch();
    $security = $pdo->query('SELECT email_gate_migrated FROM account_security_state WHERE singleton=1 FOR UPDATE')->fetch();
    if (!$state || (int)$state['schema_version'] !== 1 || (int)$state['initialized'] !== 0
        || !$security || (int)$security['email_gate_migrated'] !== 0) {
        throw new RuntimeException('Not an untouched first-install database.');
    }
    // Refuse an incomplete installation containing any real account or content.
    foreach (['users', 'posts', 'notifications', 'messages', 'friendships', 'camera_captures',
              'email_pin_challenges', 'account_security_limits'] as $table) {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        if ($count !== 0) throw new RuntimeException('Database contains existing content.');
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    unset($password);
    if (!is_string($hash)) throw new RuntimeException('Cannot hash administrator password.');
    $id = 'admin_' . bin2hex(random_bytes(12));
    $payload = json_encode(['avatar' => finderPawsRandomAvatar(), 'location' => '', 'contactNumber' => ''], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $insert = $pdo->prepare('INSERT INTO users (id,username,email,display_name,role,password_hash,session_token,email_verified_at,created_at,position_index,payload_json) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $insert->execute([$id,$username,$email,$name,'admin',$hash,'',null,gmdate('c'),0,$payload]);
    $pdo->exec("UPDATE app_state SET initialized=1,extra_json='{}' WHERE singleton=1");
    $pdo->exec('UPDATE account_security_state SET email_gate_migrated=1 WHERE singleton=1');
    $pdo->commit();
    echo "FIRST-TIME SETUP SUCCESSFUL\n";
    echo "Admin username: {$username}\n";
    echo "Admin email: {$email}\n";
    echo "Email not verified yet. Set up SMTP at /frontend/email-setup.html, then verify your email with a PIN.\n";
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    setupFail('The new administrator was NOT initialized. Confirm a new, empty database and check MariaDB connectivity.');
}
