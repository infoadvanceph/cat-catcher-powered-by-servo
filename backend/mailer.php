<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404); exit;
}

require_once __DIR__ . '/security_key.php';

// Dependency-free SMTP sender. AUTH credentials are sent only after verified TLS.
// No mail(), fake delivery mode, PIN logging, or certificate-validation bypass.
final class FinderPawsMailSetupError extends RuntimeException {
    public function __construct(public readonly string $setupCode, string $message) {
        parent::__construct($message);
    }
}

function finderPawsSavedMailPath(): string { return __DIR__ . '/storage/mail_settings.json'; }
function finderPawsMailStorageKey(): string {
    return hash_hmac('sha256', 'FinderPaws SMTP encryption v1', finderPawsSecurityKey(), true);
}
function finderPawsReadSavedMailSettings(): array {
    if (!extension_loaded('openssl')) throw new FinderPawsMailSetupError('SMTP_OPENSSL_DISABLED', 'PHP OpenSSL is required to read saved email settings.');
    try {
        $raw = file_get_contents(finderPawsSavedMailPath(), false, null, 0, 65537);
        if ($raw === false || strlen($raw) > 65536) throw new RuntimeException();
        $record = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($record) || ($record['version'] ?? 0) !== 1) throw new RuntimeException();
        $nonce = base64_decode((string)($record['nonce'] ?? ''), true);
        $tag = base64_decode((string)($record['tag'] ?? ''), true);
        $cipher = base64_decode((string)($record['ciphertext'] ?? ''), true);
        if ($nonce === false || strlen($nonce)!==12 || $tag === false || strlen($tag)!==16 || $cipher === false || $cipher==='') throw new RuntimeException();
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', finderPawsMailStorageKey(), OPENSSL_RAW_DATA, $nonce, $tag, 'FinderPaws SMTP settings v1');
        if ($plain === false) throw new RuntimeException();
        $config = json_decode($plain, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($config)) throw new RuntimeException();
        return $config;
    } catch (Throwable $error) {
        throw new FinderPawsMailSetupError('SMTP_SAVED_SETTINGS_UNREADABLE', 'Saved email settings cannot be decrypted. Preserve the original security key or reconfigure the sender through Administrator Email Setup.');
    }
}
function finderPawsSaveMailSettings(array $config, string $adminId): void {
    $nonce = random_bytes(12); $tag = '';
    $config['tested_at'] = gmdate('c'); $config['saved_by'] = $adminId;
    $cipher = openssl_encrypt(json_encode($config, JSON_THROW_ON_ERROR), 'aes-256-gcm', finderPawsMailStorageKey(), OPENSSL_RAW_DATA, $nonce, $tag, 'FinderPaws SMTP settings v1', 16);
    if ($cipher === false) throw new RuntimeException('Could not protect sender settings.');
    $record = json_encode(['version'=>1,'nonce'=>base64_encode($nonce),'tag'=>base64_encode($tag),'ciphertext'=>base64_encode($cipher)], JSON_THROW_ON_ERROR);
    $path = finderPawsSavedMailPath();
    $temporary = tempnam(dirname($path), 'mail_settings_');
    if ($temporary === false) throw new RuntimeException('Protected sender storage is not writable.');
    try {
        @chmod($temporary, 0600);
        $handle = fopen($temporary, 'wb');
        if (!$handle) throw new RuntimeException('Protected sender storage could not be opened.');
        try {
            if (fwrite($handle, $record)!==strlen($record) || !fflush($handle)) throw new RuntimeException('Sender settings could not be saved.');
        } finally { fclose($handle); }
        if (!rename($temporary, $path)) throw new RuntimeException('Sender settings could not be replaced.');
        @chmod($path, 0600);
    } finally { if (is_file($temporary)) @unlink($temporary); }
}
function finderPawsMailEnvironmentManaged(): bool {
    foreach (['HOST','PORT','ENCRYPTION','USERNAME','PASSWORD','FROM_EMAIL','FROM_NAME','CAFILE'] as $name) {
        if (getenv('FINDERPAWS_SMTP_' . $name) !== false) return true;
    }
    return false;
}
function finderPawsMailRevision(): string {
    $parts = [];
    foreach ([finderPawsSavedMailPath(), __DIR__ . '/mail.config.local.php'] as $path) {
        $parts[] = is_file($path) ? (hash_file('sha256', $path) ?: 'unreadable') : 'missing';
    }
    foreach (['HOST','PORT','ENCRYPTION','USERNAME','PASSWORD','FROM_EMAIL','FROM_NAME','CAFILE'] as $name) $parts[] = getenv('FINDERPAWS_SMTP_' . $name);
    return hash_hmac('sha256', json_encode($parts, JSON_THROW_ON_ERROR), finderPawsSecurityKey());
}

function finderPawsMailConfig(): array {
    $local = __DIR__ . '/mail.config.local.php';
    $exists = is_file($local);
    $saved = is_file(finderPawsSavedMailPath());
    $config = [];
    if ($saved) { $config = finderPawsReadSavedMailSettings(); }
    elseif ($exists) {
        $bufferLevel = ob_get_level();
        ob_start();
        try {
            $config = require $local;
            $unexpectedOutput = (string)ob_get_contents();
        } catch (Throwable $error) {
            // Parser messages can contain literal credential text. Never print
            // or log the original exception from a private config file.
            throw new FinderPawsMailSetupError('SMTP_CONFIG_SYNTAX', 'The private sender configuration has a PHP syntax error. Fix backend/mail.config.local.php.');
        } finally {
            // A missing PHP opening tag can print the entire private file.
            // Swallow all config output before returning a safe error.
            while (ob_get_level() > $bufferLevel) ob_end_clean();
        }
        if (trim($unexpectedOutput) !== '') throw new FinderPawsMailSetupError('SMTP_CONFIG_SYNTAX', 'The private sender file contains output outside PHP code. Use the complete example starting with <?php and save as UTF-8 without a BOM.');
        if (!is_array($config)) throw new FinderPawsMailSetupError('SMTP_CONFIG_FORMAT', 'The private sender file must return a PHP configuration array.');
    }
    $environment = false;
    foreach (['host','port','encryption','username','password','from_email','from_name','cafile'] as $name) {
        $value = getenv('FINDERPAWS_SMTP_' . strtoupper($name));
        if ($value !== false) { $config[$name] = $value; $environment = true; }
    }
    if (!$exists && !$saved && !$environment) {
        throw new FinderPawsMailSetupError('SMTP_CONFIG_MISSING', 'No email sender has been configured. Open Administrator Email Setup on the login page and save a tested sender there.');
    }
    return finderPawsValidateMailConfig($config);
}

function finderPawsValidateMailConfig(array $config): array {
    $config += ['host'=>'','port'=>587,'encryption'=>'tls','username'=>'','password'=>'',
        'from_email'=>'','from_name'=>'FinderPaws','timeout'=>15,'cafile'=>''];
    foreach (['host','port','encryption','username','password','from_email','from_name','timeout','cafile'] as $name) {
        if (!is_string($config[$name]) && !is_int($config[$name])) {
            throw new FinderPawsMailSetupError('SMTP_CONFIG_TYPE', 'An email configuration setting has an invalid value type: ' . $name . '.');
        }
    }
    foreach (['host','encryption','username','from_email','from_name','cafile'] as $name) $config[$name] = trim((string)$config[$name]);
    $config['encryption'] = strtolower($config['encryption']);
    foreach (['username','password','from_email'] as $name) {
        if (str_contains(strtoupper((string)$config[$name]), 'YOUR_')) {
            throw new FinderPawsMailSetupError('SMTP_CREDENTIALS_PLACEHOLDER', 'The sender file still contains example email/App Password placeholders. Replace the username, password and from_email settings locally.');
        }
    }
    if ($config['host'] === '') throw new FinderPawsMailSetupError('SMTP_HOST_MISSING', 'The SMTP host is empty. Check the private sender file and any FINDERPAWS_SMTP_HOST environment override.');
    if (!preg_match('/^[A-Za-z0-9.-]+$/D', $config['host'])) throw new FinderPawsMailSetupError('SMTP_HOST_INVALID', 'The SMTP host must be a hostname, without a URL prefix or port.');
    $port = filter_var($config['port'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
    if ($port === false) throw new FinderPawsMailSetupError('SMTP_PORT_INVALID', 'The SMTP port must be a number between 1 and 65535.');
    $config['port'] = $port;
    if (!in_array($config['encryption'], ['tls','ssl'], true)) throw new FinderPawsMailSetupError('SMTP_ENCRYPTION_INVALID', 'Use tls for STARTTLS or ssl for implicit TLS.');
    if ($config['username'] === '') throw new FinderPawsMailSetupError('SMTP_USERNAME_MISSING', 'The SMTP sender username is empty. Check the private file and any environment override.');
    if ((string)$config['password'] === '') throw new FinderPawsMailSetupError('SMTP_PASSWORD_MISSING', 'The SMTP sender password/App Password is empty. Check the private file and any environment override.');
    if (!filter_var($config['from_email'], FILTER_VALIDATE_EMAIL)) throw new FinderPawsMailSetupError('SMTP_FROM_EMAIL_INVALID', 'The sender from_email must be a valid email address.');
    if (preg_match('/[\r\n]/', $config['username'] . $config['from_email'] . $config['from_name'])) throw new FinderPawsMailSetupError('SMTP_HEADER_INVALID', 'Remove line breaks from the sender username, address and name.');
    // Google displays App Passwords in groups. Remove their display spacing;
    // other providers retain their exact password, including any spaces.
    if (strtolower($config['host']) === 'smtp.gmail.com') {
        $config['password'] = preg_replace('/\s+/', '', (string)$config['password']);
        if ($config['password'] === '') throw new FinderPawsMailSetupError('SMTP_PASSWORD_MISSING', 'The Gmail App Password is empty.');
    }
    if (!extension_loaded('openssl')) throw new FinderPawsMailSetupError('SMTP_OPENSSL_DISABLED', 'PHP OpenSSL is disabled in the PHP runtime serving this project. Enable it in the loaded php.ini and restart the PHP server.');
    if ($config['cafile'] !== '' && (!is_file($config['cafile']) || !is_readable($config['cafile']))) throw new FinderPawsMailSetupError('SMTP_CA_FILE_INVALID', 'The configured trusted CA bundle cannot be read. Fix the cafile setting; keep TLS verification enabled.');
    $config['timeout'] = max(5, min(20, (int)$config['timeout']));
    return $config;
}

function finderPawsMailSetupMessage(FinderPawsMailSetupError $error): string {
    return match ($error->setupCode) {
        'SMTP_CONFIG_MISSING' => 'The system email sender has not been configured. Contact the administrator before requesting a PIN.',
        'SMTP_CREDENTIALS_PLACEHOLDER' => 'Email sender setup is incomplete: example email/App Password values are still present. Contact the administrator.',
        'SMTP_CONFIG_SYNTAX', 'SMTP_CONFIG_FORMAT', 'SMTP_CONFIG_TYPE' => 'The system email sender configuration is invalid. Contact the administrator to correct it.',
        'SMTP_OPENSSL_DISABLED' => 'The server cannot use secure email because PHP OpenSSL is disabled. Contact the administrator.',
        'SMTP_USERNAME_MISSING', 'SMTP_PASSWORD_MISSING' => 'The system sender email or App Password is missing. Contact the administrator.',
        default => 'The system email connection settings are invalid. Contact the administrator.',
    };
}

function finderPawsSmtpSession(array $config, ?callable $deliver = null): void {
    $ssl = ['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false,
        'peer_name'=>$config['host'],'crypto_method'=>STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
            | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0)];
    if ($config['cafile'] !== '') $ssl['cafile'] = $config['cafile'];
    $context = stream_context_create(['ssl'=>$ssl]);
    $scheme = $config['encryption'] === 'ssl' ? 'ssl' : 'tcp';
    $socket = @stream_socket_client($scheme . '://' . $config['host'] . ':' . (int)$config['port'],
        $errorNumber, $errorString, $config['timeout'], STREAM_CLIENT_CONNECT, $context);
    if ($socket === false) throw new RuntimeException('SMTP connection failed. Check network, host, port and trusted certificates.');
    stream_set_timeout($socket, $config['timeout']);
    $deadline = microtime(true) + 45;
    $read = function(array $allowed, string $stage) use ($socket, $deadline): string {
        $text = ''; $code = null;
        for ($i=0; $i<100; $i++) {
            if (microtime(true) > $deadline) throw new RuntimeException('SMTP total timeout during ' . $stage . '.');
            $line = fgets($socket, 4096);
            if ($line === false || !preg_match('/^(\d{3})([ -])/', $line, $matches)) {
                throw new RuntimeException('SMTP response unavailable during ' . $stage . '.');
            }
            if ($code !== null && $code !== (int)$matches[1]) throw new RuntimeException('Invalid multiline SMTP response.');
            $code = (int)$matches[1]; $text .= $line;
            if ($matches[2] === ' ') {
                if (!in_array($code, $allowed, true)) throw new RuntimeException('SMTP rejected ' . $stage . ' (code ' . $code . ').');
                return $text;
            }
        }
        throw new RuntimeException('SMTP response exceeded the limit.');
    };
    $write = function(string $value) use ($socket): void {
        $length = strlen($value); $written = 0;
        while ($written < $length) {
            $count = fwrite($socket, substr($value, $written));
            if ($count === false || $count === 0) throw new RuntimeException('SMTP write failed.');
            $written += $count;
        }
    };
    $command = function(string $value, array $allowed, string $stage) use ($write, $read): string {
        $write($value . "\r\n"); return $read($allowed, $stage);
    };
    try {
        $read([220], 'greeting');
        $hello = $command('EHLO localhost', [250], 'EHLO');
        if ($config['encryption'] === 'tls') {
            if (!preg_match('/^250[ -]STARTTLS\b/im', $hello)) throw new RuntimeException('SMTP server did not offer STARTTLS.');
            $command('STARTTLS', [220], 'STARTTLS');
            if (@stream_socket_enable_crypto($socket, true, $ssl['crypto_method']) !== true) {
                throw new RuntimeException('SMTP TLS certificate verification or handshake failed.');
            }
            $hello = $command('EHLO localhost', [250], 'secure EHLO');
        }
        if (!preg_match('/^250[ -]AUTH(?:=|\s).*\bLOGIN\b/im', $hello)) {
            throw new RuntimeException('SMTP sender requires a provider supporting AUTH LOGIN over TLS.');
        }
        $command('AUTH LOGIN', [334], 'authentication');
        $command(base64_encode((string)$config['username']), [334], 'username');
        $command(base64_encode((string)$config['password']), [235], 'credentials');
        if ($deliver !== null) $deliver($command, $write, $read);
        // Acceptance is the success boundary. A lost QUIT response must not
        // turn an accepted email into a reported delivery failure.
        @fwrite($socket, "QUIT\r\n");
    } finally { fclose($socket); }
}

function finderPawsCheckSmtp(array $config): void {
    finderPawsSmtpSession($config);
}

function finderPawsSendPin(array $config, string $recipient, string $pin, string $username): void {
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $recipient)
        || !preg_match('/^[0-9]{6}$/D', $pin)) throw new RuntimeException('Invalid verification email.');
        $subject = 'FinderPaws email verification PIN';
        $body = "Your FinderPaws verification PIN is: $pin\r\n\r\n"
            . "Account username: $username\r\nEmail: $recipient\r\n\r\n"
            . "Enter this PIN on the FinderPaws verification page. It expires in up to 10 minutes within this verification session.\r\n"
            . "Use only the newest PIN after requesting a resend. Do not share this code.\r\n"
            . "If you did not request this, ignore this email. No account is activated without verification.\r\n";
        $fromName = '=?UTF-8?B?' . base64_encode((string)$config['from_name']) . '?=';
        $headers = ['Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'From: ' . $fromName . ' <' . $config['from_email'] . '>', 'To: <' . $recipient . '>',
            'Subject: ' . $subject, 'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr(strrchr($config['from_email'], '@'), 1) . '>',
            'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64'];
    finderPawsSmtpSession($config, function(callable $command, callable $write, callable $read) use ($config, $recipient, $headers, $body): void {
        $command('MAIL FROM:<' . $config['from_email'] . '>', [250], 'sender');
        $command('RCPT TO:<' . $recipient . '>', [250,251], 'recipient');
        $command('DATA', [354], 'message');
        $write(implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n") . ".\r\n");
        $read([250], 'message acceptance');
    });
}
