<?php
declare(strict_types=1);

// Direct HTTP requests to internal backend files are not API endpoints.
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

function finderPawsConnection(array $config, bool $selectDatabase = true): PDO {
    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('Enable pdo_mysql in PHP or use the PHP included with XAMPP.');
    }
    $name = (string)($config['database'] ?? 'finderpaws');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('Invalid database name in config.php.');
    }
    $dsn = 'mysql:host=' . $config['host'] . ';port=' . (int)$config['port']
        . ($selectDatabase ? ';dbname=' . $name : '') . ';charset=utf8mb4';
    return new PDO($dsn, (string)$config['username'], (string)$config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => false,
    ]);
}

require_once __DIR__ . '/auth_header.php';

// The existing API operates on arrays. This adapter converts those arrays to
// relational rows while preserving profile/image metadata and response formats.
// A transaction locks the app_state row BEFORE reading. This prevents concurrent
// requests from overwriting each other's comments, likes or registrations.
final class FinderPawsDatabase {
    private array $snapshot = [];
    private bool $loaded = false;
    private array $tables = [
        'users', 'posts', 'post_images', 'post_likes', 'comments', 'comment_likes',
        'notifications', 'messages', 'message_hidden_for', 'friendships',
    ];
    private array $fields = [
        'users' => ['username'=>'username', 'email'=>'email', 'display_name'=>'name',
            'role'=>'role', 'password_hash'=>'password', 'session_token'=>'token',
            'email_verified_at'=>'emailVerifiedAt', 'created_at'=>'createdAt'],
        'posts' => ['author_id'=>'authorId', 'body'=>'text', 'category'=>'category', 'created_at'=>'createdAt'],
        'comments' => ['author_id'=>'authorId', 'body'=>'text', 'created_at'=>'createdAt'],
        'notifications' => ['user_id'=>'userId', 'type'=>'type', 'message'=>'message', 'is_read'=>'read', 'created_at'=>'createdAt'],
        'messages' => ['sender_id'=>'senderId', 'receiver_id'=>'receiverId', 'body'=>'text', 'is_read'=>'read', 'unsent'=>'unsent', 'created_at'=>'createdAt'],
        'friendships' => ['sender_id'=>'senderId', 'receiver_id'=>'receiverId', 'status'=>'status', 'created_at'=>'createdAt'],
    ];
    public function __construct(private PDO $pdo) {}

    private function json(array $value): string {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function decode(string $value): array {
        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) throw new RuntimeException('Invalid stored metadata.');
        return $decoded;
    }

    private function unpack(string $table, array $row): array {
        $record = $this->decode($row['payload_json']);
        $record['id'] = $row['id'];
        foreach ($this->fields[$table] as $column => $field) {
            if ($row[$column] !== null) {
                $record[$field] = in_array($column, ['is_read', 'unsent'], true)
                    ? (bool)$row[$column] : $row[$column];
            }
        }
        return $record;
    }

    public function load(bool $allowUninitialized = false): array {
        if ($this->loaded) throw new LogicException('Database data already loaded.');
        $this->pdo->beginTransaction();
        $state = $this->pdo->query('SELECT * FROM app_state WHERE singleton = 1 FOR UPDATE')->fetch();
        if (!$state || (int)$state['schema_version'] !== 1) {
            throw new RuntimeException('Database schema is not ready. Run setup_database.php.');
        }
        if (!$allowUninitialized && !(bool)$state['initialized']) {
            throw new RuntimeException('Import your existing data using setup_database.php first.');
        }
        $rows = [];
        foreach ($this->tables as $table) {
            $rows[$table] = $this->pdo->query("SELECT * FROM `$table` ORDER BY position_index, id")->fetchAll();
        }
        $data = $this->decode($state['extra_json']);
        foreach (['users','posts','notifications','messages','friendships'] as $table) {
            $data[$table] = array_map(fn(array $row): array => $this->unpack($table, $row), $rows[$table]);
        }
        $images = $postLikes = $commentLikes = $hidden = [];
        foreach ($rows['post_images'] as $row) $images[$row['post_id']][] = $row['image_data'];
        foreach ($rows['post_likes'] as $row) $postLikes[$row['post_id']][] = $row['user_id'];
        foreach ($rows['comment_likes'] as $row) $commentLikes[$row['comment_id']][] = $row['user_id'];
        foreach ($rows['message_hidden_for'] as $row) $hidden[$row['message_id']][] = $row['user_id'];
        $commentIndex = [];
        foreach ($rows['comments'] as $row) {
            $comment = $this->unpack('comments', $row);
            $comment['likes'] = $commentLikes[$row['id']] ?? [];
            $commentIndex[$row['post_id']][$row['parent_id'] ?? ''][] = $comment;
        }
        $buildComments = function(string $postId, string $parent = '', int $depth = 0) use (&$buildComments, $commentIndex): array {
            if ($depth > 100) throw new RuntimeException('Comment nesting exceeds supported depth.');
            $children = $commentIndex[$postId][$parent] ?? [];
            foreach ($children as &$child) $child['replies'] = $buildComments($postId, $child['id'], $depth + 1);
            unset($child);
            return $children;
        };
        foreach ($data['posts'] as &$post) {
            $post['images'] = $images[$post['id']] ?? [];
            $post['likes'] = $postLikes[$post['id']] ?? [];
            $post['comments'] = $buildComments($post['id']);
        }
        unset($post);
        foreach ($data['messages'] as &$message) $message['deletedFor'] = $hidden[$message['id']] ?? [];
        unset($message);
        $this->snapshot = $this->flatten($data);
        $this->loaded = true;
        return $data;
    }

    private function pack(string $table, array $record, int $position, array $relation = [], array $omit = []): array {
        $id = (string)($record['id'] ?? '');
        if ($id === '' || strlen($id) > 64) throw new RuntimeException("Invalid record ID in $table.");
        $payload = $record;
        unset($payload['id']);
        $row = ['id'=>$id] + $relation;
        foreach ($this->fields[$table] as $column => $field) {
            $value = $record[$field] ?? null;
            if (in_array($column, ['is_read','unsent'], true)) $value = (int)(bool)$value;
            if ($column === 'session_token') $value = (string)($value ?? '');
            if ($column === 'email') {
                $value = strtolower(trim((string)$value));
                $value = $value === '' ? null : $value;
            }
            $row[$column] = $value;
            unset($payload[$field]);
        }
        foreach ($omit as $field) unset($payload[$field]);
        $row['position_index'] = $position;
        $row['payload_json'] = $this->json($payload);
        return $row;
    }

    private function add(array &$rows, string $table, array $row): void {
        if (isset($rows[$table][$row['id']])) throw new RuntimeException("Duplicate record ID in $table.");
        $rows[$table][$row['id']] = $row;
    }

    private function flatten(array $data): array {
        $rows = array_fill_keys($this->tables, []);
        foreach (['users','posts','notifications','messages','friendships'] as $table) {
            if (!isset($data[$table]) || !is_array($data[$table])) throw new RuntimeException("Invalid $table collection.");
        }
        foreach (array_values($data['users']) as $position => $user) {
            if (!is_array($user) || !preg_match('/^[A-Za-z0-9_.-]{3,20}$/', (string)($user['username'] ?? ''))) {
                throw new RuntimeException('A user has an invalid username. Fix the source file before importing.');
            }
            if (!in_array($user['role'] ?? '', ['admin','user'], true)) throw new RuntimeException('Invalid user role.');
            $email = strtolower(trim((string)($user['email'] ?? '')));
            if ($email !== '' && (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                throw new RuntimeException('Invalid email in user records.');
            }
            $this->add($rows, 'users', $this->pack('users', $user, $position));
        }
        $addLikes = function(string $table, string $column, string $owner, array $likes) use (&$rows): void {
            foreach (array_values(array_unique($likes)) as $position => $userId) {
                $userId = (string)$userId;
                $this->add($rows, $table, ['id'=>$owner . ':' . $userId, $column=>$owner, 'user_id'=>$userId, 'position_index'=>$position]);
            }
        };
        $addComments = function(array $comments, string $postId, ?string $parent = null, int $depth = 0) use (&$addComments, &$rows, $addLikes): void {
            if ($depth > 100) throw new RuntimeException('Comment nesting exceeds supported depth.');
            foreach (array_values($comments) as $position => $comment) {
                $row = $this->pack('comments', $comment, $position, ['post_id'=>$postId,'parent_id'=>$parent], ['replies','likes']);
                $this->add($rows, 'comments', $row);
                $addLikes('comment_likes', 'comment_id', $row['id'], $comment['likes'] ?? []);
                $addComments($comment['replies'] ?? [], $postId, $row['id'], $depth + 1);
            }
        };
        foreach (array_values($data['posts']) as $position => $post) {
            $this->add($rows, 'posts', $this->pack('posts', $post, $position, [], ['images','likes','comments','image']));
            $images = $post['images'] ?? (!empty($post['image']) ? [$post['image']] : []);
            foreach (array_values($images) as $imagePosition => $image) {
                $this->add($rows, 'post_images', ['id'=>$post['id'] . '-image-' . $imagePosition,
                    'post_id'=>$post['id'], 'image_data'=>(string)$image, 'position_index'=>$imagePosition]);
            }
            $addLikes('post_likes', 'post_id', $post['id'], $post['likes'] ?? []);
            $addComments($post['comments'] ?? [], $post['id']);
        }
        foreach (['notifications','messages','friendships'] as $table) {
            foreach (array_values($data[$table]) as $position => $record) {
                $this->add($rows, $table, $this->pack($table, $record, $position, [], $table === 'messages' ? ['deletedFor'] : []));
                if ($table === 'messages') {
                    $addLikes('message_hidden_for', 'message_id', $record['id'], $record['deletedFor'] ?? []);
                }
            }
        }
        return $rows;
    }

    public function save(array $data): void {
        if (!$this->loaded || !$this->pdo->inTransaction()) throw new LogicException('Load data before saving.');
        $next = $this->flatten($data);
        // Delete dependent rows first. Cascade constraints also handle removed posts/replies.
        foreach (array_reverse($this->tables) as $table) {
            $delete = $this->pdo->prepare("DELETE FROM `$table` WHERE id = ?");
            foreach (array_reverse($this->snapshot[$table] ?? [], true) as $id => $row) {
                if (!isset($next[$table][$id])) $delete->execute([$id]);
            }
        }
        // Parent users/posts/comments are inserted before their dependent rows.
        foreach ($this->tables as $table) {
            $statement = null;
            foreach ($next[$table] as $id => $row) {
                if (($this->snapshot[$table][$id] ?? null) === $row) continue;
                // Plain INSERT for new users, UPDATE by ID for existing users.
                // An email conflict must never update another person's account.
                if ($table === 'users') {
                    $columns = array_keys($row);
                    if (!isset($this->snapshot['users'][$id])) {
                        $sql = 'INSERT INTO users (`' . implode('`,`', $columns) . '`) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
                        $this->pdo->prepare($sql)->execute(array_values($row));
                    } else {
                        $columns = array_values(array_filter($columns, fn(string $c): bool => $c !== 'id'));
                        $sql = 'UPDATE users SET ' . implode(',', array_map(fn(string $c): string => "`$c` = ?", $columns)) . ' WHERE id = ?';
                        $values = array_map(fn(string $c) => $row[$c], $columns);
                        $values[] = $id;
                        $this->pdo->prepare($sql)->execute($values);
                    }
                    continue;
                }
                if ($statement === null) {
                    $columns = array_keys($row);
                    $quoted = array_map(fn(string $column): string => '`' . $column . '`', $columns);
                    $updates = array_map(fn(string $column): string => "`$column` = VALUES(`$column`)", array_filter($columns, fn(string $column): bool => $column !== 'id'));
                    $sql = "INSERT INTO `$table` (" . implode(',', $quoted) . ') VALUES ('
                        . implode(',', array_fill(0, count($columns), '?')) . ') ON DUPLICATE KEY UPDATE ' . implode(',', $updates);
                    $statement = $this->pdo->prepare($sql);
                }
                $statement->execute(array_values($row));
            }
        }
        $extra = array_diff_key($data, array_flip(['users','posts','notifications','messages','friendships']));
        $this->pdo->prepare('UPDATE app_state SET extra_json = ? WHERE singleton = 1')->execute([$this->json($extra)]);
        $this->snapshot = $next;
    }

    public function markInitialized(): void {
        if (!$this->pdo->inTransaction()) throw new LogicException('No setup transaction.');
        $this->pdo->exec('UPDATE app_state SET initialized = 1 WHERE singleton = 1');
    }

    public function finish(bool $success): void {
        if ($this->pdo->inTransaction()) {
            if ($success) $this->pdo->commit();
            else $this->pdo->rollBack();
        }
    }
}

function finderPawsDatabase(): FinderPawsDatabase {
    if (!isset($GLOBALS['finderPawsDatabaseConnection'])) {
        $GLOBALS['finderPawsDatabaseConnection'] = new FinderPawsDatabase(finderPawsConnection(require __DIR__ . '/config.php'));
    }
    return $GLOBALS['finderPawsDatabaseConnection'];
}

function finderPawsFinishDatabaseRequest(bool $success): void {
    $database = $GLOBALS['finderPawsDatabaseConnection'] ?? null;
    if ($database instanceof FinderPawsDatabase) $database->finish($success);
}
