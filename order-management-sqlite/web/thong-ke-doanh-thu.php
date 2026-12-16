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
function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
function amount(mixed $v): string
{
    return number_format((float) $v, 0, ',', '.') . ' đ';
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

function revenueSource(PDO $pdo): array
{
    global $selectSql, $joinSql;
    $orders = $pdo->query($selectSql . $joinSql)->fetchAll();
    $completionDates = $pdo
        ->query(
            "SELECT order_id,MAX(created_at) AS completed_at
        FROM operation_events WHERE stage='completed' GROUP BY order_id",
        )
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    return [$orders, $completionDates];
}

function revenueYears(array $orders, array $completionDates): array
{
    $years = [];
    foreach ($orders as $order) {
        $year = (int) substr((string) $order['order_date'], 0, 4);
        if ($year >= 2000 && $year <= 2100) {
            $years[$year] = true;
        }
        $completed = $completionDates[$order['order_id']] ?? null;
        if ($completed) {
            $years[(int) substr($completed, 0, 4)] = true;
        }
    }
    if (!$years) {
        $years[(int) date('Y')] = true;
    }
    $values = array_keys($years);
    rsort($values, SORT_NUMERIC);
    return $values;
}

function revenueReport(array $orders, array $completionDates, int $year): array
{
    $monthly = array_fill(1, 12, ['revenue' => 0.0, 'cod' => 0.0, 'orders' => 0]);
    $report = [
        'year' => $year,
        'revenue' => 0.0,
        'cod' => 0.0,
        'completed' => 0,
        'created' => 0,
        'cancelled' => 0,
        'monthly' => [],
        'top_goods' => [],
    ];
    $goods = [];
    foreach ($orders as $order) {
        if ((int) substr((string) $order['order_date'], 0, 4) === $year) {
            $report['created']++;
            if (in_array($order['stage'], ['cancelled', 'pickup_cancelled'], true)) {
                $report['cancelled']++;
            }
        }
        if ($order['stage'] !== 'completed') {
            continue;
        }
        $date = $completionDates[$order['order_id']] ?? $order['order_date'];
        if ((int) substr((string) $date, 0, 4) !== $year) {
            continue;
        }
        $month = (int) substr((string) $date, 5, 2);
        if ($month < 1 || $month > 12) {
            continue;
        }
        $fee = (float) $order['fee'];
        $cod = (float) $order['cod'];
        $report['revenue'] += $fee;
        $report['cod'] += $cod;
        $report['completed']++;
        $monthly[$month]['revenue'] += $fee;
        $monthly[$month]['cod'] += $cod;
        $monthly[$month]['orders']++;
        $name = trim((string) $order['goods']) ?: 'Chưa ghi hàng hóa';
        $goods[$name] ??= ['name' => $name, 'orders' => 0, 'revenue' => 0.0];
        $goods[$name]['orders']++;
        $goods[$name]['revenue'] += $fee;
    }
    usort(
        $goods,
        fn(array $a, array $b) => $b['orders'] <=> $a['orders'] ?: $b['revenue'] <=> $a['revenue'],
    );
    $report['monthly'] = $monthly;
    $report['top_goods'] = array_slice($goods, 0, 5);
    $report['average_fee'] = $report['completed'] ? $report['revenue'] / $report['completed'] : 0.0;
    $report['cancel_rate'] = $report['created']
        ? ($report['cancelled'] * 100) / $report['created']
        : 0.0;
    return $report;
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
[$orders, $completionDates] = revenueSource($pdo);
$years = revenueYears($orders, $completionDates);
$requestedYear = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);
$year = $requestedYear && in_array($requestedYear, $years, true) ? $requestedYear : $years[0];
$report = revenueReport($orders, $completionDates, $year);
$chartMax = max(1.0, ...array_column($report['monthly'], 'revenue'));
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Thống kê doanh thu · Đơn Hàng 360</title>
    <link href="assets/vendor/bootstrap/bootstrap.min.css?v=<?= filemtime(
        __DIR__ . '/assets/vendor/bootstrap/bootstrap.min.css',
    ) ?>" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/giao-dien-chung.css">
    <link rel="stylesheet" href="assets/css/tuy-chinh-bootstrap.css?v=<?= filemtime(
        __DIR__ . '/assets/css/tuy-chinh-bootstrap.css',
    ) ?>">
    <link rel="stylesheet" href="assets/css/thong-ke-doanh-thu.css">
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
        <header class="topbar"><span>Báo cáo / Doanh thu</span><form action="dang-xuat.php" method="post"><input type="hidden" name="csrf" value="<?= e(
            $_SESSION['csrf'],
        ) ?>"><button class="btn btn-sm btn-outline-secondary">Đăng xuất</button></form></header>
        <div class="content-wrap revenue-wrap">
            <div class="page-heading">
                <div>
                    <p class="eyebrow">BÁO CÁO VẬN HÀNH</p>
                    <h1>Thống kê doanh thu</h1>
                    <p>Doanh thu là tổng cước của đơn hiện ở trạng thái giao thành công, tính theo ngày ghi nhận hoàn thành.</p>
                </div>
                <form method="get" class="year-filter">
                    <label class="form-label mb-1" for="year">Năm báo cáo</label>
                    <select class="form-select" id="year" name="year" onchange="this.form.submit()">
                        <?php foreach ($years as $option): ?>
                            <option value="<?= $option ?>" <?= $option === $year
    ? 'selected'
    : '' ?>>
                                <?= $option ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <div class="row row-cols-1 row-cols-sm-2 row-cols-xl-4 g-3 mb-4">
                <div class="col">
                    <div class="card h-100 border-0 shadow-sm stat-card">
                        <div class="card-body">
                            <span class="text-secondary small">Doanh thu cước</span>
                            <strong><?= amount($report['revenue']) ?></strong>
                            <small>Không gồm COD</small>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 border-0 shadow-sm stat-card">
                        <div class="card-body">
                            <span class="text-secondary small">Đơn giao thành công</span>
                            <strong><?= number_format($report['completed'], 0, ',', '.') ?></strong>
                            <small>Trong năm <?= $year ?></small>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 border-0 shadow-sm stat-card">
                        <div class="card-body">
                            <span class="text-secondary small">Cước trung bình / đơn</span>
                            <strong><?= amount($report['average_fee']) ?></strong>
                            <small>Chỉ tính đơn giao thành công</small>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 border-0 shadow-sm stat-card">
                        <div class="card-body">
                            <span class="text-secondary small">Tỷ lệ hủy hiện tại</span>
                            <strong><?= number_format(
                                $report['cancel_rate'],
                                1,
                                ',',
                                '.',
                            ) ?>%</strong>
                            <small><?= $report['cancelled'] ?> / <?= $report[
     'created'
 ] ?> đơn tạo trong năm</small>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-xl-8">
                    <section class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div>
                                    <h2 class="h5 fw-bold mb-1">Doanh thu theo tháng</h2>
                                    <p class="text-secondary small mb-0">Tổng cước đã hoàn thành, đơn vị đồng.</p>
                                </div>
                                <span class="badge text-bg-light">Năm <?= $year ?></span>
                            </div>

                            <div class="monthly-chart" role="img" aria-label="Biểu đồ doanh thu cước theo 12 tháng">
                                <?php foreach ($report['monthly'] as $month => $item): ?>
                                    <div class="month-item" title="Tháng <?= $month ?>: <?= amount(
    $item['revenue'],
) ?> · <?= $item['orders'] ?> đơn">
                                        <span class="month-value">
                                            <?= $item['revenue'] > 0
                                                ? number_format(
                                                        $item['revenue'] / 1000,
                                                        0,
                                                        ',',
                                                        '.',
                                                    ) . 'k'
                                                : '' ?>
                                        </span>
                                        <div class="month-track">
                                            <div
                                                class="month-bar"
                                                style="height:<?= $item['revenue'] > 0
                                                    ? max(
                                                        4,
                                                        round(($item['revenue'] / $chartMax) * 100),
                                                    )
                                                    : 0 ?>%"
                                            ></div>
                                        </div>
                                        <span class="month-label">T<?= $month ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </section>
                </div>

                <div class="col-xl-4">
                    <section class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <h2 class="h5 fw-bold mb-1">Tổng thu hộ (COD)</h2>
                            <p class="text-secondary small">Chỉ để đối soát; không cộng vào doanh thu.</p>
                            <strong class="cod-total"><?= amount($report['cod']) ?></strong>
                            <hr>
                            <h3 class="h6 fw-bold mt-4">Mặt hàng nhiều đơn hoàn thành</h3>

                            <?php if (!$report['top_goods']): ?>
                                <p class="text-secondary small">Chưa có đơn hoàn thành trong năm này.</p>
                            <?php else: ?>
                                <ol class="top-goods list-group list-group-numbered list-group-flush">
                                    <?php foreach ($report['top_goods'] as $item): ?>
                                        <li class="list-group-item d-flex justify-content-between align-items-start gap-2">
                                            <span class="goods-name"><?= e($item['name']) ?></span>
                                            <span class="badge text-bg-light rounded-pill"><?= $item[
                                                'orders'
                                            ] ?> đơn</span>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                            <?php endif; ?>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </main>
</div>
</body>
</html>

