<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_role(['admin','sales']);
$pageTitle='Order requests'; $active='orders'; $selected=(int)($_GET['order_id']??0); $staff=current_user();

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_valid($_POST['csrf']??null)) { flash('Your session expired. Please try again.','danger'); redirect('/electrotrack/admin/customer_orders.php'); }
    $id=(int)($_POST['order_id']??0); $action=(string)($_POST['action']??'');
    $exists=$pdo->prepare('SELECT order_id FROM customer_orders WHERE order_id=?'); $exists->execute([$id]);
    if (!$exists->fetchColumn()) { flash('Order not found.','danger'); redirect('/electrotrack/admin/customer_orders.php'); }

    if ($action==='approve') {
        try {
            $pdo->beginTransaction();
            $oq=$pdo->prepare('SELECT * FROM customer_orders WHERE order_id=? FOR UPDATE'); $oq->execute([$id]); $order=$oq->fetch();
            if (!$order || $order['status']!=='pending' || (int)($order['inventory_deducted']??0)===1) throw new RuntimeException('This order has already been reviewed.');
            $itemsQ=$pdo->prepare('SELECT oi.product_id,oi.quantity,oi.unit_price,p.product_name,p.tracking_type FROM customer_order_items oi JOIN products p ON p.product_id=oi.product_id WHERE oi.order_id=? ORDER BY oi.product_id');
            $itemsQ->execute([$id]); $items=$itemsQ->fetchAll();
            if (!$items) throw new RuntimeException('This order has no products.');

            $tx=$pdo->prepare("INSERT INTO transactions(transaction_type,customer_id,user_id,status,notes) VALUES('sale',?,?,'posted',?)");
            $tx->execute([(int)$order['customer_id'],(int)$staff['user_id'],'Customer order #'.str_pad((string)$id,6,'0',STR_PAD_LEFT).' approved']);
            $transactionId=(int)$pdo->lastInsertId();
            $itemInsert=$pdo->prepare('INSERT INTO transaction_items(transaction_id,product_id,quantity,unit_price) VALUES(?,?,?,?)');
            $stockMove=$pdo->prepare('INSERT INTO stock_movements(transaction_id,product_id,user_id,quantity_change,stock_before,stock_after) VALUES(?,?,?,?,?,?)');
            $serialUpdate=$pdo->prepare("UPDATE serial_numbers SET status='sold' WHERE serial_id=? AND status='available'");
            $serialLink=$pdo->prepare('INSERT INTO transaction_item_serials(item_id,serial_id) VALUES(?,?)');
            $serialMove=$pdo->prepare("INSERT INTO serial_movements(serial_id,transaction_id,previous_status,new_status) VALUES(?,?,'available','sold')");

            foreach ($items as $item) {
                $productQ=$pdo->prepare('SELECT product_id,product_name,tracking_type,stock_quantity FROM products WHERE product_id=? FOR UPDATE');
                $productQ->execute([(int)$item['product_id']]); $product=$productQ->fetch();
                if (!$product) throw new RuntimeException('A product in this order no longer exists.');
                $qty=(int)$item['quantity'];
                if ($qty<1) throw new RuntimeException('An order contains an invalid quantity.');
                $itemInsert->execute([$transactionId,(int)$product['product_id'],$qty,(float)$item['unit_price']]);
                $transactionItemId=(int)$pdo->lastInsertId();

                if ($product['tracking_type']==='quantity') {
                    $before=(int)$product['stock_quantity'];
                    if ($before<$qty) throw new RuntimeException('Insufficient stock for '.$product['product_name'].'. Available: '.$before.', requested: '.$qty.'.');
                    $upd=$pdo->prepare('UPDATE products SET stock_quantity=stock_quantity-? WHERE product_id=? AND stock_quantity>=?');
                    $upd->execute([$qty,(int)$product['product_id'],$qty]);
                    if ($upd->rowCount()!==1) throw new RuntimeException('Stock changed while this order was being approved. Please retry.');
                    $stockMove->execute([$transactionId,(int)$product['product_id'],(int)$staff['user_id'],-$qty,$before,$before-$qty]);
                } else {
                    $beforeQ=$pdo->prepare("SELECT COUNT(*) FROM serial_numbers WHERE product_id=? AND status='available'");
                    $beforeQ->execute([(int)$product['product_id']]); $before=(int)$beforeQ->fetchColumn();
                    $serialQ=$pdo->prepare("SELECT serial_id FROM serial_numbers WHERE product_id=? AND status='available' ORDER BY serial_id LIMIT {$qty} FOR UPDATE");
                    $serialQ->execute([(int)$product['product_id']]); $serialIds=$serialQ->fetchAll(PDO::FETCH_COLUMN);
                    if (count($serialIds)!==$qty) throw new RuntimeException('Not enough available serialized units for '.$product['product_name'].'. Available: '.count($serialIds).', requested: '.$qty.'.');
                    foreach ($serialIds as $serialId) {
                        $serialUpdate->execute([(int)$serialId]);
                        if ($serialUpdate->rowCount()!==1) throw new RuntimeException('A serialized unit is no longer available. Please retry.');
                        $serialLink->execute([$transactionItemId,(int)$serialId]);
                        $serialMove->execute([(int)$serialId,$transactionId]);
                    }
                    $stockMove->execute([$transactionId,(int)$product['product_id'],(int)$staff['user_id'],-$qty,$before,$before-$qty]);
                }
            }
            $save=$pdo->prepare("UPDATE customer_orders SET status='approved',approved_by=?,approved_at=NOW(),inventory_deducted=1,transaction_id=? WHERE order_id=? AND status='pending' AND inventory_deducted=0");
            $save->execute([(int)$staff['user_id'],$transactionId,$id]);
            if ($save->rowCount()!==1) throw new RuntimeException('The order could not be approved because its status changed.');
            $pdo->commit();
            require_once __DIR__.'/../portal_common.php';
            try { notify_customer_portal($pdo,(int)$order['customer_id'],'order-approved-'.$id,'Your order was approved','Your order #'.str_pad((string)$id,6,'0',STR_PAD_LEFT).' has been approved. Inventory has been updated.','/electrotrack/customer/order_status.php?order_id='.$id); }
            catch (Throwable $notifyError) { error_log('Customer approval notification #'.$id.': '.$notifyError->getMessage()); }
            flash('Order approved. Inventory was deducted and the sale was recorded.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof RuntimeException) flash('Order not approved. '.$e->getMessage(),'danger');
            else { error_log('Customer order approval #'.$id.': '.$e->getMessage()); flash('Order could not be approved because of a system error. No inventory was changed.','danger'); }
        }
    } elseif ($action==='reject') {
        $reason=trim((string)($_POST['rejection_reason']??''));
        try {
            $pdo->beginTransaction();
            $q=$pdo->prepare("UPDATE customer_orders SET status='rejected',rejected_by=?,rejected_at=NOW(),rejection_reason=? WHERE order_id=? AND status='pending' AND inventory_deducted=0");
            $q->execute([(int)$staff['user_id'],$reason!==''?mb_substr($reason,0,500):null,$id]);
            if ($q->rowCount()!==1) throw new RuntimeException('This order has already been reviewed.');
            $customerQ=$pdo->prepare('SELECT customer_id FROM customer_orders WHERE order_id=?'); $customerQ->execute([$id]); $customerId=(int)$customerQ->fetchColumn();
            $pdo->commit();
            require_once __DIR__.'/../portal_common.php';
            $msg='Your order #'.str_pad((string)$id,6,'0',STR_PAD_LEFT).' was rejected.'.($reason!==''?' Reason: '.$reason:'');
            try { notify_customer_portal($pdo,$customerId,'order-rejected-'.$id,'Your order was rejected',$msg,'/electrotrack/customer/order_status.php?order_id='.$id); }
            catch (Throwable $notifyError) { error_log('Customer rejection notification #'.$id.': '.$notifyError->getMessage()); }
            flash('Order rejected. Inventory was not changed.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof RuntimeException) flash($e->getMessage(),'danger');
            else { error_log('Customer order rejection #'.$id.': '.$e->getMessage()); flash('Order could not be rejected. Please try again.','danger'); }
        }
    } elseif ($action==='status') {
        $status=(string)($_POST['status']??'');
        if (!in_array($status,['processing','completed'],true)) flash('Only approved orders can move to processing or completed.','danger');
        else {
            $q=$pdo->prepare("UPDATE customer_orders SET status=? WHERE order_id=? AND status IN ('approved','processing') AND inventory_deducted=1"); $q->execute([$status,$id]);
            if ($q->rowCount()) {
                $c=$pdo->prepare('SELECT customer_id FROM customer_orders WHERE order_id=?'); $c->execute([$id]); $customerId=(int)$c->fetchColumn();
                require_once __DIR__.'/../portal_common.php';
                notify_customer_portal($pdo,$customerId,'order-status-'.$id.'-'.$status,'Order status updated','Your order #'.str_pad((string)$id,6,'0',STR_PAD_LEFT).' is now '.ucfirst($status).'.','/electrotrack/customer/order_status.php?order_id='.$id);
                flash('Order status updated and customer notified.');
            } else flash('The order must be approved before its fulfillment status can change.','danger');
        }
    } elseif ($action==='message') {
        $message=trim((string)($_POST['message']??''));
        if ($message!=='' && mb_strlen($message)<=2000) {
            $ins=$pdo->prepare("INSERT INTO customer_order_messages(order_id,sender_type,sender_id,sender_name,message) VALUES(?,'staff',?,?,?)"); $ins->execute([$id,(int)$staff['user_id'],$staff['full_name'],$message]);
            $customerQ=$pdo->prepare('SELECT customer_id FROM customer_orders WHERE order_id=?'); $customerQ->execute([$id]); $customerId=(int)$customerQ->fetchColumn();
            require_once __DIR__.'/../portal_common.php';
            notify_customer_portal($pdo,$customerId,'order-message-'.$pdo->lastInsertId(),'New message about your order','Our team sent you a message about order #'.str_pad((string)$id,6,'0',STR_PAD_LEFT).'.','/electrotrack/customer/order_status.php?order_id='.$id);
            flash('Message sent and customer notified.');
        } else flash('Enter a message of 1 to 2,000 characters.','danger');
    }
    redirect('/electrotrack/admin/customer_orders.php'.($action==='message'||isset($_POST['return_to_conversation'])?'?order_id='.$id:''));
}

$rows=$pdo->query("SELECT o.*,c.customer_name,COALESCE(SUM(i.quantity*i.unit_price),0) total,GROUP_CONCAT(CONCAT(p.product_name,' × ',i.quantity) SEPARATOR ', ') items FROM customer_orders o JOIN customers c ON c.customer_id=o.customer_id LEFT JOIN customer_order_items i ON i.order_id=o.order_id LEFT JOIN products p ON p.product_id=i.product_id GROUP BY o.order_id ORDER BY o.order_id DESC LIMIT 300")->fetchAll();
$selectedOrder=null; foreach($rows as $r) if((int)$r['order_id']===$selected) $selectedOrder=$r;
$messages=[]; if($selectedOrder){$m=$pdo->prepare('SELECT sender_type,sender_name,message,created_at FROM customer_order_messages WHERE order_id=? ORDER BY message_id ASC');$m->execute([$selected]);$messages=$m->fetchAll();}
require __DIR__.'/../includes/header.php'; ?>
<div class="page-heading"><div><div class="eyebrow">CUSTOMER SERVICE</div><h1>Order Requests</h1><p>Review customer orders. Approve to deduct inventory, or reject without changing stock.</p></div></div>
<div class="row g-4"><div class="col-12 <?=($selectedOrder?'col-xl-7':'')?>"><div class="table-panel"><div class="table-responsive"><table class="table"><thead><tr><th>ORDER</th><th>CUSTOMER</th><th>ITEMS</th><th>TOTAL</th><th>STATUS</th><th>ACTION</th></tr></thead><tbody>
<?php foreach($rows as $r): $orderId=(int)$r['order_id']; ?><tr><td>#<?=str_pad((string)$orderId,6,'0',STR_PAD_LEFT)?><div class="small text-muted"><?=e(date('d M Y H:i',strtotime($r['order_date'])))?></div></td><td><?=e($r['customer_name'])?><div class="small text-muted"><?=e($r['delivery_contact']??'')?></div></td><td><?=e($r['items']??'—')?></td><td>₱<?=number_format((float)$r['total'],2)?></td><td><span class="badge text-bg-<?=($r['status']==='approved'||$r['status']==='completed'?'success':($r['status']==='rejected'?'danger':($r['status']==='pending'?'warning':'primary')))?>"><?=e(ucfirst($r['status']))?></span></td><td><div class="d-flex flex-wrap gap-2 align-items-center"><a class="btn btn-sm btn-outline-primary" href="?order_id=<?=$orderId?>">Open conversation</a>
<?php if($r['status']==='pending'): ?><form method="post" class="d-flex flex-wrap gap-1 align-items-center"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="order_id" value="<?=$orderId?>"><input class="form-control form-control-sm" style="max-width:150px" name="rejection_reason" maxlength="500" placeholder="Rejection reason (optional)"><button class="btn btn-sm btn-success" name="action" value="approve" onclick="return confirm('Approve this order and deduct the ordered quantity from inventory?')">Approve</button><button class="btn btn-sm btn-outline-danger" name="action" value="reject" onclick="return confirm('Reject this order? Inventory will remain unchanged.')">Reject</button></form>
<?php elseif(in_array($r['status'],['approved','processing'],true)): ?><form method="post" class="d-flex gap-1 align-items-center"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="order_id" value="<?=$orderId?>"><input type="hidden" name="action" value="status"><select class="form-select form-select-sm" name="status" aria-label="Fulfillment status" style="min-width:125px"><option value="processing" <?=$r['status']==='processing'?'selected':''?>>Processing</option><option value="completed" <?=$r['status']==='completed'?'selected':''?>>Completed</option></select><button class="btn btn-sm btn-primary">Update</button></form><?php endif; ?></div></td></tr><?php endforeach; ?>
<?php if(!$rows): ?><tr><td colspan="6">No order requests yet.</td></tr><?php endif; ?></tbody></table></div></div></div>
<?php if($selectedOrder): ?><div class="col-12 col-xl-5"><div class="table-panel mb-3"><div class="panel-head"><div><h3>Order #<?=str_pad((string)$selected,6,'0',STR_PAD_LEFT)?></h3><small><?=e($selectedOrder['customer_name'])?> · <?=e($selectedOrder['items']??'—')?></small></div><a href="/electrotrack/admin/customer_orders.php" class="small">Close</a></div><div class="p-3 small"><b>Delivery:</b><br><?=nl2br(e($selectedOrder['delivery_address']))?><br><br><b>Total:</b> ₱<?=number_format((float)$selectedOrder['total'],2)?><br><br><b>Inventory:</b> <?=((int)$selectedOrder['inventory_deducted']===1?'Deducted':'Not deducted')?><?php if(!empty($selectedOrder['rejection_reason'])): ?><br><br><b>Rejection reason:</b> <?=e($selectedOrder['rejection_reason'])?><?php endif; ?></div></div>
<div class="table-panel"><div class="panel-head"><h3>Conversation with customer</h3></div><div class="p-3" style="max-height:360px;overflow:auto"><?php foreach($messages as $msg): ?><div class="mb-3 p-3 rounded <?=($msg['sender_type']==='staff'?'bg-primary-subtle ms-4':'bg-light me-4')?>"><div class="d-flex justify-content-between gap-2"><strong class="small"><?=e($msg['sender_name'])?> <?=($msg['sender_type']==='staff'?'· Staff':'· Customer')?></strong><small class="text-muted"><?=e(date('d M Y H:i',strtotime($msg['created_at'])))?></small></div><div class="mt-2" style="white-space:pre-wrap"><?=e($msg['message'])?></div></div><?php endforeach; ?><?php if(!$messages): ?><p class="text-muted small">No messages yet. You can start the conversation here.</p><?php endif; ?></div><form method="post" class="p-3 border-top"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="order_id" value="<?=$selected?>"><input type="hidden" name="action" value="message"><label class="form-label">Message customer</label><textarea class="form-control mb-2" name="message" rows="3" maxlength="2000" required></textarea><button class="btn btn-primary btn-sm">Send message</button></form></div></div><?php endif; ?></div>
<?php require __DIR__.'/../includes/footer.php'; ?>
