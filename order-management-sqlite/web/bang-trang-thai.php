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

function kanbanOrders(PDO $pdo): array
{
    global $selectSql, $joinSql;
    $rows = $pdo
        ->query($selectSql . $joinSql . ' ORDER BY o.order_date DESC,o.order_id DESC')
        ->fetchAll();
    $recent = [];
    foreach (
        $pdo->query(
            'SELECT order_id,stage,event_type FROM operation_events ORDER BY order_id,id DESC',
        )
        as $event
    ) {
        $id = (int) $event['order_id'];
        if (count($recent[$id] ?? []) < 2) {
            $recent[$id][] = $event;
        }
    }
    foreach ($rows as &$row) {
        $row['tracking_code'] = code($row['order_id']);
        $row['order_id'] = (int) $row['order_id'];
        $row['last_event_id'] = (int) $row['last_event_id'];
        $lastTwo = $recent[$row['order_id']] ?? [];
        $row['undo_stage'] =
            count($lastTwo) === 2 &&
            $lastTwo[0]['event_type'] === 'kanban' &&
            $lastTwo[0]['stage'] === $row['stage'] &&
            $lastTwo[1]['stage'] !== $row['stage']
                ? $lastTwo[1]['stage']
                : null;
    }
    unset($row);
    return $rows;
}

function kanbanUndoStage(PDO $pdo, int $id, string $current): ?array
{
    $query = $pdo->prepare(
        'SELECT id,stage,event_type FROM operation_events WHERE order_id=? ORDER BY id DESC LIMIT 2',
    );
    $query->execute([$id]);
    $events = $query->fetchAll();
    if (
        count($events) !== 2 ||
        $events[0]['event_type'] !== 'kanban' ||
        $events[0]['stage'] !== $current ||
        $events[1]['stage'] === $current
    ) {
        return null;
    }
    return ['stage' => $events[1]['stage'], 'event_id' => (int) $events[0]['id']];
}

// Return the shortest permitted route, including the starting and target stages.
function kanbanPath(array $flows, string $from, string $target): ?array
{
    if ($from === $target || !array_key_exists($from, $flows)) {
        return null;
    }
    $queue = [[$from]];
    $seen = [$from => true];
    for ($index = 0; $index < count($queue); $index++) {
        $path = $queue[$index];
        foreach ($flows[end($path)] ?? [] as $step) {
            if (isset($seen[$step])) {
                continue;
            }
            $nextPath = [...$path, $step];
            if ($step === $target) {
                return $nextPath;
            }
            $seen[$step] = true;
            $queue[] = $nextPath;
        }
    }
    return null;
}

function moveKanbanOrder(PDO $pdo, array $input): void
{
    global $selectSql, $joinSql, $flows, $stages;
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        throw new InvalidArgumentException('Mã đơn hàng không hợp lệ.');
    }
    $target = textField($input, 'target', 32, true);
    $expected = textField($input, 'expected_stage', 32, true);
    $version = filter_var($input['expected_event_id'] ?? null, FILTER_VALIDATE_INT);
    if ($version === false || $version === null || $version < 0) {
        throw new InvalidArgumentException('Thiếu phiên bản đơn hàng. Hãy tải lại bảng.');
    }
    $location = textField($input, 'location', 255);
    $note = textField($input, 'note', 240);
    $query = $pdo->prepare($selectSql . $joinSql . ' WHERE o.order_id=?');
    $query->execute([$id]);
    $order = $query->fetch();
    if (!$order) {
        throw new InvalidArgumentException('Đơn hàng không còn tồn tại.');
    }
    if ($order['stage'] !== $expected || (int) $order['last_event_id'] !== $version) {
        throw new DomainException(
            'Đơn đã thay đổi ở trang khác. Đóng hộp thoại và làm mới bảng trước khi thử lại.',
        );
    }
    $undo = kanbanUndoStage($pdo, $id, $order['stage']);
    $isUndo = $undo !== null && $target === $undo['stage'];
    $path = $isUndo ? null : kanbanPath($flows, $order['stage'], $target);
    $reversePath = !$isUndo && $path === null ? kanbanPath($flows, $target, $order['stage']) : null;
    $isCorrection = $reversePath !== null;
    if (!$isUndo && $path === null && !$isCorrection) {
        throw new InvalidArgumentException('Không có đường chuyển hợp lệ giữa hai trạng thái này.');
    }
    if ($isCorrection && $note === '') {
        throw new InvalidArgumentException(
            'Vui lòng nhập lý do khi điều chỉnh trạng thái ngược lại.',
        );
    }
    if (!$isUndo && in_array($target, ['cancelled', 'pickup_cancelled'], true) && $note === '') {
        throw new InvalidArgumentException('Vui lòng nhập lý do hủy đơn.');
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
    if ($isUndo) {
        $previous = $pdo->prepare(
            "SELECT location,created_at FROM operation_events WHERE order_id=? AND id<? AND location<>'' ORDER BY id DESC LIMIT 1",
        );
        $previous->execute([$id, $undo['event_id']]);
        $lastPlace = $previous->fetch();
        $location = $lastPlace['location'] ?? '';
        $pdo->prepare(
            'UPDATE operation_meta SET current_location=?,location_updated_at=? WHERE order_id=?',
        )->execute([$location, $lastPlace['created_at'] ?? null, $id]);
    } elseif ($isCorrection) {
        $previous = $pdo->prepare(
            "SELECT location,created_at FROM operation_events WHERE order_id=? AND stage=? AND id<? AND location<>'' ORDER BY id DESC LIMIT 1",
        );
        $previous->execute([$id, $target, $order['last_event_id']]);
        $lastPlace = $previous->fetch();
        $location = $lastPlace['location'] ?? '';
        $pdo->prepare(
            'UPDATE operation_meta SET current_location=?,location_updated_at=? WHERE order_id=?',
        )->execute([$location, $lastPlace['created_at'] ?? null, $id]);
    } elseif ($location !== '') {
        $pdo->prepare(
            "UPDATE operation_meta SET current_location=?,location_updated_at=datetime('now','localtime') WHERE order_id=?",
        )->execute([$location, $id]);
    }
    $skipped = $isUndo || $isCorrection ? [] : array_slice($path, 1, -1);
    $historyNote = $isUndo
        ? 'Quản trị viên hoàn tác lần kéo Kanban gần nhất: ' .
            $stages[$order['stage']][0] .
            ' → ' .
            $stages[$target][0] .
            '.'
        : ($isCorrection
            ? 'Quản trị viên điều chỉnh trạng thái từ ' .
                $stages[$order['stage']][0] .
                ' về ' .
                $stages[$target][0] .
                '.'
            : ($skipped
                ? 'Quản trị viên chuyển nhanh từ ' .
                    $stages[$order['stage']][0] .
                    ' sang ' .
                    $stages[$target][0] .
                    '; bỏ qua ' .
                    implode(', ', array_map(fn($stage) => $stages[$stage][0], $skipped)) .
                    '.'
                : 'Quản trị viên cập nhật từ bảng Kanban.'));
    if ($note !== '') {
        $historyNote .= ' Ghi chú: ' . $note;
    }
    if (iconv_strlen($historyNote, 'UTF-8') > 500) {
        throw new InvalidArgumentException(
            'Ghi chú quá dài cho hành trình chuyển nhanh. Hãy rút gọn.',
        );
    }
    $pdo->prepare(
        'INSERT INTO operation_events(order_id,stage,location,note,event_type) VALUES(?,?,?,?,?)',
    )->execute([
        $id,
        $target,
        $location,
        $historyNote,
        $isUndo ? 'undo' : ($isCorrection ? 'correction' : 'kanban'),
    ]);
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            throw new InvalidArgumentException('Yêu cầu không hợp lệ.');
        }
        if (!is_string($input['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $input['csrf'])) {
            http_response_code(403);
            echo json_encode(
                ['error' => 'Phiên làm việc hết hạn. Hãy tải lại trang.'],
                JSON_UNESCAPED_UNICODE,
            );
            exit();
        }
        $pdo->beginTransaction();
        moveKanbanOrder($pdo, $input);
        $pdo->commit();
        echo json_encode(
            ['message' => 'Đã lưu trạng thái và lịch sử đơn hàng.', 'orders' => kanbanOrders($pdo)],
            JSON_UNESCAPED_UNICODE,
        );
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(
            $error instanceof DomainException
                ? 409
                : ($error instanceof InvalidArgumentException || $error instanceof JsonException
                    ? 422
                    : 500),
        );
        error_log($error->getMessage());
        echo json_encode(
            [
                'error' =>
                    $error instanceof DomainException || $error instanceof InvalidArgumentException
                        ? $error->getMessage()
                        : 'Không thể lưu trạng thái. Hãy làm mới để kiểm tra trước khi thử lại.',
            ],
            JSON_UNESCAPED_UNICODE,
        );
    }
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit();
}
$orders = kanbanOrders($pdo);
if (($_GET['api'] ?? '') === 'board') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['orders' => $orders], JSON_UNESCAPED_UNICODE);
    exit();
}
?>
<!doctype html>
<html lang="vi">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Bảng trạng thái đơn hàng · Đơn Hàng 360</title>
  <link href="assets/vendor/bootstrap/bootstrap.min.css?v=<?= filemtime(
      __DIR__ . '/assets/vendor/bootstrap/bootstrap.min.css',
  ) ?>" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/giao-dien-chung.css"><link rel="stylesheet" href="assets/css/bang-trang-thai.css">
  <link rel="stylesheet" href="assets/css/tuy-chinh-bootstrap.css?v=<?= filemtime(
      __DIR__ . '/assets/css/tuy-chinh-bootstrap.css',
  ) ?>">
  <link rel="stylesheet" href="assets/css/kieu-chu.css?v=<?= filemtime(
      __DIR__ . '/assets/css/kieu-chu.css',
  ) ?>">
</head>
<body><div class="app-shell">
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
  <header class="topbar"><span>Đơn hàng / Kanban</span><form action="dang-xuat.php" method="post"><input type="hidden" name="csrf" value="<?= e(
      $_SESSION['csrf'],
  ) ?>"><button class="btn btn-sm btn-outline-secondary">Đăng xuất</button></form></header>
  <div class="kanban-content">
    <div class="page-heading">
      <div>
        <h1>Bảng trạng thái đơn hàng</h1>
      </div>
    </div>
    <section class="board-toolbar" aria-label="Bộ lọc">
      <label class="search-box">Tìm đơn
        <input class="form-control" type="search" id="search" placeholder="Mã đơn, tên hoặc điện thoại…">
      </label>
      <label>Kho hàng
        <select class="form-select" id="warehouse"><option value="">Tất cả kho</option></select>
      </label>
      <button type="button" id="refresh" class="btn btn-outline-secondary">↻ Làm mới</button>
      <button type="button" id="clear" class="btn btn-light border">Bỏ lọc</button>
    </section>
    <div id="feedback" role="status" aria-live="polite"></div>
    <div id="board" class="kanban-board" aria-label="Bảng đơn hàng"></div>
    <noscript><p class="alert alert-warning">Bật JavaScript để sử dụng kéo thả. Bạn vẫn có thể cập nhật trạng thái trong <a href="quan-ly-don-hang.php">danh sách đơn hàng</a>.</p></noscript>
  </div>
</main></div>
 <div class="modal fade" id="moveDialog" tabindex="-1" aria-labelledby="moveTitle" aria-hidden="true">
   <div class="modal-dialog modal-dialog-centered">
     <div class="modal-content">
       <form id="moveForm">
         <div class="modal-header">
           <h2 class="modal-title fs-5" id="moveTitle">Chuyển trạng thái đơn hàng</h2>
           <button type="button" class="btn-close" id="closeDialog" data-bs-dismiss="modal" aria-label="Đóng"></button>
         </div>
         <div class="modal-body">
           <p id="moveCode" class="text-primary-emphasis fw-semibold"></p>
           <label class="form-label" for="targetStage">Trạng thái đích</label>
           <select class="form-select" id="targetStage" required></select>
           <p id="moveHint" class="form-text"></p>
           <label class="form-label" for="moveLocation">Địa điểm mới (nếu có)</label>
           <input class="form-control" id="moveLocation" maxlength="255" placeholder="Nhập khi đã ghi nhận địa điểm mới">
           <label class="form-label mt-3" id="reasonLabel" for="moveNote">Ghi chú</label>
           <textarea class="form-control" id="moveNote" maxlength="240" rows="3"></textarea>
           <p id="moveError" class="text-danger small mt-2 mb-0" role="alert"></p>
         </div>
         <div class="modal-footer">
           <button id="cancelMove" type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Đóng</button>
           <button id="saveMove" class="btn btn-create">Xác nhận chuyển</button>
         </div>
       </form>
     </div>
   </div>
 </div>
<script>window.kanbanData=<?= json_encode(
    ['orders' => $orders, 'stages' => $stages, 'flows' => $flows, 'csrf' => $_SESSION['csrf']],
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
) ?>;</script>
<script src="assets/vendor/bootstrap/bootstrap.bundle.min.js?v=<?= filemtime(
    __DIR__ . '/assets/vendor/bootstrap/bootstrap.bundle.min.js',
) ?>"></script>
<script src="assets/js/kanban.js?v=<?= filemtime(__DIR__ . '/assets/js/kanban.js') ?>"></script>
</body></html>

