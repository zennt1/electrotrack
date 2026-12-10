<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/receiving.php';
require_role(['admin','warehouse']);
$self='/electrotrack/purchases/';

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_valid($_POST['csrf']??null)) { flash('Security check failed.','danger'); redirect($self); }
    $action=$_POST['action']??'';
    if ($action==='add') {
        $source=trim($_POST['source_name']??''); $pid=(int)($_POST['product_id']??0); $qty=(int)($_POST['quantity']??0);
        $cost=(float)($_POST['unit_cost']??-1); $date=$_POST['purchase_date']??date('Y-m-d');
        if($source===''||$pid<1||$qty<1||$cost<0||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)){flash('Enter a source, product, valid date, positive quantity, and non-negative unit cost.','danger');redirect($self);}
        $c=$pdo->prepare('SELECT COUNT(*) FROM products WHERE product_id=?');$c->execute([$pid]);
        if(!(int)$c->fetchColumn()){flash('Selected product was not found.','danger');redirect($self);}
        $q=$pdo->prepare('INSERT INTO purchase_records(source_name,source_contact,reference_no,purchase_date,product_id,quantity,received_quantity,unit_cost,notes,created_by) VALUES(?,?,?,?,?,?,0,?,?,?)');
        $q->execute([$source,trim($_POST['source_contact']??''),trim($_POST['reference_no']??''),$date,$pid,$qty,$cost,trim($_POST['notes']??''),(int)current_user()['user_id']]);
        flash('Purchase record saved. When the goods arrive, use Receive items on this record.'); redirect($self);
    }
    if ($action==='receive') {
        $purchaseId=(int)($_POST['purchase_id']??0); $qty=(int)($_POST['receive_quantity']??0); $uid=(int)current_user()['user_id'];
        $q=$pdo->prepare('SELECT pr.*,p.tracking_type,p.product_name FROM purchase_records pr JOIN products p ON p.product_id=pr.product_id WHERE pr.purchase_id=?');
        $q->execute([$purchaseId]); $pr=$q->fetch();
        if(!$pr){flash('Purchase record not found.','danger');redirect($self);}
        $remaining=(int)$pr['quantity']-(int)$pr['received_quantity'];
        if($remaining<=0){flash('This purchase is already fully received.','warning');redirect($self);}
        if($qty<1||$qty>$remaining){flash('Enter a receiving quantity between 1 and '.$remaining.'.','danger');redirect($self);}
        try {
            if($pr['tracking_type']==='serialized') {
                $serials=preg_split('/[\r\n,;]+/',(string)($_POST['serial_numbers']??''));
                $serials=array_values(array_filter(array_map('trim',$serials),fn($v)=>$v!==''));
                if(count($serials)!==$qty) throw new RuntimeException('Enter exactly '.$qty.' serial number(s) for this receipt.');
                post_stock_in($pdo,$uid,(int)$pr['product_id'],null,null,$serials);
                $u=$pdo->prepare('UPDATE purchase_records SET received_quantity=received_quantity+? WHERE purchase_id=? AND received_quantity+?<=quantity');
                $u->execute([$qty,$purchaseId,$qty]);
                if($u->rowCount()!==1) throw new RuntimeException('Purchase receiving quantity changed. Refresh and try again.');
            } else {
                $pdo->beginTransaction();
                $lock=$pdo->prepare('SELECT received_quantity,quantity FROM purchase_records WHERE purchase_id=? FOR UPDATE');$lock->execute([$purchaseId]);$locked=$lock->fetch();
                if(!$locked || (int)$locked['received_quantity']+$qty>(int)$locked['quantity']) throw new RuntimeException('The remaining purchase quantity changed. Refresh and try again.');
                $stock=$pdo->prepare('SELECT stock_quantity FROM products WHERE product_id=? FOR UPDATE');$stock->execute([(int)$pr['product_id']]);$before=(int)$stock->fetchColumn();$after=$before+$qty;
                $t=$pdo->prepare("INSERT INTO transactions(transaction_type,supplier_id,user_id,status,notes) VALUES('stock_in',NULL,?,'posted',?)");$t->execute([$uid,'Received against purchase #'.$purchaseId]);$tid=(int)$pdo->lastInsertId();
                $it=$pdo->prepare('INSERT INTO transaction_items(transaction_id,product_id,quantity,unit_price) VALUES(?,?,?,0)');$it->execute([$tid,(int)$pr['product_id'],$qty]);
                $pdo->prepare('UPDATE products SET stock_quantity=? WHERE product_id=?')->execute([$after,(int)$pr['product_id']]);
                $pdo->prepare('INSERT INTO stock_movements(transaction_id,product_id,user_id,quantity_change,stock_before,stock_after) VALUES(?,?,?,?,?,?)')->execute([$tid,(int)$pr['product_id'],$uid,$qty,$before,$after]);
                $pdo->prepare('UPDATE purchase_records SET received_quantity=received_quantity+? WHERE purchase_id=?')->execute([$qty,$purchaseId]);
                $pdo->commit();
            }
            flash($qty.' unit(s) received for '.$pr['product_name'].'. Inventory and stock movements updated.');
        } catch(Throwable $e) {
            if($pdo->inTransaction()) $pdo->rollBack();
            $msg=$e instanceof RuntimeException?$e->getMessage():'Receiving failed. No changes were saved.'; error_log($e->getMessage()); flash($msg,'danger');
        }
        redirect($self);
    }
    if($action==='delete') {
        require_role(['admin']); $id=(int)($_POST['purchase_id']??0);
        $q=$pdo->prepare('SELECT received_quantity FROM purchase_records WHERE purchase_id=?');$q->execute([$id]);$received=$q->fetchColumn();
        if($received===false){flash('Record not found.','warning');redirect($self);}
        if((int)$received>0){flash('A purchase with received items cannot be deleted; keep it for audit history.','danger');redirect($self);}
        $pdo->prepare('DELETE FROM purchase_records WHERE purchase_id=?')->execute([$id]);flash('Purchase record deleted.');redirect($self);
    }
    redirect($self);
}
$products=$pdo->query('SELECT product_id,product_name,brand,model,tracking_type FROM products ORDER BY product_name')->fetchAll();
$rows=$pdo->query('SELECT pr.*,p.product_name,p.brand,p.model,p.tracking_type,u.full_name FROM purchase_records pr JOIN products p ON p.product_id=pr.product_id JOIN users u ON u.user_id=pr.created_by ORDER BY pr.purchase_date DESC,pr.purchase_id DESC LIMIT 300')->fetchAll();
$total=$pdo->query('SELECT COALESCE(SUM(quantity*unit_cost),0) FROM purchase_records')->fetchColumn();
$pageTitle='Procurement';$active='purchases';require __DIR__.'/../includes/header.php';
?>
<div class="page-heading"><div><div class="eyebrow">PROCUREMENT</div><h1>Product sources &amp; purchase records</h1><p>Record where products come from, then receive purchased items directly into inventory with serial tracking and stock movement history.</p></div><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addPurchaseModal"><i class="bi bi-plus-lg me-1"></i>New purchase</button></div>
<div class="metric-grid mb-3"><div class="metric-card"><div class="metric-top">Purchase records</div><div class="metric-value"><?=count($rows)?></div><div class="metric-foot">Latest 300 records</div></div><div class="metric-card"><div class="metric-top">Recorded purchase value</div><div class="metric-value">₱<?=number_format((float)$total,2)?></div><div class="metric-foot">All saved purchase records</div></div></div>
<div class="modal fade" id="addPurchaseModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content"><form method="post"><div class="modal-header"><h5 class="modal-title">Create purchase record</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="add"><div class="row g-3">
<div class="col-md-4"><label class="form-label">Product source / company</label><input class="form-control" name="source_name" maxlength="180" placeholder="Manufacturer, wholesaler, importer..." required></div><div class="col-md-4"><label class="form-label">Source contact</label><input class="form-control" name="source_contact" maxlength="120"></div><div class="col-md-4"><label class="form-label">Purchase / invoice reference</label><input class="form-control" name="reference_no" maxlength="100"></div>
<div class="col-md-4"><label class="form-label">Purchase date</label><input type="date" class="form-control" name="purchase_date" value="<?=date('Y-m-d')?>" required></div><div class="col-md-4"><label class="form-label">Product</label><select class="form-select" name="product_id" required><option value="">Select product</option><?php foreach($products as $p):?><option value="<?=(int)$p['product_id']?>"><?=e($p['product_name'].' · '.$p['brand'].' '.$p['model'])?> (<?=e($p['tracking_type'])?>)</option><?php endforeach;?></select></div><div class="col-md-2"><label class="form-label">Quantity</label><input type="number" min="1" class="form-control" name="quantity" required></div><div class="col-md-2"><label class="form-label">Unit cost (₱)</label><input type="number" min="0" step="0.01" class="form-control" name="unit_cost" value="0" required></div><div class="col-12"><label class="form-label">Notes</label><input class="form-control" name="notes" maxlength="500"></div></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><i class="bi bi-save me-1"></i>Save purchase</button></div></form></div></div></div>
<div class="table-panel"><div class="panel-head"><h3>Purchase history</h3><small><?=count($rows)?> recent records</small></div><div class="table-responsive"><table class="table"><thead><tr><th>DATE</th><th>SOURCE</th><th>PRODUCT</th><th>REFERENCE</th><th>QTY</th><th>UNIT COST</th><th>TOTAL</th><th>RECEIVING STATUS</th><th>RECORDED BY</th><th>ACTIONS</th></tr></thead><tbody>
<?php foreach($rows as $r): $remaining=max(0,(int)$r['quantity']-(int)$r['received_quantity']);$status=$remaining===0?'Fully received':((int)$r['received_quantity']>0?'Partially received':'Pending'); ?>
<tr><td><?=e(date('M j, Y',strtotime($r['purchase_date'])))?></td><td><b><?=e($r['source_name'])?></b><div class="text-muted small"><?=e($r['source_contact']??'')?></div></td><td><?=e($r['product_name'].' · '.$r['brand'])?></td><td><?=e($r['reference_no']?:'—')?></td><td><?=number_format((int)$r['quantity'])?> <small class="text-muted">(received <?= (int)$r['received_quantity']?>)</small></td><td>₱<?=number_format((float)$r['unit_cost'],2)?></td><td>₱<?=number_format((float)$r['quantity']*(float)$r['unit_cost'],2)?></td><td><span class="status <?=$remaining===0?'available':((int)$r['received_quantity']>0?'':'low')?>"><?=e($status)?></span></td><td><?=e($r['full_name'])?></td><td class="text-nowrap">
<?php if($remaining>0): ?><button type="button" class="btn btn-sm btn-primary js-receive" data-bs-toggle="modal" data-bs-target="#receivePurchaseModal" data-id="<?=(int)$r['purchase_id']?>" data-name="<?=e($r['product_name'])?>" data-tracking="<?=e($r['tracking_type'])?>" data-remaining="<?=$remaining?>"><i class="bi bi-box-arrow-in-down me-1"></i>Receive items</button><?php else: ?><span class="text-muted small">Complete</span><?php endif; ?>
<?php if(current_user()['role']==='admin' && (int)$r['received_quantity']===0): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete this unreceived purchase record?')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="purchase_id" value="<?=(int)$r['purchase_id']?>"><button class="btn btn-sm btn-outline-danger" title="Delete purchase"><i class="bi bi-trash"></i></button></form><?php endif; ?></td></tr>
<?php endforeach;?><?php if(!$rows):?><tr><td colspan="10"><div class="empty-state">No purchase records yet. Create a purchase record to start tracking incoming goods.</div></td></tr><?php endif;?></tbody></table></div></div>
<div class="modal fade" id="receivePurchaseModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content"><form method="post"><div class="modal-header"><h5 class="modal-title">Receive purchased items</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="receive"><input type="hidden" name="purchase_id" id="receivePurchaseId"><p class="mb-3">Product: <strong id="receiveProductName"></strong> · Remaining: <strong id="receiveRemaining"></strong></p><div class="mb-3"><label class="form-label">Quantity received now</label><input type="number" class="form-control" min="1" name="receive_quantity" id="receiveQuantity" required></div><div class="mb-2" id="serialInputWrap"><label class="form-label">Serial numbers (one per line, or comma-separated)</label><textarea class="form-control" rows="5" name="serial_numbers" id="receiveSerials" placeholder="Scan or paste serial numbers, one per line"></textarea><div class="form-text">Enter exactly one unique serial number for each serialized unit being received.</div></div><div class="alert alert-info small mb-0">Confirming receipt updates available inventory and creates a stock movement record. Purchase quantities cannot be received beyond the amount ordered.</div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Confirm receipt</button></div></form></div></div></div>
<script>
document.querySelectorAll('.js-receive').forEach(btn=>btn.addEventListener('click',()=>{document.getElementById('receivePurchaseId').value=btn.dataset.id;document.getElementById('receiveProductName').textContent=btn.dataset.name;document.getElementById('receiveRemaining').textContent=btn.dataset.remaining;const qty=document.getElementById('receiveQuantity');qty.max=btn.dataset.remaining;qty.value=btn.dataset.remaining;const serial=btn.dataset.tracking==='serialized';document.getElementById('serialInputWrap').classList.toggle('d-none',!serial);document.getElementById('receiveSerials').required=serial;}));
</script>
<?php require __DIR__.'/../includes/footer.php'; ?>
