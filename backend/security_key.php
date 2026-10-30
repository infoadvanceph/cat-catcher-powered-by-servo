<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function finderPawsSecurityKey(): string {
    static $key = null;
    if ($key !== null) return $key;
    $provided = getenv('FINDERPAWS_SECURITY_KEY');
    if ($provided !== false && $provided !== '') {
        if (!preg_match('/^[a-f0-9]{64}$/iD', $provided)) throw new RuntimeException('Security key must contain 64 random hex characters.');
        return $key = hex2bin($provided);
    }
    $path = __DIR__ . '/storage/account_security.key';
    $handle = @fopen($path, 'c+');
    if (!$handle) throw new RuntimeException('Security key storage is not writable.');
    try {
        if (!flock($handle, LOCK_EX)) throw new RuntimeException('Security key lock failed.');
        $stored = trim(stream_get_contents($handle));
        if ($stored === '') {
            $stored = bin2hex(random_bytes(32));
            rewind($handle);
            if (fwrite($handle, $stored . "\n") !== 65 || !fflush($handle)) throw new RuntimeException('Security key could not be saved.');
            @chmod($path, 0600);
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $stored)) throw new RuntimeException('Invalid persisted security key.');
        return $key = hex2bin($stored);
    } finally { flock($handle, LOCK_UN); fclose($handle); }
}
