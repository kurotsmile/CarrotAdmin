<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$pdo = null;
$db_error = '';
require __DIR__ . '/../CarrotHome/config/database.php';

if (!$pdo instanceof PDO) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Directory is temporarily unavailable'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $action = strtolower(trim((string) ($_GET['action'] ?? 'list')));

    if ($action === 'detail') {
        $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($id === false || $id === null) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'A valid user id is required'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'User not found'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        // A detail response follows the current users schema, but credentials must
        // never leave CarrotAdmin even when new columns are added later.
        foreach (array_keys($user) as $column) {
            if (stripos((string) $column, 'password') !== false) {
                unset($user[$column]);
            }
        }

        echo json_encode([
            'ok' => true,
            'user' => $user,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($action !== 'list') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Unsupported action'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // Keep the directory payload intentionally small. The app requests the full
    // record only after a user opens an item. Pagination prevents thousands of
    // contacts from being transferred and rendered at once.
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = max(1, min(100, (int) ($_GET['limit'] ?? 30)));
    $offset = ($page - 1) * $perPage;

    // An exact phone filter supports caller identification without exposing or
    // downloading the complete directory. Formatting characters are ignored,
    // while country-code digits remain significant.
    $phoneFilter = trim((string) ($_GET['phone'] ?? ''));
    $phoneDigits = preg_replace('/\D+/u', '', $phoneFilter) ?? '';
    if (str_starts_with($phoneDigits, '00')) {
        $phoneDigits = substr($phoneDigits, 2);
    }
    if ($phoneFilter !== '' && (strlen($phoneDigits) < 6 || strlen($phoneDigits) > 15)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'A valid phone number is required'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $phoneDigitsSql = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', ''), '/', ''), CHAR(194, 160), '')";
    $normalizedPhoneSql = "CASE WHEN LEFT({$phoneDigitsSql}, 2) = '00' THEN SUBSTRING({$phoneDigitsSql}, 3) ELSE {$phoneDigitsSql} END";
    $where = "phone IS NOT NULL AND TRIM(phone) <> ''";
    if ($phoneDigits !== '') {
        $where .= " AND {$normalizedPhoneSql} = :phone";
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE {$where}");
    if ($phoneDigits !== '') $countStmt->bindValue(':phone', $phoneDigits, PDO::PARAM_STR);
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT id, name, phone, lang
        FROM users
        WHERE {$where}
        ORDER BY name ASC, id ASC
        LIMIT :limit OFFSET :offset
    ");
    if ($phoneDigits !== '') $stmt->bindValue(':phone', $phoneDigits, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $users = [];
    foreach ($stmt->fetchAll() as $user) {
        $users[] = [
            'id' => (int) ($user['id'] ?? 0),
            'name' => trim((string) ($user['name'] ?? '')),
            'phone' => trim((string) ($user['phone'] ?? '')),
            'country' => trim((string) ($user['lang'] ?? '')),
        ];
    }

    echo json_encode([
        'ok' => true,
        'count' => count($users),
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'has_more' => $offset + count($users) < $total,
        'users' => $users,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to load directory'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
