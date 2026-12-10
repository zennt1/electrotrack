<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_login();
$pageTitle = 'Products';
$active = 'products';
$role = current_user()['role'];
$canManage = in_array($role, ['admin', 'warehouse'], true);   // add and edit
$canRemove = $role === 'admin';                               // remove

/** Trims a text value. Returns null for empty, false when invalid (too long or control characters). */
function clean_code($v, int $max) {
    $v = trim((string)$v);
    if ($v === '') return null;
    if (strlen($v) > $max || preg_match('/[\x00-\x1F]/', $v)) return false;
    return $v;
}
$self = '/electrotrack/products/';
$trackingTypes = ['serialized', 'quantity'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) { http_response_code(403); exit('Access denied.'); }
    if (!csrf_valid($_POST['csrf'] ?? null)) { flash('Security check failed. Please try again.', 'danger'); redirect($self); }
    $action = $_POST['action'] ?? 'add';

    /* ---------- add one product ---------- */
    if ($action === 'add') {
        $name = trim($_POST['product_name'] ?? '');
        $barcode = clean_code($_POST['barcode'] ?? '', 50);
        $prefix = clean_code($_POST['serial_prefix'] ?? '', 40);
        $price = (float)($_POST['price'] ?? 0);
        $min = (int)($_POST['minimum_stock'] ?? 5);
        $tracking = in_array($_POST['tracking_type'] ?? '', $trackingTypes, true) ? $_POST['tracking_type'] : 'serialized';
        $problem = null;
        if ($name === '') $problem = 'Product name is required.';
        elseif ($barcode === false || $prefix === false) $problem = 'Barcode or serial prefix is too long or has invalid characters.';
        elseif ($price < 0 || $min < 0) $problem = 'Price and minimum stock cannot be negative.';
        if (!$problem && $barcode !== null) {
            $d = $pdo->prepare("SELECT product_name FROM products WHERE barcode=? LIMIT 1");
            $d->execute([$barcode]);
            if ($n = $d->fetchColumn()) $problem = "That barcode is already used by $n.";
        }
        if ($problem) { flash($problem, 'danger'); redirect($self); }
        $pdo->prepare("INSERT INTO products(category_id,product_name,brand,model,barcode,serial_prefix,tracking_type,price,minimum_stock) VALUES(?,?,?,?,?,?,?,?,?)")
            ->execute([($_POST['category_id'] ?? '') ?: null, $name, trim($_POST['brand'] ?? ''), trim($_POST['model'] ?? ''), $barcode, $prefix, $tracking, $price, $min]);
        flash('Product added successfully.');
        redirect($self);
    }

    /* ---------- save every edited row at once ---------- */
    if ($action === 'save_all') {
        $data = $_POST['p'] ?? [];
        $current = [];
        foreach ($pdo->query("SELECT * FROM products") as $r) $current[(int)$r['product_id']] = $r;
        $errors = []; $updates = []; $seenBarcodes = [];
        foreach ((is_array($data) ? $data : []) as $id => $f) {
            $id = (int)$id;
            if (!isset($current[$id]) || !is_array($f)) continue;
            $label = $current[$id]['product_name'];
            $name = trim((string)($f['product_name'] ?? ''));
            $barcode = clean_code($f['barcode'] ?? '', 50);
            $prefix = clean_code($f['serial_prefix'] ?? '', 40);
            $price = (float)($f['price'] ?? 0);
            $min = (int)($f['minimum_stock'] ?? 0);
            $cat = ($f['category_id'] ?? '') !== '' ? (int)$f['category_id'] : null;
            if ($name === '') { $errors[] = "A product name cannot be empty (was: $label)."; continue; }
            if ($barcode === false || $prefix === false) { $errors[] = "$label: barcode or serial prefix is too long or invalid."; continue; }
            if ($price < 0 || $min < 0) { $errors[] = "$label: price and minimum stock cannot be negative."; continue; }
            if ($barcode !== null) {
                $key = strtolower($barcode);
                if (isset($seenBarcodes[$key])) { $errors[] = "$label: barcode $barcode is used twice in this edit."; continue; }
                $seenBarcodes[$key] = true;
                $d = $pdo->prepare("SELECT product_name FROM products WHERE barcode=? AND product_id<>? LIMIT 1");
                $d->execute([$barcode, $id]);
                if ($n = $d->fetchColumn()) { $errors[] = "$label: barcode $barcode already belongs to $n."; continue; }
            }
            $new = [$cat, $name, trim((string)($f['brand'] ?? '')), trim((string)($f['model'] ?? '')), $barcode, $prefix, $price, $min];
            $c = $current[$id];
            $old = [$c['category_id'] !== null ? (int)$c['category_id'] : null, $c['product_name'], (string)$c['brand'], (string)$c['model'],
                    $c['barcode'] !== null && $c['barcode'] !== '' ? $c['barcode'] : null, $c['serial_prefix'] !== null && $c['serial_prefix'] !== '' ? $c['serial_prefix'] : null,
                    (float)$c['price'], (int)$c['minimum_stock']];
            if ($new != $old) $updates[$id] = $new;
        }
        if ($errors) {
            $_SESSION['edit_old'] = $data;                       // keep what was typed so nothing is lost
            flash(implode(' ', array_slice($errors, 0, 3)) . (count($errors) > 3 ? ' (and ' . (count($errors) - 3) . ' more)' : ''), 'danger');
            redirect($self);
        }
        if (!$updates) { flash('No changes to save.', 'secondary'); redirect($self); }
        try {
            $pdo->beginTransaction();
            $u = $pdo->prepare("UPDATE products SET category_id=?,product_name=?,brand=?,model=?,barcode=?,serial_prefix=?,price=?,minimum_stock=? WHERE product_id=?");
            foreach ($updates as $id => $v) $u->execute([...$v, $id]);
            $pdo->commit();
            flash(count($updates) . ' product' . (count($updates) === 1 ? '' : 's') . ' updated.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($e->getMessage());
            flash('Could not save the changes. Nothing was changed.', 'danger');
        }
        redirect($self);
    }

    /* ---------- bulk remove products with no stock or transaction history ---------- */
    if ($action === 'bulk_delete') {
        if (!$canRemove) { flash('Only an admin can remove products.', 'danger'); redirect($self); }
        $ids = array_values(array_unique(array_filter(array_map('intval', $_POST['product_ids'] ?? []))));
        if (!$ids) { flash('Select at least one product to remove.', 'warning'); redirect($self); }
        $removed = 0; $blocked = [];
        foreach ($ids as $id) {
            $q = $pdo->prepare('SELECT product_name,stock_quantity FROM products WHERE product_id=?'); $q->execute([$id]); $productRow = $q->fetch(); $name = $productRow['product_name'] ?? false;
            if ($name === false) continue;
            $q = $pdo->prepare('SELECT (SELECT COUNT(*) FROM serial_numbers WHERE product_id=?)+(SELECT COUNT(*) FROM transaction_items WHERE product_id=?)+(SELECT COUNT(*) FROM stock_movements WHERE product_id=?)'); $q->execute([$id,$id,$id]);
            $history = (int)$q->fetchColumn();
            $q = $pdo->prepare("SELECT COUNT(*) FROM scan_sessions WHERE product_id=? AND status='open'"); $q->execute([$id]); $open = (int)$q->fetchColumn();
            if ($history || $open || (int)($productRow['stock_quantity'] ?? 0)>0) { $blocked[] = $name; continue; }
            try { $pdo->prepare('DELETE FROM scan_sessions WHERE product_id=?')->execute([$id]); $d=$pdo->prepare('DELETE FROM products WHERE product_id=?'); $d->execute([$id]); $removed += $d->rowCount(); }
            catch (Throwable $e) { error_log($e->getMessage()); $blocked[] = $name; }
        }
        $message = $removed . ' product' . ($removed===1?'':'s') . ' removed successfully.';
        if ($blocked) $message .= ' Retained because stock, transaction, or receiving history exists: ' . implode(', ', array_slice($blocked,0,5)) . '.';
        flash($message, $blocked ? 'warning' : 'success'); redirect($self);
    }

    /* ---------- remove one product (only if it has no stock history) ---------- */
    if ($action === 'delete') {
        if (!$canRemove) { flash('Only an admin can remove products.', 'danger'); redirect($self); }
        $id = (int)($_POST['product_id'] ?? 0);
        $p = $pdo->prepare("SELECT product_name FROM products WHERE product_id=?");
        $p->execute([$id]);
        $name = $p->fetchColumn();
        if ($name === false) { flash('That product no longer exists.', 'danger'); redirect($self); }
        $units = (int)$pdo->query("SELECT COUNT(*) FROM serial_numbers WHERE product_id=$id")->fetchColumn();
        $quantityStock = (int)$pdo->query("SELECT stock_quantity FROM products WHERE product_id=$id")->fetchColumn();
        $moves = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM transaction_items WHERE product_id=$id)+(SELECT COUNT(*) FROM stock_movements WHERE product_id=$id)")->fetchColumn();
        $open = 0;
        try { $open = (int)$pdo->query("SELECT COUNT(*) FROM scan_sessions WHERE product_id=$id AND status='open'")->fetchColumn(); } catch (Throwable $e) {}
        if ($units > 0 || $moves > 0 || $quantityStock > 0) {
            flash("$name cannot be removed because it has $units registered unit" . ($units === 1 ? '' : 's') . " and stock history. Products with stock or history are kept so your records stay accurate.", 'danger');
        } elseif ($open > 0) {
            flash("$name is being received right now. Finish or cancel that receiving session first.", 'danger');
        } else {
            try {
                try { $pdo->prepare("DELETE FROM scan_sessions WHERE product_id=?")->execute([$id]); } catch (Throwable $e) {}
                $pdo->prepare("DELETE FROM products WHERE product_id=?")->execute([$id]);
                flash("$name was removed.");
            } catch (Throwable $e) {
                error_log($e->getMessage());
                flash('Could not remove that product.', 'danger');
            }
        }
        redirect($self);
    }
    redirect($self);
}

$oldEdit = $_SESSION['edit_old'] ?? null;
unset($_SESSION['edit_old']);
$categories = $pdo->query("SELECT * FROM categories ORDER BY category_name")->fetchAll();
$rows = $pdo->query("SELECT p.*,c.category_name,
    (SELECT COUNT(*) FROM serial_numbers s WHERE s.product_id=p.product_id AND s.status='available') available,
    (SELECT pr.source_name FROM purchase_records pr WHERE pr.product_id=p.product_id ORDER BY pr.purchase_date DESC,pr.purchase_id DESC LIMIT 1) latest_source
    FROM products p LEFT JOIN categories c ON c.category_id=p.category_id ORDER BY p.product_id DESC")->fetchAll();

$purchaseHistory = [];
foreach ($pdo->query("SELECT pr.purchase_id,pr.product_id,pr.source_name,pr.source_contact,pr.reference_no,pr.purchase_date,pr.quantity,pr.received_quantity,pr.unit_cost,pr.notes,u.full_name
    FROM purchase_records pr LEFT JOIN users u ON u.user_id=pr.created_by ORDER BY pr.purchase_date DESC,pr.purchase_id DESC") as $pr) {
    $purchaseHistory[(int)$pr['product_id']][] = $pr;
}
$movementHistory = [];
foreach ($pdo->query("SELECT sm.product_id,sm.quantity_change,sm.stock_before,sm.stock_after,sm.movement_date,t.transaction_type,t.status,t.notes,u.full_name
    FROM stock_movements sm LEFT JOIN transactions t ON t.transaction_id=sm.transaction_id LEFT JOIN users u ON u.user_id=sm.user_id
    ORDER BY sm.movement_date DESC") as $sm) {
    $movementHistory[(int)$sm['product_id']][] = $sm;
}
$val = fn(array $r, string $f) => $oldEdit[$r['product_id']][$f] ?? ($r[$f] ?? '');
require __DIR__.'/../includes/header.php';
?>
<style>
  .prod-table:not(.editing) .e{display:none}
  .prod-table.editing .v{display:none}
  .prod-scroll{overflow-x:auto}
  .prod-table{min-width:1100px}
  .prod-table.editing{min-width:1500px}
  .prod-table td{vertical-align:middle}
  .prod-table .e .form-control,.prod-table .e .form-select{font-size:13px;padding:3px 6px;min-width:130px}
  .prod-table .e.wide .form-control{min-width:200px}
  .prod-table .e.narrow .form-control{min-width:70px;max-width:90px}
  .prod-table .code-cell .e .form-control{min-width:140px}
  .prod-table td .e .form-select{min-width:160px}
  .code-cell{font-family:ui-monospace,Consolas,monospace;font-size:12px}
</style>
<div class="page-heading"><div><div class="eyebrow">CATALOG</div><h1>Products</h1><p>Manage electronics models and inventory tracking settings.</p></div></div>
<?php $tab = 'products'; require __DIR__.'/../includes/product_tabs.php'; ?>

<?php if ($canManage): ?>
<div class="modal fade" id="addProductModal" tabindex="-1" aria-labelledby="addProductModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header"><div><div class="eyebrow">PRODUCT CATALOG</div><h5 class="modal-title" id="addProductModalLabel">Add new product</h5></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <form method="post"><div class="modal-body"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add">
      <div class="row g-3">
        <div class="col-md-6"><label class="form-label">Product name <span class="text-danger">*</span></label><input name="product_name" class="form-control" required maxlength="150" placeholder="e.g. Laptop"></div>
        <div class="col-md-3"><label class="form-label">Brand</label><input name="brand" class="form-control" maxlength="100" placeholder="e.g. Lenovo"></div>
        <div class="col-md-3"><label class="form-label">Model</label><input name="model" class="form-control" maxlength="100" placeholder="Model number"></div>
        <div class="col-md-6"><label class="form-label">Category</label><select name="category_id" class="form-select"><option value="">Uncategorized</option><?php foreach ($categories as $c): ?><option value="<?= (int)$c['category_id'] ?>"><?= e($c['category_name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-6"><label class="form-label">Product barcode (EAN/UPC)</label><input name="barcode" class="form-control" maxlength="50" placeholder="Optional barcode" autocomplete="off"></div>
        <div class="col-md-4"><label class="form-label">Serial prefix</label><input name="serial_prefix" class="form-control" maxlength="40" placeholder="Optional, e.g. PF" autocomplete="off"></div>
        <div class="col-md-4"><label class="form-label">Tracking type</label><select name="tracking_type" class="form-select"><option value="serialized">Serialized</option><option value="quantity">Quantity</option></select></div>
        <div class="col-md-4"><label class="form-label">Selling price (₱)</label><input name="price" type="number" step="0.01" min="0" class="form-control" value="0"></div>
        <div class="col-md-4"><label class="form-label">Minimum stock</label><input name="minimum_stock" type="number" min="0" class="form-control" value="5"></div>
      </div><div class="form-text mt-3">Products with a barcode can be verified during receiving. A serial prefix validates scanned serial numbers.</div>
    </div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Save product</button></div></form>
  </div></div>
</div>
<?php endif; ?>

<div class="table-panel">
  <div class="panel-head"><h3>Product catalog</h3>
    <div class="d-flex align-items-center gap-2 flex-wrap">
      <small><?= count($rows) ?> products</small><?php if ($canRemove): ?><button class="btn btn-outline-danger btn-sm" type="button" id="bulkDeleteBtn"><i class="bi bi-trash me-1"></i>Delete selected</button><?php endif; ?>
      <?php if ($canManage): ?>
      <span id="viewButtons" class="d-flex gap-2">
        <?php if ($rows): ?><button class="btn btn-outline-primary btn-sm" type="button" id="editBtn"><i class="bi bi-pencil-square me-1"></i>Edit</button><?php endif; ?>
        <button class="btn btn-primary btn-sm" type="button" data-bs-toggle="modal" data-bs-target="#addProductModal"><i class="bi bi-plus-lg me-1"></i>Add product</button>
      </span>
      <span id="editButtons" class="d-none gap-2">
        <button class="btn btn-success btn-sm" type="submit" form="editForm"><i class="bi bi-check2 me-1"></i>Save all changes</button>
        <button class="btn btn-light btn-sm" type="button" id="cancelBtn">Cancel</button>
      </span>
      <?php endif; ?>
    </div>
  </div>
  <form method="post" id="editForm">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_all">
  <div class="prod-scroll"><table class="table prod-table" id="prodTable"><thead><tr>
    <?php if ($canRemove): ?><th><input type="checkbox" class="form-check-input" data-select-all="productRows" aria-label="Select all"></th><?php endif; ?><th>PRODUCT</th><th>SOURCE</th><th>CATEGORY</th><th>BRAND</th><th>MODEL</th><th>BARCODE</th><th>SERIAL PREFIX</th><th>TRACKING</th><th>AVAILABLE</th><th>MIN. STOCK</th><th>PRICE</th><?php if ($canRemove): ?><th></th><?php endif; ?>
  </tr></thead><tbody>
  <?php foreach ($rows as $r): $id = (int)$r['product_id']; ?><tr>
    <?php if ($canRemove): ?><td><input class="form-check-input" type="checkbox" name="product_ids[]" value="<?= $id ?>" form="productBulk" data-row-select="productRows"></td><?php endif; ?>
    <td><div class="product-cell"><span class="product-thumb"><?php if(!empty($r['image_path'])):?><img src="/electrotrack/<?=e($r['image_path'])?>" alt="" style="width:100%;height:100%;object-fit:contain"><?php else:?><i class="bi bi-laptop"></i><?php endif;?></span>
      <span class="v"><?= e($r['product_name']) ?></span>
      <span class="e wide"><input class="form-control" name="p[<?= $id ?>][product_name]" value="<?= e($val($r, 'product_name')) ?>" required></span></div></td>
    <td><span class="small"><?= e($r['latest_source'] ?: 'Not recorded') ?></span></td>
    <td><span class="v"><?= e($r['category_name'] ?? '—') ?></span>
      <span class="e"><select class="form-select" name="p[<?= $id ?>][category_id]"><option value="">Uncategorized</option>
        <?php $selCat = (string)$val($r, 'category_id'); foreach ($categories as $c): ?><option value="<?= (int)$c['category_id'] ?>" <?= $selCat === (string)$c['category_id'] ? 'selected' : '' ?>><?= e($c['category_name']) ?></option><?php endforeach; ?></select></span></td>
    <td><span class="v"><?= e($r['brand'] ?: '—') ?></span><span class="e"><input class="form-control" name="p[<?= $id ?>][brand]" value="<?= e($val($r, 'brand')) ?>"></span></td>
    <td><span class="v"><?= e($r['model'] ?: '—') ?></span><span class="e"><input class="form-control" name="p[<?= $id ?>][model]" value="<?= e($val($r, 'model')) ?>"></span></td>
    <td class="code-cell"><span class="v"><?= e($r['barcode'] ?: '—') ?></span><span class="e"><input class="form-control" name="p[<?= $id ?>][barcode]" value="<?= e($val($r, 'barcode')) ?>" autocomplete="off"></span></td>
    <td class="code-cell"><span class="v"><?= e($r['serial_prefix'] ?: '—') ?></span><span class="e"><input class="form-control" name="p[<?= $id ?>][serial_prefix]" value="<?= e($val($r, 'serial_prefix')) ?>" autocomplete="off"></span></td>
    <td><?= e(ucfirst($r['tracking_type'])) ?></td>
    <td><span class="fw-semibold"><?= $r['tracking_type']==='quantity' ? (int)$r['stock_quantity'] : (int)$r['available'] ?></span> <?php $currentStock=$r['tracking_type']==='quantity'?(int)$r['stock_quantity']:(int)$r['available']; if($currentStock <= (int)$r['minimum_stock']): ?><span class="badge text-bg-warning ms-1">Low stock</span><?php endif; ?></td>
    <td><span class="v"><?= (int)$r['minimum_stock'] ?></span><span class="e narrow"><input class="form-control" type="number" min="0" name="p[<?= $id ?>][minimum_stock]" value="<?= e((string)$val($r, 'minimum_stock')) ?>"></span></td>
    <td><span class="v">₱<?= number_format((float)$r['price'], 2) ?></span><span class="e"><input class="form-control" type="number" step="0.01" min="0" name="p[<?= $id ?>][price]" value="<?= e((string)$val($r, 'price')) ?>"></span></td>
    <td class="text-center"><button type="button" class="btn btn-sm btn-outline-primary js-history" title="Product history" data-id="<?= $id ?>" data-name="<?= e($r['product_name']) ?>" data-purchases="<?= e(json_encode($purchaseHistory[$id] ?? [], JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP)) ?>" data-movements="<?= e(json_encode($movementHistory[$id] ?? [], JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP)) ?>"><i class="bi bi-clock-history"></i></button></td>
    <?php if ($canRemove): ?><td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger js-remove" data-id="<?= $id ?>" data-name="<?= e($r['product_name']) ?>" title="Remove product"><i class="bi bi-trash"></i></button></td><?php endif; ?>
  </tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="13"><div class="empty-state">No products yet. Add your first product using the Add product button.<?php if ($role === 'admin'): ?> Or <a href="/electrotrack/admin/demo.php">load demo products</a> to try the system.<?php endif; ?></div></td></tr><?php endif; ?>
  </tbody></table></div>
  </form>
</div>

<?php if ($canRemove): ?>
<form method="post" id="productBulk" class="d-none"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="bulk_delete"></form>
<div class="modal fade" id="bulkDeleteModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h5 class="modal-title">Delete selected products?</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body">Selected products with stock, serial numbers, sales, or stock movement history will be retained.</div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="confirmBulkDelete">Continue</button></div></div></div></div>
<form method="post" id="delForm" class="d-none">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="product_id" id="delId">
</form>
<?php endif; ?>

<?php if ($canRemove): ?>
<div class="modal fade" id="deleteProductModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h5 class="modal-title">Confirm product removal</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body">Are you sure you want to remove <strong id="deleteProductName">this product</strong>? Products linked to serial numbers, sales, or stock movements will be protected.</div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="confirmProductDelete">Remove product</button></div></div></div></div>
<?php endif; ?>

<div class="modal fade" id="productHistoryModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
<div class="modal-header"><div><div class="eyebrow">PRODUCT RECORD</div><h5 class="modal-title">Product history · <span id="historyProductName"></span></h5></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
<div class="modal-body">
<h6 class="mb-2">Purchase sources</h6><div class="table-responsive mb-4"><table class="table table-sm"><thead><tr><th>DATE</th><th>SOURCE</th><th>CONTACT</th><th>REFERENCE</th><th>QTY</th><th>RECEIVED</th><th>UNIT COST</th><th>RECORDED BY</th></tr></thead><tbody id="historyPurchases"></tbody></table></div>
<h6 class="mb-2">Stock movement history</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>DATE</th><th>TYPE</th><th>CHANGE</th><th>BEFORE</th><th>AFTER</th><th>RECORDED BY</th><th>NOTES</th></tr></thead><tbody id="historyMovements"></tbody></table></div>
</div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<script>
(function () {
  const table = document.getElementById('prodTable'), viewB = document.getElementById('viewButtons'), editB = document.getElementById('editButtons');
  function setEdit(on) {
    if (!viewB) return;
    table.classList.toggle('editing', on);
    viewB.classList.toggle('d-none', on); viewB.classList.toggle('d-flex', !on);
    editB.classList.toggle('d-none', !on); editB.classList.toggle('d-flex', on);
  }
  const eb = document.getElementById('editBtn'); if (eb) eb.addEventListener('click', () => setEdit(true));
  const cb = document.getElementById('cancelBtn'); if (cb) cb.addEventListener('click', () => location.reload());
  document.querySelectorAll('.js-remove').forEach(b => b.addEventListener('click', () => {
    const id=document.getElementById('delId'); id.value=b.dataset.id; const label=document.getElementById('deleteProductName'); if(label) label.textContent=b.dataset.name; const modalEl=document.getElementById('deleteProductModal'); if(window.bootstrap && modalEl){bootstrap.Modal.getOrCreateInstance(modalEl).show();} else if(confirm('Remove '+b.dataset.name+'? Products with history will be retained.')) document.getElementById('delForm').submit();
  }));
  const confirmDelete=document.getElementById('confirmProductDelete'); if(confirmDelete) confirmDelete.addEventListener('click',()=>document.getElementById('delForm').submit());
  const bulkBtn=document.getElementById('bulkDeleteBtn'), bulkModal=document.getElementById('bulkDeleteModal'); if(bulkBtn && bulkModal) bulkBtn.addEventListener('click',()=>{if(!document.querySelector('[data-row-select=productRows]:checked')){alert('Select at least one product first.');return;} bootstrap.Modal.getOrCreateInstance(bulkModal).show();});
  const confirmBulk=document.getElementById('confirmBulkDelete'); if(confirmBulk) confirmBulk.addEventListener('click',()=>document.getElementById('productBulk').submit());
  document.querySelectorAll('.js-history').forEach(btn=>btn.addEventListener('click',()=>{
    document.getElementById('historyProductName').textContent=btn.dataset.name;
    const purchases=JSON.parse(btn.dataset.purchases||'[]'), movements=JSON.parse(btn.dataset.movements||'[]');
    const esc=v=>String(v??'—').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const pbody=document.getElementById('historyPurchases'), mbody=document.getElementById('historyMovements');
    pbody.innerHTML=purchases.length?purchases.map(x=>`<tr><td>${esc(x.purchase_date)}</td><td>${esc(x.source_name)}</td><td>${esc(x.source_contact)}</td><td>${esc(x.reference_no)}</td><td>${esc(x.quantity)}</td><td>${esc(x.received_quantity)}</td><td>₱${Number(x.unit_cost||0).toFixed(2)}</td><td>${esc(x.full_name)}</td></tr>`).join(''):'<tr><td colspan="8" class="text-center text-muted">No purchase source records yet.</td></tr>';
    mbody.innerHTML=movements.length?movements.map(x=>`<tr><td>${esc(x.movement_date)}</td><td>${esc(x.transaction_type)}</td><td>${Number(x.quantity_change)>0?'+':''}${esc(x.quantity_change)}</td><td>${esc(x.stock_before)}</td><td>${esc(x.stock_after)}</td><td>${esc(x.full_name)}</td><td>${esc(x.notes)}</td></tr>`).join(''):'<tr><td colspan="7" class="text-center text-muted">No stock movements recorded yet.</td></tr>';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('productHistoryModal')).show();
  }));
  <?php if ($oldEdit): ?>setEdit(true);<?php endif; ?>
})();
</script>
<?php require __DIR__.'/../includes/footer.php'; ?>
