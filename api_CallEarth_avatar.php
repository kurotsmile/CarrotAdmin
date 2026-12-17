<?php

declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=3600');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if ($id === false || $id === null) {
    http_response_code(400);
    exit;
}

$pdo = null;
require __DIR__ . '/../CarrotHome/config/database.php';
if (!$pdo instanceof PDO) {
    http_response_code(503);
    exit;
}

try {
    $stmt = $pdo->prepare('SELECT avatar FROM users WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $avatar = trim((string) $stmt->fetchColumn());
    if ($avatar === '') {
        http_response_code(404);
        exit;
    }

    if (preg_match('#^data:(image/(?:png|jpeg|webp|gif));base64,(.+)$#is', $avatar, $match)) {
        $bytes = base64_decode($match[2], true);
        if ($bytes === false || strlen($bytes) > 5 * 1024 * 1024) {
            http_response_code(422);
            exit;
        }
        header('Content-Type: ' . strtolower($match[1]));
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }

    $isHttpsUrl = str_starts_with($avatar, 'https://')
        && filter_var($avatar, FILTER_VALIDATE_URL) !== false
        && !str_contains($avatar, "\r")
        && !str_contains($avatar, "\n");
    $isLocalPath = preg_match('#^/(?!/)[^\r\n]+$#', $avatar) === 1;
    if ($isHttpsUrl || $isLocalPath) {
        header('Location: ' . $avatar, true, 302);
        exit;
    }

    http_response_code(422);
} catch (Throwable $e) {
    http_response_code(500);
}
