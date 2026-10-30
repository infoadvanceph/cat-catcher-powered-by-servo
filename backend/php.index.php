<?php
declare(strict_types=1);

// FinderPaws Backend API
// Persistent MySQL/MariaDB storage through PDO. Run setup_database.php once.
// Start from the project root with: php -S localhost:8000 router.php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/database.php';

function out(array $payload, int $status = 200): never {
    finderPawsFinishDatabaseRequest($status < 400);
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function body(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}
function loadData(): array {
    return finderPawsDatabase()->load();
}
function saveData(array $data): void {
    finderPawsDatabase()->save($data);
}
function newId(string $prefix): string { return $prefix . '_' . bin2hex(random_bytes(8)); }
function addNotification(
    array &$data,
    string $userId,
    string $type,
    string $message,
    string $actorId = '',
    string $postId = '',
    string $commentId = ''
): void {
    if ($userId === '') {
        return;
    }

    $data['notifications'][] = [
        'id' => newId('notif'),
        'userId' => $userId,
        'type' => $type,
        'message' => $message,
        'actorId' => $actorId,
        'postId' => $postId,
        'commentId' => $commentId,
        'read' => false,
        'createdAt' => date('c')
    ];
}

function notifyCommentMentions(
    array &$data,
    array $actor,
    string $text,
    string $postId,
    string $commentId
): void {
    $accounts = [];

    foreach ($data['users'] as $account) {
        $accounts[strtolower((string)$account['username'])] = $account;
    }

    preg_match_all(
        '~(?<![\p{L}\p{N}_.@-])@([A-Za-z0-9_.-]+)(?![\p{L}\p{N}_.@-])~u',
        $text,
        $matches
    );

    $recipients = [];

    foreach ($matches[1] ?? [] as $mention) {
        $username = strtolower($mention);

        $account = $accounts[$username]
            ?? $accounts[rtrim($username, '.')]
            ?? null;

        if (!$account || $account['id'] === $actor['id']) {
            continue;
        }

        $recipients[$account['id']] = true;
    }

    foreach (array_keys($recipients) as $recipientId) {
        $message = $actor['name'] . ' mentioned you in a comment.';
        $alreadyNotified = false;

        foreach ($data['notifications'] as &$notification) {
            if (
                ($notification['userId'] ?? '') === $recipientId &&
                ($notification['postId'] ?? '') === $postId &&
                ($notification['commentId'] ?? '') === $commentId &&
                ($notification['actorId'] ?? '') === $actor['id'] &&
                in_array($notification['type'] ?? '', [
                    'post_comment',
                    'post_reply',
                    'comment_reply',
                    'comment_mention'
                ], true)
            ) {
                $notification['type'] = 'comment_mention';
                $notification['message'] = $message;
                $alreadyNotified = true;
                break;
            }
        }

        unset($notification);

        if (!$alreadyNotified) {
            addNotification(
                $data,
                $recipientId,
                'comment_mention',
                $message,
                $actor['id'],
                $postId,
                $commentId
            );
        }
    }
}

function finderPawsCommentMentions(array $data, string $text): array {
    $accounts = [];

    foreach ($data['users'] as $account) {
        $accounts[strtolower((string)$account['username'])] = $account;
    }

    preg_match_all(
        '~(?<![\p{L}\p{N}_.@-])@([A-Za-z0-9_.-]+)(?![\p{L}\p{N}_.@-])~u',
        $text,
        $matches
    );

    $mentions = [];

    foreach ($matches[1] ?? [] as $word) {
        $key = strtolower($word);

        $account = $accounts[$key]
            ?? $accounts[rtrim($key, '.')]
            ?? null;

        if (!$account) continue;

        $mentions[$account['id']] = [
            'id' => $account['id'],
            'username' => $account['username']
        ];
    }

    return array_values($mentions);
}

function finderPawsNotifyCommentMentions(
    array &$data,
    array $actor,
    array $mentions,
    string $postId,
    string $commentId,
    array $previousMentions = []
): void {
    $previousIds = array_column($previousMentions, 'id');

    foreach ($mentions as $mentioned) {
        $recipientId = $mentioned['id'];

        if (
            $recipientId === $actor['id'] ||
            in_array($recipientId, $previousIds, true)
        ) continue;

        $message = $actor['name'] . ' mentioned you in a comment.';
        $exists = false;

        foreach ($data['notifications'] as &$notification) {
            if (
                ($notification['userId'] ?? '') !== $recipientId ||
                ($notification['postId'] ?? '') !== $postId ||
                ($notification['commentId'] ?? '') !== $commentId
            ) continue;

            if (($notification['type'] ?? '') === 'comment_mention') {
                $exists = true;
                break;
            }

            if (
                ($notification['actorId'] ?? '') === $actor['id'] &&
                in_array(
                    $notification['type'] ?? '',
                    ['post_comment', 'post_reply', 'comment_reply'],
                    true
                )
            ) {
                $notification['type'] = 'comment_mention';
                $notification['message'] = $message;
                $exists = true;
                break;
            }
        }

        unset($notification);

        if (!$exists) {
            addNotification(
                $data,
                $recipientId,
                'comment_mention',
                $message,
                $actor['id'],
                $postId,
                $commentId
            );
        }
    }
}
function notifyAllUsers(
    array &$data,
    string $type,
    string $message,
    string $actorId = '',
    string $postId = ''
): void {
    foreach ($data['users'] as $targetUser) {

        $targetUserId = (string)($targetUser['id'] ?? '');

        // Huwag padalhan ng notification ang mismong gumawa ng action.
        if ($actorId !== '' && $targetUserId === $actorId) {
            continue;
        }

        addNotification(
            $data,
            $targetUserId,
            $type,
            $message,
            $actorId,
            $postId
        );
    }
}
function authUser(array $data): ?array {
    $header = finderPawsAuthorizationHeader();
    if (!preg_match('/Bearer\s+(.+)/i', $header, $m)) return null;
    $token = trim($m[1]);
    foreach ($data['users'] as $user) {
        if (!empty($user['token']) && hash_equals((string)$user['token'], $token)) return $user;
    }
    return null;
}
function requireAuth(array $data): array {
    $user = authUser($data);
    if (!$user) out(['error'=>'Your session has expired. Please log in again.',
        'errorCode'=>finderPawsAuthorizationHeader() === '' ? 'AUTH_HEADER_MISSING' : 'AUTH_SESSION_INVALID'], 401);
    if (empty($user['emailVerifiedAt'])) out(['error'=>'Verify your email through the login page first.'], 403);
    return $user;
}
function isAdmin(?array $user): bool { return $user !== null && ($user['role'] ?? 'user') === 'admin'; }
function publicUser(array $user, bool $includeEmail = false): array {
    $public = [
        'id' => $user['id'],
        'username' => $user['username'],
        'name' => $user['name'],
        'role' => $user['role'] ?? 'user',
        'avatar' => $user['avatar'] ?? '🐱',
        'location' => $user['location'] ?? '',
        'contactNumber' => $user['contactNumber'] ?? ''
    ];
    // Email is only returned for the authenticated user's own session/profile.
    if ($includeEmail) {
        $public['email'] = $user['email'] ?? '';
        $public['emailVerified'] = !empty($user['emailVerifiedAt']);
    }
    return $public;
}
function appendReplyRecursive(array &$comments, string $wanted, array $reply): bool {
    foreach ($comments as &$comment) {
        if (($comment['id'] ?? '') === $wanted) {
            if (!isset($comment['replies']) || !is_array($comment['replies'])) $comment['replies'] = [];
            $comment['replies'][] = $reply;
            return true;
        }
        if (isset($comment['replies']) && is_array($comment['replies']) && appendReplyRecursive($comment['replies'], $wanted, $reply)) return true;
    }
    return false;
}
function updateCommentRecursive(array &$comments, string $wanted, string $text, string $updatedAt): ?array {
    foreach ($comments as &$comment) {
        if (($comment['id'] ?? '') === $wanted) {
            $comment['text'] = $text;
            $comment['edited'] = true;
            $comment['updatedAt'] = $updatedAt;
            return $comment;
        }
        if (isset($comment['replies']) && is_array($comment['replies'])) {
            $found = updateCommentRecursive($comment['replies'], $wanted, $text, $updatedAt);
            if ($found !== null) return $found;
        }
    }
    return null;
}
function findComment(array $comments, string $wanted): ?array {
    foreach ($comments as $comment) {
        if (($comment['id'] ?? '') === $wanted) return $comment;
        if (isset($comment['replies']) && is_array($comment['replies'])) {
            $found = findComment($comment['replies'], $wanted);
            if ($found !== null) return $found;
        }
    }
    return null;
}
function countComments(array $comments): int {
    $total = 0;
    foreach ($comments as $comment) $total += 1 + countComments(is_array($comment['replies'] ?? null) ? $comment['replies'] : []);
    return $total;
}
function deleteCommentRecursive(array &$comments, string $wanted): bool {
    foreach ($comments as $i => &$comment) {
        if (($comment['id'] ?? '') === $wanted) { array_splice($comments, $i, 1); return true; }
        if (isset($comment['replies']) && is_array($comment['replies']) && deleteCommentRecursive($comment['replies'], $wanted)) return true;
    }
    return false;
}
function likeInCommentRecursive(array &$comments, string $wanted, string $userId, ?bool &$liked = null): bool {
    foreach ($comments as &$comment) {
        if (($comment['id'] ?? '') === $wanted) {
            $comment['likes'] = is_array($comment['likes'] ?? null) ? $comment['likes'] : [];
            $idx = array_search($userId, $comment['likes'], true);
            if ($idx === false) { $comment['likes'][] = $userId; $liked = true; }
            else { array_splice($comment['likes'], $idx, 1); $liked = false; }
            return true;
        }
        if (isset($comment['replies']) && is_array($comment['replies']) && likeInCommentRecursive($comment['replies'], $wanted, $userId, $liked)) return true;
    }
    return false;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

try {
    if (in_array($action, ['admin_mail_status','admin_mail_save','login','register','account_verify_start','email_pin_verify','email_pin_resend','account_status'], true)) {
        require_once __DIR__ . '/accounts.php';
        finderPawsHandleAccountRequest($action, $method);
    }
    if (in_array($action, ['capture_save', 'capture_list', 'capture_image', 'capture_delete', 'capture_record'], true)) {
        require_once __DIR__ . '/captures.php';
        finderPawsHandleCaptureRequest($action, $method);
    }
    if (str_starts_with($action, 'pi_')) {
        require_once __DIR__ . '/hardware.php';
        finderPawsHandleHardwareRequest($action, $method);
    }
    $data = loadData();
    switch ($action) {
        case 'reset_password':
            if ($method !== 'POST') out(['error'=>'POST required.'], 405);
            // Username alone is not proof of identity. Recovery will require a
            // verified email link when the email delivery service is configured.
            out(['error'=>'Password recovery is not available yet. Please contact the administrator.'], 403);

case 'profile':
    $user = requireAuth($data);

    if ($method === 'GET') {
        out([
            'user' => publicUser($user, true)
        ]);
    }

    if ($method === 'PUT') {
        $b = body();

        $currentEmail = strtolower(trim((string)($user['email'] ?? '')));
        $email = strtolower(trim((string)($b['email'] ?? $currentEmail)));
        if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            out(['error'=>'Please enter a valid email address.'], 422);
        }
        if ($currentEmail !== '' && $currentEmail !== $email) {
            out(['error'=>'The email linked to this account cannot be changed here.'], 422);
        }
        foreach ($data['users'] as $storedUser) {
            if (($storedUser['id'] ?? '') !== $user['id'] && strtolower(trim((string)($storedUser['email'] ?? ''))) === $email) {
                out(['error'=>'This email is already registered to another account.'], 409);
            }
        }
        $name = trim((string)($b['name'] ?? ''));
        $location = trim((string)($b['location'] ?? ''));
        $contactNumber = trim((string)($b['contactNumber'] ?? ''));
        $avatar = (string)($b['avatar'] ?? '');

        if ($name === '') {
            out([
                'error' => 'Name is required.'
            ], 422);
        }

        if (strlen($name) > 50) {
            out([
                'error' => 'Name is too long.'
            ], 422);
        }

        if (
            $contactNumber !== '' &&
            !preg_match('/^[0-9+\-\s]{7,20}$/', $contactNumber)
        ) {
            out([
                'error' => 'Invalid contact number.'
            ], 422);
        }

        if (
            $avatar !== '' &&
            !preg_match(
                '#^data:image/(jpeg|jpg|png|gif|webp);base64,#i',
                $avatar
            )
        ) {
            out([
                'error' => 'Invalid profile picture.'
            ], 422);
        }

        if (strlen($avatar) > 4 * 1024 * 1024) {
            out([
                'error' => 'Profile picture is too large.'
            ], 413);
        }

        foreach ($data['users'] as $i => $storedUser) {
            if (($storedUser['id'] ?? '') === $user['id']) {
                $data['users'][$i]['name'] = $name;
                $data['users'][$i]['email'] = $email;
                $data['users'][$i]['location'] = $location;
                $data['users'][$i]['contactNumber'] = $contactNumber;

                if ($avatar !== '') {
                    $data['users'][$i]['avatar'] = $avatar;
                }

                saveData($data);

                out([
                    'message' => 'Profile updated successfully.',
                    'user' => publicUser($data['users'][$i], true)
                ]);
            }
        }

        out([
            'error' => 'User not found.'
        ], 404);
    }

    out([
        'error' => 'Method not allowed.'
    ], 405);
    
    case 'users':
    $viewer = requireAuth($data);

    if ($method !== 'GET') {
        out([
            'error' => 'GET required.'
        ], 405);
    }

    $query = trim((string)($_GET['q'] ?? ''));

    $friendsOnly =
        (string)($_GET['friends_only'] ?? '') === '1';

    $users = [];

    foreach ($data['users'] as $storedUser) {

        $userId = (string)($storedUser['id'] ?? '');

        // Huwag ipakita ang sariling account.
        if ($userId === ($viewer['id'] ?? '')) {
            continue;
        }

        // =========================
        // FRIENDS ONLY FILTER
        // =========================
        if ($friendsOnly) {

            $isFriend = false;

            foreach ($data['friendships'] as $friendship) {

                if (
                    ($friendship['status'] ?? '') !== 'accepted'
                ) {
                    continue;
                }

                $senderId =
                    (string)($friendship['senderId'] ?? '');

                $receiverId =
                    (string)($friendship['receiverId'] ?? '');

                $samePair =
                    (
                        $senderId === ($viewer['id'] ?? '') &&
                        $receiverId === $userId
                    )
                    ||
                    (
                        $senderId === $userId &&
                        $receiverId === ($viewer['id'] ?? '')
                    );

                if ($samePair) {
                    $isFriend = true;
                    break;
                }
            }

            if (!$isFriend) {
                continue;
            }
        }

        $name = (string)($storedUser['name'] ?? '');
        $username = (string)($storedUser['username'] ?? '');

        // Kapag may search keyword,
        // pangalan o username ang hahanapin.
        if (
            $query !== '' &&
            stripos($name, $query) === false &&
            stripos($username, $query) === false
        ) {
            continue;
        }

        $users[] = [
            'id' => $userId,
            'name' => $name,
            'username' => $username,
            'role' => $storedUser['role'] ?? 'user',
            'avatar' => $storedUser['avatar'] ?? '🐱'
        ];

        // Maximum 20 recommendations/results.
        if (count($users) >= 20) {
            break;
        }
    }

    out([
        'users' => $users
    ]);
    case 'friends':
        $user = requireAuth($data);
        // =========================
        // GET FRIENDSHIP STATUS / REQUESTS
        // =========================
        if ($method === 'GET') {

            $targetUserId = trim(
                (string)($_GET['user_id'] ?? '')
            );

            // =================================
            // CHECK STATUS WITH ONE USER
            // =================================
            if ($targetUserId !== '') {

                if ($targetUserId === $user['id']) {
                    out([
                        'status' => 'self',
                        'friendship' => null
                    ]);
                }

                $targetExists = false;

                foreach ($data['users'] as $storedUser) {
                    if (
                        ($storedUser['id'] ?? '') === $targetUserId
                    ) {
                        $targetExists = true;
                        break;
                    }
                }

                if (!$targetExists) {
                    out([
                        'error' => 'User not found.'
                    ], 404);
                }

                foreach ($data['friendships'] as $friendship) {

                    $senderId =
                        (string)($friendship['senderId'] ?? '');

                    $receiverId =
                        (string)($friendship['receiverId'] ?? '');

                    $samePair =
                        (
                            $senderId === $user['id'] &&
                            $receiverId === $targetUserId
                        )
                        ||
                        (
                            $senderId === $targetUserId &&
                            $receiverId === $user['id']
                        );

                    if (!$samePair) {
                        continue;
                    }

                    $status =
                        (string)($friendship['status'] ?? '');

                    // Friends na.
                    if ($status === 'accepted') {
                        out([
                            'status' => 'friends',
                            'friendship' => $friendship
                        ]);
                    }

                    // Pending request.
                    if ($status === 'pending') {

                        if ($senderId === $user['id']) {
                            out([
                                'status' => 'pending_sent',
                                'friendship' => $friendship
                            ]);
                        }

                        out([
                            'status' => 'pending_received',
                            'friendship' => $friendship
                        ]);
                    }
                }

                // Walang active friendship/request.
                out([
                    'status' => 'none',
                    'friendship' => null
                ]);
            }

            // =================================
            // GET INCOMING PENDING REQUESTS
            // =================================

            $requests = [];

            foreach ($data['friendships'] as $friendship) {

                if (
                    ($friendship['receiverId'] ?? '') !== $user['id'] ||
                    ($friendship['status'] ?? '') !== 'pending'
                ) {
                    continue;
                }

                $senderId =
                    (string)($friendship['senderId'] ?? '');

                $senderUser = null;

                foreach ($data['users'] as $storedUser) {

                    if (
                        ($storedUser['id'] ?? '') === $senderId
                    ) {
                        $senderUser = $storedUser;
                        break;
                    }
                }

                if (!$senderUser) {
                    continue;
                }

                $requests[] = [
                    'friendship' => $friendship,

                    'user' => [
                        'id' => $senderUser['id'],
                        'name' => $senderUser['name'],
                        'username' => $senderUser['username'],
                        'role' => $senderUser['role'] ?? 'user',
                        'avatar' => $senderUser['avatar'] ?? '🐱'
                    ]
                ];
            }

            out([
                'requests' => $requests,
                'count' => count($requests)
            ]);
        }

        // =========================
        // SEND FRIEND REQUEST
        // =========================
        if ($method === 'POST') {

            $b = body();

            $targetUserId = trim(
                (string)($b['userId'] ?? '')
            );

            if ($targetUserId === '') {
                out([
                    'error' => 'User id is required.'
                ], 422);
            }

            // Hindi puwedeng i-add ang sarili.
            if ($targetUserId === $user['id']) {
                out([
                    'error' => 'You cannot add yourself.'
                ], 422);
            }

            // Check kung existing ang target user/admin.
            $targetExists = false;

            foreach ($data['users'] as $storedUser) {

                if (
                    ($storedUser['id'] ?? '') === $targetUserId
                ) {
                    $targetExists = true;
                    break;
                }
            }

            if (!$targetExists) {
                out([
                    'error' => 'User not found.'
                ], 404);
            }

            // Check existing friendship/request.
            foreach ($data['friendships'] as $i => $friendship) {

                $senderId =
                    (string)($friendship['senderId'] ?? '');

                $receiverId =
                    (string)($friendship['receiverId'] ?? '');

                $samePair =
                    (
                        $senderId === $user['id'] &&
                        $receiverId === $targetUserId
                    )
                    ||
                    (
                        $senderId === $targetUserId &&
                        $receiverId === $user['id']
                    );

                if (!$samePair) {
                    continue;
                }

                $status =
                    (string)($friendship['status'] ?? '');

                // Already friends.
                if ($status === 'accepted') {
                    out([
                        'error' => 'You are already friends.'
                    ], 409);
                }

                // Existing pending request.
                if ($status === 'pending') {

                    if ($senderId === $user['id']) {
                        out([
                            'error' => 'Friend request already sent.'
                        ], 409);
                    }

                    out([
                        'error' => 'This user already sent you a friend request.'
                    ], 409);
                }

                // Kapag previously declined,
                // puwedeng mag-send ulit.
                $data['friendships'][$i] = [
                    'id' =>
                        $friendship['id'] ?? newId('friend'),

                    'senderId' =>
                        $user['id'],

                    'receiverId' =>
                        $targetUserId,

                    'status' =>
                        'pending',

                    'createdAt' =>
                        date('c'),

                    'updatedAt' =>
                        date('c')
                ];

                addNotification(
                    $data,
                    $targetUserId,
                    'friend_request',
                    $user['name'] . ' sent you a friend request.',
                    $user['id']
                );

                saveData($data);

                out([
                    'message' => 'Friend request sent.',
                    'friendship' =>
                        $data['friendships'][$i]
                ]);
            }

            // New friend request.
            $friendship = [
                'id' => newId('friend'),
                'senderId' => $user['id'],
                'receiverId' => $targetUserId,
                'status' => 'pending',
                'createdAt' => date('c')
            ];

            $data['friendships'][] =
                $friendship;

            addNotification(
                $data,
                $targetUserId,
                'friend_request',
                $user['name'] . ' sent you a friend request.',
                $user['id']
            );

            saveData($data);

            out([
                'message' => 'Friend request sent.',
                'friendship' => $friendship
            ], 201);
        }
        // =========================
        // ACCEPT / DECLINE REQUEST
        // =========================
        if ($method === 'PUT') {

            $b = body();

            $friendshipId = trim(
                (string)($b['friendshipId'] ?? '')
            );

            $friendAction = trim(
                (string)($b['friendAction'] ?? '')
            );

            if ($friendshipId === '') {
                out([
                    'error' => 'Friend request id is required.'
                ], 422);
            }

            if (
                $friendAction !== 'accept' &&
                $friendAction !== 'decline'
            ) {
                out([
                    'error' => 'Invalid friend request action.'
                ], 422);
            }

            foreach ($data['friendships'] as $i => $friendship) {

                if (
                    ($friendship['id'] ?? '') !==
                    $friendshipId
                ) {
                    continue;
                }

                $senderId =
                    (string)($friendship['senderId'] ?? '');

                $receiverId =
                    (string)($friendship['receiverId'] ?? '');

                $status =
                    (string)($friendship['status'] ?? '');

                // Receiver lang ang puwedeng
                // mag accept o decline.
                if ($receiverId !== $user['id']) {
                    out([
                        'error' =>
                            'You cannot manage this friend request.'
                    ], 403);
                }

                // Pending requests lang ang puwedeng baguhin.
                if ($status !== 'pending') {
                    out([
                        'error' =>
                            'This friend request is no longer pending.'
                    ], 409);
                }

                // =========================
                // ACCEPT
                // =========================
                if ($friendAction === 'accept') {

                $data['friendships'][$i]['status'] =
                    'accepted';

                $data['friendships'][$i]['updatedAt'] =
                    date('c');

                addNotification(
                    $data,
                    $senderId,
                    'friend_accepted',
                    $user['name'] . ' accepted your friend request.',
                    $user['id']
                );

                saveData($data);

                out([
                    'message' =>
                        'Friend request accepted.',

                    'friendship' =>
                        $data['friendships'][$i]
                ]);
            }

                // =========================
                // DECLINE
                // =========================

                $data['friendships'][$i]['status'] =
                    'declined';

                $data['friendships'][$i]['updatedAt'] =
                    date('c');

                saveData($data);

                out([
                    'message' =>
                        'Friend request declined.',

                    'friendship' =>
                        $data['friendships'][$i]
                ]);
            }

            out([
                'error' => 'Friend request not found.'
            ], 404);
        }

        out([
            'error' => 'Method not allowed.'
        ], 405);

    case 'public_profile':
        $viewer = requireAuth($data);

        if ($method !== 'GET') {
            out([
                'error' => 'GET required.'
            ], 405);
        }

        $targetUserId = (string)($_GET['id'] ?? '');

        if ($targetUserId === '') {
            out([
                'error' => 'User id is required.'
            ], 422);
        }

        $targetUser = null;

        foreach ($data['users'] as $storedUser) {
            if (($storedUser['id'] ?? '') === $targetUserId) {
                $targetUser = $storedUser;
                break;
            }
        }

        if (!$targetUser) {
            out([
                'error' => 'User not found.'
            ], 404);
        }

        // Public profile information.
        $profile = [
            'id' => $targetUser['id'],
            'username' => $targetUser['username'],
            'name' => $targetUser['name'],
            'role' => $targetUser['role'] ?? 'user',
            'avatar' => $targetUser['avatar'] ?? '🐱',
            'location' => $targetUser['location'] ?? ''
        ];

        // Kunin lamang ang posts na ginawa ng user na ito.
        $userPosts = array_values(array_filter(
            $data['posts'],
            fn($post) =>
                ($post['authorId'] ?? '') === $targetUserId
        ));

        // Latest post muna.
        usort(
            $userPosts,
            fn($a, $b) =>
                strtotime($b['createdAt'] ?? '') <=>
                strtotime($a['createdAt'] ?? '')
        );

        out([
            'user' => $profile,
            'posts' => $userPosts
        ]);

        case 'posts':
            if ($method === 'GET') {
                // Normalize old records so the frontend can safely render them.
                foreach ($data['posts'] as &$p) {
                    $p['likes'] = is_array($p['likes'] ?? null) ? array_values(array_unique($p['likes'])) : [];
                    $p['comments'] = is_array($p['comments'] ?? null) ? $p['comments'] : [];
                }
                unset($p);
                $posts = $data['posts'];

                $withMentions = function (array $comments) use (
                    &$withMentions,
                    $data
                ): array {
                    foreach ($comments as &$comment) {
                        $comment['mentionedUsers'] =
                            finderPawsCommentMentions(
                                $data,
                                (string)($comment['text'] ?? '')
                            );

                        $comment['replies'] = $withMentions(
                            $comment['replies'] ?? []
                        );
                    }

                    unset($comment);
                    return $comments;
                };

                foreach ($posts as &$post) {
                    $post['comments'] = $withMentions(
                        $post['comments'] ?? []
                    );
                }

                unset($post);

                out(['posts' => $posts]);
            }
            $user = requireAuth($data);
            if ($method === 'POST') {
                $b = body();

                $text = trim((string)($b['text'] ?? ''));

                $category = strtolower(
                    trim((string)($b['category'] ?? ''))
                );

                $allowedCategories = [
                    'missing',
                    'found',
                    'adoption',
                    'rescue',
                    'general'
                ];

                if (
                    $category === '' ||
                    !in_array($category, $allowedCategories, true)
                ) {
                    out([
                        'error' => 'Please select a valid category.'
                    ], 422);
                }

                $images = [];

                // New multiple-image format
                if (array_key_exists('images', $b)) {
                    if (!is_array($b['images'])) {
                        out(['error' => 'Invalid images.'], 422);
                    }

                    foreach ($b['images'] as $image) {
                        if (is_string($image) && $image !== '') {
                            $images[] = $image;
                        }
                    }

                // Backward compatibility for old single-image posts
                } elseif (!empty($b['image'])) {
                    $images[] = (string)$b['image'];
                }

                if ($text === '' && count($images) === 0) {
                    out(['error' => 'Post cannot be empty.'], 422);
                }

                if (count($images) > 4) {
                    out(['error' => 'You can upload up to 4 photos per post.'], 422);
                }

                foreach ($images as $image) {
                    if (!preg_match(
                        '#^data:image/(jpeg|jpg|png|gif|webp);base64,#i',
                        $image
                    )) {
                        out(['error' => 'Invalid image format.'], 422);
                    }

                    if (strlen($image) > 8 * 1024 * 1024) {
                        out(['error' => 'Each photo must be 5 MB or smaller.'], 413);
                    }
                }

                $post = [
                    'id' => newId('post'),
                    'authorId' => $user['id'],
                    'authorName' => $user['name'],
                    'authorRole' => $user['role'],
                    'avatar' => $user['avatar'] ?? '🐱',
                    'text' => $text,
                    'category' => $category,
                    'images' => $images,
                    'likes' => [],
                    'comments' => [],
                    'edited' => false,
                    'createdAt' => date('c')
                ];

                $data['posts'][] = $post;

                notifyAllUsers(
                    $data,
                    'new_post',
                    $user['name'] . ' created a new post.',
                    $user['id'],
                    $post['id']
                );

                saveData($data);

                out([
                    'post' => $post
                ], 201);
            }
            if ($method === 'PUT') {
                $id = (string)($_GET['id'] ?? '');
                $b = body();

                foreach ($data['posts'] as $i => $p) {
                    if (($p['id'] ?? '') !== $id) {
                        continue;
                    }

                    $isOwner = ($p['authorId'] ?? '') === $user['id'];

                    if (!$isOwner && !isAdmin($user)) {
                        out([
                            'error' => 'You can only edit your own post.'
                        ], 403);
                    }

                    if (array_key_exists('text', $b)) {
                        $data['posts'][$i]['text'] =
                            trim((string)$b['text']);
                    }

                    if (array_key_exists('category', $b)) {

                        $category = strtolower(
                            trim((string)$b['category'])
                        );

                        $allowedCategories = [
                            'missing',
                            'found',
                            'adoption',
                            'rescue',
                            'general'
                        ];

                        if (
                            $category === '' ||
                            !in_array($category, $allowedCategories, true)
                        ) {
                            out([
                                'error' => 'Please select a valid category.'
                            ], 422);
                        }

                        $data['posts'][$i]['category'] = $category;
                    }

                    if (array_key_exists('images', $b)) {
                        if (!is_array($b['images'])) {
                            out(['error' => 'Invalid images.'], 422);
                        }

                        $images = [];

                        foreach ($b['images'] as $image) {
                            if (is_string($image) && $image !== '') {
                                $images[] = $image;
                            }
                        }

                        if (count($images) > 4) {
                            out([
                                'error' => 'You can upload up to 4 photos per post.'
                            ], 422);
                        }

                        foreach ($images as $image) {
                            if (!preg_match(
                                '#^data:image/(jpeg|jpg|png|gif|webp);base64,#i',
                                $image
                            )) {
                                out(['error' => 'Invalid image format.'], 422);
                            }

                            if (strlen($image) > 8 * 1024 * 1024) {
                                out([
                                    'error' => 'Each photo must be 5 MB or smaller.'
                                ], 413);
                            }
                        }

                        $data['posts'][$i]['images'] = $images;

                        // Remove old single-image field
                        unset($data['posts'][$i]['image']);

                    } elseif (array_key_exists('image', $b)) {
                        // Backward compatibility
                        $image = (string)$b['image'];

                        $data['posts'][$i]['images'] =
                            $image !== '' ? [$image] : [];

                        unset($data['posts'][$i]['image']);
                    }

                    $currentText =
                        trim((string)($data['posts'][$i]['text'] ?? ''));

                    $currentImages = [];

                    if (is_array($data['posts'][$i]['images'] ?? null)) {
                        $currentImages = array_values(
                            array_filter($data['posts'][$i]['images'])
                        );
                    } elseif (!empty($data['posts'][$i]['image'])) {
                        $currentImages = [
                            $data['posts'][$i]['image']
                        ];
                    }

                    if ($currentText === '' && count($currentImages) === 0) {
                        out(['error' => 'Post cannot be empty.'], 422);
                    }

                    $data['posts'][$i]['edited'] = true;
                    $data['posts'][$i]['updatedAt'] = date('c');

                    saveData($data);

                    out([
                        'post' => $data['posts'][$i]
                    ]);
                }

                out([
                    'error' => 'Post not found.'
                ], 404);
            }
            if ($method === 'DELETE') {
                $id = (string)($_GET['id'] ?? '');

                foreach ($data['posts'] as $i => $post) {
                    if (($post['id'] ?? '') !== $id) {
                        continue;
                    }

                    $isOwner = ($post['authorId'] ?? '') === $user['id'];

                    if (!$isOwner && !isAdmin($user)) {
                        out([
                            'error' => 'You can only delete your own post.'
                        ], 403);
                    }

                    array_splice($data['posts'], $i, 1);

                    saveData($data);

                    out([
                        'message' => 'Post deleted.'
                    ]);
                }

                out([
                    'error' => 'Post not found.'
                ], 404);
            }
            out(['error'=>'Method not allowed.'],405);

        case 'like_post':
            if ($method !== 'POST') {
                out(['error' => 'POST required.'], 405);
            }

            $user = requireAuth($data);
            $id = (string)($_GET['id'] ?? '');

            foreach ($data['posts'] as $i => $p) {
                if (($p['id'] ?? '') !== $id) {
                    continue;
                }

                $likes = is_array($p['likes'] ?? null)
                    ? $p['likes']
                    : [];

                $idx = array_search($user['id'], $likes, true);
                $liked = false;

                if ($idx === false) {
                    $likes[] = $user['id'];
                    $liked = true;
                } else {
                    array_splice($likes, $idx, 1);
                }

                $data['posts'][$i]['likes'] = array_values(
                    array_unique($likes)
                );

                $postOwnerId = (string)($p['authorId'] ?? '');

                if (
                    $liked &&
                    $postOwnerId !== '' &&
                    $postOwnerId !== $user['id']
                ) {
                    addNotification(
                        $data,
                        $postOwnerId,
                        'post_like',
                        $user['name'] . ' reacted to your post.',
                        $user['id'],
                        $id
                    );
                }

                saveData($data);

                out([
                    'count' => count($data['posts'][$i]['likes']),
                    'liked' => $liked
                ]);
            }

            out(['error' => 'Post not found.'], 404);

        case 'comment':
            $user = requireAuth($data);
            $postId = (string)($_GET['id'] ?? $_GET['post_id'] ?? '');
            $commentId = (string)($_GET['comment_id'] ?? '');
            foreach ($data['posts'] as $pi => $post) if (($post['id'] ?? '') === $postId) {
                $data['posts'][$pi]['comments'] = is_array($post['comments'] ?? null) ? $post['comments'] : [];
                if ($method === 'POST') {
                    $b = body(); $text = trim((string)($b['text'] ?? '')); $replyTo = trim((string)($b['replyTo'] ?? ''));
                    if ($text === '') out(['error'=>'Comment cannot be empty.'],422);
                    $replyToUserId = null; $replyToUserName = null;
                    if ($replyTo !== '') {
                        $parent = findComment($data['posts'][$pi]['comments'],$replyTo);
                        if (!$parent) out(['error'=>'The comment you are replying to no longer exists.'],404);
                        $replyToUserId = $parent['authorId'] ?? null; $replyToUserName = $parent['authorName'] ?? null;
                    }
                    $comment = ['id'=>newId($replyTo !== '' ? 'reply' : 'comment'),'authorId'=>$user['id'],'authorName'=>$user['name'],'avatar'=>$user['avatar'] ?? '🐱','text'=>$text,'likes'=>[],'replies'=>[],'replyToUserId'=>$replyToUserId,'replyToUserName'=>$replyToUserName,'edited'=>false,'createdAt'=>date('c')];
                    if ($replyTo === '') $data['posts'][$pi]['comments'][] = $comment;
                    else {
                        if (!appendReplyRecursive($data['posts'][$pi]['comments'], $replyTo, $comment)) out(['error'=>'Reply target not found.'],404);
                    }
                    $postOwnerId = (string)($post['authorId'] ?? '');

                    if (
                        $postOwnerId !== '' &&
                        $postOwnerId !== $user['id']
                    ) {
                        addNotification(
                            $data,
                            $postOwnerId,
                            $replyTo === '' ? 'post_comment' : 'post_reply',
                            $replyTo === ''
                                ? $user['name'] . ' commented on your post.'
                                : $user['name'] . ' replied in your post.',
                            $user['id'],
                            $postId,
                            $comment['id']
                        );
                    }

                    if (
                        $replyTo !== '' &&
                        $replyToUserId !== null &&
                        $replyToUserId !== $user['id'] &&
                        $replyToUserId !== $postOwnerId
                    ) {
                        addNotification(
                            $data,
                            $replyToUserId,
                            'comment_reply',
                            $user['name'] . ' replied to your comment.',
                            $user['id'],
                            $postId,
                            $comment['id']
                        );
                    }

                    $mentionText = trim((string)($b['text'] ?? ''));

                    // May sarili nang notification ang automatic reply tag.
                    if ($replyTo !== '' && $replyToUserName !== null) {
                        $mentionText = preg_replace(
                            '~^@' . preg_quote($replyToUserName, '~') . '(?=\s|$)\s*~iu',
                            '',
                            $mentionText
                        ) ?? $mentionText;
                    }

                    notifyCommentMentions(
                        $data,
                        $user,
                        $mentionText,
                        $postId,
                        $comment['id']
                    );

                    finderPawsNotifyCommentMentions(
                        $data,
                        $user,
                        finderPawsCommentMentions($data, $text),
                        $postId,
                        $comment['id']
                    );

                    saveData($data);

                    out([
                        'comment' => $comment,
                        'totalComments' => countComments(
                            $data['posts'][$pi]['comments']
                        )
                    ], 201);
                }
                if ($method === 'PUT') {
                    if ($commentId === '') out(['error'=>'Comment id is required.'],422);
                    $target = findComment($data['posts'][$pi]['comments'],$commentId);
                    if (!$target) out(['error'=>'Comment not found.'],404);
                    if (($target['authorId'] ?? '') !== $user['id'] && !isAdmin($user)) out(['error'=>'You can only edit your own comment.'],403);
                    $b=body(); $text=trim((string)($b['text'] ?? '')); if($text==='')out(['error'=>'Comment cannot be empty.'],422);
                                        $previousMentions = finderPawsCommentMentions(
                        $data,
                        (string)($target['text'] ?? '')
                    );

                    $mentions = finderPawsCommentMentions(
                        $data,
                        $text
                    );
                                        $previousMentions = finderPawsCommentMentions(
                        $data,
                        (string)($target['text'] ?? '')
                    );

                    $mentions = finderPawsCommentMentions(
                        $data,
                        $text
                    );
                    $updated = updateCommentRecursive($data['posts'][$pi]['comments'], $commentId, $text, date('c'));
                    if ($updated === null) out(['error'=>'Comment not found.'],404);
                    finderPawsNotifyCommentMentions(
                        $data,
                        $user,
                        $mentions,
                        $postId,
                        $commentId,
                        $previousMentions
                    );
                    saveData($data); out(['comment'=>$updated]);
                }
                if ($method === 'DELETE') {
                    if ($commentId === '') out(['error'=>'Comment id is required.'],422);
                    $target=findComment($data['posts'][$pi]['comments'],$commentId); if(!$target)out(['error'=>'Comment not found.'],404);
                    if (($target['authorId'] ?? '') !== $user['id'] && !isAdmin($user)) out(['error'=>'You can only delete your own comment.'],403);
                    if(!deleteCommentRecursive($data['posts'][$pi]['comments'],$commentId))out(['error'=>'Comment not found.'],404);
                    saveData($data); out(['message'=>'Comment deleted.','totalComments'=>countComments($data['posts'][$pi]['comments'])]);
                }
            }
            out(['error'=>'Post not found.'],404);

        case 'like_comment':
            if ($method !== 'POST') {
                out(['error' => 'POST required.'], 405);
            }

            $user = requireAuth($data);
            $postId = (string)($_GET['post_id'] ?? '');
            $commentId = (string)($_GET['comment_id'] ?? '');

            foreach ($data['posts'] as $pi => $post) {
                if (($post['id'] ?? '') !== $postId) {
                    continue;
                }

                $liked = null;

                if (
                    !likeInCommentRecursive(
                        $data['posts'][$pi]['comments'],
                        $commentId,
                        $user['id'],
                        $liked
                    )
                ) {
                    out(['error' => 'Comment not found.'], 404);
                }

                $comment = findComment(
                    $data['posts'][$pi]['comments'],
                    $commentId
                );

                if (!$comment) {
                    out(['error' => 'Comment not found.'], 404);
                }

                $commentOwnerId = (string)($comment['authorId'] ?? '');

                if (
                    $liked === true &&
                    $commentOwnerId !== '' &&
                    $commentOwnerId !== $user['id']
                ) {
                    addNotification(
                        $data,
                        $commentOwnerId,
                        'comment_like',
                        $user['name'] . ' reacted to your comment.',
                        $user['id'],
                        $postId,
                        $commentId
                    );
                }

                saveData($data);

                out([
                    'liked' => $liked,
                    'count' => count($comment['likes'] ?? [])
                ]);
            }

            out(['error' => 'Post not found.'], 404);
            case 'messages':
    $user = requireAuth($data);

    // =========================
    // GET PRIVATE MESSAGES
    // =========================
    if ($method === 'GET') {

        $otherUserId = trim(
            (string)($_GET['user_id'] ?? '')
        );

        // Kapag walang user_id,
        // ibalik muna ang lahat ng conversations
        // ng currently logged-in user.
        if ($otherUserId === '') {

            $conversationUsers = [];
            $unreadByUser = [];
            $totalUnread = 0;

            foreach ($data['messages'] as $message) {

                $senderId =
                    (string)($message['senderId'] ?? '');

                $receiverId =
                    (string)($message['receiverId'] ?? '');

                if (
                    $senderId !== $user['id'] &&
                    $receiverId !== $user['id']
                ) {
                    continue;
                }

                // =========================
                // DELETE FOR ME
                // =========================
                $deletedFor =
                    is_array($message['deletedFor'] ?? null)
                        ? $message['deletedFor']
                        : [];

                // Huwag isama sa conversation preview
                // kung dinelete na ng current user.
                if (in_array($user['id'], $deletedFor, true)) {
                    continue;
                }

                $otherId =
                    $senderId === $user['id']
                        ? $receiverId
                        : $senderId;

                if ($otherId === '') {
                    continue;
                }

                // =========================
                // SHOW FRIEND CONVERSATIONS ONLY
                // =========================

                $isFriend = false;

                foreach ($data['friendships'] as $friendship) {

                    if (
                        ($friendship['status'] ?? '') !== 'accepted'
                    ) {
                        continue;
                    }

                    $friendSenderId =
                        (string)($friendship['senderId'] ?? '');

                    $friendReceiverId =
                        (string)($friendship['receiverId'] ?? '');

                    $samePair =
                        (
                            $friendSenderId === $user['id'] &&
                            $friendReceiverId === $otherId
                        )
                        ||
                        (
                            $friendSenderId === $otherId &&
                            $friendReceiverId === $user['id']
                        );

                    if ($samePair) {
                        $isFriend = true;
                        break;
                    }
                }

                if (!$isFriend) {
                    continue;
                }

                // Gumawa ng visible version ng message.
                $visibleMessage = $message;

                // Kapag unsent, ito ang ipakita sa preview.
                if ($visibleMessage['unsent'] ?? false) {
                    $visibleMessage['text'] =
                        'Message unsent';
                }

                $conversationUsers[$otherId] =
                    $visibleMessage;

                // Bilangin lang ang unread messages
                // na visible pa at hindi unsent.
                if (
                    $receiverId === $user['id'] &&
                    !($message['read'] ?? false) &&
                    !($message['unsent'] ?? false)
                ) {
                    $unreadByUser[$otherId] =
                        ($unreadByUser[$otherId] ?? 0) + 1;

                    $totalUnread++;
                }
            }

            $conversations = [];

            foreach ($conversationUsers as $otherId => $lastMessage) {

                foreach ($data['users'] as $storedUser) {

                    if (
                        ($storedUser['id'] ?? '') !== $otherId
                    ) {
                        continue;
                    }

                    $conversations[] = [
                        'user' => [
                            'id' => $storedUser['id'],
                            'name' => $storedUser['name'],
                            'username' => $storedUser['username'],
                            'role' => $storedUser['role'] ?? 'user',
                            'avatar' => $storedUser['avatar'] ?? '🐱'
                        ],

                        'lastMessage' => $lastMessage,

                        'unread' =>
                            $unreadByUser[$otherId] ?? 0
                    ];

                    break;
                }
            }

            usort(
                $conversations,
                fn($a, $b) =>
                    strtotime(
                        $b['lastMessage']['createdAt'] ?? ''
                    )
                    <=>
                    strtotime(
                        $a['lastMessage']['createdAt'] ?? ''
                    )
            );

            out([
                'conversations' => $conversations,
                'unread' => $totalUnread
            ]);
        }

        $otherUserExists = false;

        foreach ($data['users'] as $storedUser) {
            if (
                ($storedUser['id'] ?? '') === $otherUserId
            ) {
                $otherUserExists = true;
                break;
            }
        }

        if (!$otherUserExists) {
            out([
                'error' => 'User not found.'
            ], 404);
        }

        // =========================
        // FRIENDS ONLY DIRECT CHAT
        // =========================

        $areFriends = false;

        foreach ($data['friendships'] as $friendship) {

            if (
                ($friendship['status'] ?? '') !== 'accepted'
            ) {
                continue;
            }

            $friendSenderId =
                (string)($friendship['senderId'] ?? '');

            $friendReceiverId =
                (string)($friendship['receiverId'] ?? '');

            $samePair =
                (
                    $friendSenderId === $user['id'] &&
                    $friendReceiverId === $otherUserId
                )
                ||
                (
                    $friendSenderId === $otherUserId &&
                    $friendReceiverId === $user['id']
                );

            if ($samePair) {
                $areFriends = true;
                break;
            }
        }

        if (!$areFriends) {
            out([
                'error' =>
                    'You can only open conversations with friends.'
            ], 403);
        }

        $messages = [];

        foreach ($data['messages'] as $i => $message) {

            $senderId =
                (string)($message['senderId'] ?? '');

            $receiverId =
                (string)($message['receiverId'] ?? '');

            $belongsToConversation =
                (
                    $senderId === $user['id'] &&
                    $receiverId === $otherUserId
                )
                ||
                (
                    $senderId === $otherUserId &&
                    $receiverId === $user['id']
                );

            if (!$belongsToConversation) {
                continue;
            }

            // =========================
            // DELETE FOR ME
            // =========================
            $deletedFor =
                is_array($message['deletedFor'] ?? null)
                    ? $message['deletedFor']
                    : [];

            // Kapag dinelete ng current user,
            // huwag na ipakita sa side niya.
            if (in_array($user['id'], $deletedFor, true)) {
                continue;
            }

            // Mark incoming message as read.
            if (
                $receiverId === $user['id'] &&
                !($message['read'] ?? false)
            ) {
                $data['messages'][$i]['read'] = true;
            }

            // Gumawa ng visible copy para hindi
            // natin baguhin ang original stored data.
            $visibleMessage =
                $data['messages'][$i];

            // =========================
            // UNSENT MESSAGE
            // =========================
            if ($visibleMessage['unsent'] ?? false) {
                $visibleMessage['text'] =
                    'Message unsent';
            }

            $messages[] =
                $visibleMessage;
        }

        usort(
            $messages,
            fn($a, $b) =>
                strtotime($a['createdAt'] ?? '') <=>
                strtotime($b['createdAt'] ?? '')
        );

        saveData($data);

        out([
            'messages' => $messages
        ]);
    }


    // =========================
    // SEND PRIVATE MESSAGE
    // =========================
    if ($method === 'POST') {

        $b = body();

        $receiverId = trim(
            (string)($b['receiverId'] ?? '')
        );

        $text = trim(
            (string)($b['text'] ?? '')
        );

        if ($receiverId === '') {
            out([
                'error' => 'Receiver is required.'
            ], 422);
        }

        if ($receiverId === $user['id']) {
            out([
                'error' => 'You cannot message yourself.'
            ], 422);
        }

        if ($text === '') {
            out([
                'error' => 'Message cannot be empty.'
            ], 422);
        }

        if (strlen($text) > 2000) {
            out([
                'error' => 'Message is too long.'
            ], 422);
        }

        $receiverExists = false;

        foreach ($data['users'] as $storedUser) {
            if (
                ($storedUser['id'] ?? '') === $receiverId
            ) {
                $receiverExists = true;
                break;
            }
        }

        if (!$receiverExists) {
            out([
                'error' => 'Receiver not found.'
            ], 404);
        }

        // =========================
        // FRIENDS ONLY MESSAGING
        // =========================

        $areFriends = false;

        foreach ($data['friendships'] as $friendship) {

            $senderId =
                (string)($friendship['senderId'] ?? '');

            $friendReceiverId =
                (string)($friendship['receiverId'] ?? '');

            $friendStatus =
                (string)($friendship['status'] ?? '');

            $samePair =
                (
                    $senderId === $user['id'] &&
                    $friendReceiverId === $receiverId
                )
                ||
                (
                    $senderId === $receiverId &&
                    $friendReceiverId === $user['id']
                );

            if (
                $samePair &&
                $friendStatus === 'accepted'
            ) {
                $areFriends = true;
                break;
            }
        }

        if (!$areFriends) {
            out([
                'error' =>
                    'You can only send messages to friends.'
            ], 403);
        }

        $message = [
            'id' => newId('message'),
            'senderId' => $user['id'],
            'receiverId' => $receiverId,
            'text' => $text,

            // Kapag sender ang nag-unsend,
            // magiging true ito at "Message unsent" ang makikita ng dalawa.
            'unsent' => false,

            // Mga user na nag-delete ng message sa sarili nilang view.
            // Example: a list of user IDs who hid the message
            'deletedFor' => [],

            'read' => false,
            'createdAt' => date('c')
        ];

        $data['messages'][] = $message;

        saveData($data);

        out([
            'message' => $message
        ], 201);
    }
    // =========================
    // DELETE / UNSEND MESSAGE
    // =========================
    if ($method === 'DELETE') {

        $messageId = trim(
            (string)($_GET['id'] ?? '')
        );

        if ($messageId === '') {
            out([
                'error' => 'Message id is required.'
            ], 422);
        }

        foreach ($data['messages'] as $i => $message) {

            if (($message['id'] ?? '') !== $messageId) {
                continue;
            }

            $senderId =
                (string)($message['senderId'] ?? '');

            $receiverId =
                (string)($message['receiverId'] ?? '');

            // Security:
            // dapat participant ka ng message.
            if (
                $senderId !== $user['id'] &&
                $receiverId !== $user['id']
            ) {
                out([
                    'error' => 'You cannot delete this message.'
                ], 403);
            }

            // =========================
            // SARILI MONG MESSAGE
            // = UNSEND FOR BOTH
            // =========================
            if ($senderId === $user['id']) {

                $data['messages'][$i]['unsent'] = true;

                // Burahin talaga ang original text.
                $data['messages'][$i]['text'] = '';

                saveData($data);

                out([
                    'message' => 'Message unsent.',
                    'mode' => 'unsent'
                ]);
            }

            // =========================
            // MESSAGE NG KAUSAP
            // = DELETE FOR ME ONLY
            // =========================

            $deletedFor =
                is_array($message['deletedFor'] ?? null)
                    ? $message['deletedFor']
                    : [];

            if (!in_array($user['id'], $deletedFor, true)) {
                $deletedFor[] = $user['id'];
            }

            $data['messages'][$i]['deletedFor'] =
                array_values(array_unique($deletedFor));

            saveData($data);

            out([
                'message' => 'Message deleted for you.',
                'mode' => 'deleted_for_me'
            ]);
        }

        out([
            'error' => 'Message not found.'
        ], 404);
    }


    out([
        'error' => 'Method not allowed.'
    ], 405);
        case 'notifications':
            $user = requireAuth($data);

            if ($method === 'GET') {
                $items = array_values(array_filter(
                    $data['notifications'],
                    fn($notification) =>
                        ($notification['userId'] ?? '') === $user['id']
                        // Hide older removal-workflow alerts without deleting user data.
                        && !str_starts_with((string)($notification['type'] ?? ''), 'account_deletion')
                ));

                usort(
                    $items,
                    fn($a, $b) =>
                        strtotime($b['createdAt'] ?? '') <=>
                        strtotime($a['createdAt'] ?? '')
                );

                $unread = count(array_filter(
                    $items,
                    fn($notification) =>
                        !($notification['read'] ?? false)
                ));

                out([
                    'notifications' => $items,
                    'unread' => $unread
                ]);
            }

            if ($method === 'PUT') {
                $body = body();

                $notificationId = (string)($body['id'] ?? '');
                $markAll = (bool)($body['all'] ?? false);

                // Default = mark as read.
                // Kapag may "read": false sa request,
                // puwedeng ibalik ang notification sa unread.
                $readState = array_key_exists('read', $body)
                    ? (bool)$body['read']
                    : true;

                foreach ($data['notifications'] as $i => $notification) {

                    // Current user's notifications lang ang puwedeng baguhin.
                    if (($notification['userId'] ?? '') !== $user['id']) {
                        continue;
                    }

                    if ($markAll) {
                        $data['notifications'][$i]['read'] = true;
                        continue;
                    }

                    if (($notification['id'] ?? '') === $notificationId) {
                        $data['notifications'][$i]['read'] = $readState;
                    }
                }

                saveData($data);

                out([
                    'message' => 'Notifications updated.'
                ]);
            }

            out([
                'error' => 'Method not allowed.'
            ], 405);
        default:
            // Unsupported actions must not silently return a successful API index.
            if ($action !== '') out(['error'=>'Unknown action.'], 404);
            out(['name'=>'FinderPaws API','status'=>'ok','actions'=>['login','register','reset_password','posts','like_post','comment','like_comment','notifications','capture_save','capture_list','capture_image','capture_delete','account_verify_start','email_pin_verify','email_pin_resend','account_status','admin_mail_status','admin_mail_save']]);
    }
 } catch (PDOException $e) {
    error_log('FinderPaws database error: ' . $e->getMessage());
    if ((int)($e->errorInfo[1] ?? 0) === 1062) {
        out(['error'=>'That username or email is already registered. Please log in.'], 409);
    }
    out(['error'=>'Database operation failed. Check the MySQL connection and run the database setup first.'], 503);
} catch (Throwable $e) {
    error_log('FinderPaws API error: ' . $e->getMessage());
    out(['error'=>'The server could not complete this request. Check the database setup or contact the administrator.'], 500);
}
