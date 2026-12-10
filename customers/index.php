<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_login();
$pageTitle='Customers'; $active='customers';
$self='/electrotrack/customers/';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_valid($_POST['csrf']??null)) { flash('Security check failed. Please refresh and try again.','danger'); redirect($self); }
    $action=$_POST['action']??'add';
    if ($action==='add') {
        $name=trim($_POST['customer_name']??'');
        if ($name==='') { flash('Customer name is required.','danger'); redirect($self); }
        $q=$pdo->prepare("INSERT INTO customers(customer_name,contact_number,email,address) VALUES(?,?,?,?)");
        $q->execute([$name,trim($_POST['contact_number']??''),trim($_POST['email']??''),trim($_POST['address']??'')]);
        flash('Customer added successfully.'); redirect($self);
    }
    if ($action==='delete' || $action==='bulk_delete') {
        require_role(['admin']);
        $ids=$action==='delete'?[(int)($_POST['id']??0)]:array_values(array_unique(array_filter(array_map('intval',$_POST['ids']??[]))));
        if (!$ids) { flash('Select at least one customer to remove.','warning'); redirect($self); }
        $deleted=0; $blocked=[];
        foreach ($ids as $id) {
            $check=$pdo->prepare('SELECT customer_name FROM customers WHERE customer_id=?'); $check->execute([$id]); $name=$check->fetchColumn();
            if ($name===false) continue;
            $usage=$pdo->prepare('SELECT COUNT(*) FROM transactions WHERE customer_id=?'); $usage->execute([$id]);
            if ((int)$usage->fetchColumn()>0) { $blocked[]=$name; continue; }
            $del=$pdo->prepare('DELETE FROM customers WHERE customer_id=?'); $del->execute([$id]); $deleted += $del->rowCount();
        }
        $msg=$deleted.' customer'.($deleted===1?'':'s').' removed successfully.';
        if ($blocked) $msg.=' Kept because transaction history exists: '.implode(', ',array_slice($blocked,0,5)).'.';
        flash($msg,$blocked?'warning':'success'); redirect($self);
    }
    redirect($self);
}
$rows=$pdo->query('SELECT * FROM customers ORDER BY customer_id DESC')->fetchAll();
$overview=$pdo->query("SELECT COUNT(*) customers, (SELECT COUNT(DISTINCT customer_id) FROM transactions WHERE transaction_type='sale' AND status='posted' AND customer_id IS NOT NULL) purchasing_customers, (SELECT COUNT(*) FROM transactions WHERE transaction_type='sale' AND status='posted') sales_count FROM customers")->fetch();
require __DIR__.'/../includes/header.php';
?>
<div class="page-heading"><div><div class="eyebrow">DIRECTORY</div><h1>Customers</h1><p>Manage customer contact information and records.</p></div></div>

<div class="metric-grid mb-3"><div class="metric-card"><div class="metric-top">Registered customers <span class="metric-icon"><i class="bi bi-people"></i></span></div><div class="metric-value"><?= (int)$overview['customers'] ?></div><div class="metric-foot">Total customer records</div></div><div class="metric-card"><div class="metric-top">Purchasing customers <span class="metric-icon"><i class="bi bi-person-check"></i></span></div><div class="metric-value"><?= (int)$overview['purchasing_customers'] ?></div><div class="metric-foot">Customers with posted sales</div></div><div class="metric-card"><div class="metric-top">Posted sales <span class="metric-icon"><i class="bi bi-receipt"></i></span></div><div class="metric-value"><?= (int)$overview['sales_count'] ?></div><div class="metric-foot">Recorded sales transactions</div></div></div>
<div class="content-card mb-3"><h6 class="mb-3">Add customer</h6><form method="post" class="row g-2 align-items-end"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="add"><div class="col-md-3"><label class="form-label">Customer name</label><input name="customer_name" class="form-control" required maxlength="150"></div><div class="col-md-2"><label class="form-label">Contact</label><input name="contact_number" class="form-control" maxlength="20"></div><div class="col-md-3"><label class="form-label">Email</label><input name="email" type="email" class="form-control" maxlength="100"></div><div class="col-md-3"><label class="form-label">Address</label><input name="address" class="form-control"></div><div class="col-md-1"><button class="btn btn-primary btn-sm w-100">Add</button></div></form></div>
<div class="table-panel"><div class="panel-head"><h3>Customer directory</h3><div class="d-flex align-items-center gap-2"><small>{count($rows)} records</small><?php if(current_user()['role']==='admin'): ?><button class="btn btn-outline-danger btn-sm" type="submit" form="bulkForm" onclick="return confirm('Remove the selected customer records? Records with transaction history will be retained.')"><i class="bi bi-trash me-1"></i>Delete selected</button><?php endif; ?></div></div>
<form method="post" id="bulkForm"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="bulk_delete"><div class="table-responsive"><table class="table"><thead><tr><?php if(current_user()['role']==='admin'): ?><th><input type="checkbox" class="form-check-input" data-select-all="customersRows" aria-label="Select all"></th><?php endif; ?><th>CUSTOMER</th><th>CONTACT</th><th>EMAIL</th><th>ADDRESS</th></tr></thead><tbody><?php foreach($rows as $r): ?><tr><?php if(current_user()['role']==='admin'): ?><td><input class="form-check-input" type="checkbox" name="ids[]" value="<?= (int)$r['customer_id'] ?>" data-row-select="customersRows"></td><?php endif; ?><td><b><?=e($r['customer_name'])?></b></td><td><?=e($r['contact_number']??'')?></td><td><?=e($r['email']??'')?></td><td><?=e($r['address']??'')?></td></tr><?php endforeach; ?><?php if(!$rows): ?><tr><td colspan="5"><div class="empty-state">No customers added yet.</div></td></tr><?php endif; ?></tbody></table></div></form></div>
<?php require __DIR__.'/../includes/footer.php'; ?>
