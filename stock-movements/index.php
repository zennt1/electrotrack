<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app.php';
require_login();
require_role(['admin','warehouse']);

$self = '/electrotrack/stock-movements/';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf'] ?? null)) {
        flash('Security check failed. Please refresh and try again.', 'danger');
        redirect($self);
    }

    $productId = (int)($_POST['product_id'] ?? 0);
    $direction = ($_POST['direction'] ?? '') === 'out' ? 'out' : 'in';
    $reason = trim((string)($_POST['reason'] ?? ''));
    $notes = trim((string)($_POST['notes'] ?? ''));
    $rawQty = (int)($_POST['quantity'] ?? 0);
    $rawSerials = preg_split('/[\r\n,;]+/', (string)($_POST['serial_numbers'] ?? '')) ?: [];
    $serials = [];
    foreach ($rawSerials as $serial) {
        $serial = trim($serial);
        if ($serial !== '') $serials[strtolower($serial)] = $serial;
    }
    $serials = array_values($serials);

    if ($productId < 1 || $reason === '') {
        flash('Choose a product and provide an adjustment reason.', 'danger');
        redirect($self);
    }
    if (strlen($reason) > 120 || strlen($notes) > 350) {
        flash('The reason or notes are too long.', 'danger');
        redirect($self);
    }

    try {
        $pdo->beginTransaction();
        $productQ = $pdo->prepare('SELECT product_id, product_name, tracking_type, price FROM products WHERE product_id=? FOR UPDATE');
        $productQ->execute([$productId]);
        $product = $productQ->fetch();
        if (!$product) throw new RuntimeException('The selected product could not be found.');

        $qty = $product['tracking_type'] === 'serialized' ? count($serials) : $rawQty;
        if ($qty < 1 || ($product['tracking_type'] === 'serialized' && $qty > 250) || ($product['tracking_type'] === 'quantity' && $qty > 100000)) {
            throw new RuntimeException($product['tracking_type'] === 'serialized' ? 'Enter between 1 and 250 unique serial numbers.' : 'Enter a quantity between 1 and 100,000.');
        }

        if ($product['tracking_type'] === 'quantity') {
            $stockQ = $pdo->prepare('SELECT stock_quantity FROM products WHERE product_id=? FOR UPDATE');
            $stockQ->execute([$productId]);
            $stockBefore = (int)$stockQ->fetchColumn();
        } else {
            $stockQ = $pdo->prepare("SELECT COUNT(*) FROM serial_numbers WHERE product_id=? AND status='available'");
            $stockQ->execute([$productId]);
            $stockBefore = (int)$stockQ->fetchColumn();
        }

        $change = $direction === 'in' ? $qty : -$qty;
        $type = $direction === 'in' ? 'adjustment_in' : 'adjustment_out';
        $transaction = $pdo->prepare("INSERT INTO transactions(transaction_type,user_id,status,notes) VALUES(?,?,'posted',?)");
        $transaction->execute([$type, (int)current_user()['user_id'], $reason . ($notes !== '' ? ' — ' . $notes : '')]);
        $transactionId = (int)$pdo->lastInsertId();
        $item = $pdo->prepare('INSERT INTO transaction_items(transaction_id,product_id,quantity,unit_price) VALUES(?,?,?,?)');
        $item->execute([$transactionId, $productId, $qty, (float)$product['price']]);
        $itemId = (int)$pdo->lastInsertId();
        if ($product['tracking_type'] === 'quantity') {
            $currentStock = $stockBefore;
            if ($direction === 'out' && $qty > $currentStock) throw new RuntimeException('The adjustment exceeds the current stock quantity (' . $currentStock . ').');
            $update = $pdo->prepare('UPDATE products SET stock_quantity=stock_quantity+? WHERE product_id=?');
            $update->execute([$change, $productId]);
        } else {
            if ($direction === 'in') {
                $check = $pdo->prepare('SELECT serial_number FROM serial_numbers WHERE serial_number=? LIMIT 1');
                $insert = $pdo->prepare("INSERT INTO serial_numbers(product_id,serial_number,status) VALUES(?,?,'available')");
                $serialMovement = $pdo->prepare("INSERT INTO serial_movements(serial_id,transaction_id,previous_status,new_status) VALUES(?, ?, NULL, 'available')");
                $link = $pdo->prepare('INSERT INTO transaction_item_serials(item_id,serial_id) VALUES(?,?)');
                foreach ($serials as $serial) {
                    $check->execute([$serial]);
                    if ($check->fetchColumn()) throw new RuntimeException('Serial number already exists: ' . $serial . '. No changes were saved.');
                    $insert->execute([$productId, $serial]);
                    $serialId = (int)$pdo->lastInsertId();
                    $serialMovement->execute([$serialId, $transactionId]);
                    $link->execute([$itemId, $serialId]);
                }
            } else {
                $get = $pdo->prepare("SELECT serial_id,serial_number,status FROM serial_numbers WHERE serial_number=? AND product_id=? FOR UPDATE");
                $update = $pdo->prepare("UPDATE serial_numbers SET status='adjusted_out' WHERE serial_id=?");
                $serialMovement = $pdo->prepare("INSERT INTO serial_movements(serial_id,transaction_id,previous_status,new_status) VALUES(?,?,?,'adjusted_out')");
                $link = $pdo->prepare('INSERT INTO transaction_item_serials(item_id,serial_id) VALUES(?,?)');
                foreach ($serials as $serial) {
                    $get->execute([$serial, $productId]);
                    $unit = $get->fetch();
                    if (!$unit) throw new RuntimeException('Serial number not found for this product: ' . $serial . '.');
                    if ($unit['status'] !== 'available') throw new RuntimeException('Serial ' . $serial . ' is not available (current status: ' . $unit['status'] . ').');
                    $update->execute([(int)$unit['serial_id']]);
                    $serialMovement->execute([(int)$unit['serial_id'], $transactionId, $unit['status']]);
                    $link->execute([$itemId, (int)$unit['serial_id']]);
                }
            }
        }
        $stockAfter = $stockBefore + $change;
        $movement = $pdo->prepare('INSERT INTO stock_movements(transaction_id,product_id,user_id,quantity_change,stock_before,stock_after) VALUES(?,?,?,?,?,?)');
        $movement->execute([$transactionId, $productId, (int)current_user()['user_id'], $change, $stockBefore, $stockAfter]);
        $pdo->commit();
        notify_inventory_roles($pdo, 'movement-'.$transactionId, 'Inventory adjustment recorded', $product['product_name'] . ' adjusted by ' . ($change > 0 ? '+' : '') . $change . ' unit(s).', 'info', '/electrotrack/stock-movements/');
        flash('Inventory adjustment posted successfully. ' . ($change > 0 ? '+' : '') . $change . ' unit(s) recorded for ' . $product['product_name'] . '.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof RuntimeException) flash($e->getMessage(), 'danger');
        else { error_log('Stock adjustment: ' . $e->getMessage()); flash('The adjustment could not be saved. No inventory changes were made.', 'danger'); }
    }
    redirect($self);
}

$products = $pdo->query("SELECT product_id,product_name,brand,model,tracking_type,stock_quantity FROM products ORDER BY product_name")->fetchAll();
$history = $pdo->query("SELECT m.movement_id,m.quantity_change,m.stock_before,m.stock_after,m.movement_date,p.product_name,p.brand,p.model,p.tracking_type,t.transaction_type,t.notes,u.full_name,ti.quantity FROM stock_movements m JOIN products p ON p.product_id=m.product_id JOIN transactions t ON t.transaction_id=m.transaction_id JOIN users u ON u.user_id=m.user_id LEFT JOIN transaction_items ti ON ti.transaction_id=t.transaction_id AND ti.product_id=p.product_id ORDER BY m.movement_date DESC,m.movement_id DESC LIMIT 250")->fetchAll();
$totalIn = 0; $totalOut = 0;
foreach ($history as $row) { if ((int)$row['quantity_change'] > 0) $totalIn += (int)$row['quantity_change']; else $totalOut += abs((int)$row['quantity_change']); }
$pageTitle = 'Stock Movement History'; $active = 'movements';
require __DIR__ . '/../includes/header.php';
?>
<div class="subnav-tabs mb-4" role="navigation" aria-label="Sales and inventory activity">
 <a class="subnav-tab " href="/electrotrack/sales/"><i class="bi bi-receipt me-1"></i>Sales & Transactions</a>
 <?php if (in_array(current_user()['role'], ['admin','warehouse'], true)): ?><a class="subnav-tab active" href="/electrotrack/stock-movements/"><i class="bi bi-clock-history me-1"></i>Stock Movement History</a><?php endif; ?>
</div>
<style>.subnav-tabs{display:flex;gap:8px;flex-wrap:wrap;border-bottom:1px solid #e9edf4;padding-bottom:12px}.subnav-tab{display:inline-flex;align-items:center;padding:9px 14px;border-radius:9px;text-decoration:none;color:#64748b;font-size:13px;font-weight:600;background:#f8fafc}.subnav-tab:hover{color:#315fce;background:#eef3ff}.subnav-tab.active{color:#2458d3;background:#eaf0ff}</style>
<div class="page-heading"><div><div class="eyebrow">INVENTORY CONTROL</div><h1>Stock Movement History</h1><p>Automatically records completed stock receipts and sales, plus verified manual corrections, with before-and-after quantities.</p></div></div>
<div class="row g-3 mb-4">
 <div class="col-md-4"><div class="metric-card"><span class="metric-top">MOVEMENTS SHOWN</span><div class="metric-value"><?= count($history) ?></div><div class="metric-foot">Latest 250 records</div></div></div>
 <div class="col-md-4"><div class="metric-card"><span class="metric-top">UNITS ADDED</span><strong class="metric-value positive">+<?= $totalIn ?></strong><div class="metric-foot">In the displayed history</div></div></div>
 <div class="col-md-4"><div class="metric-card"><span class="metric-top">UNITS REMOVED</span><strong class="metric-value" style="color:#d56e6e">−<?= $totalOut ?></strong><div class="metric-foot">In the displayed history</div></div></div>
</div>
<div class="table-panel mb-4">
 <div class="panel-head"><div><h3>Manual stock correction</h3><p class="text-muted mb-0 small">Routine receipts and sales are logged automatically. Use this only to correct a verified physical-count difference, damage, loss, or found stock.</p></div></div>
 <form method="post" class="p-3" id="adjustmentForm">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <div class="row g-3">
   <div class="col-lg-5"><label class="form-label" for="product_id">Product</label><select class="form-select" name="product_id" id="product_id" required><option value="">Choose product...</option><?php foreach($products as $p): ?><option value="<?= (int)$p['product_id'] ?>" data-tracking="<?= e($p['tracking_type']) ?>" data-stock="<?= (int)$p['stock_quantity'] ?>"><?= e(trim($p['product_name'].' '.$p['brand'].' '.$p['model'])) ?> · <?= e(ucfirst($p['tracking_type'])) ?></option><?php endforeach; ?></select></div>
   <div class="col-lg-3"><label class="form-label" for="direction">Adjustment type</label><select class="form-select" name="direction" id="direction"><option value="in">Add stock (+)</option><option value="out">Remove stock (−)</option></select></div>
   <div class="col-lg-4" id="quantityWrap"><label class="form-label" for="quantity">Quantity</label><input class="form-control" type="number" min="1" max="100000" name="quantity" id="quantity" value="1"></div>
   <div class="col-12 d-none" id="serialWrap"><label class="form-label" for="serial_numbers">Serial numbers</label><textarea class="form-control" rows="3" name="serial_numbers" id="serial_numbers" placeholder="Enter one serial number per line, or separate them with commas"></textarea><div class="form-text" id="serialHelp">For stock-in, enter the new serial numbers. For stock-out, enter the existing available serial numbers being removed.</div></div>
   <div class="col-md-6"><label class="form-label" for="reason">Reason</label><select class="form-select" name="reason" id="reason" required><option value="">Choose a reason...</option><option>Physical stock count correction</option><option>Damaged or unusable stock</option><option>Lost or missing stock</option><option>Found stock</option><option>Data entry correction</option><option>Other verified reason</option></select></div>
   <div class="col-md-6"><label class="form-label" for="notes">Additional notes (optional)</label><input class="form-control" type="text" maxlength="350" name="notes" id="notes" placeholder="Reference number or explanation"></div>
   <div class="col-12 d-flex justify-content-end"><button class="btn btn-primary" type="submit" onclick="return confirm('Post this inventory adjustment? The action will be recorded in stock movement history.')"><i class="bi bi-check2-circle me-1"></i>Post adjustment</button></div>
  </div>
 </form>
</div>
<div class="table-panel"><div class="panel-head"><div><h3>Movement ledger</h3><p class="text-muted mb-0 small">Most recent 250 movements, including the user and reason.</p></div></div>
 <div class="table-responsive"><table class="table align-middle"><thead><tr><th>DATE</th><th>PRODUCT</th><th>TYPE</th><th>CHANGE</th><th>STOCK BEFORE → AFTER</th><th>REASON / NOTES</th><th>RECORDED BY</th></tr></thead><tbody>
 <?php foreach($history as $m): $delta=(int)$m['quantity_change']; ?><tr><td><?= e(date('M d, Y h:i A',strtotime($m['movement_date']))) ?></td><td><strong><?= e(trim($m['product_name'].' '.$m['brand'].' '.$m['model'])) ?></strong><div class="small text-muted"><?= e(ucfirst($m['tracking_type'])) ?></div></td><td><?= e(str_replace('_',' ',ucfirst($m['transaction_type']))) ?></td><td><span class="fw-semibold <?= $delta>0?'text-success':'text-danger' ?>"><?= $delta>0?'+':'' ?><?= $delta ?></span></td><td><?= $m['stock_before'] === null || $m['stock_after'] === null ? '—' : (int)$m['stock_before'].' → '.(int)$m['stock_after'] ?></td><td><?= e($m['notes'] ?: '—') ?></td><td><?= e($m['full_name']) ?></td></tr><?php endforeach; ?>
 <?php if(!$history): ?><tr><td colspan="7"><div class="empty-state">No stock movements have been recorded yet.</div></td></tr><?php endif; ?>
 </tbody></table></div></div>
<script>
(() => {
 const product = document.getElementById('product_id');
 const direction = document.getElementById('direction');
 const qtyWrap = document.getElementById('quantityWrap');
 const serialWrap = document.getElementById('serialWrap');
 const qty = document.getElementById('quantity');
 const serials = document.getElementById('serial_numbers');
 const help = document.getElementById('serialHelp');
 function updateMode() {
   const opt = product.options[product.selectedIndex];
   const serialized = opt && opt.dataset.tracking === 'serialized';
   qtyWrap.classList.toggle('d-none', !!serialized);
   serialWrap.classList.toggle('d-none', !serialized);
   qty.required = !serialized;
   serials.required = !!serialized;
   help.textContent = direction.value === 'in' ? 'Enter new unique serial numbers, one per line or separated by commas.' : 'Enter existing available serial numbers for this product, one per line or separated by commas.';
 }
 product.addEventListener('change', updateMode);
 direction.addEventListener('change', updateMode);
 updateMode();
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
