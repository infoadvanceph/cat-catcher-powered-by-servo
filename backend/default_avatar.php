<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404); exit;
}

// Pick once when the verified account is created. No external avatar service or GD needed.
function finderPawsRandomAvatar(): string {
    $file = __DIR__ . '/avatars/cat-' . sprintf('%02d', random_int(1, 24)) . '.png';
    $bytes = file_get_contents($file);
    if ($bytes === false) throw new RuntimeException('Default profile picture is unavailable.');
    return 'data:image/png;base64,' . base64_encode($bytes);
}
