<?php
declare(strict_types=1);

// Tệp dữ liệu nằm ngoài thư mục web để trình duyệt không tải trực tiếp được.
date_default_timezone_set('Asia/Bangkok');
$databasePath = getenv('ORDER_MANAGEMENT_SQLITE_FILE') ?: __DIR__ . '/du-lieu/don-hang.sqlite';

if (!is_file($databasePath)) {
    http_response_code(503);
    exit('Chưa có tệp dữ liệu SQLite. Hãy kiểm tra thư mục du-lieu.');
}

try {
    $pdo = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
} catch (PDOException $exception) {
    error_log('SQLite: ' . $exception->getMessage());
    http_response_code(503);
    exit('Không thể mở tệp dữ liệu SQLite. Kiểm tra quyền ghi vào thư mục du-lieu.');
}
