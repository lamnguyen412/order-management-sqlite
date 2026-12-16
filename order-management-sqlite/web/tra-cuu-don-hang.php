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
    $s = trim((string) ($data[$key] ?? ''));
    $len = iconv_strlen($s, 'UTF-8');
    if ($len === false || $len > $max || ($required && $s === '')) {
        throw new InvalidArgumentException(
            'Kiểm tra trường ' . $key . ' (tối đa ' . $max . ' ký tự).',
        );
    }
    return $s;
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

function shipmentEvents(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare(
        'SELECT stage, created_at, location, note, event_type FROM operation_events WHERE order_id=? ORDER BY created_at, id',
    );
    $stmt->execute([$id]);
    return $stmt->fetchAll();
}

function updateShipmentLocation(PDO $pdo, array $data): int
{
    global $selectSql, $joinSql;
    $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        throw new InvalidArgumentException('Mã đơn không hợp lệ.');
    }
    $location = textField($data, 'location', 255, true);
    $note = textField($data, 'event_note', 500);
    $expected = textField($data, 'expected_stage', 32, true);
    // Caller owns the transaction so event and latest location commit together.
    $stmt = $pdo->prepare($selectSql . $joinSql . ' WHERE o.order_id=?');
    $stmt->execute([$id]);
    $shipment = $stmt->fetch();
    if (!$shipment) {
        throw new InvalidArgumentException('Không tìm thấy đơn hàng.');
    }
    if ($shipment['stage'] !== $expected) {
        throw new InvalidArgumentException(
            'Trạng thái đơn vừa thay đổi. Hãy tải lại trước khi cập nhật vị trí.',
        );
    }
    if (
        in_array(
            $shipment['stage'],
            ['draft', 'completed', 'returned', 'cancelled', 'pickup_cancelled'],
            true,
        )
    ) {
        throw new InvalidArgumentException(
            'Không cập nhật hành trình cho đơn nháp hoặc đơn đã kết thúc.',
        );
    }
    $pdo->prepare(
        "INSERT INTO operation_meta(order_id,stage,current_location,location_updated_at)
        VALUES(?,?,?,datetime('now','localtime')) ON CONFLICT(order_id) DO UPDATE SET
        current_location=excluded.current_location,location_updated_at=datetime('now','localtime')",
    )->execute([$id, $shipment['stage'], $location]);
    $pdo->prepare(
        "INSERT INTO operation_events(order_id,stage,location,note,event_type)
        VALUES(?,?,?,?,'location')",
    )->execute([$id, $shipment['stage'], $location, $note]);
    return $id;
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$trackingQuery = trim((string) ($_GET['q'] ?? ''));
$trackingError = null;
$shipment = null;
$matches = [];
$events = [];
$notice = $_SESSION['tracking_notice'] ?? null;
unset($_SESSION['tracking_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            http_response_code(403);
            throw new InvalidArgumentException('Phiên làm việc hết hạn. Vui lòng tải lại trang.');
        }
        if (($_POST['action'] ?? '') !== 'location') {
            throw new InvalidArgumentException('Thao tác không hợp lệ.');
        }
        $pdo->beginTransaction();
        $id = updateShipmentLocation($pdo, $_POST);
        $pdo->commit();
        $_SESSION['tracking_notice'] = 'Đã cập nhật vị trí và ghi vào lịch sử hành trình.';
        header('Location: tra-cuu-don-hang.php?q=' . rawurlencode(code($id)));
        exit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($ex->getMessage());
        $trackingError =
            $ex instanceof InvalidArgumentException
                ? $ex->getMessage()
                : 'Không thể cập nhật vị trí. Vui lòng thử lại.';
        $trackingQuery = code(max(0, (int) ($_POST['id'] ?? 0)));
    }
}

if ($trackingQuery !== '') {
    $digits = preg_replace('/[\s.\-]/', '', $trackingQuery);
    if (preg_match('/^DH0*([1-9][0-9]{0,9})$/i', $trackingQuery, $match)) {
        $stmt = $pdo->prepare($selectSql . $joinSql . ' WHERE o.order_id=?');
        $stmt->execute([(int) $match[1]]);
        $shipment = $stmt->fetch() ?: null;
    } elseif (preg_match('/^[0-9]{9,11}$/D', $digits)) {
        $stmt = $pdo->prepare(
            $selectSql .
                $joinSql .
                " WHERE REPLACE(REPLACE(REPLACE(c.phone,' ',''),'-',''),'.','')=? ORDER BY o.order_id DESC",
        );
        $stmt->execute([$digits]);
        $matches = $stmt->fetchAll();
        if (count($matches) === 1) {
            $shipment = $matches[0];
            $matches = [];
        }
    } else {
        $trackingError ??=
            'Nhập mã nội bộ dạng DH000001 hoặc số điện thoại người nhận (9–11 chữ số).';
    }
    if (!$shipment && !$matches && !$trackingError) {
        $trackingError = 'Không tìm thấy đơn hàng theo thông tin đã nhập.';
    }
}
if ($shipment) {
    $shipment['tracking_code'] = code($shipment['order_id']);
    $events = shipmentEvents($pdo, (int) $shipment['order_id']);
}
foreach ($matches as &$match) {
    $match['tracking_code'] = code($match['order_id']);
}
unset($match);
$examples = $pdo
    ->query(
        $selectSql .
            $joinSql .
            " WHERE m.is_demo=1 ORDER BY (m.stage IN ('shipping','delivering','returning')) DESC,o.order_id DESC LIMIT 4",
    )
    ->fetchAll();
foreach ($examples as &$example) {
    $example['tracking_code'] = code($example['order_id']);
}
unset($example);
$revision = hash(
    'sha256',
    json_encode($pdo->query($selectSql . $joinSql . ' ORDER BY o.order_id DESC')->fetchAll()),
);
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Tra cứu hành trình đơn hàng · Đơn Hàng 360</title>
    <link href="assets/vendor/bootstrap/bootstrap.min.css?v=<?= filemtime(
        __DIR__ . '/assets/vendor/bootstrap/bootstrap.min.css',
    ) ?>" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/giao-dien-chung.css">
    <link rel="stylesheet" href="assets/css/quan-ly-don-hang.css">
    <link rel="stylesheet" href="assets/css/tra-cuu-don-hang.css">
    <link rel="stylesheet" href="assets/css/tuy-chinh-bootstrap.css?v=<?= filemtime(
        __DIR__ . '/assets/css/tuy-chinh-bootstrap.css',
    ) ?>">
    <link rel="stylesheet" href="assets/css/kieu-chu.css?v=<?= filemtime(
        __DIR__ . '/assets/css/kieu-chu.css',
    ) ?>">
</head>
<body data-revision="<?= e($revision) ?>">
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
        <header class="topbar"><span>Trung tâm quản lý đơn hàng</span><form action="dang-xuat.php" method="post"><input type="hidden" name="csrf" value="<?= e(
            $_SESSION['csrf'],
        ) ?>"><button class="btn btn-sm btn-outline-secondary">Đăng xuất</button></form></header>
        <div class="content-wrap tracking-wrap">
            <div class="page-heading">
                <div>
                    <p class="eyebrow">HÀNH TRÌNH VẬN CHUYỂN</p>
                    <h1>Đơn hàng đang ở đâu?</h1>
                    <p>Tra cứu vị trí được ghi nhận gần nhất và lịch sử xử lý đơn hàng.</p>
                </div>
                <a href="quan-ly-don-hang.php" class="btn btn-light border">← Quản lý đơn hàng</a>
            </div>
            <?php if ($trackingError): ?><div class="alert alert-danger" role="alert"><?= e(
    $trackingError,
) ?></div><?php endif; ?>
            <?php if ($notice): ?><div class="alert alert-success" role="status"><?= e(
    $notice,
) ?></div><?php endif; ?>
            <section class="panel card shadow-sm search-panel" aria-label="Tìm đơn hàng">
                <form action="tra-cuu-don-hang.php" method="get" class="tracking-search">
                    <label for="trackingQuery">Mã đơn hàng hoặc số điện thoại người nhận</label>
                    <div class="search-controls"><input id="trackingQuery" name="q" class="form-control" value="<?= e(
                        $trackingQuery,
                    ) ?>" placeholder="Ví dụ: DH000123 hoặc số điện thoại" maxlength="100" required autocomplete="off"><button class="btn btn-create">Tra cứu hành trình</button></div>
                </form>
                <?php if (
                    $examples
                ): ?><div class="demo-examples"><span>Tra cứu nhanh:</span><?php foreach (
    array_slice($examples, 0, 4)
    as $example
): ?><a href="tra-cuu-don-hang.php?q=<?= e(code($example['order_id'])) ?>"><?= e(
    code($example['order_id']),
) ?></a><?php endforeach; ?></div><?php endif; ?>
            </section>
            <?php if (!$shipment && $matches): ?>
                <section class="panel mt-4"><h2>Các đơn hàng của số điện thoại này</h2><p class="text-secondary small">Chọn một đơn để xem vị trí và hành trình.</p><div class="match-list">
                <?php foreach (
                    $matches
                    as $match
                ): ?><a class="match-card" href="tra-cuu-don-hang.php?q=<?= e(
    code($match['order_id']),
) ?>"><div><strong><?= e(code($match['order_id'])) ?></strong><small><?= e(
    $match['goods'] ?: 'Chưa có thông tin hàng hóa',
) ?></small></div><div><span class="stage-pill" style="background:<?= e(
    $stages[$match['stage']][1],
) ?>"><?= e($stages[$match['stage']][0]) ?></span><small><?= e(
    $match['current_location'] ?: 'Chưa ghi nhận vị trí',
) ?></small></div><span aria-hidden="true">→</span></a><?php endforeach; ?>
                </div></section>
            <?php elseif (!$shipment && $trackingQuery !== '' && !$trackingError): ?>
                <section class="panel empty-tracking">
                    <div class="empty-symbol" aria-hidden="true">⌖</div>
                    <h2>Không tìm thấy đơn hàng</h2>
                    <p>Kiểm tra lại mã đơn hoặc nhập đầy đủ số điện thoại người nhận.</p>
                </section>
            <?php elseif (!$shipment && !$trackingError): ?>
                <section class="panel empty-tracking">
                    <div class="empty-symbol" aria-hidden="true">⌖</div>
                    <h2>Theo dõi từng chặng của đơn hàng</h2>
                    <p>Nhập mã đơn để xem trạng thái, địa điểm cập nhật và lịch sử vận chuyển.</p>
                </section>
            <?php endif; ?>
            <?php if ($shipment):

                $stage = $shipment['stage'];
                $terminal = in_array(
                    $stage,
                    ['completed', 'returned', 'cancelled', 'pickup_cancelled'],
                    true,
                );
                ?>
                <section class="panel card shadow-sm location-card" aria-label="Tình trạng đơn hàng">
                    <div class="shipment-heading"><div><span class="text-secondary small">MÃ ĐƠN HÀNG</span><h2><?= e(
                        code($shipment['order_id']),
                    ) ?></h2></div><span class="stage-pill" style="background:<?= e(
    $stages[$stage][1],
) ?>"><?= e($stages[$stage][0]) ?></span></div>
                    <div class="latest-location"><span class="location-symbol" aria-hidden="true">⌖</span><div><span class="location-label"><?= $terminal
                        ? 'Địa điểm ghi nhận cuối cùng'
                        : 'Địa điểm ghi nhận gần nhất' ?></span><h3><?= e(
    $shipment['current_location'] ?: 'Chưa có thông tin vị trí',
) ?></h3><p><?= !empty($shipment['location_updated_at'])
    ? 'Ghi nhận lúc ' . e(date('H:i · d/m/Y', strtotime($shipment['location_updated_at'])))
    : 'Vị trí sẽ xuất hiện khi có cập nhật từ người vận hành.' ?></p></div></div>
                    <?php if (
                        $stage === 'draft'
                    ): ?><p class="custody-note">Đơn đang ở dạng nháp, chưa xác nhận bàn giao hàng cho đơn vị vận chuyển.</p>
                    <?php elseif (
                        in_array($stage, ['accepted', 'picking'], true)
                    ): ?><p class="custody-note">Đơn chưa được xác nhận lấy hàng thành công.</p>
                    <?php elseif (
                        $stage === 'completed'
                    ): ?><p class="custody-note">Đơn đã ghi nhận giao thành công. Hành trình vận chuyển đã kết thúc.</p>
                    <?php elseif (
                        $stage === 'returned'
                    ): ?><p class="custody-note">Đơn đã ghi nhận trả hàng. Hành trình hoàn hàng đã kết thúc.</p>
                    <?php elseif (
                        in_array($stage, ['cancelled', 'pickup_cancelled'], true)
                    ): ?><p class="custody-note">Đơn đã hủy. Địa điểm cuối cùng không xác nhận vị trí hàng hóa hiện tại.</p><?php endif; ?>
                </section>
                <div class="tracking-columns">
                    <section class="panel timeline-panel"><div class="section-heading"><h2>Lịch sử hành trình</h2><span><?= count(
                        $events,
                    ) ?> mốc cập nhật</span></div><p class="text-secondary small">Hiển thị từ cập nhật mới nhất.</p>
                        <?php if (
                            !$events
                        ): ?><p class="text-secondary">Đơn hàng này chưa có lịch sử hành trình.</p><?php else: ?><ol class="shipment-timeline">
                        <?php foreach (
                            array_reverse($events)
                            as $position => $event
                        ): ?><li class="<?= $position === 0
    ? 'latest'
    : '' ?>"><span class="timeline-dot" style="--stage-color:<?= e(
    $stages[$event['stage']][1] ?? '#87909e',
) ?>"></span><time><?= e(
    date('H:i · d/m/Y', strtotime($event['created_at'])),
) ?></time><h3><?= ($event['event_type'] ?? '') === 'location'
    ? 'Cập nhật địa điểm'
    : e($stages[$event['stage']][0] ?? $event['stage']) ?></h3><?php
if (!empty($event['location'])): ?><p class="event-location">⌖ <?= e(
    $event['location'],
) ?></p><?php endif;
if (!empty($event['note'])): ?><p class="event-note"><?= e($event['note']) ?></p><?php endif;
?></li><?php endforeach; ?></ol><?php endif; ?>
                    </section>
                    <div class="tracking-side">
                        <section class="panel"><h2>Thông tin đơn hàng</h2><dl class="shipment-info"><?php foreach (
                            [
                                'Người gửi' => $shipment['sender'],
                                'Người nhận' => $shipment['full_name'],
                                'Điện thoại' => $shipment['phone'],
                                'Địa chỉ nhận' => $shipment['shipping_address'],
                                'Hàng hóa' => $shipment['goods'],
                                'Kho gửi' => $shipment['warehouse'],
                                'Dịch vụ' =>
                                    ['standard' => 'Thông thường', 'storage' => 'Lưu kho'][
                                        $shipment['service']
                                    ] ?? 'Thông thường',
                                'Người trả cước' =>
                                    $shipment['payer'] === 'sender' ? 'Người gửi' : 'Người nhận',
                                'Giá trị hàng' => amount($shipment['total_amount']),
                                'Thu hộ (COD)' => amount($shipment['cod']),
                                'Tổng cước' => amount($shipment['fee']),
                            ]
                            as $label => $value
                        ): ?><div><dt><?= e($label) ?></dt><dd><?= e(
    $value ?: '—',
) ?></dd></div><?php endforeach; ?></dl></section>
                        <?php if (!$terminal && $stage !== 'draft'): ?>
                            <section class="panel update-location">
                                <h2>Cập nhật địa điểm</h2>
                                <p class="text-secondary small">Ghi nhận điểm xử lý mới và bổ sung vào lịch sử đơn hàng.</p>

                                <form method="post" action="tra-cuu-don-hang.php" id="locationForm">
                                    <input type="hidden" name="action" value="location">
                                    <input type="hidden" name="csrf" value="<?= e(
                                        $_SESSION['csrf'],
                                    ) ?>">
                                    <input type="hidden" name="id" value="<?= (int) $shipment[
                                        'order_id'
                                    ] ?>">
                                    <input type="hidden" name="expected_stage" value="<?= e(
                                        $stage,
                                    ) ?>">

                                    <label class="form-label" for="location">Địa điểm ghi nhận *</label>
                                    <input id="location" name="location" class="form-control" maxlength="255" required placeholder="Ví dụ: Trung tâm khai thác Hà Nội">

                                    <label class="form-label mt-3" for="eventNote">Ghi chú hành trình</label>
                                    <textarea id="eventNote" name="event_note" class="form-control" rows="3" maxlength="500" placeholder="Ví dụ: Đã đến kho, chờ phân tuyến giao"></textarea>

                                    <button class="btn btn-create mt-3 w-100">Lưu địa điểm</button>
                                    <p id="dirtyHint" class="dirty-hint" hidden>Tạm dừng tự làm mới khi bạn đang nhập thông tin.</p>
                                </form>
                            </section>
                        <?php endif; ?>
                    </div>
                </div>
            <?php
            endif; ?>
        </div>
    </main>
</div>
<script src="assets/js/tracking.js?v=<?= filemtime(__DIR__ . '/assets/js/tracking.js') ?>"></script>
</body></html>

