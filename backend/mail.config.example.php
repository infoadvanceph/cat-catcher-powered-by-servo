<?php
declare(strict_types=1);
// Copy this WHOLE file to mail.config.local.php and fill in the sender settings.
// Keep the local file private. Never put a sender password in frontend JavaScript.
return [
    'host' => 'smtp.gmail.com',
    'port' => 587,
    'encryption' => 'tls', // tls = STARTTLS (587); ssl = implicit TLS (465)
    'username' => 'YOUR_SENDER_EMAIL@gmail.com',
    'password' => 'YOUR_APP_PASSWORD',
    'from_email' => 'YOUR_SENDER_EMAIL@gmail.com',
    'from_name' => 'FinderPaws',
    'timeout' => 15,
    'cafile' => '', // Optional absolute path to a trusted CA certificate bundle.
];
