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

function adminLoggedIn(): bool
{
    adminSession();
    return isset($_SESSION['admin_id']) && (int) $_SESSION['admin_id'] > 0;
}

require dirname(__DIR__) . '/ket-noi-sqlite.php';

adminSession();
header('Cache-Control: no-store');
if (adminLoggedIn()) {
    header('Location: index.php', true, 303);
    exit();
}
$_SESSION['login_csrf'] ??= bin2hex(random_bytes(32));
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string) ($_POST['csrf'] ?? '');
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $lockedUntil = (int) ($_SESSION['login_locked_until'] ?? 0);
    if (!hash_equals($_SESSION['login_csrf'], $token)) {
        $error = 'Phiên làm việc hết hạn. Hãy tải lại trang.';
    } elseif ($lockedUntil > time()) {
        $error = 'Đã thử quá nhiều lần. Vui lòng đợi một phút rồi thử lại.';
    } elseif ($username === '' || $password === '') {
        $error = 'Nhập tên đăng nhập và mật khẩu.';
    } else {
        $query = $pdo->prepare('SELECT id,password_hash FROM admin_users WHERE username=? LIMIT 1');
        $query->execute([$username]);
        $admin = $query->fetch();
        if ($admin && password_verify($password, $admin['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION = [
                'admin_id' => (int) $admin['id'],
                'admin_seen_at' => time(),
                'csrf' => bin2hex(random_bytes(32)),
            ];
            header('Location: index.php', true, 303);
            exit();
        }
        $tries = (int) ($_SESSION['login_failures'] ?? 0) + 1;
        $_SESSION['login_failures'] = $tries;
        if ($tries >= 5) {
            $_SESSION['login_locked_until'] = time() + 60;
            $_SESSION['login_failures'] = 0;
        }
        $error = 'Tên đăng nhập hoặc mật khẩu không đúng.';
    }
}
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Đăng nhập quản trị · Đơn Hàng 360</title>
    <link href="assets/vendor/bootstrap/bootstrap.min.css?v=<?= filemtime(
        __DIR__ . '/assets/vendor/bootstrap/bootstrap.min.css',
    ) ?>" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/dang-nhap.css">
    <link rel="stylesheet" href="assets/css/kieu-chu.css?v=<?= filemtime(
        __DIR__ . '/assets/css/kieu-chu.css',
    ) ?>">
</head>
<body>
<main class="container min-vh-100 d-flex align-items-center justify-content-center py-5">
    <section class="card border-0 shadow-lg login-card w-100" aria-labelledby="loginTitle">
        <div class="card-body p-4 p-md-5">
            <div class="brand-icon mb-3" aria-hidden="true">Đ</div>
            <p class="text-uppercase fw-bold small text-danger mb-1">Đơn Hàng 360</p>
            <h1 id="loginTitle" class="h3 fw-bold mb-2">Đăng nhập quản trị</h1>
            <p class="text-secondary small mb-4">Truy cập dữ liệu đơn hàng và báo cáo doanh thu.</p>
            <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= htmlspecialchars(
    $error,
    ENT_QUOTES,
    'UTF-8',
) ?></div><?php endif; ?>
            <form method="post" autocomplete="on">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(
                    $_SESSION['login_csrf'],
                    ENT_QUOTES,
                    'UTF-8',
                ) ?>">
                <label class="form-label fw-semibold" for="username">Tên đăng nhập</label>
                <input class="form-control mb-3" id="username" name="username" autocomplete="username" maxlength="50" value="<?= htmlspecialchars(
                    (string) ($_POST['username'] ?? ''),
                    ENT_QUOTES,
                    'UTF-8',
                ) ?>" required autofocus>
                <label class="form-label fw-semibold" for="password">Mật khẩu</label>
                <input class="form-control mb-4" id="password" name="password" type="password" autocomplete="current-password" required>
                <button class="btn btn-danger w-100 fw-semibold py-2">Đăng nhập</button>
            </form>
            <p class="text-center small text-secondary mt-3 mb-0">
                Là khách hàng? <a href="khach-hang/">Đăng nhập tại đây</a>
            </p>
        </div>
    </section>
</main>
</body>
</html>

