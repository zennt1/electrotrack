<?php
require_once __DIR__.'/../config/database.php'; require_once __DIR__.'/../config/app.php'; require_login();
$pageTitle='Inventory'; $active='products'; $self='/electrotrack/inventory/';
if ($_SERVER['REQUEST_METHOD']==='POST') {
 if (!csrf_valid($_POST['csrf']??null)) { flash('Security check failed. Please refresh and try again.','danger'); redirect($self); }
 require_role(['admin']);
 $ids=array_values(array_unique(array_filter(array_map('intval',$_POST['product_ids']??[]))));
 if (!$ids) { flash('Select at least one product.','warning'); redirect($self); }
 $removed=0; $kept=0;
 try { $pdo->beginTransaction();
  $find=$pdo->prepare("SELECT s.serial_id FROM serial_numbers s WHERE s.product_id=? AND s.status IN ('available','defective') AND NOT EXISTS (SELECT 1 FROM transaction_item_serials tis WHERE tis.serial_id=s.serial_id) AND NOT EXISTS (SELECT 1 FROM serial_movements sm WHERE sm.serial_id=s.serial_id)");
  $del=$pdo->prepare('DELETE FROM serial_numbers WHERE serial_id=?');
  foreach($ids as $id) { $find->execute([$id]); $units=$find->fetchAll(PDO::FETCH_COLUMN); foreach($units as $sid){$del->execute([(int)$sid]);$removed+=$del->rowCount();} $total=$pdo->prepare("SELECT COUNT(*) FROM serial_numbers WHERE product_id=? AND status IN ('available','defective')");$total->execute([$id]);$kept+=(int)$total->fetchColumn(); }
  $pdo->commit(); flash($removed.' inventory unit'.($removed===1?'':'s').' removed. '.$kept.' unit(s) retained because they have movement or transaction history.');
 } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); error_log($e->getMessage()); flash('Inventory could not be updated. No changes were saved.','danger'); }
 redirect($self);
}
$rows=$pdo->query("SELECT p.product_id,p.product_name,p.brand,p.model,p.tracking_type,p.minimum_stock,p.stock_quantity,COUNT(CASE WHEN s.status='available' THEN 1 END) available,COUNT(CASE WHEN s.status='sold' THEN 1 END) sold,COUNT(CASE WHEN s.status='defective' THEN 1 END) defective FROM products p LEFT JOIN serial_numbers s ON s.product_id=p.product_id GROUP BY p.product_id ORDER BY p.product_name")->fetchAll();
require __DIR__.'/../includes/header.php'; ?>
<div class="page-heading"><div><div class="eyebrow">WAREHOUSE</div><h1>Inventory</h1><p>Current stock position by product. Deletion removes eligible stock units only; product and sales history remain intact.</p></div><a href="/electrotrack/serials/" class="btn btn-primary btn-sm"><i class="bi bi-upc-scan me-1"></i>Receive product</a></div>
<?php $tab='inventory'; require __DIR__.'/../includes/product_tabs.php'; ?>
<div class="table-panel"><div class="panel-head"><h3>Stock overview</h3><?php if(current_user()['role']==='admin'): ?><button class="btn btn-outline-danger btn-sm" type="submit" form="inventoryBulk" onclick="return confirm('Remove eligible available and defective stock units for selected products? Historical units will be retained.')"><i class="bi bi-trash me-1"></i>Delete selected stock</button><?php endif; ?></div>
<form method="post" id="inventoryBulk"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><div class="table-responsive"><table class="table"><thead><tr><?php if(current_user()['role']==='admin'): ?><th><input type="checkbox" class="form-check-input" data-select-all="inventoryRows" aria-label="Select all"></th><?php endif; ?><th>PRODUCT</th><th>TRACKING</th><th>AVAILABLE</th><th>SOLD</th><th>DEFECTIVE</th><th>MINIMUM</th><th>STOCK STATUS</th></tr></thead><tbody><?php foreach($rows as $r): $low=($r['tracking_type']==='quantity'?(int)$r['stock_quantity']:(int)$r['available'])<=(int)$r['minimum_stock']; ?><tr><?php if(current_user()['role']==='admin'): ?><td><input class="form-check-input" type="checkbox" name="product_ids[]" value="<?= (int)$r['product_id'] ?>" data-row-select="inventoryRows"></td><?php endif; ?><td class="product-cell"><span class="product-thumb"><i class="bi bi-box"></i></span><?=e(trim($r['product_name'].' '.$r['brand'].' '.$r['model']))?></td><td><?=e(ucfirst($r['tracking_type']))?></td><td><?= $r['tracking_type']==='quantity'?(int)$r['stock_quantity']:(int)$r['available'] ?></td><td><?= (int)$r['sold'] ?></td><td><?= (int)$r['defective'] ?></td><td><?= (int)$r['minimum_stock'] ?></td><td><span class="status <?=$low?'low':'available'?>"><?=$low?'Low stock':'Healthy'?></span></td></tr><?php endforeach; ?><?php if(!$rows): ?><tr><td colspan="8"><div class="empty-state">Add products to see inventory.</div></td></tr><?php endif; ?></tbody></table></div></form></div>
<?php require __DIR__.'/../includes/footer.php'; ?>
