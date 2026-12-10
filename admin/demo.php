<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/demo_data.php';
require_once __DIR__.'/../includes/receiving.php';
require_role(['admin']);
$pageTitle = 'Demo data';
$active = 'products';
$self = '/electrotrack/admin/demo.php';

$find = $pdo->prepare("SELECT product_id,barcode,serial_prefix FROM products WHERE product_name=? AND brand=? AND model=? LIMIT 1");

/** First day of the month $back months ago, then a day of that month (never in the future). */
function demo_date(int $back, int $day): string {
    $d = new DateTime('first day of this month');
    $d->modify("-$back month");
    $last = (int)$d->format('t');
    $day = max(1, min($day, $last));
    if ($back === 0) $day = min($day, (int)date('j'));
    return $d->format('Y-m-') . sprintf('%02d', $day) . ' 10:00:00';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf'] ?? null)) { flash('Security check failed. Please try again.', 'danger'); redirect($self); }
    $action = $_POST['action'] ?? 'load';

    /* ----- remove older demo products that are no longer in the list (only if unused) ----- */
    if ($action === 'remove_old') {
        ensure_scan_tables($pdo);
        $names = array_column(demo_catalog(), 'name');
        $in = implode(',', array_fill(0, count($names), '?'));
        $del = $pdo->prepare("DELETE p FROM products p WHERE p.product_name LIKE '%(Demo)' AND p.product_name NOT IN ($in)
            AND NOT EXISTS(SELECT 1 FROM serial_numbers x WHERE x.product_id=p.product_id)
            AND NOT EXISTS(SELECT 1 FROM transaction_items x WHERE x.product_id=p.product_id)
            AND NOT EXISTS(SELECT 1 FROM stock_movements x WHERE x.product_id=p.product_id)
            AND NOT EXISTS(SELECT 1 FROM scan_sessions x WHERE x.product_id=p.product_id)");
        $del->execute($names);
        flash($del->rowCount() . ' old demo products removed.');
        redirect($self);
    }

    /* ----- optional sample sales history, so the dashboard graphs have something to show ----- */
    if ($action === 'load_history') {
        $ids = [];
        foreach (demo_catalog() as $d) {
            $find->execute([$d['name'], $d['brand'], $d['model']]);
            $r = $find->fetch();
            if (!$r) { flash('Load the demo products first (Step 1).', 'danger'); redirect($self); }
            $ids[$d['code']] = (int)$r['product_id'];
        }
        if ($pdo->query("SELECT 1 FROM serial_numbers WHERE serial_number LIKE 'DEMO-HIST-%' LIMIT 1")->fetchColumn()) {
            flash('Sample history is already loaded.', 'secondary'); redirect($self);
        }
        try {
            $uid = (int)current_user()['user_id'];
            $sup = (int)$pdo->query("SELECT supplier_id FROM suppliers WHERE supplier_name='Demo Supplier Co.' LIMIT 1")->fetchColumn() ?: null;
            $cus = (int)$pdo->query("SELECT customer_id FROM customers WHERE customer_name='Demo Customer' LIMIT 1")->fetchColumn() ?: null;
            $wh = (int)$pdo->query("SELECT MIN(warehouse_id) FROM warehouses")->fetchColumn() ?: null;
            $pdo->beginTransaction();
            $tIns = $pdo->prepare("INSERT INTO transactions(transaction_type,supplier_id,customer_id,user_id,transaction_date,status) VALUES(?,?,?,?,?,'posted')");
            $iIns = $pdo->prepare("INSERT INTO transaction_items(transaction_id,product_id,quantity,unit_price) VALUES(?,?,?,?)");
            $sIns = $pdo->prepare("INSERT INTO serial_numbers(product_id,warehouse_id,serial_number,status,created_at) VALUES(?,?,?,'available',?)");
            $lIns = $pdo->prepare("INSERT INTO transaction_item_serials(item_id,serial_id) VALUES(?,?)");
            $mIns = $pdo->prepare("INSERT INTO serial_movements(serial_id,transaction_id,previous_status,new_status,movement_date) VALUES(?,?,?,?,?)");
            $vIns = $pdo->prepare("INSERT INTO stock_movements(transaction_id,product_id,user_id,quantity_change,movement_date) VALUES(?,?,?,?,?)");
            $setSold = $pdo->prepare("UPDATE serial_numbers SET status='sold' WHERE serial_id=?");

            foreach (demo_catalog() as $pi => $d) {
                $pid = $ids[$d['code']]; $pool = []; $n = 0; $s = $d['sales'];
                $receive = function (int $qty, string $when) use (&$pool, &$n, $pdo, $tIns, $iIns, $sIns, $lIns, $mIns, $vIns, $uid, $sup, $wh, $pid, $d) {
                    if ($qty <= 0) return;
                    $tIns->execute(['stock_in', $sup, null, $uid, $when]); $tid = (int)$pdo->lastInsertId();
                    $iIns->execute([$tid, $pid, $qty, 0]); $item = (int)$pdo->lastInsertId();
                    for ($k = 0; $k < $qty; $k++) {
                        $sIns->execute([$pid, $wh, sprintf('DEMO-HIST-%s-%03d', $d['code'], ++$n), $when]); $sid = (int)$pdo->lastInsertId();
                        $lIns->execute([$item, $sid]); $mIns->execute([$sid, $tid, null, 'available', $when]); $pool[] = $sid;
                    }
                    $vIns->execute([$tid, $pid, $uid, $qty, $when]);
                };
                for ($m = 5; $m >= 0; $m--) {                       // oldest month first
                    $idx = 5 - $m;
                    if ($m === 5) $receive($s[0] + $s[1] + $s[2], demo_date(5, 2));
                    if ($m === 2) $receive($s[3] + $s[4] + $s[5] + $d['leave'], demo_date(2, 3));
                    $qty = $s[$idx];
                    if ($qty <= 0) continue;
                    $when = demo_date($m, 6 + (($pi * 4 + $m * 3) % 20));
                    $tIns->execute(['sale', null, $cus, $uid, $when]); $tid = (int)$pdo->lastInsertId();
                    $iIns->execute([$tid, $pid, $qty, $d['price']]); $item = (int)$pdo->lastInsertId();
                    for ($k = 0; $k < $qty; $k++) {
                        $sid = array_shift($pool);
                        $lIns->execute([$item, $sid]); $setSold->execute([$sid]); $mIns->execute([$sid, $tid, 'available', 'sold', $when]);
                    }
                    $vIns->execute([$tid, $pid, $uid, -$qty, $when]);
                }
            }
            $pdo->commit();
            flash('Sample sales history loaded. Open the Dashboard to see the graphs and calendar.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($e->getMessage());
            flash('Could not load the sample history. Nothing was changed.', 'danger');
        }
        redirect($self);
    }

    if ($action === 'remove_history') {
        try {
            $pdo->beginTransaction();
            $tids = $pdo->query("SELECT DISTINCT ti.transaction_id FROM transaction_items ti
                JOIN transaction_item_serials tis ON tis.item_id=ti.item_id JOIN serial_numbers sn ON sn.serial_id=tis.serial_id
                WHERE sn.serial_number LIKE 'DEMO-HIST-%'")->fetchAll(PDO::FETCH_COLUMN);
            $units = (int)$pdo->query("SELECT COUNT(*) FROM serial_numbers WHERE serial_number LIKE 'DEMO-HIST-%'")->fetchColumn();
            $hist = "(SELECT serial_id FROM serial_numbers WHERE serial_number LIKE 'DEMO-HIST-%')";
            $pdo->exec("DELETE FROM serial_movements WHERE serial_id IN $hist");
            $pdo->exec("DELETE FROM transaction_item_serials WHERE serial_id IN $hist");
            if ($tids) {
                $in = implode(',', array_map('intval', $tids));
                $pdo->exec("DELETE FROM stock_movements WHERE transaction_id IN ($in)");
                $pdo->exec("DELETE FROM transaction_items WHERE transaction_id IN ($in)");
                $pdo->exec("DELETE FROM transactions WHERE transaction_id IN ($in)");
            }
            $pdo->exec("DELETE FROM serial_numbers WHERE serial_number LIKE 'DEMO-HIST-%'");
            $pdo->commit();
            flash("Sample history removed ($units sample units and " . count($tids) . ' transactions).');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($e->getMessage());
            flash('Could not remove the sample history. Nothing was changed.', 'danger');
        }
        redirect($self);
    }

    /* ----- load demo products (also adds barcodes and serial prefixes to ones loaded earlier) ----- */
    $added = 0; $updated = 0;
    try {
        $pdo->beginTransaction();
        $cat = $pdo->prepare("SELECT category_id FROM categories WHERE category_name=? LIMIT 1");
        $newCat = $pdo->prepare("INSERT INTO categories(category_name) VALUES(?)");
        $ins = $pdo->prepare("INSERT INTO products(category_id,product_name,brand,model,barcode,serial_prefix,tracking_type,price,minimum_stock) VALUES(?,?,?,?,?,?,'serialized',?,?)");
        $upd = $pdo->prepare("UPDATE products SET barcode=?, serial_prefix=? WHERE product_id=?");
        foreach (demo_catalog() as $d) {
            $find->execute([$d['name'], $d['brand'], $d['model']]);
            if ($row = $find->fetch()) {
                if (trim((string)$row['barcode']) === '' || trim((string)$row['serial_prefix']) === '') {
                    $upd->execute([trim((string)$row['barcode']) !== '' ? $row['barcode'] : $d['barcode'],
                                   trim((string)$row['serial_prefix']) !== '' ? $row['serial_prefix'] : $d['serial_prefix'], $row['product_id']]);
                    $updated++;
                }
                continue;
            }
            $cat->execute([$d['category']]);
            $catId = $cat->fetchColumn();
            if (!$catId) { $newCat->execute([$d['category']]); $catId = (int)$pdo->lastInsertId(); }
            $ins->execute([$catId, $d['name'], $d['brand'], $d['model'], $d['barcode'], $d['serial_prefix'], $d['price'], $d['min']]);
            $added++;
        }
        if (!$pdo->query("SELECT 1 FROM suppliers WHERE supplier_name='Demo Supplier Co.' LIMIT 1")->fetchColumn())
            $pdo->exec("INSERT INTO suppliers(supplier_name,contact_number,email,address) VALUES('Demo Supplier Co.','0917 000 0000','supplier@demo.test','Cagayan de Oro City')");
        if (!$pdo->query("SELECT 1 FROM customers WHERE customer_name='Demo Customer' LIMIT 1")->fetchColumn())
            $pdo->exec("INSERT INTO customers(customer_name,contact_number,email,address) VALUES('Demo Customer','0917 111 1111','customer@demo.test','Cagayan de Oro City')");
        $pdo->commit();
        flash($added || $updated ? "$added demo products loaded, $updated updated with barcodes." : 'Demo products were already loaded.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($e->getMessage());
        flash('Could not load demo data. The barcode may already be used by another product.', 'danger');
    }
    redirect($self);
}

$names = array_column(demo_catalog(), 'name');
$in = implode(',', array_fill(0, count($names), '?'));
$oldQ = $pdo->prepare("SELECT product_name FROM products WHERE product_name LIKE '%(Demo)' AND product_name NOT IN ($in)");
$oldQ->execute($names);
$oldDemo = $oldQ->fetchAll(PDO::FETCH_COLUMN);
$rows = []; $todo = 0; $allLoaded = true;
foreach (demo_catalog() as $d) {
    $find->execute([$d['name'], $d['brand'], $d['model']]);
    $r = $find->fetch();
    $d['exists'] = (bool)$r;
    $d['ready'] = $r && trim((string)$r['barcode']) !== '' && trim((string)$r['serial_prefix']) !== '';
    if (!$d['ready']) $todo++;
    if (!$d['exists']) $allLoaded = false;
    $rows[] = $d;
}
$histUnits = (int)$pdo->query("SELECT COUNT(*) FROM serial_numbers WHERE serial_number LIKE 'DEMO-HIST-%'")->fetchColumn();
require __DIR__.'/../includes/header.php';
?>
<div class="page-heading"><div><div class="eyebrow">ADMINISTRATION</div><h1>Demo data</h1><p>Load sample laptops and computers and print barcodes to try scanning with your phone.</p></div></div>

<div class="content-card mb-3" style="max-width:940px">
  <h6 class="mb-3">Step 1: Load demo products</h6>
  <div class="table-responsive mb-3"><table class="table table-sm mb-0"><thead><tr><th>PRODUCT</th><th>BRAND / MODEL</th><th>PRICE</th><th>PRODUCT BARCODE</th><th>SERIAL NUMBERS</th><th>IN SYSTEM</th></tr></thead><tbody>
  <?php foreach ($rows as $d): ?><tr>
    <td><?= e($d['name']) ?></td><td><?= e($d['brand'].' '.$d['model']) ?></td><td>₱<?= number_format($d['price'], 2) ?></td>
    <td style="font-family:ui-monospace,Consolas,monospace;font-size:12px"><?= e($d['barcode']) ?></td>
    <td><?= e($d['prefix']) ?>-0001 to 0005</td>
    <td><?= $d['ready'] ? '<span class="status available">Ready</span>' : ($d['exists'] ? '<span class="text-muted">Needs barcode</span>' : '<span class="text-muted">Not yet</span>') ?></td>
  </tr><?php endforeach; ?>
  </tbody></table></div>
  <form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="load">
    <button class="btn btn-primary" <?= $todo ? '' : 'disabled' ?>><?= $todo ? 'Load demo products' : 'Already loaded' ?></button></form>
  <span class="text-muted small ms-2">Adds 6 products with barcodes, a demo supplier and a demo customer. Safe to press more than once; products loaded earlier get their barcodes added.</span>
</div>

<?php if ($oldDemo): ?>
<div class="alert alert-warning" style="max-width:940px">
  <b>Older demo products found:</b> <?= e(implode(', ', $oldDemo)) ?>.
  They are not part of the laptops and computers demo. Products that have no stock or sales can be removed here; any with stock are kept.
  <form method="post" class="mt-2 mb-0"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="remove_old">
  <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Remove the older demo products that have no stock?')">Remove old demo products</button></form>
</div>
<?php endif; ?>

<div class="content-card mb-3" style="max-width:940px">
  <h6 class="mb-3">Step 2: Open the barcode sheet</h6>
  <p class="mb-2">Open it on the computer and either <b>print it</b> or keep it on screen. For each product it shows one <b>product barcode</b> (the box barcode, scanned first) and five <b>serial number</b> barcodes.</p>
  <a class="btn btn-outline-primary btn-sm" target="_blank" href="/electrotrack/admin/demo_barcodes.php"><i class="bi bi-upc me-1"></i>Open barcode sheet</a>
</div>

<div class="content-card mb-3" style="max-width:940px">
  <h6 class="mb-3">Step 3: Receive them with the right-product check</h6>
  <ol class="mb-0">
    <li>Go to <b>Products → Receive product</b>, choose a demo product (for example IdeaPad 3 15), choose the demo supplier, press <b>Start</b>, and pair the phone.</li>
    <li><b>Step 1 on the phone:</b> scan that product's <b>product barcode</b>. A green "Success: right product" appears. Try scanning another product's barcode first to see it rejected as the wrong product.</li>
    <li><b>Step 2 on the phone:</b> scan the <b>DEMO-LEN</b> serial barcodes. Serials of other products (for example DEMO-HPL) are rejected.</li>
    <li>Press <b>Confirm and save stock</b> on the computer. The units are now in your database.</li>
  </ol>
</div>

<div class="content-card" style="max-width:940px">
  <h6 class="mb-1">Step 4 (optional): Sample sales history</h6>
  <p class="text-muted small mb-3">Fills the last 6 months with sample receipts and sales so the dashboard bar graph, "most purchased" line graph, calendar and report downloads show real-looking data. These are marked <b>DEMO-HIST</b> and can be removed again.</p>
  <div class="d-flex gap-2 flex-wrap">
    <form method="post" class="m-0"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="load_history">
      <button class="btn btn-outline-primary btn-sm" <?= ($allLoaded && !$histUnits) ? '' : 'disabled' ?>><?= $histUnits ? 'Sample history loaded' : 'Load sample sales history' ?></button></form>
    <?php if ($histUnits): ?>
    <form method="post" class="m-0" onsubmit="return confirm('Remove all sample history? Your own receiving and sales are not touched.')"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="remove_history">
      <button class="btn btn-outline-danger btn-sm">Remove sample history (<?= $histUnits ?> units)</button></form>
    <?php endif; ?>
  </div>
  <?php if (!$allLoaded): ?><div class="text-muted small mt-2">Load the demo products first.</div><?php endif; ?>
</div>
<?php require __DIR__.'/../includes/footer.php'; ?>
