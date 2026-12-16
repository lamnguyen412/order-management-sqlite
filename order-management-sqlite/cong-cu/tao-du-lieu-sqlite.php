<?php
declare(strict_types=1);

// Chạy trên máy gốc để tạo bản dữ liệu di động; không cần chạy ở máy trường.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

$destination = dirname(__DIR__) . '/du-lieu/don-hang.sqlite';
if (file_exists($destination)) {
    fwrite(STDERR, "Tệp SQLite đã tồn tại; không ghi đè: {$destination}\n");
    exit(1);
}

$mysql = new PDO('mysql:host=127.0.0.1;port=3306;dbname=quan_ly_don_hang;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$sqlite = new PDO('sqlite:' . $destination, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$schema = [
    'customers' => <<<'SQL'
        CREATE TABLE customers (
            customer_id INTEGER PRIMARY KEY AUTOINCREMENT,
            full_name TEXT NOT NULL, phone TEXT, email TEXT, address TEXT,
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )
        SQL,
    'users' => <<<'SQL'
        CREATE TABLE users (
            user_id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL,
            full_name TEXT NOT NULL, email TEXT, role TEXT DEFAULT 'staff',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )
        SQL,
    'products' => <<<'SQL'
        CREATE TABLE products (
            product_id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_name TEXT NOT NULL, price REAL NOT NULL,
            stock_quantity INTEGER NOT NULL DEFAULT 0, description TEXT
        )
        SQL,
    'orders' => <<<'SQL'
        CREATE TABLE orders (
            order_id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL, user_id INTEGER,
            order_date TEXT DEFAULT (datetime('now','localtime')),
            total_amount REAL DEFAULT 0, status TEXT DEFAULT 'pending',
            shipping_address TEXT, note TEXT,
            FOREIGN KEY (customer_id) REFERENCES customers(customer_id)
        )
        SQL,
    'order_items' => <<<'SQL'
        CREATE TABLE order_items (
            order_item_id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL, product_id INTEGER NOT NULL,
            quantity INTEGER NOT NULL, unit_price REAL NOT NULL, subtotal REAL,
            FOREIGN KEY (order_id) REFERENCES orders(order_id),
            FOREIGN KEY (product_id) REFERENCES products(product_id)
        )
        SQL,
    'operation_meta' => <<<'SQL'
        CREATE TABLE operation_meta (
            order_id INTEGER PRIMARY KEY, stage TEXT NOT NULL DEFAULT 'accepted',
            sender TEXT NOT NULL DEFAULT '', goods TEXT NOT NULL DEFAULT '',
            warehouse TEXT NOT NULL DEFAULT '', payer TEXT NOT NULL DEFAULT 'sender',
            service TEXT NOT NULL DEFAULT 'standard', cod REAL NOT NULL DEFAULT 0,
            fee REAL NOT NULL DEFAULT 0, printed_at TEXT,
            updated_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
            current_location TEXT NOT NULL DEFAULT '', location_updated_at TEXT,
            is_demo INTEGER NOT NULL DEFAULT 0, seed_key TEXT UNIQUE
        )
        SQL,
    'operation_events' => <<<'SQL'
        CREATE TABLE operation_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER NOT NULL,
            stage TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
            location TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '',
            event_type TEXT NOT NULL DEFAULT 'status'
        )
        SQL,
    'admin_users' => <<<'SQL'
        CREATE TABLE admin_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
        )
        SQL,
    'order_edits' => <<<'SQL'
        CREATE TABLE order_edits (
            id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER NOT NULL,
            admin_id INTEGER NOT NULL, changes_json TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
        )
        SQL,
    'customer_accounts' => <<<'SQL'
        CREATE TABLE customer_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE,
            full_name TEXT NOT NULL, phone TEXT, password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
        )
        SQL,
    'customer_order_links' => <<<'SQL'
        CREATE TABLE customer_order_links (
            order_id INTEGER PRIMARY KEY, account_id INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (account_id) REFERENCES customer_accounts(id) ON DELETE CASCADE,
            FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE
        )
        SQL,
];

try {
    $sqlite->exec('PRAGMA foreign_keys = OFF');
    $sqlite->beginTransaction();
    foreach ($schema as $table => $createSql) {
        $sqlite->exec($createSql);
        $rows = $mysql->query("SELECT * FROM `{$table}`");
        $count = 0;
        $insert = null;
        foreach ($rows as $row) {
            if ($insert === null) {
                $columns = array_keys($row);
                $quoted = array_map(static fn (string $column): string => '"' . $column . '"', $columns);
                $placeholders = implode(',', array_fill(0, count($columns), '?'));
                $insert = $sqlite->prepare(
                    'INSERT INTO "' . $table . '" (' . implode(',', $quoted) . ') VALUES (' . $placeholders . ')',
                );
            }
            $insert->execute(array_values($row));
            $count++;
        }
        echo "{$table}: {$count}\n";
    }

    $sqlite->exec('CREATE INDEX idx_orders_customer ON orders(customer_id)');
    $sqlite->exec('CREATE INDEX idx_events_order ON operation_events(order_id,id)');
    $sqlite->exec('CREATE INDEX idx_edits_order ON order_edits(order_id,id)');
    $sqlite->exec('CREATE INDEX idx_customer_links_account ON customer_order_links(account_id,order_id)');
    $sqlite->exec(<<<'SQL'
        CREATE TRIGGER operation_meta_touch AFTER UPDATE ON operation_meta
        WHEN NEW.updated_at = OLD.updated_at
        BEGIN
            UPDATE operation_meta SET updated_at = datetime('now','localtime')
            WHERE order_id = NEW.order_id;
        END
        SQL);
    $sqlite->commit();
    $sqlite->exec('PRAGMA foreign_keys = ON');
    if ($sqlite->query('PRAGMA foreign_key_check')->fetch() !== false) {
        throw new RuntimeException('Dữ liệu có liên kết không hợp lệ.');
    }
    echo "Đã tạo {$destination}\n";
} catch (Throwable $exception) {
    if ($sqlite->inTransaction()) {
        $sqlite->rollBack();
    }
    fwrite(STDERR, 'Chuyển dữ liệu thất bại: ' . $exception->getMessage() . "\n");
    exit(1);
}
