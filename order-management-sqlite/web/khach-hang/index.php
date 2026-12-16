<?php
declare(strict_types=1);

// Khu vực khách hàng tự chứa: đăng ký, đăng nhập, đơn hàng và theo dõi.
session_name('ORDERFLOW_CUSTOMER');
$customerCookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/khach-hang/index.php')), '/') ?: '/';
session_set_cookie_params([
    'lifetime' => 0,
    'path' => $customerCookiePath,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Bangkok');
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

require dirname(__DIR__, 2) . '/ket-noi-sqlite.php';

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function orderCode(int $id): string
{
    return 'DH' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
}

function money(mixed $value): string
{
    return number_format((float) $value, 0, ',', '.') . ' đ';
}

function checkedText(array $input, string $key, int $max, bool $required = true): string
{
    $value = trim((string) ($input[$key] ?? ''));
    $length = iconv_strlen($value, 'UTF-8');
    if ($length === false || $length > $max || ($required && $value === '')) {
        throw new InvalidArgumentException("Vui lòng kiểm tra trường {$key} (tối đa {$max} ký tự).");
    }
    return $value;
}

function checkedMoney(array $input, string $key): string
{
    $value = trim((string) ($input[$key] ?? '0'));
    if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $value)) {
        throw new InvalidArgumentException("Số tiền {$key} không hợp lệ.");
    }
    return $value;
}

function csrfCheck(): void
{
    if (!hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''))) {
        throw new InvalidArgumentException('Phiên làm việc hết hạn. Hãy tải lại trang.');
    }
}

function redirectTo(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit();
}

function ownedOrder(PDO $pdo, int $accountId, int $orderId): array|false
{
    $sql = "SELECT o.order_id,o.order_date,o.total_amount,o.shipping_address,o.note,
                   c.full_name AS recipient,c.phone AS recipient_phone,
                   COALESCE(m.goods,'') AS goods,COALESCE(m.cod,0) AS cod,
                   COALESCE(m.service,'standard') AS service,
                   COALESCE(m.current_location,'') AS current_location,m.location_updated_at,
                   COALESCE(m.stage,CASE o.status
                       WHEN 'confirmed' THEN 'picked' WHEN 'shipping' THEN 'shipping'
                       WHEN 'completed' THEN 'completed' WHEN 'cancelled' THEN 'cancelled'
                       ELSE 'accepted' END) AS stage
            FROM customer_order_links l
            JOIN orders o ON o.order_id=l.order_id
            JOIN customers c ON c.customer_id=o.customer_id
            LEFT JOIN operation_meta m ON m.order_id=o.order_id
            WHERE l.account_id=? AND o.order_id=?";
    $statement = $pdo->prepare($sql);
    $statement->execute([$accountId, $orderId]);
    return $statement->fetch();
}

$stageNames = [
    'draft' => 'Đơn nháp', 'accepted' => 'Đã tiếp nhận',
    'picking' => 'Đang lấy hàng', 'picked' => 'Đã lấy hàng',
    'shipping' => 'Đang vận chuyển', 'delivering' => 'Đang giao hàng',
    'retry' => 'Chờ phát lại', 'pending' => 'Chờ xử lý',
    'completed' => 'Giao thành công', 'return_approved' => 'Đã duyệt hoàn',
    'returning' => 'Đang chuyển hoàn', 'forwarding' => 'Phát tiếp',
    'returned' => 'Đã trả', 'cancelled' => 'Đã hủy giao',
    'pickup_cancelled' => 'Hủy lấy',
];
$page = (string) ($_GET['trang'] ?? 'don-hang');
if (!in_array($page, ['dang-nhap', 'dang-ky', 'don-hang', 'tao-don', 'theo-doi'], true)) {
    http_response_code(404);
    exit('Không tìm thấy trang.');
}

$account = null;
if (isset($_SESSION['customer_account_id'])) {
    $statement = $pdo->prepare('SELECT id,username,full_name,phone FROM customer_accounts WHERE id=?');
    $statement->execute([(int) $_SESSION['customer_account_id']]);
    $account = $statement->fetch() ?: null;
    if ($account === null) {
        unset($_SESSION['customer_account_id']);
    }
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrfCheck();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'login' && $account === null) {
            if ((int) ($_SESSION['login_locked_until'] ?? 0) > time()) {
                throw new InvalidArgumentException('Đã thử quá nhiều lần. Vui lòng đợi một phút.');
            }
            $username = checkedText($_POST, 'username', 50);
            $password = (string) ($_POST['password'] ?? '');
            $statement = $pdo->prepare('SELECT id,password_hash FROM customer_accounts WHERE username=?');
            $statement->execute([$username]);
            $found = $statement->fetch();
            if (!$found || !password_verify($password, $found['password_hash'])) {
                $_SESSION['login_failures'] = (int) ($_SESSION['login_failures'] ?? 0) + 1;
                if ($_SESSION['login_failures'] >= 5) {
                    $_SESSION['login_locked_until'] = time() + 60;
                    $_SESSION['login_failures'] = 0;
                }
                throw new InvalidArgumentException('Tên đăng nhập hoặc mật khẩu không đúng.');
            }
            session_regenerate_id(true);
            $_SESSION = [
                'customer_account_id' => (int) $found['id'],
                'csrf' => bin2hex(random_bytes(32)),
            ];
            redirectTo('?trang=don-hang');
        }

        if ($action === 'register' && $account === null) {
            $username = checkedText($_POST, 'username', 50);
            $name = checkedText($_POST, 'full_name', 100);
            $phone = checkedText($_POST, 'phone', 20);
            $password = (string) ($_POST['password'] ?? '');
            if (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/D', $username)) {
                throw new InvalidArgumentException('Tên đăng nhập dài 3–50 ký tự, chỉ gồm chữ không dấu, số, dấu chấm, gạch dưới hoặc gạch ngang.');
            }
            if (!preg_match('/^0\d{9,10}$/D', $phone)) {
                throw new InvalidArgumentException('Số điện thoại cần có 10 hoặc 11 chữ số và bắt đầu bằng 0.');
            }
            if (strlen($password) < 8 || strlen($password) > 72 || $password !== (string) ($_POST['confirm_password'] ?? '')) {
                throw new InvalidArgumentException('Mật khẩu cần từ 8 ký tự và hai ô mật khẩu phải giống nhau.');
            }
            try {
                $pdo->prepare('INSERT INTO customer_accounts(username,full_name,phone,password_hash) VALUES(?,?,?,?)')
                    ->execute([$username, $name, $phone, password_hash($password, PASSWORD_DEFAULT)]);
            } catch (PDOException $duplicate) {
                if ($duplicate->getCode() === '23000') {
                    throw new InvalidArgumentException('Tên đăng nhập đã được sử dụng.');
                }
                throw $duplicate;
            }
            session_regenerate_id(true);
            $_SESSION = [
                'customer_account_id' => (int) $pdo->lastInsertId(),
                'csrf' => bin2hex(random_bytes(32)),
            ];
            redirectTo('?trang=don-hang');
        }

        if ($action === 'logout' && $account !== null) {
            $_SESSION = [];
            session_regenerate_id(true);
            redirectTo('?trang=dang-nhap');
        }

        if ($account === null) {
            throw new InvalidArgumentException('Vui lòng đăng nhập.');
        }

        if ($action === 'create') {
            $name = checkedText($_POST, 'recipient', 100);
            $phone = checkedText($_POST, 'recipient_phone', 20);
            $address = checkedText($_POST, 'address', 255);
            $goods = checkedText($_POST, 'goods', 255);
            $note = checkedText($_POST, 'note', 500, false);
            $amount = checkedMoney($_POST, 'amount');
            $cod = checkedMoney($_POST, 'cod');
            $service = (string) ($_POST['service'] ?? 'standard');
            if (!preg_match('/^0\d{9,10}$/D', $phone) || !in_array($service, ['standard', 'storage'], true)) {
                throw new InvalidArgumentException('Số điện thoại người nhận hoặc dịch vụ không hợp lệ.');
            }
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO customers(full_name,phone,address) VALUES(?,?,?)')
                ->execute([$name, $phone, $address]);
            $recipientId = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO orders(customer_id,total_amount,status,shipping_address,note) VALUES(?,?,'pending',?,?)")
                ->execute([$recipientId, $amount, $address, $note]);
            $orderId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO operation_meta(order_id,stage,sender,goods,payer,service,cod,fee) VALUES(?,?,?,?,?,?,?,0)')
                ->execute([$orderId, 'accepted', $account['full_name'], $goods, 'sender', $service, $cod]);
            $pdo->prepare('INSERT INTO customer_order_links(order_id,account_id) VALUES(?,?)')
                ->execute([$orderId, (int) $account['id']]);
            $pdo->prepare('INSERT INTO operation_events(order_id,stage) VALUES(?,?)')
                ->execute([$orderId, 'accepted']);
            $pdo->commit();
            redirectTo('?trang=theo-doi&id=' . $orderId . '&ok=created');
        }

        if ($action === 'cancel') {
            $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $reason = checkedText($_POST, 'reason', 400);
            if (!$orderId) {
                throw new InvalidArgumentException('Đơn hàng không hợp lệ.');
            }
            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                "SELECT COALESCE(m.stage,CASE o.status
                    WHEN 'confirmed' THEN 'picked' WHEN 'shipping' THEN 'shipping'
                    WHEN 'completed' THEN 'completed' WHEN 'cancelled' THEN 'cancelled'
                    ELSE 'accepted' END) AS stage
                 FROM customer_order_links l JOIN orders o ON o.order_id=l.order_id
                 LEFT JOIN operation_meta m ON m.order_id=o.order_id
                 WHERE l.account_id=? AND o.order_id=?",
            );
            $statement->execute([(int) $account['id'], $orderId]);
            $current = $statement->fetchColumn();
            if (!in_array($current, ['draft', 'accepted'], true)) {
                throw new InvalidArgumentException('Chỉ có thể hủy đơn nháp hoặc đơn chưa bắt đầu lấy hàng.');
            }
            $pdo->prepare(
                'INSERT INTO operation_meta(order_id,stage) VALUES(?,?) ON CONFLICT(order_id) DO UPDATE SET stage=excluded.stage',
            )->execute([$orderId, 'pickup_cancelled']);
            $pdo->prepare('UPDATE orders SET status=? WHERE order_id=?')
                ->execute(['cancelled', $orderId]);
            $pdo->prepare('INSERT INTO operation_events(order_id,stage,note) VALUES(?,?,?)')
                ->execute([$orderId, 'pickup_cancelled', 'Khách hàng yêu cầu hủy: ' . $reason]);
            $pdo->commit();
            redirectTo('?trang=theo-doi&id=' . $orderId . '&ok=cancelled');
        }

        throw new InvalidArgumentException('Thao tác không hợp lệ.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof InvalidArgumentException) {
            $error = $exception->getMessage();
        } else {
            error_log($exception->getMessage());
            $error = 'Không thể lưu dữ liệu. Vui lòng thử lại.';
        }
    }
}

if ($account === null && !in_array($page, ['dang-nhap', 'dang-ky'], true)) {
    redirectTo('?trang=dang-nhap');
}
if ($account !== null && in_array($page, ['dang-nhap', 'dang-ky'], true)) {
    redirectTo('?trang=don-hang');
}

$orders = [];
$tracked = false;
$events = [];
if ($account !== null && $page === 'don-hang') {
    $statement = $pdo->prepare(
        "SELECT o.order_id,o.order_date,o.total_amount,c.full_name AS recipient,
                COALESCE(m.goods,'') AS goods,COALESCE(m.current_location,'') AS current_location,
                COALESCE(m.stage,CASE o.status
                    WHEN 'confirmed' THEN 'picked' WHEN 'shipping' THEN 'shipping'
                    WHEN 'completed' THEN 'completed' WHEN 'cancelled' THEN 'cancelled'
                    ELSE 'accepted' END) AS stage
         FROM customer_order_links l JOIN orders o ON o.order_id=l.order_id
         JOIN customers c ON c.customer_id=o.customer_id
         LEFT JOIN operation_meta m ON m.order_id=o.order_id
         WHERE l.account_id=? ORDER BY o.order_date DESC,o.order_id DESC",
    );
    $statement->execute([(int) $account['id']]);
    $orders = $statement->fetchAll();
}
if ($account !== null && $page === 'theo-doi') {
    $query = trim((string) ($_GET['q'] ?? ''));
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($query !== '') {
        $id = preg_match('/^(?:DH)?0*([1-9]\d*)$/iD', $query, $match) ? (int) $match[1] : false;
    }
    if ($id) {
        $tracked = ownedOrder($pdo, (int) $account['id'], (int) $id);
        if ($tracked) {
            $statement = $pdo->prepare(
                'SELECT stage,location,created_at FROM operation_events WHERE order_id=? ORDER BY created_at DESC,id DESC',
            );
            $statement->execute([(int) $id]);
            $events = $statement->fetchAll();
        }
    }
}
$message = match ((string) ($_GET['ok'] ?? '')) {
    'created' => 'Đã tạo đơn hàng. Bạn có thể theo dõi hành trình tại đây.',
    'cancelled' => 'Đã ghi nhận yêu cầu hủy đơn.',
    default => null,
};
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Khu vực khách hàng · Đơn Hàng 360</title>
    <link rel="stylesheet" href="../assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="../assets/css/kieu-chu.css">
    <link rel="stylesheet" href="giao-dien.css">
</head>
<body>
<header class="portal-header border-bottom bg-white">
    <div class="container py-3 d-flex flex-wrap align-items-center justify-content-between gap-3">
        <a class="portal-brand text-decoration-none" href="index.php">Đơn Hàng 360 <span>· Khách hàng</span></a>
        <?php if ($account): ?>
            <nav class="d-flex flex-wrap align-items-center gap-2" aria-label="Điều hướng khách hàng">
                <a class="btn btn-sm <?= $page === 'don-hang' ? 'btn-danger' : 'btn-outline-secondary' ?>" href="?trang=don-hang">Đơn hàng của tôi</a>
                <a class="btn btn-sm <?= $page === 'tao-don' ? 'btn-danger' : 'btn-outline-secondary' ?>" href="?trang=tao-don">Tạo đơn</a>
                <a class="btn btn-sm <?= $page === 'theo-doi' ? 'btn-danger' : 'btn-outline-secondary' ?>" href="?trang=theo-doi">Theo dõi đơn</a>
                <form method="post" class="m-0">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button class="btn btn-sm btn-link text-secondary">Đăng xuất</button>
                </form>
            </nav>
        <?php else: ?>
            <nav class="d-flex gap-2" aria-label="Điều hướng khách hàng">
                <a class="btn btn-sm btn-outline-secondary" href="?trang=dang-nhap">Đăng nhập</a>
                <a class="btn btn-sm btn-danger" href="?trang=dang-ky">Đăng ký</a>
            </nav>
        <?php endif; ?>
    </div>
</header>
<main class="container py-4 py-md-5">
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($message): ?><div class="alert alert-success" role="status"><?= e($message) ?></div><?php endif; ?>

    <?php if ($page === 'dang-nhap'): ?>
        <section class="card portal-auth shadow-sm mx-auto">
            <div class="card-body p-4 p-md-5">
                <h1 class="h3 mb-2">Đăng nhập khách hàng</h1>
                <p class="text-secondary mb-4">Xem và theo dõi những đơn hàng thuộc tài khoản của bạn.</p>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="action" value="login">
                    <label class="form-label" for="username">Tên đăng nhập</label>
                    <input class="form-control mb-3" id="username" name="username" maxlength="50" autocomplete="username" value="<?= e($_POST['username'] ?? '') ?>" required autofocus>
                    <label class="form-label" for="password">Mật khẩu</label>
                    <input class="form-control mb-4" id="password" name="password" type="password" autocomplete="current-password" required>
                    <button class="btn btn-danger w-100">Đăng nhập</button>
                </form>
                <p class="small text-secondary mt-3 mb-0">Chưa có tài khoản? <a href="?trang=dang-ky">Đăng ký</a></p>
            </div>
        </section>
    <?php elseif ($page === 'dang-ky'): ?>
        <section class="card portal-auth shadow-sm mx-auto">
            <div class="card-body p-4 p-md-5">
                <h1 class="h3 mb-2">Tạo tài khoản khách hàng</h1>
                <p class="text-secondary mb-4">Tài khoản mới chỉ thấy các đơn được tạo từ tài khoản này.</p>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="action" value="register">
                    <label class="form-label" for="registerName">Họ tên</label>
                    <input class="form-control mb-3" id="registerName" name="full_name" maxlength="100" value="<?= e($_POST['full_name'] ?? '') ?>" required>
                    <label class="form-label" for="registerPhone">Số điện thoại</label>
                    <input class="form-control mb-3" id="registerPhone" name="phone" inputmode="tel" maxlength="11" value="<?= e($_POST['phone'] ?? '') ?>" required>
                    <label class="form-label" for="registerUser">Tên đăng nhập</label>
                    <input class="form-control mb-3" id="registerUser" name="username" maxlength="50" autocomplete="username" value="<?= e($_POST['username'] ?? '') ?>" required>
                    <label class="form-label" for="registerPass">Mật khẩu (tối thiểu 8 ký tự)</label>
                    <input class="form-control mb-3" id="registerPass" name="password" type="password" minlength="8" autocomplete="new-password" required>
                    <label class="form-label" for="registerConfirm">Nhập lại mật khẩu</label>
                    <input class="form-control mb-4" id="registerConfirm" name="confirm_password" type="password" minlength="8" autocomplete="new-password" required>
                    <button class="btn btn-danger w-100">Đăng ký</button>
                </form>
            </div>
        </section>
    <?php elseif ($page === 'don-hang'): ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
            <div><p class="text-secondary small mb-1">Xin chào, <?= e($account['full_name']) ?></p><h1 class="h3 mb-0">Đơn hàng của tôi</h1></div>
            <a class="btn btn-danger" href="?trang=tao-don">+ Tạo đơn hàng</a>
        </div>
        <?php if (!$orders): ?>
            <div class="card portal-empty"><div class="card-body p-5 text-center"><h2 class="h5">Chưa có đơn hàng</h2><p class="text-secondary">Tạo đơn đầu tiên để bắt đầu theo dõi hành trình.</p><a class="btn btn-outline-danger" href="?trang=tao-don">Tạo đơn</a></div></div>
        <?php else: ?>
            <div class="card shadow-sm"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
                <thead><tr><th>Mã đơn</th><th>Người nhận</th><th>Hàng hóa</th><th>Giá trị</th><th>Trạng thái</th><th>Ngày tạo</th><th></th></tr></thead>
                <tbody><?php foreach ($orders as $order): ?><tr>
                    <td class="fw-semibold"><?= e(orderCode((int) $order['order_id'])) ?></td>
                    <td><?= e($order['recipient']) ?></td><td><?= e($order['goods']) ?></td>
                    <td><?= e(money($order['total_amount'])) ?></td>
                    <td><span class="badge text-bg-light border"><?= e($stageNames[$order['stage']] ?? $order['stage']) ?></span></td>
                    <td class="text-secondary small"><?= e($order['order_date']) ?></td>
                    <td><a class="btn btn-sm btn-outline-danger" href="?trang=theo-doi&amp;id=<?= (int) $order['order_id'] ?>">Chi tiết</a></td>
                </tr><?php endforeach; ?></tbody>
            </table></div></div>
        <?php endif; ?>
    <?php elseif ($page === 'tao-don'): ?>
        <div class="mb-4"><h1 class="h3 mb-1">Tạo đơn hàng</h1><p class="text-secondary">Đơn mới được gửi cho admin xử lý; cước vận chuyển sẽ được xác nhận sau.</p></div>
        <form method="post" class="card shadow-sm portal-form"><div class="card-body p-4">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="create">
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label" for="recipient">Tên người nhận *</label><input class="form-control" id="recipient" name="recipient" maxlength="100" value="<?= e($_POST['recipient'] ?? '') ?>" required></div>
                <div class="col-md-6"><label class="form-label" for="recipientPhone">Số điện thoại người nhận *</label><input class="form-control" id="recipientPhone" name="recipient_phone" inputmode="tel" maxlength="11" value="<?= e($_POST['recipient_phone'] ?? '') ?>" required></div>
                <div class="col-12"><label class="form-label" for="address">Địa chỉ giao hàng *</label><input class="form-control" id="address" name="address" maxlength="255" value="<?= e($_POST['address'] ?? '') ?>" required></div>
                <div class="col-12"><label class="form-label" for="goods">Hàng hóa *</label><input class="form-control" id="goods" name="goods" maxlength="255" value="<?= e($_POST['goods'] ?? '') ?>" required></div>
                <div class="col-md-4"><label class="form-label" for="amount">Giá trị hàng (đ) *</label><input class="form-control" id="amount" name="amount" type="number" min="0" step="0.01" value="<?= e($_POST['amount'] ?? '0') ?>" required></div>
                <div class="col-md-4"><label class="form-label" for="cod">Tiền thu hộ COD (đ) *</label><input class="form-control" id="cod" name="cod" type="number" min="0" step="0.01" value="<?= e($_POST['cod'] ?? '0') ?>" required></div>
                <div class="col-md-4"><label class="form-label" for="service">Dịch vụ</label><select class="form-select" id="service" name="service"><option value="standard">Giao thông thường</option><option value="storage">Lưu kho</option></select></div>
                <div class="col-12"><label class="form-label" for="note">Ghi chú cho admin</label><textarea class="form-control" id="note" name="note" maxlength="500" rows="3"><?= e($_POST['note'] ?? '') ?></textarea></div>
            </div>
            <button class="btn btn-danger mt-4">Gửi đơn hàng</button>
        </div></form>
    <?php else: ?>
        <h1 class="h3 mb-3">Theo dõi đơn hàng</h1>
        <form method="get" class="card shadow-sm mb-4"><div class="card-body"><input type="hidden" name="trang" value="theo-doi"><label class="form-label" for="tracking">Mã đơn thuộc tài khoản của bạn</label><div class="d-flex flex-wrap gap-2"><input class="form-control portal-search" id="tracking" name="q" placeholder="Ví dụ: DH000038" value="<?= e($_GET['q'] ?? '') ?>" required><button class="btn btn-danger">Tra cứu</button></div></div></form>
        <?php if ($tracked): ?>
            <section class="card shadow-sm mb-4"><div class="card-body p-4">
                <div class="d-flex flex-wrap justify-content-between gap-2"><div><p class="small text-secondary mb-1">Mã đơn</p><h2 class="h4 mb-0"><?= e(orderCode((int) $tracked['order_id'])) ?></h2></div><span class="badge text-bg-danger align-self-start fs-6"><?= e($stageNames[$tracked['stage']] ?? $tracked['stage']) ?></span></div>
                <hr><div class="row g-3 small"><div class="col-md-6"><span class="text-secondary">Người nhận:</span> <?= e($tracked['recipient']) ?> · <?= e($tracked['recipient_phone']) ?></div><div class="col-md-6"><span class="text-secondary">Hàng hóa:</span> <?= e($tracked['goods']) ?></div><div class="col-md-6"><span class="text-secondary">Địa chỉ:</span> <?= e($tracked['shipping_address']) ?></div><div class="col-md-6"><span class="text-secondary">COD:</span> <?= e(money($tracked['cod'])) ?></div><div class="col-12"><span class="text-secondary">Địa điểm ghi nhận gần nhất:</span> <?= e($tracked['current_location'] ?: 'Chưa có cập nhật') ?><?php if ($tracked['location_updated_at']): ?> · <?= e($tracked['location_updated_at']) ?><?php endif; ?></div></div>
                <?php if (in_array($tracked['stage'], ['draft', 'accepted'], true)): ?><form method="post" class="mt-4 border-top pt-4"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="order_id" value="<?= (int) $tracked['order_id'] ?>"><label class="form-label" for="cancelReason">Nếu cần hủy đơn, hãy cho biết lý do</label><div class="d-flex flex-wrap gap-2"><input class="form-control portal-search" id="cancelReason" name="reason" maxlength="400" required><button class="btn btn-outline-danger">Yêu cầu hủy</button></div></form><?php endif; ?>
            </div></section>
            <section class="card shadow-sm"><div class="card-body p-4"><h2 class="h5 mb-4">Lịch sử hành trình</h2>
                <?php if (!$events): ?><p class="text-secondary mb-0">Chưa có mốc hành trình.</p><?php else: ?><ol class="portal-timeline mb-0"><?php foreach ($events as $event): ?><li><strong><?= e($stageNames[$event['stage']] ?? $event['stage']) ?></strong><div class="small text-secondary"><?= e($event['created_at']) ?></div><?php if ($event['location'] !== ''): ?><div><?= e($event['location']) ?></div><?php endif; ?></li><?php endforeach; ?></ol><?php endif; ?>
            </div></section>
        <?php elseif (isset($_GET['id']) || trim((string) ($_GET['q'] ?? '')) !== ''): ?>
            <div class="alert alert-warning">Không tìm thấy đơn hàng trong tài khoản này.</div>
        <?php else: ?>
            <p class="text-secondary">Nhập mã đơn hoặc mở chi tiết từ <a href="?trang=don-hang">danh sách đơn hàng của tôi</a>.</p>
        <?php endif; ?>
        <p class="small text-secondary mt-3">Địa điểm do người vận hành ghi nhận, không phải GPS trực tiếp.</p>
    <?php endif; ?>
</main>
</body>
</html>
