<?php
// Shared receiving logic: scan-session tables and the stock-in posting.

/** Creates the paired-scanner tables if they do not exist yet (safe to call repeatedly). */
function ensure_scan_tables(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS scan_sessions (
        session_id INT AUTO_INCREMENT PRIMARY KEY,
        token CHAR(32) NOT NULL UNIQUE,
        product_id INT NOT NULL, supplier_id INT NULL, warehouse_id INT NULL, user_id INT NOT NULL,
        status ENUM('open','completed','cancelled') NOT NULL DEFAULT 'open',
        product_verified TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        last_seen DATETIME NULL,
        FOREIGN KEY(product_id) REFERENCES products(product_id),
        FOREIGN KEY(user_id) REFERENCES users(user_id)
    ) ENGINE=InnoDB");
    if (!$pdo->query("SHOW COLUMNS FROM scan_sessions LIKE 'product_verified'")->fetch()) {
        $pdo->exec("ALTER TABLE scan_sessions ADD COLUMN product_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS scan_items (
        scan_id INT AUTO_INCREMENT PRIMARY KEY,
        session_id INT NOT NULL,
        serial_number VARCHAR(150) NOT NULL,
        scanned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_session_serial (session_id, serial_number),
        FOREIGN KEY(session_id) REFERENCES scan_sessions(session_id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
}

/**
 * Registers a batch of serialized units as received stock.
 * Throws RuntimeException with a user-safe message for expected problems;
 * anything else is an unexpected error. All-or-nothing.
 */
function post_stock_in(PDO $pdo, int $uid, int $pid, ?int $supplier, ?int $warehouse, array $serials): int {
    $unique = [];
    foreach ($serials as $sn) {
        $sn = trim((string)$sn);
        if ($sn !== '' && strlen($sn) <= 150) $unique[strtolower($sn)] = $sn;
    }
    $serials = array_values($unique);
    if (!$serials) throw new RuntimeException('There are no scanned serial numbers to save.');
    if (count($serials) > 500) throw new RuntimeException('Too many units in one batch (maximum 500).');

    $chk = $pdo->prepare("SELECT 1 FROM products WHERE product_id=? AND tracking_type='serialized'");
    $chk->execute([$pid]);
    if (!$chk->fetchColumn()) throw new RuntimeException('That product is not a serialized product.');

    $in = implode(',', array_fill(0, count($serials), '?'));
    $dup = $pdo->prepare("SELECT serial_number FROM serial_numbers WHERE serial_number IN ($in)");
    $dup->execute($serials);
    $existing = $dup->fetchAll(PDO::FETCH_COLUMN);
    if ($existing) {
        $more = count($existing) > 5 ? ' and ' . (count($existing) - 5) . ' more' : '';
        throw new RuntimeException('Nothing was saved. Already registered: ' . implode(', ', array_slice($existing, 0, 5)) . $more . '.');
    }

    try {
        $pdo->beginTransaction();
        $beforeQ = $pdo->prepare("SELECT COUNT(*) FROM serial_numbers WHERE product_id=? AND status='available'");
        $beforeQ->execute([$pid]);
        $stockBefore = (int)$beforeQ->fetchColumn();

        $t = $pdo->prepare("INSERT INTO transactions(transaction_type,supplier_id,user_id,status) VALUES('stock_in',?,?,'posted')");
        $t->execute([$supplier, $uid]);
        $tid = (int)$pdo->lastInsertId();

        $it = $pdo->prepare("INSERT INTO transaction_items(transaction_id,product_id,quantity,unit_price) VALUES(?,?,?,0)");
        $it->execute([$tid, $pid, count($serials)]);
        $item = (int)$pdo->lastInsertId();

        $ins  = $pdo->prepare("INSERT INTO serial_numbers(product_id,warehouse_id,serial_number,status) VALUES(?,?,?,'available')");
        $link = $pdo->prepare("INSERT INTO transaction_item_serials(item_id,serial_id) VALUES(?,?)");
        $sm   = $pdo->prepare("INSERT INTO serial_movements(serial_id,transaction_id,previous_status,new_status) VALUES(?,?,NULL,'available')");
        foreach ($serials as $sn) {
            $ins->execute([$pid, $warehouse, $sn]);
            $sid = (int)$pdo->lastInsertId();
            $link->execute([$item, $sid]);
            $sm->execute([$sid, $tid]);
        }
        $mv = $pdo->prepare("INSERT INTO stock_movements(transaction_id,product_id,user_id,quantity_change,stock_before,stock_after) VALUES(?,?,?,?,?,?)");
        $mv->execute([$tid, $pid, $uid, count($serials), $stockBefore, $stockBefore + count($serials)]);
        $pdo->commit();
        notify_inventory_roles($pdo, 'receipt-'.$tid, 'Stock received', count($serials).' unit(s) received for product #'.$pid.'.', 'success', '/electrotrack/stock-movements/');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($e->getMessage());
        throw new RuntimeException('Receiving failed and nothing was saved. Please try again.');
    }
    return count($serials);
}
