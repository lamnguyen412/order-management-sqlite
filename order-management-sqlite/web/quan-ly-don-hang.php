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

function requireAdmin(): void
{
    adminSession();
    header('Cache-Control: private, no-store');
    $expired =
        isset($_SESSION['admin_seen_at']) && time() - (int) $_SESSION['admin_seen_at'] > 8 * 3600;
    if ($expired) {
        unset($_SESSION['admin_id'], $_SESSION['admin_seen_at'], $_SESSION['csrf']);
    }
    if (adminLoggedIn()) {
        $_SESSION['admin_seen_at'] = time();
        return;
    }
    if (isset($_GET['api']) || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(
            ['error' => 'Phiên đăng nhập đã hết hạn. Hãy đăng nhập lại.'],
            JSON_UNESCAPED_UNICODE,
        );
    } else {
        header('Location: dang-nhap.php', true, 303);
    }
    exit();
}

requireAdmin();

require dirname(__DIR__) . '/ket-noi-sqlite.php';

date_default_timezone_set('Asia/Bangkok');

$stages = [
    'draft' => ['Đơn nháp', '#b4bac1'],
    'accepted' => ['Đã tiếp nhận', '#2585a4'],
    'picking' => ['Đang lấy hàng', '#11b6a4'],
    'picked' => ['Đã lấy hàng', '#086568'],
    'shipping' => ['Đang vận chuyển', '#508488'],
    'delivering' => ['Đang giao hàng', '#df644a'],
    'retry' => ['Chờ phát lại', '#b43550'],
    'pending' => ['Chờ xử lý', '#c9b49e'],
    'completed' => ['Giao thành công', '#22915d'],
    'return_approved' => ['Đã duyệt hoàn', '#d2a014'],
    'returning' => ['Đang chuyển hoàn', '#bcbcbc'],
    'forwarding' => ['Phát tiếp', '#969696'],
    'returned' => ['Đã trả', '#46a2a5'],
    'cancelled' => ['Đã hủy giao', '#ed527b'],
    'pickup_cancelled' => ['Hủy lấy', '#ba6f86'],
];
$flows = [
    'draft' => ['accepted', 'pickup_cancelled'],
    'accepted' => ['picking', 'pickup_cancelled'],
    'picking' => ['picked', 'pickup_cancelled'],
    'picked' => ['shipping', 'pending', 'return_approved'],
    'shipping' => ['delivering', 'pending', 'return_approved'],
    'delivering' => ['completed', 'retry', 'pending', 'return_approved', 'cancelled'],
    'retry' => ['delivering', 'return_approved', 'cancelled'],
    'pending' => ['shipping', 'delivering', 'return_approved', 'cancelled'],
    'return_approved' => ['returning', 'forwarding'],
    'returning' => ['returned', 'forwarding'],
    'forwarding' => ['shipping', 'delivering'],
    'completed' => [],
    'returned' => [],
    'cancelled' => [],
    'pickup_cancelled' => [],
];
function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
function amount(mixed $v): string
{
    return number_format((float) $v, 0, ',', '.') . ' đ';
}
function code(mixed $v): string
{
    return 'DH' . str_pad((string) $v, 6, '0', STR_PAD_LEFT);
}
function textField(array $data, string $key, int $max, bool $required = false): string
{
    $value = trim((string) ($data[$key] ?? ''));
    $length = iconv_strlen($value, 'UTF-8');

    if ($length === false || $length > $max || ($required && $value === '')) {
        throw new InvalidArgumentException(
            'Kiểm tra trường ' . $key . ' (tối đa ' . $max . ' ký tự).',
        );
    }

    return $value;
}

function moneyField(array $data, string $key): string
{
    $value = trim((string) ($data[$key] ?? '0'));

    if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/D', $value)) {
        throw new InvalidArgumentException('Số tiền ' . $key . ' không hợp lệ.');
    }

    return $value;
}

function createShipment(PDO $pdo, array $data): int
{
    $name = textField($data, 'name', 100, true);
    $phone = textField($data, 'phone', 20);
    $address = textField($data, 'address', 255);
    $sender = textField($data, 'sender', 100);
    $goods = textField($data, 'goods', 255, true);
    $warehouse = textField($data, 'warehouse', 100);
    $note = textField($data, 'note', 2000);

    $total = moneyField($data, 'amount');
    $cod = moneyField($data, 'cod');
    $fee = moneyField($data, 'fee');
    $service = (string) ($data['service'] ?? 'standard');
    $payer = (string) ($data['payer'] ?? 'sender');

    if (
        !in_array($service, ['standard', 'storage'], true) ||
        !in_array($payer, ['sender', 'receiver'], true)
    ) {
        throw new InvalidArgumentException('Dịch vụ hoặc người trả cước không hợp lệ.');
    }

    $stage = ($data['draft'] ?? '') === '1' ? 'draft' : 'accepted';

    $pdo->prepare('INSERT INTO customers(full_name,phone,address) VALUES(?,?,?)')->execute([
        $name,
        $phone ?: null,
        $address ?: null,
    ]);
    $customer = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO orders(customer_id,total_amount,status,shipping_address,note) VALUES(?,?,'pending',?,?)",
    )->execute([$customer, $total, $address, $note]);
    $id = (int) $pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO operation_meta(order_id,stage,sender,goods,warehouse,payer,service,cod,fee) VALUES(?,?,?,?,?,?,?,?,?)',
    )->execute([$id, $stage, $sender, $goods, $warehouse, $payer, $service, $cod, $fee]);

    $pdo->prepare('INSERT INTO operation_events(order_id,stage) VALUES(?,?)')->execute([
        $id,
        $stage,
    ]);

    return $id;
}
$stageSql =
    "COALESCE(m.stage,CASE o.status WHEN 'confirmed' THEN 'picked' WHEN 'shipping' THEN 'shipping' WHEN 'completed' THEN 'completed' WHEN 'cancelled' THEN 'cancelled' ELSE 'accepted' END)";
$selectSql = <<<SQL
SELECT
    o.order_id,
    o.customer_id,
    o.order_date,
    o.total_amount,
    o.shipping_address,
    o.note,
    c.full_name,
    c.phone,
    $stageSql AS stage,
    COALESCE(m.sender, '') sender,
    COALESCE(m.goods, '') goods,
    COALESCE(m.warehouse, '') warehouse,
    COALESCE(m.payer, 'sender') payer,
    COALESCE(m.service, 'standard') service,
    COALESCE(m.cod, 0) cod,
    COALESCE(m.fee, 0) fee,
    m.printed_at,
    COALESCE(m.current_location, '') current_location,
    m.location_updated_at,
    COALESCE(m.is_demo, 0) is_demo,
    (SELECT MAX(ev.id) FROM operation_events ev WHERE ev.order_id = o.order_id) last_event_id,
    (SELECT MAX(ev.created_at) FROM operation_events ev WHERE ev.order_id = o.order_id) last_event_at
SQL;
$joinSql =
    ' FROM orders o JOIN customers c ON c.customer_id=o.customer_id LEFT JOIN operation_meta m ON m.order_id=o.order_id';
function updateShipment(PDO $pdo, array $data, int $adminId): int
{
    global $selectSql, $joinSql;
    $id = (int) ($data['id'] ?? 0);
    if ($id < 1 || $adminId < 1) {
        throw new InvalidArgumentException('Đơn hàng không hợp lệ.');
    }
    $stmt = $pdo->prepare($selectSql . $joinSql . ' WHERE o.order_id=?');
    $stmt->execute([$id]);
    $old = $stmt->fetch();
    if (!$old) {
        throw new InvalidArgumentException('Không tìm thấy đơn hàng.');
    }
    if (!hash_equals((string) $old['stage'], (string) ($data['expected_stage'] ?? ''))) {
        throw new InvalidArgumentException('Trạng thái đơn đã thay đổi. Hãy mở lại chi tiết.');
    }
    if (in_array($old['stage'], ['completed', 'returned', 'cancelled', 'pickup_cancelled'], true)) {
        throw new InvalidArgumentException('Đơn đã kết thúc, không thể sửa thông tin.');
    }

    $new = [
        'full_name' => textField($data, 'name', 100, true),
        'phone' => textField($data, 'phone', 20),
        'shipping_address' => textField($data, 'address', 255),
        'sender' => textField($data, 'sender', 100),
        'goods' => textField($data, 'goods', 255, true),
        'warehouse' => textField($data, 'warehouse', 100),
        'total_amount' => moneyField($data, 'amount'),
        'cod' => moneyField($data, 'cod'),
        'fee' => moneyField($data, 'fee'),
        'note' => textField($data, 'note', 2000),
        'payer' => (string) ($data['payer'] ?? ''),
        'service' => (string) ($data['service'] ?? ''),
    ];
    if (
        !in_array($new['payer'], ['sender', 'receiver'], true) ||
        !in_array($new['service'], ['standard', 'storage'], true)
    ) {
        throw new InvalidArgumentException('Dịch vụ hoặc người trả cước không hợp lệ.');
    }
    $changes = [];
    foreach ($new as $field => $value) {
        $previous = (string) ($old[$field] ?? '');
        if (in_array($field, ['total_amount', 'cod', 'fee'], true)) {
            $previous = number_format((float) $previous, 2, '.', '');
            $value = number_format((float) $value, 2, '.', '');
            $new[$field] = $value;
        }
        if ($previous !== $value) {
            $changes[$field] = ['before' => $previous, 'after' => $value];
        }
    }
    if (!$changes) {
        throw new InvalidArgumentException('Thông tin đơn hàng chưa thay đổi.');
    }

    if (
        isset($changes['full_name']) ||
        isset($changes['phone']) ||
        isset($changes['shipping_address'])
    ) {
        $count = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE customer_id=?');
        $count->execute([(int) $old['customer_id']]);
        if ((int) $count->fetchColumn() > 1) {
            $pdo->prepare('INSERT INTO customers(full_name,phone,address) VALUES(?,?,?)')->execute([
                $new['full_name'],
                $new['phone'] ?: null,
                $new['shipping_address'] ?: null,
            ]);
            $customerId = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE orders SET customer_id=? WHERE order_id=?')->execute([
                $customerId,
                $id,
            ]);
        } else {
            $pdo->prepare(
                'UPDATE customers SET full_name=?,phone=?,address=? WHERE customer_id=?',
            )->execute([
                $new['full_name'],
                $new['phone'] ?: null,
                $new['shipping_address'] ?: null,
                (int) $old['customer_id'],
            ]);
        }
    }
    $pdo->prepare(
        'UPDATE orders SET shipping_address=?,total_amount=?,note=? WHERE order_id=?',
    )->execute([$new['shipping_address'], $new['total_amount'], $new['note'], $id]);
    $pdo->prepare(
        'INSERT INTO operation_meta(order_id,stage,sender,goods,warehouse,payer,service,cod,fee) ' .
            'VALUES(?,?,?,?,?,?,?,?,?) ON CONFLICT(order_id) DO UPDATE SET ' .
            'sender=excluded.sender,goods=excluded.goods,warehouse=excluded.warehouse,' .
            'payer=excluded.payer,service=excluded.service,cod=excluded.cod,fee=excluded.fee',
    )->execute([
        $id,
        $old['stage'],
        $new['sender'],
        $new['goods'],
        $new['warehouse'],
        $new['payer'],
        $new['service'],
        $new['cod'],
        $new['fee'],
    ]);
    $pdo->prepare('INSERT INTO order_edits(order_id,admin_id,changes_json) VALUES(?,?,?)')->execute(
        [$id, $adminId, json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
    );
    return $id;
}

function attentionReasons(array $order, ?int $now = null): array
{
    $stage = (string) $order['stage'];
    $finishedStages = ['draft', 'completed', 'returned', 'cancelled', 'pickup_cancelled'];

    if (in_array($stage, $finishedStages, true)) {
        return [];
    }

    $reasons = [];

    if ($stage === 'pending') {
        $reasons[] = 'Đơn đang chờ xử lý';
    }
    if ($stage === 'retry') {
        $reasons[] = 'Cần sắp xếp giao lại';
    }
    if (trim((string) ($order['phone'] ?? '')) === '') {
        $reasons[] = 'Thiếu số điện thoại người nhận';
    }
    if (trim((string) ($order['shipping_address'] ?? '')) === '') {
        $reasons[] = 'Thiếu địa chỉ nhận';
    }

    $hours = [
        'accepted' => 24,
        'picking' => 24,
        'shipping' => 72,
        'delivering' => 24,
        'retry' => 24,
        'pending' => 24,
    ];

    if (isset($hours[$stage])) {
        $since = strtotime((string) ($order['last_event_at'] ?: $order['order_date']));

        if ($since !== false && ($now ?? time()) - $since >= $hours[$stage] * 3600) {
            $reasons[] = 'Chưa chuyển trạng thái sau ' . $hours[$stage] . ' giờ';
        }
    }

    return $reasons;
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$error = null;
$editedOrderId = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            http_response_code(403);
            throw new InvalidArgumentException('Phiên hết hạn. Vui lòng tải lại.');
        }

        $action = (string) ($_POST['action'] ?? '');
        $pdo->beginTransaction();

        if ($action === 'create') {
            createShipment($pdo, $_POST);
        } elseif ($action === 'edit') {
            $editedOrderId = updateShipment($pdo, $_POST, (int) $_SESSION['admin_id']);
        } elseif ($action === 'status') {
            $id = (int) ($_POST['id'] ?? 0);
            $target = (string) ($_POST['stage'] ?? '');
            $location = textField($_POST, 'location', 255);
            $eventNote = textField($_POST, 'event_note', 500);

            $stmt = $pdo->prepare(
                "SELECT $stageSql AS stage" . $joinSql . ' WHERE o.order_id=?',
            );
            $stmt->execute([$id]);
            $current = $stmt->fetchColumn();

            if (!$current || !in_array($target, $flows[$current] ?? [], true)) {
                throw new InvalidArgumentException(
                    'Trạng thái đã thay đổi hoặc bước chuyển không hợp lệ. Hãy mở lại chi tiết.',
                );
            }

            $pdo->prepare(
                'INSERT INTO operation_meta(order_id,stage) VALUES(?,?) ON CONFLICT(order_id) DO UPDATE SET stage=excluded.stage',
            )->execute([$id, $target]);

            $legacy = match ($target) {
                'completed' => 'completed',
                'cancelled', 'pickup_cancelled', 'returned' => 'cancelled',
                'picked' => 'confirmed',
                'draft', 'accepted', 'picking' => 'pending',
                default => 'shipping',
            };
            $pdo->prepare('UPDATE orders SET status=? WHERE order_id=?')->execute([$legacy, $id]);

            if ($location !== '') {
                $pdo->prepare(
                    "UPDATE operation_meta SET current_location=?,location_updated_at=datetime('now','localtime') WHERE order_id=?",
                )->execute([$location, $id]);
            }

            $pdo->prepare(
                'INSERT INTO operation_events(order_id,stage,location,note) VALUES(?,?,?,?)',
            )->execute([$id, $target, $location, $eventNote]);
        } else {
            throw new InvalidArgumentException('Thao tác không hợp lệ.');
        }

        $pdo->commit();
        $_SESSION['notice'] = 'Đã lưu thành công.';
        header(
            'Location: ' .
                ($editedOrderId
                    ? 'quan-ly-don-hang.php?q=' . rawurlencode(code($editedOrderId)) . '#orders'
                    : 'quan-ly-don-hang.php'),
        );
        exit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log($ex->getMessage());
        $error =
            $ex instanceof InvalidArgumentException
                ? $ex->getMessage()
                : 'Không thể lưu. Vui lòng kiểm tra dữ liệu và thử lại.';
    }
}
if (($_GET['api'] ?? '') === 'history') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $stmt = $pdo->prepare(
        'SELECT stage,created_at,location,note,event_type FROM operation_events WHERE order_id=? ORDER BY created_at,id',
    );
    $stmt->execute([(int) ($_GET['id'] ?? 0)]);
    echo json_encode($stmt->fetchAll());
    exit();
}
if (($_GET['api'] ?? '') === 'edits') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $stmt = $pdo->prepare(
        'SELECT e.created_at,e.changes_json,u.username FROM order_edits e LEFT JOIN admin_users u ON u.id=e.admin_id WHERE e.order_id=? ORDER BY e.id DESC LIMIT 20',
    );
    $stmt->execute([(int) ($_GET['id'] ?? 0)]);
    echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
    exit();
}
// Lấy đơn từ MySQL; mỗi dòng có trạng thái `stage` để thống kê và lọc.
$all = $pdo->query($selectSql . $joinSql . ' ORDER BY o.order_id DESC')->fetchAll();
$attentionCount = count(array_filter($all, fn($order) => attentionReasons($order) !== []));
$revision = hash('sha256', json_encode($all));
if (($_GET['api'] ?? '') === 'revision') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['revision' => $revision]);
    exit();
}
// Đọc bộ lọc trên URL: `stage` là trạng thái được chọn khi bấm biểu đồ.
$f = [];
foreach (
    ['q', 'from', 'to', 'warehouse', 'payer', 'service', 'stage', 'group']
    as $key
) {
    $f[$key] = trim((string) ($_GET[$key] ?? ''));
}
if (!in_array($f['service'], ['', 'standard', 'storage'], true)) {
    $f['service'] = '';
}
$groups = [
    'all' => array_keys($stages),
    'draft' => ['draft'],
    'waiting' => ['accepted', 'picking'],
    'picked' => [
        'picked',
        'shipping',
        'delivering',
        'retry',
        'pending',
        'completed',
        'return_approved',
        'returning',
        'forwarding',
        'returned',
        'cancelled',
    ],
    'cancelled' => ['pickup_cancelled'],
];

$filtered = array_values(
    array_filter($all, function ($order) use ($f) {
        $searchText =
            code($order['order_id']) .
            ' ' .
            $order['order_id'] .
            ' ' .
            $order['full_name'] .
            ' ' .
            $order['phone'];
        if ($f['q'] !== '' && stripos($searchText, $f['q']) === false) {
            return false;
        }
        if ($f['from'] !== '' && substr($order['order_date'], 0, 10) < $f['from']) {
            return false;
        }
        if ($f['to'] !== '' && substr($order['order_date'], 0, 10) > $f['to']) {
            return false;
        }

        foreach (['warehouse', 'payer', 'service'] as $key) {
            if ($f[$key] !== '' && $order[$key] !== $f[$key]) {
                return false;
            }
        }
        return true;
    }),
);


$counts = array_fill_keys(array_keys($stages), 0);
foreach ($filtered as $order) {
    $counts[$order['stage']] = ($counts[$order['stage']] ?? 0) + 1;
}
$total = count($filtered);


$rows = array_values(
    array_filter(
        $filtered,
        fn($order) => ($f['stage'] === '' || $order['stage'] === $f['stage']) &&
            ($f['group'] === '' || in_array($order['stage'], $groups[$f['group']] ?? [], true)),
    ),
);
function linkTo(array $changes = []): string
{
    global $f;
    // Giữ bộ lọc đang có, thay `stage` bằng màu vừa chọn và tạo URL truy vấn mới.
    return '?' . http_build_query(array_merge($f, $changes));
}
$count = count($rows);
$pages = max(1, (int) ceil($count / 20));
$page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$rows = array_slice($rows, ($page - 1) * 20, 20);
$warehouses = array_unique(array_filter(array_column($all, 'warehouse')));
sort($warehouses);
$notice = $_SESSION['notice'] ?? null;
unset($_SESSION['notice']);
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Quản lý vận hành · Đơn Hàng 360</title>
    <link href="assets/vendor/bootstrap/bootstrap.min.css?v=<?= filemtime(
        __DIR__ . '/assets/vendor/bootstrap/bootstrap.min.css',
    ) ?>" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/giao-dien-chung.css">
    <link rel="stylesheet" href="assets/css/quan-ly-don-hang.css?v=<?= filemtime(
        __DIR__ . '/assets/css/quan-ly-don-hang.css',
    ) ?>">
    <link rel="stylesheet" href="assets/css/tuy-chinh-bootstrap.css?v=<?= filemtime(
        __DIR__ . '/assets/css/tuy-chinh-bootstrap.css',
    ) ?>">
    <link rel="stylesheet" href="assets/css/kieu-chu.css?v=<?= filemtime(
        __DIR__ . '/assets/css/kieu-chu.css',
    ) ?>">
</head>
<body data-revision="<?= e($revision) ?>"><div class="app-shell"><aside class="sidebar">
    <a class="brand" href="index.php" aria-label="Đơn Hàng 360 · Trang chủ"><span class="brand-mark">Đ</span><span>ĐƠN HÀNG<small><span class="brand-accent">360</span> · Quản lý đơn</small></span></a>
    <?php
    $sidebarPage = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    $sidebarHome = $sidebarPage === 'index.php';
    $sidebarOperations = $sidebarPage === 'quan-ly-don-hang.php';
    ?>
<nav class="side-nav nav nav-pills flex-column" aria-label="Điều hướng chính">
    <a
        href="index.php"
        class="nav-link <?= $sidebarHome ? 'active' : '' ?>"
        <?= $sidebarHome ? 'aria-current="page"' : '' ?>
    >▷ &nbsp; Trang chủ</a>

    <?php if ($sidebarOperations): ?>
        <button type="button" class="nav-link nav-create" data-bs-toggle="modal" data-bs-target="#createModal">
            ＋ &nbsp; Tạo đơn
        </button>
    <?php else: ?>
        <a class="nav-link" href="quan-ly-don-hang.php?new=1">＋ &nbsp; Tạo đơn</a>
    <?php endif; ?>

    <a
        href="quan-ly-don-hang.php"
        class="nav-link <?= $sidebarOperations ? 'active' : '' ?>"
        <?= $sidebarOperations ? 'aria-current="page"' : '' ?>
    >▤ &nbsp; Quản lý vận hành</a>
    <a
        href="tra-cuu-don-hang.php"
        class="nav-link <?= $sidebarPage === 'tra-cuu-don-hang.php' ? 'active' : '' ?>"
        <?= $sidebarPage === 'tra-cuu-don-hang.php' ? 'aria-current="page"' : '' ?>
    >⌖ &nbsp; Tra cứu đơn hàng</a>
    <a
        href="bang-trang-thai.php"
        class="nav-link <?= $sidebarPage === 'bang-trang-thai.php' ? 'active' : '' ?>"
        <?= $sidebarPage === 'bang-trang-thai.php' ? 'aria-current="page"' : '' ?>
    >▥ &nbsp; Bảng trạng thái đơn hàng</a>
    <a
        href="thong-ke-doanh-thu.php"
        class="nav-link <?= $sidebarPage === 'thong-ke-doanh-thu.php' ? 'active' : '' ?>"
        <?= $sidebarPage === 'thong-ke-doanh-thu.php' ? 'aria-current="page"' : '' ?>
    >▥ &nbsp; Thống kê doanh thu</a>
</nav>

    <div class="sidebar-bottom"><i></i> Không gian quản trị</div>
</aside>

<main class="main-content"><header class="topbar justify-content-end"><form action="dang-xuat.php" method="post"><input type="hidden" name="csrf" value="<?= e(
    $_SESSION['csrf'],
) ?>"><button class="btn btn-sm btn-outline-secondary">Đăng xuất</button></form></header><div class="content-wrap">
<?php
if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif;
if ($notice): ?><div class="alert alert-success" role="status"><?= e($notice) ?></div><?php endif;
?>
<div class="page-heading">
    <div>
        <h1>Quản lý vận hành</h1>
        <p>Theo dõi toàn bộ quá trình lấy, giao và hoàn hàng.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a class="btn btn-outline-danger fw-semibold attention-shortcut" href="don-can-xu-ly.php">
            Đơn cần xử lý (<?= $attentionCount ?>)
        </a>
        <button class="btn btn-create" data-bs-toggle="modal" data-bs-target="#createModal">
            ＋ Tạo đơn
        </button>
    </div>
</div>
<section class="panel card shadow-sm ops-panel">
<form class="filter-bar" method="get"><input class="form-control" name="q" aria-label="Tìm đơn hàng" placeholder="Mã đơn, người nhận, điện thoại" value="<?= e(
    $f['q'],
) ?>"><label>Từ <input class="form-control" type="date" name="from" value="<?= e(
    $f['from'],
) ?>"></label><label>Đến <input class="form-control" type="date" name="to" value="<?= e(
    $f['to'],
) ?>"></label>
<?php
$options = [
    'warehouse' => ['' => 'Tất cả kho'] + array_combine($warehouses, $warehouses),
    'payer' => ['' => 'Người trả cước', 'sender' => 'Người gửi', 'receiver' => 'Người nhận'],
    'service' => ['' => 'Tất cả dịch vụ', 'standard' => 'Thông thường', 'storage' => 'Lưu kho'],
];
foreach ($options as $field => $values): ?><select class="form-select" name="<?= e(
    $field,
) ?>" aria-label="<?= e($values['']) ?>"><?php foreach (
    $values
    as $value => $label
): ?><option value="<?= e($value) ?>" <?= $f[$field] === $value ? 'selected' : '' ?>><?= e(
    $label,
) ?></option><?php endforeach; ?></select><?php endforeach;
?><button class="btn btn-dark">Tìm kiếm</button><a class="btn btn-light border" href="quan-ly-don-hang.php">Bỏ lọc</a></form>
<div class="summary-strip row row-cols-2 row-cols-md-3 row-cols-xl-5 g-2" aria-label="Thống kê đơn hàng">
    <?php foreach (
        [
            'all' => 'Tổng số đơn',
            'picked' => 'Lấy thành công',
            'waiting' => 'Chờ lấy',
            'cancelled' => 'Hủy lấy',
            'draft' => 'Đơn nháp',
        ]
        as $key => $label
    ):
        $n = array_sum(array_intersect_key($counts, array_flip($groups[$key])));
        ?>
        <div class="col">
            <div class="card h-100 text-center">
                <div class="card-body">
                    <span><?= e($label) ?></span>
                    <strong><?= $n ?> <small>đơn</small></strong>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<details id="chart" class="chart-panel" open>
    <summary>Biểu đồ tương quan</summary>

    <!-- Mỗi thẻ a là một đoạn màu: độ rộng = số đơn trạng thái / tổng số đơn. -->
    <div class="stacked-chart" role="img" aria-label="Tỷ lệ đơn theo trạng thái">
        <?php foreach ($stages as $key => [$label, $color]): ?>
            <?php if ($counts[$key] === 0) {
                continue;
            } ?>
            <?php $percentage = $total > 0 ? ($counts[$key] / $total) * 100 : 0; ?>
            <a
                title="<?= e($label) ?>: <?= $counts[$key] ?>"
                href="<?= e(linkTo(['stage' => $key, 'group' => ''])) ?>"
                style="width: <?= $percentage ?>%; background: <?= e($color) ?>"
            ></a>
        <?php endforeach; ?>
        <?php if ($total === 0): ?>
            <span class="empty-chart">Chưa có dữ liệu</span>
        <?php endif; ?>
    </div>

    <!-- Chú giải dùng cùng $counts; bấm vào một dòng sẽ chọn trạng thái của dòng đó. -->
    <div class="chart-legend">
        <?php foreach ($stages as $key => [$label, $color]): ?>
            <?php $percentage = $total > 0 ? round(($counts[$key] * 100) / $total, 1) : 0; ?>
            <a href="<?= e(linkTo(['stage' => $key, 'group' => ''])) ?>">
                <i style="background: <?= e($color) ?>"></i>
                <span><?= $percentage ?>% <?= e($label) ?></span>
                <b><?= $counts[$key] ?></b>
                <span>›</span>
            </a>
        <?php endforeach; ?>
    </div>
</details>
<div class="table-responsive" id="orders">
        <table class="table table-hover align-middle operation-table">
            <thead>
                <tr>
                    <th>MÃ ĐƠN</th>
                    <th>NGƯỜI GỬI</th>
                    <th>NGƯỜI NHẬN</th>
                    <th>HÀNG HÓA</th>
                    <th>TRẠNG THÁI</th>
                    <th>NGÀY LẬP</th>
                    <th>THU HỘ</th>
                    <th>TỔNG CƯỚC</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$rows): ?>
                    <tr>
                        <td colspan="8" class="empty-state">
                            Không có đơn hàng phù hợp. Tạo đơn mới hoặc thay đổi bộ lọc.
                        </td>
                    </tr>
                <?php endif; ?>

                <?php foreach ($rows as $o): ?>
                    <tr>
                        <td>
                            <a class="tracking" href="tra-cuu-don-hang.php?q=<?= e(
                                code($o['order_id']),
                            ) ?>">
                                <?= e(code($o['order_id'])) ?>
                            </a>
                            <button type="button" class="detail-link" data-bs-toggle="modal" data-bs-target="#detailModal" data-order="<?= e(
                                json_encode($o, JSON_UNESCAPED_UNICODE),
                            ) ?>">
                                Xem chi tiết
                            </button>
                        </td>
                        <td>
                            <?= e($o['sender'] ?: '—') ?>
                            <small><?= e($o['warehouse']) ?></small>
                        </td>
                        <td>
                            <?= e($o['full_name']) ?>
                            <small><?= e($o['phone']) ?></small>
                        </td>
                        <td>
                            <?= e($o['goods'] ?: '—') ?>
                            <small><?= ['standard' => 'Thông thường', 'storage' => 'Lưu kho'][
                                $o['service']
                            ] ?? 'Thông thường' ?></small>
                        </td>
                        <td>
                            <span class="stage-pill" style="background:<?= $stages[
                                $o['stage']
                            ][1] ?>">
                                <?= e($stages[$o['stage']][0]) ?>
                            </span>
                            <small class="latest-location-cell">
                                <?= e($o['current_location'] ?: 'Chưa ghi nhận địa điểm') ?>
                            </small>
                        </td>
                        <td>
                            <?= e(date('d/m/Y', strtotime($o['order_date']))) ?>
                            <small><?= e(date('H:i:s', strtotime($o['order_date']))) ?></small>
                        </td>
                        <td class="tracking"><?= amount($o['cod']) ?></td>
                        <td class="tracking"><?= amount($o['fee']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
</div>
<div class="table-footer">
    <span><?= $count ?> đơn · Trang <?= $page ?>/<?= $pages ?></span>
    <div>
        <?php if ($page > 1): ?>
            <a href="<?= e(linkTo(['page' => $page - 1])) ?>">← Trước</a>
        <?php endif; ?>
        <?php if ($page < $pages): ?>
            <a href="<?= e(linkTo(['page' => $page + 1])) ?>">Sau →</a>
        <?php endif; ?>
    </div>
</div>
</section>
</div>
</main>
</div>
<div class="modal fade" id="createModal" tabindex="-1" aria-label="Tạo đơn">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="create">

                <div class="modal-header">
                    <h2 class="fs-5">Tạo đơn hàng</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                </div>

                <div class="modal-body">
                    <div class="row g-3">
                        <?php foreach (
                            [
                                'name' => 'Người nhận *',
                                'phone' => 'Điện thoại',
                                'address' => 'Địa chỉ nhận',
                                'sender' => 'Người gửi',
                                'goods' => 'Hàng hóa *',
                                'warehouse' => 'Kho hàng',
                                'amount' => 'Giá trị hàng',
                                'cod' => 'Tiền thu hộ (COD)',
                                'fee' => 'Tổng cước',
                            ]
                            as $key => $label
                        ): ?>
                            <?php
                            $numeric = in_array($key, ['amount', 'cod', 'fee']);
                            $maxLength = in_array($key, ['goods', 'address'])
                                ? 255
                                : ($key === 'phone'
                                    ? 20
                                    : 100);
                            ?>
                            <div class="col-md-6">
                                <label class="form-label w-100">
                                    <?= e($label) ?>
                                    <input
                                        class="form-control"
                                        name="<?= $key ?>"
                                        type="<?= $numeric ? 'number' : 'text' ?>"
                                        <?php if ($numeric): ?>
                                            min="0" max="9999999999.99" step="0.01" value="0"
                                        <?php else: ?>
                                            maxlength="<?= $maxLength ?>"
                                        <?php endif; ?>
                                        <?= in_array($key, ['name', 'goods']) ? 'required' : '' ?>
                                    >
                                </label>
                            </div>
                        <?php endforeach; ?>

                        <div class="col-md-6">
                            <label class="form-label w-100">
                                Dịch vụ
                                <select class="form-select" name="service">
                                    <option value="standard">Thông thường</option>
                                    <option value="storage">Lưu kho</option>
                                </select>
                            </label>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label w-100">
                                Người trả cước
                                <select class="form-select" name="payer">
                                    <option value="sender">Người gửi</option>
                                    <option value="receiver">Người nhận</option>
                                </select>
                            </label>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label w-100">
                                Ghi chú
                                <textarea class="form-control" name="note" maxlength="2000"></textarea>
                            </label>
                        </div>
                    </div>

                    <label>
                        <input type="checkbox" name="draft" value="1"> Lưu đơn nháp
                    </label>
                </div>

                <div class="modal-footer">
                    <button class="btn btn-create">Lưu đơn hàng</button>
                </div>
            </form>
        </div>
    </div>
</div>
<div class="modal fade" id="detailModal" tabindex="-1" aria-label="Chi tiết đơn">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="fs-5" id="detailTitle">Chi tiết đơn</h2>
                <button class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>

            <div class="modal-body">
                <a id="trackingLink" class="btn btn-outline-danger mb-3" href="tra-cuu-don-hang.php">
                    Xem vị trí và hành trình →
                </a>
                <div id="detailBody" class="detail-grid"></div>
                <h3 class="fs-6 mt-4">Lịch sử trạng thái</h3>
                <ol id="history"></ol>
            </div>

            <form method="post">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="status">
                <input type="hidden" name="id" id="statusOrderId">

                <div class="px-3 pb-2">
                    <label class="form-label w-100">
                        Địa điểm ghi nhận khi chuyển trạng thái
                        <input class="form-control" name="location" maxlength="255" placeholder="Không nhập nếu chưa có vị trí mới">
                    </label>
                    <label class="form-label w-100">
                        Ghi chú hành trình
                        <input class="form-control" name="event_note" maxlength="500">
                    </label>
                </div>

                <div class="modal-footer">
                    <select class="form-select" name="stage" id="nextStatus" aria-label="Trạng thái mới"></select>
                    <button class="btn btn-create" id="statusSubmit">Cập nhật trạng thái</button>
                </div>
            </form>
        </div>
    </div>
</div>
<div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editTitle">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form method="post" action="quan-ly-don-hang.php" id="editOrderForm">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id">
                <input type="hidden" name="expected_stage">

                <div class="modal-header">
                    <h2 class="fs-5 mb-0" id="editTitle">Sửa thông tin đơn</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                </div>

                <div class="modal-body">
                    <div class="alert alert-light border small">
                        Chỉ sửa thông tin của đơn đang xử lý. Mọi thay đổi sẽ được ghi vào lịch sử.
                    </div>

                    <div class="row g-3">
                        <?php foreach (
                            [
                                'name' => ['Người nhận', 100],
                                'phone' => ['Điện thoại', 20],
                                'address' => ['Địa chỉ nhận', 255],
                                'sender' => ['Người gửi', 100],
                                'goods' => ['Hàng hóa', 255],
                                'warehouse' => ['Kho hàng', 100],
                                'amount' => ['Giá trị hàng', 0],
                                'cod' => ['Tiền thu hộ (COD)', 0],
                                'fee' => ['Tổng cước', 0],
                            ]
                            as $key => $spec
                        ): ?>
                            <div class="col-md-6">
                                <label class="form-label w-100">
                                    <?= e($spec[0]) ?>
                                    <input
                                        class="form-control"
                                        name="<?= e($key) ?>"
                                        type="<?= $spec[1] ? 'text' : 'number' ?>"
                                        <?php if ($spec[1]): ?>
                                            maxlength="<?= $spec[1] ?>"
                                        <?php else: ?>
                                            min="0" max="9999999999.99" step="0.01"
                                        <?php endif; ?>
                                        <?= in_array($key, ['name', 'goods'], true)
                                            ? 'required'
                                            : '' ?>
                                    >
                                </label>
                            </div>
                        <?php endforeach; ?>

                        <div class="col-md-6">
                            <label class="form-label w-100">
                                Dịch vụ
                                <select class="form-select" name="service">
                                    <option value="standard">Thông thường</option>
                                    <option value="storage">Lưu kho</option>
                                </select>
                            </label>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label w-100">
                                Người trả cước
                                <select class="form-select" name="payer">
                                    <option value="sender">Người gửi</option>
                                    <option value="receiver">Người nhận</option>
                                </select>
                            </label>
                        </div>
                        <div class="col-12">
                            <label class="form-label w-100">
                                Ghi chú
                                <textarea class="form-control" name="note" maxlength="2000" rows="2"></textarea>
                            </label>
                        </div>
                    </div>

                    <h3 class="fs-6 mt-4">Lịch sử chỉnh sửa</h3>
                    <div id="editHistory" class="small text-secondary">Đang tải…</div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Đóng</button>
                    <button class="btn btn-create">Lưu thay đổi</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
    window.opsStages = <?= json_encode($stages, JSON_UNESCAPED_UNICODE) ?>;
    window.opsFlows = <?= json_encode($flows) ?>;
</script>
<script src="assets/vendor/bootstrap/bootstrap.bundle.min.js?v=<?= filemtime(
    __DIR__ . '/assets/vendor/bootstrap/bootstrap.bundle.min.js',
) ?>"></script>
<script src="assets/js/operations.js?v=<?= filemtime(
    __DIR__ . '/assets/js/operations.js',
) ?>"></script>
</body>
</html>

