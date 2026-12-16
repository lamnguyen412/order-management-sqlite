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
function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
function code(mixed $v): string
{
    return 'DH' . str_pad((string) $v, 6, '0', STR_PAD_LEFT);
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
function attentionReasons(array $order, ?int $now = null): array
{
    $stage = (string) $order['stage'];
    if (
        in_array($stage, ['draft', 'completed', 'returned', 'cancelled', 'pickup_cancelled'], true)
    ) {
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

$orders = $pdo
    ->query($selectSql . $joinSql . ' ORDER BY o.order_date DESC,o.order_id DESC')
    ->fetchAll();
$totalOrders = count($orders);
$activeOrders = 0;
$completedOrders = 0;
$attentionOrders = 0;
foreach ($orders as $order) {
    if (
        !in_array(
            $order['stage'],
            ['draft', 'completed', 'returned', 'cancelled', 'pickup_cancelled'],
            true,
        )
    ) {
        $activeOrders++;
    }
    if ($order['stage'] === 'completed') {
        $completedOrders++;
    }
    if (attentionReasons($order)) {
        $attentionOrders++;
    }
}
$recentOrders = array_slice($orders, 0, 5);
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Trang chủ · Đơn Hàng 360</title>
    <link href="assets/vendor/bootstrap/bootstrap.min.css?v=<?= filemtime(
        __DIR__ . '/assets/vendor/bootstrap/bootstrap.min.css',
    ) ?>" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/giao-dien-chung.css">
    <link rel="stylesheet" href="assets/css/tuy-chinh-bootstrap.css?v=<?= filemtime(
        __DIR__ . '/assets/css/tuy-chinh-bootstrap.css',
    ) ?>">
    <link rel="stylesheet" href="assets/css/trang-chu.css?v=<?= filemtime(
        __DIR__ . '/assets/css/trang-chu.css',
    ) ?>">
    <link rel="stylesheet" href="assets/css/kieu-chu.css?v=<?= filemtime(
        __DIR__ . '/assets/css/kieu-chu.css',
    ) ?>">
</head>
<body>
<div class="app-shell">
    <aside class="sidebar">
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

    <main class="main-content">
        <header class="topbar"><span>Trang chủ / Tổng quan</span><form action="dang-xuat.php" method="post"><input type="hidden" name="csrf" value="<?= e(
            $_SESSION['csrf'],
        ) ?>"><button class="btn btn-sm btn-outline-secondary">Đăng xuất</button></form></header>
        <div class="content-wrap home-wrap">
            <section class="home-hero" aria-labelledby="welcomeTitle">
                <div class="home-hero-content">
                    <span class="home-eyebrow">ĐƠN HÀNG 360 · TRUNG TÂM QUẢN LÝ</span>
                    <h1 id="welcomeTitle">Chào mừng trở lại, Admin</h1>
                    <p>Chúc bạn một ngày làm việc hiệu quả. Từ đây bạn có thể tạo đơn, theo dõi vận hành và xem báo cáo.</p>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-light fw-semibold" href="quan-ly-don-hang.php?new=1">＋ Tạo đơn mới</a>
                        <a class="btn btn-outline-light fw-semibold" href="quan-ly-don-hang.php">Xem đơn hàng →</a>
                    </div>
                </div>
                <div class="home-hero-mark" aria-hidden="true">O</div>
            </section>

            <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
                <div><h2 class="h4 fw-bold mb-0">Tổng quan đơn hàng</h2></div>
            </div>
            <div class="row row-cols-2 row-cols-xl-4 g-3 mb-4">
                <div class="col"><div class="card border-0 shadow-sm h-100 home-stat"><div class="card-body"><span class="stat-icon stat-all">▤</span><p>Tổng số đơn</p><strong><?= number_format(
                    $totalOrders,
                    0,
                    ',',
                    '.',
                ) ?></strong></div></div></div>
                <div class="col"><div class="card border-0 shadow-sm h-100 home-stat"><div class="card-body"><span class="stat-icon stat-active">↗</span><p>Đang xử lý</p><strong><?= number_format(
                    $activeOrders,
                    0,
                    ',',
                    '.',
                ) ?></strong></div></div></div>
                <div class="col"><div class="card border-0 shadow-sm h-100 home-stat"><div class="card-body"><span class="stat-icon stat-done">✓</span><p>Giao thành công</p><strong><?= number_format(
                    $completedOrders,
                    0,
                    ',',
                    '.',
                ) ?></strong></div></div></div>
                <div class="col">
                    <a class="card border-0 shadow-sm h-100 home-stat text-decoration-none" href="don-can-xu-ly.php">
                        <div class="card-body">
                            <span class="stat-icon stat-attention">!</span>
                            <p>Cần chú ý</p>
                            <strong><?= number_format($attentionOrders, 0, ',', '.') ?></strong>
                            <span class="d-block text-secondary small mt-2">Xem lý do →</span>
                        </div>
                    </a>
                </div>
            </div>

            <section class="mb-4" aria-labelledby="quickTitle">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 id="quickTitle" class="h5 fw-bold mb-0">Đi tới chức năng</h2>
                    <span class="text-secondary small">Chọn việc bạn muốn làm tiếp</span>
                </div>
                <div class="row row-cols-1 row-cols-sm-2 row-cols-xl-4 g-3">
                    <div class="col">
                        <a class="card border-0 shadow-sm h-100 quick-card" href="quan-ly-don-hang.php">
                            <div class="card-body"><span class="quick-icon">▤</span><h3>Quản lý vận hành</h3><p>Xem, lọc và cập nhật đơn hàng.</p><span class="quick-arrow">Xem danh sách →</span></div>
                        </a>
                    </div>
                    <div class="col">
                        <a class="card border-0 shadow-sm h-100 quick-card" href="bang-trang-thai.php">
                            <div class="card-body"><span class="quick-icon">▥</span><h3>Bảng trạng thái</h3><p>Kéo thả đơn qua các bước xử lý.</p><span class="quick-arrow">Mở bảng →</span></div>
                        </a>
                    </div>
                    <div class="col">
                        <a class="card border-0 shadow-sm h-100 quick-card" href="tra-cuu-don-hang.php">
                            <div class="card-body"><span class="quick-icon">⌖</span><h3>Tra cứu hành trình</h3><p>Xem vị trí ghi nhận và lịch sử đơn.</p><span class="quick-arrow">Tra cứu →</span></div>
                        </a>
                    </div>
                    <div class="col">
                        <a class="card border-0 shadow-sm h-100 quick-card" href="thong-ke-doanh-thu.php">
                            <div class="card-body"><span class="quick-icon">▥</span><h3>Thống kê doanh thu</h3><p>Theo dõi tổng cước và đơn hoàn thành.</p><span class="quick-arrow">Xem báo cáo →</span></div>
                        </a>
                    </div>
                </div>
            </section>

            <section class="card border-0 shadow-sm recent-card" aria-labelledby="recentTitle">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
                        <div>
                            <h2 id="recentTitle" class="h5 fw-bold mb-1">Đơn hàng gần đây</h2>
                            <p class="text-secondary small mb-0">Năm đơn được tạo gần nhất.</p>
                        </div>
                        <a class="btn btn-sm btn-outline-secondary" href="quan-ly-don-hang.php">Xem tất cả</a>
                    </div>

                    <?php if (!$recentOrders): ?>
                        <p class="text-secondary mb-0">
                            Chưa có đơn hàng. <a href="quan-ly-don-hang.php?new=1">Tạo đơn đầu tiên</a>.
                        </p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Mã đơn</th>
                                        <th>Người nhận</th>
                                        <th>Trạng thái</th>
                                        <th>Ngày tạo</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($recentOrders as $order): ?>
                                        <tr>
                                            <td>
                                                <a class="fw-bold home-code" href="tra-cuu-don-hang.php?q=<?= e(
                                                    code($order['order_id']),
                                                ) ?>">
                                                    <?= e(code($order['order_id'])) ?>
                                                </a>
                                            </td>
                                            <td><?= e($order['full_name']) ?></td>
                                            <td>
                                                <span class="badge rounded-pill home-stage" style="background:<?= e(
                                                    $stages[$order['stage']][1],
                                                ) ?>">
                                                    <?= e($stages[$order['stage']][0]) ?>
                                                </span>
                                            </td>
                                            <td class="text-secondary small">
                                                <?= e(
                                                    date(
                                                        'd/m/Y H:i',
                                                        strtotime($order['order_date']),
                                                    ),
                                                ) ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </main>
</div>
</body>
</html>

