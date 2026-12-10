<?php
// Data downloads for the admin: category definitions, query runner and CSV / TXT / ZIP writers.

/** Every downloadable dataset. 'dated' ones can be limited with a from/to date (on t.transaction_date). */
function export_datasets(): array {
    $units = fn(string $st) => "(SELECT COUNT(*) FROM serial_numbers s WHERE s.product_id=p.product_id AND s.status='$st')";
    return [
        'products' => ['group' => 'Catalog', 'title' => 'Products', 'dated' => false,
            'desc' => 'Every product with its barcode, price and stock counts.',
            'sql' => "SELECT p.product_id AS `Product ID`, p.product_name AS `Product`, p.brand AS `Brand`, p.model AS `Model`,
                        COALESCE(c.category_name,'') AS `Category`, p.tracking_type AS `Tracking`, COALESCE(p.barcode,'') AS `Barcode`,
                        COALESCE(p.serial_prefix,'') AS `Serial prefix`, p.price AS `Price`, p.minimum_stock AS `Minimum stock`,
                        CASE WHEN p.tracking_type='quantity' THEN p.stock_quantity ELSE {$units('available')} END AS `Available units`, CASE WHEN p.tracking_type='quantity' THEN 0 ELSE {$units('sold')} END AS `Sold units`, p.created_at AS `Added on`
                      FROM products p LEFT JOIN categories c ON c.category_id=p.category_id ORDER BY p.product_name"],
        'inventory' => ['group' => 'Catalog', 'title' => 'Inventory summary', 'dated' => false,
            'desc' => 'Units per status for each product, stock status and stock value.',
            'sql' => "SELECT p.product_name AS `Product`, p.brand AS `Brand`, p.model AS `Model`, COALESCE(c.category_name,'') AS `Category`,
                        CASE WHEN p.tracking_type='quantity' THEN p.stock_quantity ELSE (SELECT COUNT(*) FROM serial_numbers s WHERE s.product_id=p.product_id) END AS `Total units`,
                        CASE WHEN p.tracking_type='quantity' THEN p.stock_quantity ELSE {$units('available')} END AS `Available`,
                        CASE WHEN p.tracking_type='quantity' THEN 0 ELSE {$units('reserved')} END AS `Reserved`,
                        CASE WHEN p.tracking_type='quantity' THEN 0 ELSE {$units('sold')} END AS `Sold`,
                        CASE WHEN p.tracking_type='quantity' THEN 0 ELSE {$units('returned')} END AS `Returned`,
                        CASE WHEN p.tracking_type='quantity' THEN 0 ELSE {$units('defective')} END AS `Defective`, p.minimum_stock AS `Minimum stock`,
                        CASE WHEN (CASE WHEN p.tracking_type='quantity' THEN p.stock_quantity ELSE {$units('available')} END) <= p.minimum_stock THEN 'Low' ELSE 'Healthy' END AS `Stock status`,
                        (CASE WHEN p.tracking_type='quantity' THEN p.stock_quantity ELSE {$units('available')} END) * p.price AS `Stock value`
                      FROM products p LEFT JOIN categories c ON c.category_id=p.category_id ORDER BY p.product_name"],
        'units' => ['group' => 'Catalog', 'title' => 'Serial numbers (all units)', 'dated' => false,
            'desc' => 'Every registered unit with its current status and warehouse.',
            'sql' => "SELECT sn.serial_number AS `Serial number`, p.product_name AS `Product`, p.brand AS `Brand`, p.model AS `Model`,
                        sn.status AS `Status`, COALESCE(w.warehouse_name,'') AS `Warehouse`, sn.created_at AS `Registered on`
                      FROM serial_numbers sn JOIN products p ON p.product_id=sn.product_id LEFT JOIN warehouses w ON w.warehouse_id=sn.warehouse_id
                      ORDER BY sn.serial_id"],
        'sales' => ['group' => 'Sales and receiving', 'title' => 'Sales (one row per unit sold)', 'dated' => true,
            'desc' => 'Date, customer, product, serial number, price and who made the sale.',
            'sql' => "SELECT t.transaction_date AS `Date`, t.transaction_id AS `Transaction`, COALESCE(c.customer_name,'') AS `Customer`,
                        p.product_name AS `Product`, p.brand AS `Brand`, p.model AS `Model`, sn.serial_number AS `Serial number`,
                        ti.unit_price AS `Unit price`, u.full_name AS `Sold by`
                      FROM transactions t JOIN transaction_items ti ON ti.transaction_id=t.transaction_id
                      JOIN transaction_item_serials tis ON tis.item_id=ti.item_id JOIN serial_numbers sn ON sn.serial_id=tis.serial_id
                      JOIN products p ON p.product_id=ti.product_id JOIN users u ON u.user_id=t.user_id LEFT JOIN customers c ON c.customer_id=t.customer_id
                      WHERE t.transaction_type='sale' AND t.status='posted' /*DATE*/ ORDER BY t.transaction_date, t.transaction_id"],
        'monthly' => ['group' => 'Sales and receiving', 'title' => 'Monthly sales by product', 'dated' => true,
            'desc' => 'Units sold and revenue per product for each month.',
            'sql' => "SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') AS `Month`, p.product_name AS `Product`, p.brand AS `Brand`, p.model AS `Model`,
                        SUM(ti.quantity) AS `Units sold`, SUM(ti.quantity*ti.unit_price) AS `Revenue`
                      FROM transactions t JOIN transaction_items ti ON ti.transaction_id=t.transaction_id JOIN products p ON p.product_id=ti.product_id
                      WHERE t.transaction_type='sale' AND t.status='posted' /*DATE*/
                      GROUP BY DATE_FORMAT(t.transaction_date,'%Y-%m'), p.product_id, p.product_name, p.brand, p.model ORDER BY `Month`, `Units sold` DESC"],
        'received' => ['group' => 'Sales and receiving', 'title' => 'Stock received (one row per unit)', 'dated' => true,
            'desc' => 'Date, product, serial number and who received it.',
            'sql' => "SELECT t.transaction_date AS `Date`, t.transaction_id AS `Transaction`, 'Internal stock' AS `Source`,
                        p.product_name AS `Product`, p.brand AS `Brand`, p.model AS `Model`, sn.serial_number AS `Serial number`, u.full_name AS `Received by`
                      FROM transactions t JOIN transaction_items ti ON ti.transaction_id=t.transaction_id
                      JOIN transaction_item_serials tis ON tis.item_id=ti.item_id JOIN serial_numbers sn ON sn.serial_id=tis.serial_id
                      JOIN products p ON p.product_id=ti.product_id JOIN users u ON u.user_id=t.user_id
                      WHERE t.transaction_type='stock_in' AND t.status='posted' /*DATE*/ ORDER BY t.transaction_date, t.transaction_id"],
        'serial_history' => ['group' => 'History', 'title' => 'Unit history (status changes)', 'dated' => true,
            'desc' => 'Every status change of every unit, for tracing a serial number.',
            'sql' => "SELECT sm.movement_date AS `Date`, sn.serial_number AS `Serial number`, p.product_name AS `Product`,
                        COALESCE(sm.previous_status,'') AS `From status`, sm.new_status AS `To status`, t.transaction_type AS `Transaction type`,
                        t.transaction_id AS `Transaction`, u.full_name AS `Done by`
                      FROM serial_movements sm JOIN transactions t ON t.transaction_id=sm.transaction_id JOIN serial_numbers sn ON sn.serial_id=sm.serial_id
                      JOIN products p ON p.product_id=sn.product_id JOIN users u ON u.user_id=t.user_id
                      WHERE 1=1 /*DATE*/ ORDER BY sm.movement_date, sm.serial_movement_id"],
        'stock_movements' => ['group' => 'History', 'title' => 'Stock movements', 'dated' => true,
            'desc' => 'Quantity added or removed per product, per transaction.',
            'sql' => "SELECT m.movement_date AS `Date`, p.product_name AS `Product`, m.quantity_change AS `Change`, t.transaction_type AS `Transaction type`,
                        t.transaction_id AS `Transaction`, u.full_name AS `Done by`
                      FROM stock_movements m JOIN transactions t ON t.transaction_id=m.transaction_id JOIN products p ON p.product_id=m.product_id
                      JOIN users u ON u.user_id=m.user_id WHERE 1=1 /*DATE*/ ORDER BY m.movement_date, m.movement_id"],
        'customers' => ['group' => 'Contacts', 'title' => 'Customers', 'dated' => false, 'desc' => 'Customer names and contact details.',
            'sql' => "SELECT customer_id AS `Customer ID`, customer_name AS `Customer`, COALESCE(contact_number,'') AS `Contact`, COALESCE(email,'') AS `Email`, COALESCE(address,'') AS `Address` FROM customers ORDER BY customer_name"],
    ];
}

/** Validates a YYYY-MM-DD date; returns null if empty or invalid. */
function export_date(?string $d): ?string {
    $d = trim((string)$d);
    if ($d === '') return null;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d : null;
}

/** Runs one dataset. Returns [headers, rows]. */
function export_run(PDO $pdo, string $key, ?string $from, ?string $to): array {
    $ds = export_datasets()[$key];
    $clause = ''; $params = [];
    if ($ds['dated']) {
        if ($from) { $clause .= ' AND t.transaction_date >= ?'; $params[] = $from . ' 00:00:00'; }
        if ($to)   { $clause .= ' AND t.transaction_date < DATE_ADD(?, INTERVAL 1 DAY)'; $params[] = $to; }
        if ($key === 'stock_movements') $clause = str_replace('t.transaction_date', 'm.movement_date', $clause);
        if ($key === 'serial_history')  $clause = str_replace('t.transaction_date', 'sm.movement_date', $clause);
    }
    $st = $pdo->prepare(str_replace('/*DATE*/', $clause, $ds['sql']));
    $st->execute($params);
    $headers = [];
    for ($i = 0; $i < $st->columnCount(); $i++) $headers[] = $st->getColumnMeta($i)['name'];
    return [$headers, $st->fetchAll(PDO::FETCH_NUM)];
}

/** Stops spreadsheet programs from running text such as =1+1 as a formula; keeps real numbers intact. */
function export_cell($v): string {
    $v = (string)$v;
    if ($v !== '' && !is_numeric($v) && preg_match('/^[=+\-@\t\r]/', $v)) return "'" . $v;
    return $v;
}
function export_csv(array $headers, array $rows, $out): void {
    fputcsv($out, array_map('export_cell', $headers));
    foreach ($rows as $r) fputcsv($out, array_map('export_cell', $r));
}
function export_len(string $s): int { return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s); }
/** Readable, column-aligned text for Notepad. */
function export_txt(string $title, array $headers, array $rows, $out, string $note = ''): void {
    $cap = 70;
    $cells = [];
    foreach ($rows as $r) $cells[] = array_map(fn($v) => str_replace(["\r", "\n", "\t"], ' ', (string)$v), $r);
    $w = array_map('export_len', $headers);
    foreach ($cells as $r) foreach ($r as $i => $v) $w[$i] = min($cap, max($w[$i], export_len($v)));
    $line = function (array $r) use ($w): string {
        $parts = [];
        foreach ($r as $i => $v) {
            if (export_len($v) > $w[$i]) $v = (function_exists('mb_substr') ? mb_substr($v, 0, $w[$i] - 1) : substr($v, 0, $w[$i] - 1)) . '…';
            $parts[] = $v . str_repeat(' ', max(0, $w[$i] - export_len($v)));
        }
        return rtrim(implode('  ', $parts)) . "\r\n";
    };
    fwrite($out, $title . ($note !== '' ? "  ($note)" : '') . "\r\n" . str_repeat('=', max(export_len($title), 8)) . "\r\n");
    fwrite($out, $line($headers));
    fwrite($out, implode('  ', array_map(fn($x) => str_repeat('-', $x), $w)) . "\r\n");
    foreach ($cells as $r) fwrite($out, $line($r));
    fwrite($out, count($rows) . ' row' . (count($rows) === 1 ? '' : 's') . "\r\n");
}
