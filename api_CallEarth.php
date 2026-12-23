<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$pdo = null;
$db_error = '';
require __DIR__ . '/../CarrotHome/config/database.php';
require_once __DIR__ . '/includes/callearth.php';

if (!$pdo instanceof PDO) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Directory is temporarily unavailable'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $action = strtolower(trim((string) ($_GET['action'] ?? 'list')));

    if ($action === 'apps') {
        if ($requestMethod !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $limit = max(1, min(15, (int) ($_GET['limit'] ?? 15)));
        $stmt = $pdo->prepare("
            SELECT a.id, a.decription, a.icon, a.type,
                   COALESCE(NULLIF(content.title, ''), a.id) AS title
            FROM app a
            LEFT JOIN (
                SELECT app_id, MAX(title) AS title
                FROM app_content
                WHERE lang_key = 'en'
                GROUP BY app_id
            ) content ON content.app_id = a.id
            WHERE COALESCE(a.status, '') <> 'trash'
              AND LOWER(REPLACE(REPLACE(a.id, ' ', ''), '-', '')) <> 'callearth'
            ORDER BY RAND()
            LIMIT :limit
        ");
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $apps = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $app) {
            $id = trim((string) ($app['id'] ?? ''));
            if ($id === '') continue;
            $slug = preg_replace('/\s+/u', '-', $id) ?: $id;
            $description = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($app['decription'] ?? ''))) ?? '');
            if (mb_strlen($description) > 180) {
                $description = rtrim(mb_substr($description, 0, 177)) . '...';
            }
            $apps[] = [
                'id' => $id,
                'title' => trim((string) ($app['title'] ?? $id)) ?: $id,
                'description' => $description,
                'icon' => trim((string) ($app['icon'] ?? '')),
                'type' => trim((string) ($app['type'] ?? '')),
                'url' => 'https://carrot28.com/' . rawurlencode($slug),
            ];
        }
        echo json_encode(['ok' => true, 'apps' => $apps], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($action === 'add') {
        if ($requestMethod !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 16384) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid request body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid JSON body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
        $phone = is_string($payload['phone'] ?? null) ? trim($payload['phone']) : '';
        $email = is_string($payload['email'] ?? null) ? trim($payload['email']) : '';
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'code' => 'invalid_email', 'error' => 'A valid email is required']);
            exit;
        }
        $phoneDigits = preg_replace('/\D+/u', '', $phone) ?? '';
        if (str_starts_with($phoneDigits, '00')) {
            $phoneDigits = substr($phoneDigits, 2);
        }
        if ($name === '' || mb_strlen($name) > 150) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'A contact name is required'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        if (mb_strlen($phone) > 64 || !preg_match('~^\\+?[0-9 ()/.-]+$~D', $phone) || strlen($phoneDigits) < 4 || strlen($phoneDigits) > 15) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'code' => 'invalid_phone', 'error' => 'A valid phone number is required'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        // Older clients sent no country. Keep their submissions valid.
        $lang = null;
        if (array_key_exists('country_id', $payload)) {
            $countryId = filter_var($payload['country_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $lookup = $pdo->prepare("SELECT lang_key, lang_country FROM country WHERE id = ? AND TRIM(name) <> ''");
            $lookup->execute([$countryId ?: 0]);
            $country = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$countryId || !$country) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'code' => 'invalid_country', 'error' => 'Invalid country']);
                exit;
            }
            $lang = strtolower(trim($country['lang_key'])) . '-' . strtoupper(trim($country['lang_country']));
        }

        $duplicate = callearth_duplicate($pdo, $email, $phoneDigits);
        if (!$duplicate) {
            try {
                $stmt = $pdo->prepare('INSERT INTO callearth_pending (name, email, phone, phone_digits, lang) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute([$name, $email, $phone, $phoneDigits, $lang]);
            } catch (PDOException $e) {
                // A concurrent submission may have won the unique key.
                if (($e->errorInfo[1] ?? 0) !== 1062) throw $e;
                $duplicate = callearth_duplicate($pdo, $email, $phoneDigits);
                if (!$duplicate) throw $e;
            }
        }
        if ($duplicate) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'code' => $duplicate, 'error' => 'Contact already exists']);
            exit;
        }
        http_response_code(201);
        echo json_encode(['ok' => true, 'created' => true, 'status' => 'pending']);
        exit;
    }

    if ($action === 'detail') {
        if ($requestMethod !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($id === false || $id === null) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'A valid user id is required'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id AND COALESCE(type, '') NOT IN ('draf', 'callearth_rejected') LIMIT 1");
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

    if (!in_array($action, ['list', 'countries'], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Unsupported action'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($requestMethod !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($action === 'countries') {
        $countries = $pdo->query("SELECT id, name, icon, lang_key, lang_country
            FROM country WHERE TRIM(name) <> '' ORDER BY name ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['ok' => true, 'countries' => $countries], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
    $phoneLikeFilter = trim((string) ($_GET['phone_like'] ?? ''));
    $phoneLikeDigits = preg_replace('/\D+/u', '', $phoneLikeFilter) ?? '';
    if (str_starts_with($phoneLikeDigits, '00')) {
        $phoneLikeDigits = substr($phoneLikeDigits, 2);
    }
    if ($phoneFilter !== '' && (strlen($phoneDigits) < 6 || strlen($phoneDigits) > 15)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'A valid phone number is required'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($phoneLikeFilter !== '' && (strlen($phoneLikeDigits) < 4 || strlen($phoneLikeDigits) > 15)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'A valid partial phone number is required'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $queryFilter = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($queryFilter) > 100) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Search query is too long'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $queryDigits = preg_replace('/\D+/u', '', $queryFilter) ?? '';
    if (str_starts_with($queryDigits, '00')) {
        $queryDigits = substr($queryDigits, 2);
    }
    $normalizedPhoneSql = callearth_phone_sql();
    $where = "phone IS NOT NULL AND TRIM(phone) <> '' AND COALESCE(type, '') NOT IN ('draf', 'callearth_rejected')";
    $countryParams = [];
    if (isset($_GET['country_id'])) {
        $countryId = filter_var($_GET['country_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $lookup = $pdo->prepare('SELECT lang_key, lang_country FROM country WHERE id = ?');
        $lookup->execute([$countryId ?: 0]);
        $country = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!$countryId || !$country) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid country']);
            exit;
        }
        // Legacy profiles have only a language. Respect a region when one is present.
        $language = strtolower(trim($country['lang_key']));
        $countryParams = [
            ':language' => $language,
            ':locale' => $language . '-' . strtolower(trim($country['lang_country'])),
        ];
        $where .= " AND LOWER(REPLACE(TRIM(lang), '_', '-')) IN (:language, :locale)";
    }
    if ($phoneDigits !== '') {
        $where .= " AND {$normalizedPhoneSql} = :phone";
    } elseif ($phoneLikeDigits !== '') {
        $where .= " AND {$normalizedPhoneSql} LIKE :phone_like";
    }
    if ($queryFilter !== '') {
        $where .= $queryDigits !== ''
            ? " AND (name LIKE :query_name OR {$normalizedPhoneSql} LIKE :query_phone)"
            : " AND name LIKE :query_name";
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE {$where}");
    foreach ($countryParams as $key => $value) $countStmt->bindValue($key, $value, PDO::PARAM_STR);
    if ($phoneDigits !== '') $countStmt->bindValue(':phone', $phoneDigits, PDO::PARAM_STR);
    elseif ($phoneLikeDigits !== '') $countStmt->bindValue(':phone_like', '%' . $phoneLikeDigits . '%', PDO::PARAM_STR);
    if ($queryFilter !== '') {
        $countStmt->bindValue(':query_name', '%' . $queryFilter . '%', PDO::PARAM_STR);
        if ($queryDigits !== '') $countStmt->bindValue(':query_phone', '%' . $queryDigits . '%', PDO::PARAM_STR);
    }
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT id, name, phone, lang
        FROM users
        WHERE {$where}
        ORDER BY name ASC, id ASC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($countryParams as $key => $value) $stmt->bindValue($key, $value, PDO::PARAM_STR);
    if ($phoneDigits !== '') $stmt->bindValue(':phone', $phoneDigits, PDO::PARAM_STR);
    elseif ($phoneLikeDigits !== '') $stmt->bindValue(':phone_like', '%' . $phoneLikeDigits . '%', PDO::PARAM_STR);
    if ($queryFilter !== '') {
        $stmt->bindValue(':query_name', '%' . $queryFilter . '%', PDO::PARAM_STR);
        if ($queryDigits !== '') $stmt->bindValue(':query_phone', '%' . $queryDigits . '%', PDO::PARAM_STR);
    }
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
    echo json_encode(['ok' => false, 'error' => 'Unable to process directory request'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
