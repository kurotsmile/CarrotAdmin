<?php
session_start();
require __DIR__ . '/config/account.php';
require __DIR__ . '/includes/schema.php';

$isCli = PHP_SAPI === 'cli';

if (!$isCli && empty($_SESSION['admin_user'])) {
    header('Location: index.php');
    exit;
}

function install_carrot_home_pdo(): PDO
{
    $homePdo = null;
    $homeError = null;
    (static function () use (&$homePdo, &$homeError): void {
        require __DIR__ . '/../CarrotHome/config/database.php';
        $homePdo = $pdo ?? null;
        $homeError = $db_error ?? null;
    })();

    if (!$homePdo instanceof PDO) {
        throw new RuntimeException('Không thể kết nối CarrotHome database: ' . ($homeError ?: 'unknown error'));
    }

    return $homePdo;
}

function install_run_step(string $name, callable $callback): array
{
    try {
        $message = $callback();
        return ['name' => $name, 'status' => 'success', 'message' => $message ?: 'OK'];
    } catch (Throwable $e) {
        return ['name' => $name, 'status' => 'error', 'message' => $e->getMessage()];
    }
}

function install_ensure_visit_country_columns(PDO $pdo): void
{
    $pdo->exec('ALTER TABLE visit_daily_ip ADD COLUMN IF NOT EXISTS country_code CHAR(2) DEFAULT NULL AFTER hits');
    $pdo->exec('ALTER TABLE visit_hourly_ip ADD COLUMN IF NOT EXISTS country_code CHAR(2) DEFAULT NULL AFTER hits');
    $pdo->exec('ALTER TABLE visit_daily_ip ADD INDEX IF NOT EXISTS idx_visit_country_date (country_code, visit_date)');
    $pdo->exec('ALTER TABLE visit_hourly_ip ADD INDEX IF NOT EXISTS idx_visit_hourly_country_date (country_code, visit_date)');
    $pdo->exec('ALTER TABLE visit_traffic_report ADD COLUMN IF NOT EXISTS country_hits_json JSON DEFAULT NULL AFTER hourly_unique_json');
    $pdo->exec('ALTER TABLE visit_traffic_report ADD COLUMN IF NOT EXISTS country_unique_json JSON DEFAULT NULL AFTER country_hits_json');
}

require __DIR__ . '/../CarrotCoc/config/database.php';
$cocPdo = $pdo ?? null;
$cocError = $db_error ?? null;

$results = [];
$results[] = install_run_step('CarrotCoc schema.sql', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    $schemaFile = __DIR__ . '/../CarrotCoc/sql/schema.sql';
    if (!is_file($schemaFile)) {
        throw new RuntimeException('Không tìm thấy file schema: ' . $schemaFile);
    }

    $cocPdo->exec(file_get_contents($schemaFile));
});

$results[] = install_run_step('CarrotCoc object table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    $cocPdo->exec("
        CREATE TABLE IF NOT EXISTS coc_object (
          id BIGINT UNSIGNED NOT NULL,
          name VARCHAR(255) NOT NULL,
          icon VARCHAR(1024) DEFAULT NULL,
          photo_levels LONGTEXT DEFAULT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          KEY idx_coc_object_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
});

$results[] = install_run_step('CarrotCoc app table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_app_table($cocPdo);
});

$results[] = install_run_step('CarrotCoc app store table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_app_store_table($cocPdo);
});

$results[] = install_run_step('CarrotHome app view table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotHome database.');
    }

    admin_ensure_app_view_table($cocPdo);
});

$results[] = install_run_step('CarrotCoc app photo table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_app_photo_table($cocPdo);
});

$results[] = install_run_step('CarrotCoc app content table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_app_content_table($cocPdo);
});

$results[] = install_run_step('CarrotMusic tables', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_music_tables($cocPdo);
});

$results[] = install_run_step('CarrotMusic song view table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_song_view_table($cocPdo);
});

$results[] = install_run_step('CarrotMusic app query indexes', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotMusic database.');
    }

    $songIndexes = array_unique(array_column($cocPdo->query('SHOW INDEX FROM song')->fetchAll(PDO::FETCH_ASSOC), 'Key_name'));
    if (!in_array('idx_song_lang_created', $songIndexes, true)) {
        $cocPdo->exec('ALTER TABLE song ADD KEY idx_song_lang_created (lang, created_at)');
    }

    $viewIndexes = array_unique(array_column($cocPdo->query('SHOW INDEX FROM song_view')->fetchAll(PDO::FETCH_ASSOC), 'Key_name'));
    if (!in_array('idx_song_view_date_song', $viewIndexes, true)) {
        $cocPdo->exec('ALTER TABLE song_view ADD KEY idx_song_view_date_song (view_date, song_id)');
    }
});

$results[] = install_run_step('CarrotMusic song search log table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotMusic database.');
    }

    admin_ensure_song_search_log_table($cocPdo);
});

$results[] = install_run_step('CarrotMusic playlist table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotMusic database.');
    }

    admin_ensure_music_playlist_table($cocPdo);
});

$results[] = install_run_step('CarrotCoc app category tables', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_app_category_tables($cocPdo);
});

$results[] = install_run_step('CarrotHome app orders table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotHome database.');
    }

    admin_ensure_app_order_table($cocPdo);
});

$results[] = install_run_step('CarrotEbook tables', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối database.');
    }

    admin_ensure_ebook_tables($cocPdo);
});

$results[] = install_run_step('CarrotRom tables', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối database.');
    }

    admin_ensure_rom_tables($cocPdo);
});

$results[] = install_run_step('PayPal config table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối database.');
    }

    admin_ensure_paypal_config_table($cocPdo);
});

$results[] = install_run_step('AI support config table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối database.');
    }

    admin_ensure_ai_support_table($cocPdo);
});

$results[] = install_run_step('CarrotCoc country table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_country_table($cocPdo);
});

$results[] = install_run_step('CarrotCoc country seed data', static function () use ($cocPdo, $cocError): string {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    return admin_seed_country_table($cocPdo) . ' countries';
});

$results[] = install_run_step('CarrotCoc text label table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_text_label_table($cocPdo);
});

$results[] = install_run_step('HeartbeatPlay app language labels', static function () use ($cocPdo, $cocError): string {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối HeartbeatPlay database.');
    }

    admin_ensure_music_app_language_tables($cocPdo);
    $result = admin_sync_music_app_language_manifest($cocPdo, __DIR__ . '/../CarrotMusic/app-ui-labels.json');
    return number_format((int) $result['active_keys']) . ' active keys, '
        . number_format((int) $result['marked_unused']) . ' marked unused';
});

$results[] = install_run_step('CarrotCoc visit daily IP table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_visit_daily_ip_table($cocPdo, 'coc');
    admin_ensure_visit_hourly_ip_table($cocPdo, 'coc');
    admin_ensure_visit_traffic_report_table($cocPdo);
    install_ensure_visit_country_columns($cocPdo);
});

$results[] = install_run_step('CarrotMusic visit daily IP table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotMusic database.');
    }

    admin_ensure_visit_daily_ip_table($cocPdo, 'music');
    admin_ensure_visit_hourly_ip_table($cocPdo, 'music');
    admin_ensure_visit_traffic_report_table($cocPdo);
    install_ensure_visit_country_columns($cocPdo);
});

$results[] = install_run_step('CarrotEbook visit daily IP table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotEbook database.');
    }

    admin_ensure_visit_daily_ip_table($cocPdo, 'ebook');
    admin_ensure_visit_hourly_ip_table($cocPdo, 'ebook');
    admin_ensure_visit_traffic_report_table($cocPdo);
    install_ensure_visit_country_columns($cocPdo);
});

$results[] = install_run_step('CarrotCoc bank table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_bank_table($cocPdo);
});

$results[] = install_run_step('CarrotCoc sites table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_sites_table($cocPdo);
});

$results[] = install_run_step('CarrotCoc sites Google Search verification table', static function () use ($cocPdo, $cocError): void {
    if (!$cocPdo instanceof PDO) {
        throw new RuntimeException($cocError ?? 'Không thể kết nối CarrotCoc database.');
    }

    admin_ensure_sites_table($cocPdo);
    admin_ensure_sites_google_search_verification_table($cocPdo);
});

$results[] = install_run_step('CarrotHome page table', static function (): void {
    admin_ensure_page_table(install_carrot_home_pdo());
});

$results[] = install_run_step('CarrotHome users table', static function (): void {
    admin_ensure_user_table(install_carrot_home_pdo());
});

$results[] = install_run_step('CarrotHome app rate table', static function (): void {
    $homePdo = install_carrot_home_pdo();
    admin_ensure_app_table($homePdo);
    admin_ensure_app_rate_table($homePdo);
});

$results[] = install_run_step('CarrotHome API config table', static function (): void {
    admin_ensure_api_table(install_carrot_home_pdo());
});

$results[] = install_run_step('CarrotHome PayPal config table', static function (): void {
    admin_ensure_paypal_config_table(install_carrot_home_pdo());
});

$results[] = install_run_step('CarrotHome visit daily IP table', static function (): void {
    $homePdo = install_carrot_home_pdo();
    admin_ensure_visit_daily_ip_table($homePdo, 'home');
    admin_ensure_visit_hourly_ip_table($homePdo, 'home');
    admin_ensure_visit_traffic_report_table($homePdo);
    install_ensure_visit_country_columns($homePdo);
});

$results[] = install_run_step('CarrotCloud visit daily IP table', static function (): void {
    $homePdo = install_carrot_home_pdo();
    admin_ensure_visit_daily_ip_table($homePdo, 'cloud');
    admin_ensure_visit_hourly_ip_table($homePdo, 'cloud');
    admin_ensure_visit_traffic_report_table($homePdo);
    install_ensure_visit_country_columns($homePdo);
});

$hasError = array_reduce($results, static fn(bool $carry, array $result): bool => $carry || $result['status'] !== 'success', false);

if ($isCli) {
    foreach ($results as $result) {
        echo '[' . strtoupper($result['status']) . '] ' . $result['name'] . ': ' . $result['message'] . PHP_EOL;
    }
    exit($hasError ? 1 : 0);
}
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Carrot Admin - Install</title>
    <link rel="apple-touch-icon" sizes="180x180" href="favicon/apple-touch-icon.png">
    <link rel="icon" type="image/png" sizes="32x32" href="favicon/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="favicon/favicon-16x16.png">
    <link rel="manifest" href="favicon/site.webmanifest">
    <link rel="shortcut icon" href="favicon/favicon.ico">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body{background:#eef2f7;color:#172033}
        .glass-panel{border:1px solid rgba(15,23,42,.08);border-radius:8px;background:rgba(255,255,255,.96);box-shadow:0 14px 36px rgba(15,23,42,.06)}
        .muted-text{color:#64748b}
    </style>
</head>
<body>
<div class="container py-5">
    <div class="glass-panel p-4 mx-auto" style="max-width: 760px">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
            <div>
                <p class="muted-text text-uppercase fw-bold mb-1">Carrot Admin</p>
                <h1 class="h3 mb-0">Install / Update database</h1>
            </div>
            <a class="btn btn-secondary fw-bold" href="index.php">Về admin</a>
        </div>

        <?php if ($hasError): ?>
            <div class="alert alert-warning">Có bước cập nhật bị lỗi. Vui lòng xem chi tiết bên dưới.</div>
        <?php else: ?>
            <div class="alert alert-success">Đã cập nhật database thành công.</div>
        <?php endif; ?>

        <div class="table-responsive-sm">
            <table class="table table-striped table-hover align-middle">
                <thead>
                <tr>
                    <th>Bước</th>
                    <th>Status</th>
                    <th>Message</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($results as $result): ?>
                    <tr>
                        <td><?= htmlspecialchars($result['name']) ?></td>
                        <td>
                            <span class="badge <?= $result['status'] === 'success' ? 'text-bg-success' : 'text-bg-danger' ?>">
                                <?= htmlspecialchars(strtoupper($result['status'])) ?>
                            </span>
                        </td>
                        <td><?= htmlspecialchars($result['message']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
