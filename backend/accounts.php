<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404); exit;
}
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/mail_setup.php';
require_once __DIR__ . '/default_avatar.php';

function accountText(array $body, string $key, string $default = ''): string {
    return isset($body[$key]) && is_string($body[$key]) ? $body[$key] : $default;
}
function accountLength(string $value): int {
    $count = preg_match_all('/./us', $value);
    return $count === false ? PHP_INT_MAX : $count;
}
function accountBody(): array {
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if ($raw === false || strlen($raw) > 16384) out(['error'=>'Account request is too large.'], 413);
    $value = json_decode($raw, true);
    if (!is_array($value)) out(['error'=>'A JSON account request is required.'], 422);
    return $value;
}
function accountKey(): string { return finderPawsSecurityKey(); }

function accountLock(PDO $pdo): void {
    $pdo->beginTransaction();
    // Lock the same app state row as the community adapter to serialize
    // account registration, verification and other account changes.
    $state = $pdo->query('SELECT * FROM app_state WHERE singleton = 1 FOR UPDATE')->fetch();
    if (!$state || !(bool)$state['initialized']) throw new RuntimeException('Run database setup first.');
    $security = $pdo->query('SELECT email_gate_migrated FROM account_security_state WHERE singleton = 1')->fetch();
    if (!$security || !(bool)$security['email_gate_migrated']) throw new RuntimeException('Run the updated database setup first.');
}
function accountReply(PDO $pdo, array $payload, int $status = 200): never {
    // Commit deliberately on ordinary invalid-password/PIN replies so attempt
    // counters survive. Exceptions roll back in the route's catch block.
    if ($pdo->inTransaction()) $pdo->commit();
    out($payload, $status);
}
function accountRow(PDO $pdo, string $sql, array $values = []): ?array {
    $statement = $pdo->prepare($sql); $statement->execute($values);
    return $statement->fetch() ?: null;
}
function accountLimit(PDO $pdo, string $category, string $identity, int $maximum, int $seconds): bool {
    $key = hash_hmac('sha256', $category . ':' . $identity, accountKey()); $now = time();
    $row = accountRow($pdo, 'SELECT * FROM account_security_limits WHERE limit_key = ? FOR UPDATE', [$key]);
    if (!$row || $now - (int)$row['window_start'] >= $seconds) {
        $pdo->prepare('INSERT INTO account_security_limits (limit_key,window_start,hits) VALUES (?,?,1) ON DUPLICATE KEY UPDATE window_start=VALUES(window_start),hits=1')->execute([$key,$now]);
        return true;
    }
    if ((int)$row['hits'] >= $maximum) return false;
    $pdo->prepare('UPDATE account_security_limits SET hits=hits+1 WHERE limit_key=?')->execute([$key]);
    return true;
}
function accountIp(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'); }
function accountAuth(PDO $pdo): array {
    $header = finderPawsAuthorizationHeader();
    if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/iD', $header, $m)) accountReply($pdo, ['error'=>'The server did not receive a valid login token.','errorCode'=>$header === '' ? 'AUTH_HEADER_MISSING' : 'AUTH_HEADER_INVALID'], 401);
    $user = accountRow($pdo, 'SELECT * FROM users WHERE session_token=? AND session_token<>? LIMIT 1', [$m[1],'']);
    if (!$user) accountReply($pdo, ['error'=>'Your session has expired. Please log in again.','errorCode'=>'AUTH_SESSION_INVALID'], 401);
    if (!$user['email_verified_at']) accountReply($pdo, ['error'=>'Verify your email through the login page first.'], 403);
    return $user;
}
function accountPublic(array $row): array {
    $extra = json_decode($row['payload_json'], true) ?: [];
    return ['id'=>$row['id'],'username'=>$row['username'],'name'=>$row['display_name'],
        'email'=>$row['email'],'emailVerified'=>!empty($row['email_verified_at']),
        'role'=>$row['role'],'avatar'=>$extra['avatar'] ?? '🐱',
        'location'=>$extra['location'] ?? '', 'contactNumber'=>$extra['contactNumber'] ?? ''];
}
function accountValidateEmail(PDO $pdo, string $email, string $userId = ''): void {
    if (strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL) || preg_match('/[^\x21-\x7e]/', $email)) {
        accountReply($pdo, ['error'=>'Enter a valid email address using standard email characters.'], 422);
    }
    if (accountRow($pdo, 'SELECT id FROM users WHERE email=? AND id<>? LIMIT 1', [$email,$userId])) {
        accountReply($pdo, ['error'=>'This email cannot be used for another active account. Try logging in.'], 409);
    }
}
function accountPinHash(string $id, string $pin): string { return hash_hmac('sha256', $id . ':' . $pin, accountKey()); }
function accountMailReady(PDO $pdo): array {
    try { return finderPawsMailConfig(); }
    catch (FinderPawsMailSetupError $error) {
        error_log('FinderPaws SMTP setup [' . $error->setupCode . ']: ' . $error->getMessage());
        accountReply($pdo, ['error'=>finderPawsMailSetupMessage($error),'errorCode'=>$error->setupCode], 503);
    }
    catch (Throwable $error) {
        // Private config parse/errors must not expose literal credentials.
        error_log('FinderPaws SMTP setup: unexpected configuration error.');
        accountReply($pdo, ['error'=>'Email sender setup could not be loaded. Contact the administrator.','errorCode'=>'SMTP_SETUP_FAILED'], 503);
    }
}
function accountSendChallenge(PDO $pdo, array $config, array $challenge, string $pin): never {
    $pdo->commit(); // Do not hold the whole community lock during SMTP I/O.
    try { finderPawsSendPin($config, $challenge['email'], $pin, $challenge['username']); }
    catch (Throwable $error) {
        error_log('FinderPaws SMTP delivery: ' . $error->getMessage());
        // No verification succeeds before SMTP acceptance; no user was created.
        out(['error'=>'The verification email could not be sent. Check the sender setup or try again later.'], 503);
    }
    $pdo->prepare('UPDATE email_pin_challenges SET delivered_at=? WHERE id=? AND pin_hash=? AND consumed_at IS NULL')
        ->execute([time(),$challenge['id'],accountPinHash($challenge['id'],$pin)]);
    out(['verificationRequired'=>true,'challengeId'=>$challenge['id'],'email'=>$challenge['email'],
        'expiresAt'=>gmdate('c',$challenge['expires_at']),'resendAfter'=>60,
        'message'=>'A verification PIN was sent to the email you provided. Check your inbox and spam folder.'], 202);
}
function accountNewChallenge(PDO $pdo, array $details, array $config): never {
    $email = $details['email']; $now = time();
    if (!accountLimit($pdo,'send-email',$email,3,3600) || !accountLimit($pdo,'send-ip',accountIp(),12,3600)) {
        accountReply($pdo,['error'=>'Too many verification emails requested. Try again in one hour.'],429);
    }
    // Periodic cleanup removes temporary password hashes and stale rate buckets.
    $pdo->prepare('DELETE FROM email_pin_challenges WHERE hard_expires_at<?')->execute([$now-3600]);
    $pdo->prepare('DELETE FROM account_security_limits WHERE window_start<?')->execute([$now-86400]);
    $id=bin2hex(random_bytes(32)); $pin=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);
    $challenge=$details+['id'=>$id,'expires_at'=>$now+600];
    $pdo->prepare('INSERT INTO email_pin_challenges (id,purpose,user_id,username,email,display_name,password_hash,pin_hash,created_at,expires_at,hard_expires_at,last_sent_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$details['purpose'],$details['user_id'],$details['username'],$email,$details['display_name'],
            $details['password_hash'],accountPinHash($id,$pin),$now,$now+600,$now+1800,$now]);
    accountSendChallenge($pdo,$config,$challenge,$pin);
}
function accountChallenge(PDO $pdo, string $id): array {
    if (!preg_match('/^[a-f0-9]{64}$/D',$id)) accountReply($pdo,['error'=>'Start email verification again.'],422);
    $row=accountRow($pdo,'SELECT * FROM email_pin_challenges WHERE id=? FOR UPDATE',[$id]);
    if (!$row || $row['consumed_at']!==null || (int)$row['hard_expires_at']<=time()) accountReply($pdo,['error'=>'This verification session ended. Start again.'],410);
    if ((int)$row['attempts']>=5) accountReply($pdo,['error'=>'Too many incorrect PIN attempts. Start verification again.'],429);
    return $row;
}
function finderPawsHandleAccountRequest(string $action, string $method): never {
    $pdo=finderPawsConnection(require __DIR__ . '/config.php');
    header('Cache-Control: private, no-store');
    try {
        accountLock($pdo);
        if (in_array($action, ['admin_mail_status','admin_mail_save'], true)) finderPawsHandleMailSetup($pdo, $action, $method);
        if ($action==='login' || $action==='account_verify_start') {
            if ($method!=='POST') accountReply($pdo,['error'=>'POST required.'],405);
            $body=accountBody(); $identifier=trim(accountText($body,'username')); $password=accountText($body,'password');
            if (strlen($identifier)>254 || strlen($password)>1024) accountReply($pdo,['error'=>'Invalid login details.'],422);
            if (!accountLimit($pdo,'login-ip',accountIp(),30,900) || !accountLimit($pdo,'login-account',strtolower($identifier),12,900)) {
                accountReply($pdo,['error'=>'Too many login attempts. Try again in 15 minutes.'],429);
            }
            $user=accountRow($pdo,'SELECT * FROM users WHERE username=? OR email=? LIMIT 1',[$identifier,strtolower($identifier)]);
            $valid=password_verify($password,$user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi');
            if (!$user || !$valid) accountReply($pdo,['error'=>'Incorrect username/email or password.'],401);
            if ($action==='login') {
                if (!$user['email_verified_at']) accountReply($pdo,['error'=>'Verify your email before logging in.',
                    'verificationRequired'=>true,'needsEmail'=>empty($user['email']),'email'=>$user['email'] ?? ''],403);
                $token=bin2hex(random_bytes(32));
                $pdo->prepare('UPDATE users SET session_token=? WHERE id=?')->execute([$token,$user['id']]);
                accountReply($pdo,['user'=>accountPublic($user),'token'=>$token]);
            }
            if ($user['email_verified_at']) accountReply($pdo,['error'=>'This account is already verified. Please log in.'],409);
            $email=strtolower(trim($user['email'] ?: accountText($body,'email')));
            accountValidateEmail($pdo,$email,$user['id']);
            $config=accountMailReady($pdo);
            accountNewChallenge($pdo,['purpose'=>'existing','user_id'=>$user['id'],'username'=>$user['username'],
                'email'=>$email,'display_name'=>$user['display_name'],'password_hash'=>null],$config);
        }
        if ($action==='register') {
            if ($method!=='POST') accountReply($pdo,['error'=>'POST required.'],405);
            $body=accountBody(); $username=trim(accountText($body,'username')); $name=trim(accountText($body,'name'));
            $email=strtolower(trim(accountText($body,'email'))); $password=accountText($body,'password');
            if (!preg_match('/^[A-Za-z0-9_.-]{3,20}$/D',$username)) accountReply($pdo,['error'=>'Username must be 3–20 characters: letters, numbers, dot, dash or underscore.'],422);
            if (accountLength($password)<10 || strlen($password)>72) accountReply($pdo,['error'=>'Use a password with 10–72 bytes (at least 10 characters).'],422);
            if ($name==='' || accountLength($name)>50) accountReply($pdo,['error'=>'Enter a name using at most 50 characters.'],422);
            accountValidateEmail($pdo,$email);
            if (accountRow($pdo,'SELECT id FROM users WHERE username=?',[$username])) accountReply($pdo,['error'=>'This username is unavailable.'],409);
            $config=accountMailReady($pdo);
            accountNewChallenge($pdo,['purpose'=>'registration','user_id'=>null,'username'=>$username,'email'=>$email,
                'display_name'=>$name,'password_hash'=>password_hash($password,PASSWORD_DEFAULT)],$config);
        }
        if ($action==='email_pin_resend') {
            if ($method!=='POST') accountReply($pdo,['error'=>'POST required.'],405);
            $body=accountBody(); $row=accountChallenge($pdo,accountText($body,'challengeId')); $now=time();
            if ($now-(int)$row['last_sent_at']<60) accountReply($pdo,['error'=>'Wait 60 seconds between verification emails.'],429);
            $config=accountMailReady($pdo);
            if (!accountLimit($pdo,'send-email',$row['email'],3,3600) || !accountLimit($pdo,'send-ip',accountIp(),12,3600)) accountReply($pdo,['error'=>'Too many verification emails requested. Try again in one hour.'],429);
            $pin=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);
            $expiry=min($now+600,(int)$row['hard_expires_at']);
            $pdo->prepare('UPDATE email_pin_challenges SET pin_hash=?,expires_at=?,last_sent_at=?,delivered_at=NULL WHERE id=?')
                ->execute([accountPinHash($row['id'],$pin),$expiry,$now,$row['id']]);
            $row['expires_at']=$expiry;
            accountSendChallenge($pdo,$config,$row,$pin);
        }
        if ($action==='email_pin_verify') {
            if ($method!=='POST') accountReply($pdo,['error'=>'POST required.'],405);
            $body=accountBody(); $row=accountChallenge($pdo,accountText($body,'challengeId')); $pin=trim(accountText($body,'pin'));
            if (!accountLimit($pdo,'pin-ip',accountIp(),40,900)) accountReply($pdo,['error'=>'Too many PIN attempts. Try again in 15 minutes.'],429);
            if ($row['delivered_at']===null) accountReply($pdo,['error'=>'The verification email has not been accepted by the sender. Request a new PIN or start again.'],409);
            if ((int)$row['expires_at']<=time()) accountReply($pdo,['error'=>'PIN expired. Request a new PIN.'],410);
            if (!preg_match('/^[0-9]{6}$/D',$pin) || !hash_equals($row['pin_hash'],accountPinHash($row['id'],$pin))) {
                $pdo->prepare('UPDATE email_pin_challenges SET attempts=attempts+1 WHERE id=?')->execute([$row['id']]);
                accountReply($pdo,['error'=>'Incorrect PIN. ' . max(0,4-(int)$row['attempts']) . ' attempts remaining.'],422);
            }
            accountValidateEmail($pdo,$row['email'],$row['user_id'] ?? '');
            if ($row['purpose']==='registration') {
                if (accountRow($pdo,'SELECT id FROM users WHERE username=?',[$row['username']])) accountReply($pdo,['error'=>'This username was registered while you were verifying. Start with another username.'],409);
                $position=(int)$pdo->query('SELECT COALESCE(MAX(position_index),0)+1 FROM users')->fetchColumn();
                $id=newId('user'); $now=gmdate('c');
                $pdo->prepare('INSERT INTO users (id,username,email,display_name,role,password_hash,session_token,email_verified_at,created_at,position_index,payload_json) VALUES (?,?,?,?,?,?,?, ?,?,?,?)')
                    ->execute([$id,$row['username'],$row['email'],$row['display_name'],'user',$row['password_hash'],'',$now,$now,$position,
                        json_encode(['avatar'=>finderPawsRandomAvatar(),'location'=>'','contactNumber'=>''],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
            } else {
                $user=accountRow($pdo,'SELECT * FROM users WHERE id=?',[$row['user_id']]);
                if (!$user || $user['email_verified_at'] || ($user['email'] && strcasecmp($user['email'],$row['email'])!==0)) accountReply($pdo,['error'=>'This account verification is no longer valid. Please log in again.'],409);
                $pdo->prepare('UPDATE users SET email=?,email_verified_at=?,session_token=? WHERE id=?')->execute([$row['email'],gmdate('c'),'',$user['id']]);
            }
            // Consume every parallel draft for this email and wipe password/PIN
            // hashes immediately. A verified PIN never creates a second user.
            $pdo->prepare("UPDATE email_pin_challenges SET consumed_at=?,password_hash=NULL,pin_hash=REPEAT('0',64) WHERE email=? AND consumed_at IS NULL")
                ->execute([time(),$row['email']]);
            accountReply($pdo,['message'=>'Email verified. You can now log in.','email'=>$row['email']]);
        }
        $user=accountAuth($pdo);
        // Account Settings is read-only: no account-removal operations exist.
        if ($action==='account_status') {
            if ($method!=='GET') accountReply($pdo,['error'=>'GET required.'],405);
            accountReply($pdo,['user'=>accountPublic($user)]);
        }
        accountReply($pdo,['error'=>'Unknown account action.'],404);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
