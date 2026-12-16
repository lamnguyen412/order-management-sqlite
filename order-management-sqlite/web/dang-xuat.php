<?php
declare(strict_types=1);
// Page is self-contained: backend and HTML are together.

function adminSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('ORDERFLOW_ADMIN');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

adminSession();
if (
    $_SERVER['REQUEST_METHOD'] !== 'POST' ||
    !isset($_SESSION['csrf']) ||
    !hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))
) {
    http_response_code(403);
    exit('Yêu cầu không hợp lệ.');
}
$_SESSION = [];
session_regenerate_id(true);
session_destroy();
header('Location: dang-nhap.php', true, 303);
