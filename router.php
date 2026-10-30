<?php
declare(strict_types=1);

// Run the local PHP server with this router to keep backups/configuration private.
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$normalized = '/' . ltrim(str_replace('\\', '/', $path), '/');
$lowerPath = strtolower($normalized);
if (preg_match('#(^|/)\.\.?(/|$)#', $normalized)
    || preg_match('#(^|/)[^/]*[. ](/|$)#', $normalized)
    || str_contains($normalized, ':')
    || (preg_match('#^/backend(?:/|$)#', $lowerPath) && $normalized !== '/backend/php.index.php')
    || $lowerPath === '/router.php') {
    http_response_code(404);
    exit;
}
if ($normalized === '/frontend/index.html') {
    $query = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
    header('Location: /frontend/dashboard.html' . ($query ? '?' . $query : ''), true, 302);
    exit;
}
return false;
