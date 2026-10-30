<?php
declare(strict_types=1);
// Local administrator diagnostics only. Never expose this script over HTTP.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/mailer.php';

$arguments = array_slice($argv, 1);
if (array_diff($arguments, ['--smtp'])) {
    fwrite(STDERR, "Usage: php backend/check_email.php [--smtp]\n"); exit(1);
}
echo "FinderPaws email setup check\n";
echo 'Project: ' . dirname(__DIR__) . "\n";
echo 'PHP executable: ' . PHP_BINARY . "\n";
echo 'Loaded php.ini: ' . (php_ini_loaded_file() ?: '(none)') . "\n";
echo 'OpenSSL: ' . (extension_loaded('openssl') ? 'enabled' : 'DISABLED') . "\n";
echo 'Saved sender settings: ' . (is_file(finderPawsSavedMailPath()) ? 'found' : 'not saved through web setup yet') . "\n";
echo 'Legacy private sender file: ' . (is_file(__DIR__ . '/mail.config.local.php') ? 'found' : 'MISSING') . "\n";
$overrides = [];
foreach (['HOST','PORT','ENCRYPTION','USERNAME','PASSWORD','FROM_EMAIL','FROM_NAME','CAFILE'] as $name) {
    if (getenv('FINDERPAWS_SMTP_' . $name) !== false) $overrides[] = $name;
}
if ($overrides) echo 'Environment overrides in use (names only): ' . implode(', ', $overrides) . "\n";
try {
    $config = finderPawsMailConfig();
    echo "PASS: sender settings have valid format; no example placeholders remain.\n";
    if (!in_array('--smtp', $arguments, true)) {
        echo "NEXT: run this command with --smtp to test TLS and sender authentication.\n";
        echo "This check did not contact the provider or send any email.\n"; exit(0);
    }
    finderPawsCheckSmtp($config);
    echo "PASS: SMTP connection, verified TLS and sender authentication succeeded.\n";
    echo "No email was sent by this checker. Now request a PIN from the login/signup page.\n";
    exit(0);
} catch (FinderPawsMailSetupError $error) {
    fwrite(STDERR, 'FAIL [' . $error->setupCode . ']: ' . $error->getMessage() . "\n"); exit(2);
} catch (RuntimeException $error) {
    // SMTP exceptions contain only stage names/status codes, never commands,
    // credentials, PINs or raw provider responses.
    fwrite(STDERR, 'FAIL [SMTP_CONNECTION_FAILED]: ' . $error->getMessage() . "\n"); exit(3);
} catch (Throwable $error) {
    fwrite(STDERR, "FAIL [SMTP_CHECK_FAILED]: unexpected email setup/connection error. Check PHP OpenSSL and the private configuration.\n"); exit(3);
}
