<?php
declare(strict_types=1);

// Internal API module; the public entry point is php.index.php only.
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

function capturePublicRecord(array $row): array {
    return [
        'id' => $row['id'], 'trapId' => $row['trap_id'],
        'source' => $row['capture_source'],
        'confidence' => $row['confidence'] === null ? null : (float)$row['confidence'],
        'threshold' => $row['confidence_threshold'] === null ? null : (float)$row['confidence_threshold'],
        'model' => $row['model_name'], 'capturedAt' => $row['captured_at'],
        'savedAt' => str_replace(' ', 'T', $row['saved_at']) . 'Z',
        'width' => (int)$row['width'], 'height' => (int)$row['height'],
        'bytes' => (int)$row['size_bytes'],
        'filename' => 'FinderPaws_' . $row['capture_source'] . '_' . $row['id'] . '.jpg',
    ];
}

function captureStorageRoot(): string {
    $configured = getenv('FINDERPAWS_CAPTURE_DIR');
    // On an online host, this may be an absolute directory outside the web root.
    return rtrim($configured !== false && $configured !== ''
        ? $configured : __DIR__ . '/storage/captures', '/\\');
}

function captureStoredPath(string $relative): ?string {
    if (!preg_match('~^\d{4}/\d{2}/\d{2}/[a-f0-9]{32}\.jpg$~D', $relative)) return null;
    $root = realpath(captureStorageRoot());
    $path = realpath(captureStorageRoot() . '/' . $relative);
    if ($root === false || $path === false || !is_file($path)
        || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) return null;
    return $path;
}

function captureJsonBody(): array {
    $maximum = 6 * 1024 * 1024;
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $maximum) {
        out(['error'=>'Image request is too large. Maximum JPEG size is 4 MB.'], 413);
    }
    $raw = file_get_contents('php://input', false, null, 0, $maximum + 1);
    if ($raw === false || strlen($raw) > $maximum) out(['error'=>'Image request is too large.'], 413);
    $value = json_decode($raw, true);
    if (!is_array($value)) out(['error'=>'A JSON image request is required.'], 422);
    return $value;
}

function finderPawsHandleCaptureRequest(string $action, string $method): never {
    $pdo = finderPawsConnection(require __DIR__ . '/config.php');
    $header = finderPawsAuthorizationHeader();
    if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/iD', $header, $matches)) {
        out(['error'=>'Please log in again.','errorCode'=>$header === '' ? 'AUTH_HEADER_MISSING' : 'AUTH_HEADER_INVALID'], 401);
    }
    $statement = $pdo->prepare('SELECT id, role, email_verified_at FROM users WHERE session_token = ? AND session_token <> ? LIMIT 1');
    $statement->execute([$matches[1], '']);
    $admin = $statement->fetch();
    if (!$admin) out(['error'=>'Your session has expired. Please log in again.','errorCode'=>'AUTH_SESSION_INVALID'], 401);
    if (!$admin['email_verified_at']) out(['error'=>'Verify your email through the login page first.'], 403);
    if ($admin['role'] !== 'admin') out(['error'=>'Only administrators can access camera captures.'], 403);
    header('Cache-Control: private, no-store');

    if ($action === 'capture_record') {
        if ($method !== 'GET') out(['error'=>'GET required.'],405);
        $id=(string)($_GET['id']??'');
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) out(['error'=>'Invalid capture ID.'],422);
        $q=$pdo->prepare('SELECT * FROM camera_captures WHERE id=?');$q->execute([$id]);$row=$q->fetch();
        if (!$row) out(['error'=>'Picture not found.'],404);
        out(['capture'=>capturePublicRecord($row)]);
    }

    if ($action === 'capture_list') {
        if ($method !== 'GET') out(['error'=>'GET required.'], 405);
        $source = (string)($_GET['source'] ?? 'all');
        if (!in_array($source, ['all','manual','automatic','hardware'], true)) out(['error'=>'Invalid capture filter.'], 422);
        $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>1000000]]);
        if ($offset === false) out(['error'=>'Invalid gallery page.'], 422);
        $where = []; $parameters = [];
        if ($source !== 'all') { $where[] = 'capture_source = ?'; $parameters[] = $source; }
        $day = (string)($_GET['day'] ?? '');
        if ($day !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d') !== $day) out(['error'=>'Invalid date filter.'], 422);
            $where[] = 'saved_at >= ? AND saved_at < ?';
            $parameters[] = $date->format('Y-m-d H:i:s');
            $parameters[] = $date->modify('+1 day')->format('Y-m-d H:i:s');
        }
        // Integers are validated; all user-provided filter values use parameters.
        $sql = 'SELECT * FROM camera_captures' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY saved_at DESC, id DESC LIMIT 25 OFFSET ' . $offset;
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);
        $rows = $statement->fetchAll();
        $more = count($rows) > 24;
        $total = (int)$pdo->query('SELECT COUNT(*) FROM camera_captures')->fetchColumn();
        out(['captures'=>array_map('capturePublicRecord', array_slice($rows, 0, 24)),
            'hasMore'=>$more, 'nextOffset'=>$offset + min(count($rows), 24), 'totalCount'=>$total]);
    }

    if ($action === 'capture_delete') {
        if ($method !== 'DELETE') out(['error'=>'DELETE required.'], 405);
        $id = (string)($_GET['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) out(['error'=>'Invalid image ID.'], 422);
        $original = null; $staged = null;
        try {
            $pdo->beginTransaction();
            $statement = $pdo->prepare('SELECT * FROM camera_captures WHERE id = ? FOR UPDATE');
            $statement->execute([$id]);
            $row = $statement->fetch();
            if (!$row) {
                $pdo->rollBack();
                out(['deletedId'=>$id, 'alreadyDeleted'=>true]);
            }
            $original = captureStoredPath($row['relative_path']);
            if ($original !== null) {
                // Stage in the same private directory so a failed DB delete can
                // restore the image. A staged name cannot be served by the API.
                $staged = dirname($original) . '/.delete-' . $id . '-' . bin2hex(random_bytes(8));
                if (!@rename($original, $staged)) {
                    throw new RuntimeException('Capture file cannot be deleted. Check storage directory permissions.');
                }
            }
            $pdo->prepare('DELETE FROM camera_captures WHERE id = ?')->execute([$id]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($staged !== null && is_file($staged) && $original !== null && !is_file($original)) {
                if (!@rename($staged, $original)) error_log('FinderPaws: capture restore failed after database deletion error.');
            }
            throw $error;
        }
        $cleanupPending = $staged !== null && is_file($staged) && !@unlink($staged);
        if ($cleanupPending) error_log('FinderPaws: private capture deletion cleanup pending for ' . $id);
        out(['deletedId'=>$id, 'cleanupPending'=>$cleanupPending]);
    }

    if ($action === 'capture_image') {
        if ($method !== 'GET') out(['error'=>'GET required.'], 405);
        $id = (string)($_GET['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) out(['error'=>'Invalid image ID.'], 422);
        $statement = $pdo->prepare('SELECT * FROM camera_captures WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        $path = $row ? captureStoredPath($row['relative_path']) : null;
        if (!$path) out(['error'=>'Capture image not found. Restore the capture storage backup if this server was moved.'], 404);
        $handle = fopen($path, 'rb');
        if ($handle === false) out(['error'=>'Capture image is unavailable.'], 503);
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="' . capturePublicRecord($row)['filename'] . '"');
        fpassthru($handle);
        fclose($handle);
        exit;
    }

    if ($method !== 'POST') out(['error'=>'POST required.'], 405);
    $b = captureJsonBody();
    $source = (string)($b['source'] ?? '');
    if (!in_array($source, ['manual','automatic'], true)) out(['error'=>'Choose manual or automatic capture.'], 422);
    $trapId = trim((string)($b['trapId'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $trapId)) out(['error'=>'Invalid trap ID.'], 422);
    // A stable client-generated ID makes retrying a failed response idempotent.
    $id = (string)($b['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/D', $id)) out(['error'=>'Invalid capture ID.'], 422);
    $confidence = $threshold = $model = null;
    if ($source === 'automatic') {
        $confidence = $b['confidence'] ?? null;
        $threshold = $b['threshold'] ?? null;
        if (($b['detectedClass'] ?? '') !== 'cat' || ($b['model'] ?? '') !== 'coco-ssd-2.2.2'
            || !is_numeric($confidence) || !is_numeric($threshold)
            || !is_finite((float)$confidence) || !is_finite((float)$threshold)
            || (float)$threshold < 0.70 || (float)$threshold > 0.95
            || (float)$confidence < (float)$threshold || (float)$confidence > 1) {
            out(['error'=>'Automatic capture requires a qualifying cat detection.'], 422);
        }
        $confidence = (float)$confidence; $threshold = (float)$threshold;
        $model = 'coco-ssd-2.2.2';
    }
    $image = (string)($b['image'] ?? '');
    $prefix = 'data:image/jpeg;base64,';
    if (!str_starts_with($image, $prefix)) out(['error'=>'A JPEG camera image is required.'], 422);
    $bytes = base64_decode(substr($image, strlen($prefix)), true);
    if ($bytes === false || strlen($bytes) === 0) out(['error'=>'Invalid JPEG image.'], 422);
    if (strlen($bytes) > 4 * 1024 * 1024) out(['error'=>'JPEG exceeds the 4 MB limit.'], 413);
    $dimensions = @getimagesizefromstring($bytes);
    if (!$dimensions || ($dimensions[2] ?? 0) !== IMAGETYPE_JPEG
        || $dimensions[0] < 1 || $dimensions[1] < 1
        || $dimensions[0] > 2560 || $dimensions[1] > 2560
        || $dimensions[0] * $dimensions[1] > 4000000) {
        out(['error'=>'Invalid JPEG dimensions. Maximum is 4 megapixels and 2560 pixels per side.'], 422);
    }
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $takenAt = $now->format('Y-m-d\TH:i:s.v\Z');
    if (isset($b['capturedAt'])) {
        try { $takenAt = (new DateTimeImmutable((string)$b['capturedAt']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'); }
        catch (Throwable) { out(['error'=>'Invalid capture timestamp.'], 422); }
    }
    $relative = $now->format('Y/m/d') . '/' . $id . '.jpg';
    $directory = captureStorageRoot() . '/' . $now->format('Y/m/d');
    $temporary = null; $writtenPath = null;
    try {
        $pdo->beginTransaction();
        // Serialize uploads from this admin, including duplicate/retry requests.
        $lock = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $lock->execute([$admin['id']]);
        $existing = $pdo->prepare('SELECT * FROM camera_captures WHERE id = ?');
        $existing->execute([$id]);
        $row = $existing->fetch();
        if ($row) {
            $pdo->rollBack();
            if ($row['admin_id'] !== $admin['id']) out(['error'=>'Capture ID already exists.'], 409);
            out(['capture'=>capturePublicRecord($row), 'alreadySaved'=>true]);
        }
        if ($source === 'automatic') {
            $recent = $pdo->prepare('SELECT id FROM camera_captures WHERE admin_id = ? AND trap_id = ? AND capture_source = ? AND saved_at > ? LIMIT 1');
            $recent->execute([$admin['id'], $trapId, 'automatic', $now->modify('-10 seconds')->format('Y-m-d H:i:s.u')]);
            if ($recent->fetch()) {
                $pdo->rollBack();
                out(['error'=>'Wait at least 10 seconds between automatic captures.'], 429);
            }
        }
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Capture directory cannot be created. Check server folder permissions.');
        }
        $temporary = tempnam($directory, 'upload_');
        if ($temporary === false || dirname($temporary) !== realpath($directory)) {
            throw new RuntimeException('Capture temporary file cannot be created.');
        }
        if (file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)) {
            throw new RuntimeException('Capture image could not be written.');
        }
        @chmod($temporary, 0640);
        $final = $directory . '/' . $id . '.jpg';
        if (file_exists($final) || !rename($temporary, $final)) {
            throw new RuntimeException('Capture file could not be finalized.');
        }
        $temporary = null; $writtenPath = $final;
        $row = [
            'id'=>$id, 'trap_id'=>$trapId, 'admin_id'=>$admin['id'],
            'capture_source'=>$source, 'relative_path'=>$relative,
            'confidence'=>$confidence, 'confidence_threshold'=>$threshold, 'model_name'=>$model,
            'captured_at'=>$takenAt, 'saved_at'=>$now->format('Y-m-d H:i:s.u'),
            'width'=>$dimensions[0], 'height'=>$dimensions[1], 'size_bytes'=>strlen($bytes),
        ];
        $pdo->prepare('INSERT INTO camera_captures (id,trap_id,admin_id,capture_source,relative_path,confidence,confidence_threshold,model_name,captured_at,saved_at,width,height,size_bytes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(array_values($row));
        $pdo->commit();
        $writtenPath = null;
        out(['capture'=>capturePublicRecord($row)], 201);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_string($temporary) && is_file($temporary)) @unlink($temporary);
        if ($writtenPath !== null && is_file($writtenPath)) @unlink($writtenPath);
        throw $error;
    }
}
