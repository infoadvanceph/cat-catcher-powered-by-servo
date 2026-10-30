<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

function mailSetupAdmin(PDO $pdo, array $body): array {
    $identifier = trim(accountText($body, 'adminUsername')); $password = accountText($body, 'adminPassword');
    if ($identifier==='' || strlen($identifier)>254 || $password==='' || strlen($password)>1024) accountReply($pdo, ['error'=>'Enter the existing administrator username and password.'], 422);
    if (!accountLimit($pdo,'login-ip',accountIp(),30,900) || !accountLimit($pdo,'login-account',strtolower($identifier),12,900)) accountReply($pdo,['error'=>'Too many login attempts. Try again in 15 minutes.'],429);
    $user = accountRow($pdo,'SELECT * FROM users WHERE username=? OR email=? LIMIT 1',[$identifier,strtolower($identifier)]);
    $valid = password_verify($password, $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi');
    if (!$user || !$valid) accountReply($pdo,['error'=>'Incorrect administrator username/email or password.'],401);
    if ($user['role']!=='admin') accountReply($pdo,['error'=>'Only an existing administrator can configure the system email sender.'],403);
    // Existing admins may bootstrap SMTP before their email is verified.
    // This authorizes email setup only, never login or other system features.
    return $user;
}
function mailSetupStatus(): array {
    $settings = null; $issue = null;
    try {
        $config = finderPawsMailConfig();
        $settings = ['host'=>$config['host'],'port'=>$config['port'],'encryption'=>$config['encryption'],
            'username'=>$config['username'],'fromEmail'=>$config['from_email'],'fromName'=>$config['from_name'],
            'testedAt'=>finderPawsMailEnvironmentManaged() ? null : ($config['tested_at'] ?? null)];
    } catch (FinderPawsMailSetupError $error) { $issue = $error->setupCode; }
    catch (Throwable $error) { $issue = 'SMTP_SETUP_FAILED'; }
    return ['revision'=>finderPawsMailRevision(),'configured'=>$settings!==null,'settings'=>$settings,
        'issueCode'=>$issue,'managedByEnvironment'=>finderPawsMailEnvironmentManaged()];
}
function finderPawsHandleMailSetup(PDO $pdo, string $action, string $method): never {
    if ($method!=='POST') accountReply($pdo,['error'=>'POST required.'],405);
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS'])!=='off';
    if (!$https && !in_array(accountIp(),['127.0.0.1','::1'],true)) accountReply($pdo,['error'=>'Open email setup on HTTPS or on localhost.'],426);
    $body = accountBody(); $admin = mailSetupAdmin($pdo, $body);
    if ($action==='admin_mail_status') accountReply($pdo,['administrator'=>['username'=>$admin['username'],'name'=>$admin['display_name']], 'sender'=>mailSetupStatus()]);
    if (finderPawsMailEnvironmentManaged()) accountReply($pdo,['error'=>'Email settings are managed by the hosting environment. Ask the server administrator to update them there.'],409);
    $revision = accountText($body,'revision');
    if (!preg_match('/^[a-f0-9]{64}$/D',$revision) || !hash_equals(finderPawsMailRevision(),$revision)) accountReply($pdo,['error'=>'Sender settings changed. Check the saved setup again before making changes.'],409);
    if (!accountLimit($pdo,'mail-setup-admin',$admin['id'],5,900) || !accountLimit($pdo,'mail-setup-ip',accountIp(),10,3600)) accountReply($pdo,['error'=>'Too many sender connection tests. Try again later.'],429);
    $email = strtolower(trim(accountText($body,'senderEmail'))); $password = accountText($body,'senderPassword');
    $username = trim(accountText($body,'smtpUsername',$email)); $fromName = trim(accountText($body,'senderName','FinderPaws'));
    if ($password==='' || strlen($password)>512 || strlen($username)>254 || strlen($email)>254 || accountLength($fromName)>100) accountReply($pdo,['error'=>'Enter the sender email and its App Password, with a valid sender name.'],422);
    $config = ['host'=>accountText($body,'host','smtp.gmail.com'),'port'=>$body['port'] ?? 587,
        'encryption'=>accountText($body,'encryption','tls'),'username'=>$username,'password'=>$password,
        'from_email'=>$email,'from_name'=>$fromName ?: 'FinderPaws','timeout'=>15,'cafile'=>''];
    try { $config = finderPawsValidateMailConfig($config); }
    catch (FinderPawsMailSetupError $error) { accountReply($pdo,['error'=>'Sender settings are invalid: ' . $error->getMessage(),'errorCode'=>$error->setupCode],422); }
    $adminPassword = accountText($body,'adminPassword');
    $pdo->commit(); // Network I/O must not block all community/account requests.
    try { finderPawsCheckSmtp($config); }
    catch (Throwable $error) {
        // Do not print raw provider replies or any form credentials.
        error_log('FinderPaws sender connection test did not pass.');
        $reason = $error instanceof RuntimeException ? $error->getMessage() : 'SMTP connection check failed.';
        if (str_contains($reason,'credentials (code 535)')) $reason = 'The sender email/App Password was rejected. Use the same Gmail account that generated the App Password.';
        out(['error'=>$reason . ' Sender settings were not saved; the previous setup was kept.','errorCode'=>'SMTP_TEST_FAILED'],503);
    }
    accountLock($pdo);
    $current = accountRow($pdo,"SELECT * FROM users WHERE id=? AND role='admin'",[$admin['id']]);
    if (!$current || !password_verify($adminPassword,$current['password_hash'])) accountReply($pdo,['error'=>'Administrator access changed during the connection test. Authenticate again.'],403);
    if (finderPawsMailEnvironmentManaged() || !hash_equals(finderPawsMailRevision(),$revision)) accountReply($pdo,['error'=>'Sender settings changed during the connection test. Check setup again. No settings were overwritten.'],409);
    try { finderPawsSaveMailSettings($config,$admin['id']); }
    catch (Throwable $error) { accountReply($pdo,['error'=>'The sender passed its connection test, but protected server storage is not writable. Ask the administrator to fix storage permissions.','errorCode'=>'SMTP_SAVE_FAILED'],503); }
    accountReply($pdo,['message'=>'Sender connection verified and saved. Users can now request email PINs using their own email addresses.', 'sender'=>mailSetupStatus()]);
}
