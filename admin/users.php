<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_role(['admin']);

$pageTitle='User management';
$active='users';

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_valid($_POST['csrf']??null)) {
        flash('Session expired. Please try again.','danger');
        redirect('/electrotrack/admin/users.php');
    }

    $action=(string)($_POST['action']??'');
    if ($action==='delete_staff') {
        $id=(int)($_POST['user_id']??0);
        $me=(int)current_user()['user_id'];
        if ($id===$me) {
            flash('You cannot delete the account you are currently using.','danger');
        } else {
            $q=$pdo->prepare("SELECT role FROM users WHERE user_id=?");
            $q->execute([$id]);
            $target=$q->fetch();
            if (!$target) {
                flash('User account not found.','danger');
            } elseif ($target['role']==='admin' && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn()<=1) {
                flash('The last administrator account cannot be deleted.','danger');
            } else {
                $q=$pdo->prepare("SELECT (SELECT COUNT(*) FROM transactions WHERE user_id=?) + (SELECT COUNT(*) FROM stock_movements WHERE user_id=?) + (SELECT COUNT(*) FROM scan_sessions WHERE user_id=?)");
                $q->execute([$id,$id,$id]);
                if ((int)$q->fetchColumn()>0) {
                    flash('This user has recorded inventory activity and cannot be deleted without damaging transaction history.','danger');
                } else {
                    try {
                        $q=$pdo->prepare("DELETE FROM users WHERE user_id=?");
                        $q->execute([$id]);
                        flash('User account deleted.');
                    } catch(PDOException $e) {
                        flash('This account is still referenced by system records and cannot be deleted.','danger');
                    }
                }
            }
        }
    } elseif ($action==='remove_customer_login') {
        $accountId=(int)($_POST['account_id']??0);
        if ($accountId<1) {
            flash('Customer account not found.','danger');
        } else {
            // Remove only portal credentials. The customer record and all order/history
            // records are intentionally retained.
            $q=$pdo->prepare('DELETE FROM customer_portal_accounts WHERE account_id=?');
            $q->execute([$accountId]);
            flash($q->rowCount() ? 'Customer portal access removed. Customer and purchase records were preserved.' : 'Customer portal account not found.',$q->rowCount() ? 'success' : 'warning');
        }
    } elseif ($action==='create_staff') {
        $name=trim($_POST['full_name']??'');
        $username=trim($_POST['username']??'');
        $email=trim($_POST['email']??'');
        $password=(string)($_POST['password']??'');
        $role=$_POST['role']??'warehouse';
        if ($name==='' || $username==='' || strlen($password)<8 || !in_array($role,['warehouse','sales'],true) || ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL))) {
            flash('Check the account details. Password must contain at least 8 characters.','danger');
        } else {
            // Usernames are shared by the common sign-in form, so avoid collisions
            // with self-registered customer usernames.
            $taken=$pdo->prepare('SELECT 1 FROM users WHERE username=? UNION SELECT 1 FROM customer_portal_accounts WHERE username=? LIMIT 1');
            $taken->execute([$username,$username]);
            if ($taken->fetchColumn()) {
                flash('That username is already in use by another account.','danger');
            } else {
                try {
                    $s=$pdo->prepare("INSERT INTO users(full_name,username,email,password,role) VALUES(?,?,?,?,?)");
                    $s->execute([$name,$username,$email?:null,password_hash($password,PASSWORD_DEFAULT),$role]);
                    flash('Staff account created.');
                } catch(PDOException $e) {
                    flash('Could not create account. Username or email may already exist.','danger');
                }
            }
        }
    } else {
        flash('Unsupported user-management action.','danger');
    }
    redirect('/electrotrack/admin/users.php');
}

$staffRows=$pdo->query("SELECT user_id,full_name,username,email,role,created_at FROM users ORDER BY user_id DESC")->fetchAll();
$customerRows=$pdo->query("SELECT c.customer_id,c.customer_name,c.contact_number,c.email,c.address,a.account_id,a.username,a.created_at AS account_created_at FROM customers c LEFT JOIN customer_portal_accounts a ON a.customer_id=c.customer_id ORDER BY c.customer_id DESC")->fetchAll();
require __DIR__.'/../includes/header.php';
?>
<div class="page-heading">
  <div>
    <div class="eyebrow">ADMINISTRATION</div>
    <h1>User management</h1>
    <p>Manage staff and administrator access alongside customer portal accounts. Customers create their own portal accounts from the login page.</p>
  </div>
</div>

<div class="content-card mb-3">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div><h3 class="mb-1">Create staff account</h3><p class="text-muted small mb-0">Customer portal accounts are created by customers through self-registration.</p></div>
  </div>
  <form method="post" class="row g-2 align-items-end" data-animate-form>
    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <input type="hidden" name="action" value="create_staff">
    <div class="col-md-2"><label class="form-label">Full name</label><input name="full_name" class="form-control" required></div>
    <div class="col-md-2"><label class="form-label">Username</label><input name="username" class="form-control" required></div>
    <div class="col-md-2"><label class="form-label">Email</label><input name="email" type="email" class="form-control"></div>
    <div class="col-md-2"><label class="form-label">Temporary password</label><div class="password-wrap"><input id="newUserPass" name="password" type="password" minlength="8" class="form-control" required><button class="password-toggle" type="button" data-toggle-password="newUserPass" aria-label="Show password"><i class="bi bi-eye"></i></button></div></div>
    <div class="col-md-2"><label class="form-label">Role</label><select name="role" class="form-select"><option value="warehouse">Warehouse</option><option value="sales">Sales</option></select></div>
    <div class="col-md-2"><button class="btn btn-primary btn-sm w-100">Create staff account</button></div>
  </form>
</div>

<div class="table-panel mb-3">
  <div class="panel-head"><div><h3>Staff and administrator accounts</h3><div class="text-muted small">Includes all administrator accounts and internal staff accounts.</div></div><span class="badge bg-light text-dark"><?=count($staffRows)?> accounts</span></div>
  <div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>NAME</th><th>USERNAME</th><th>EMAIL</th><th>ROLE</th><th>CREATED</th><th>ACTION</th></tr></thead>
    <tbody>
    <?php if(!$staffRows): ?><tr><td colspan="6" class="text-center text-muted py-4">No staff accounts found.</td></tr><?php endif; ?>
    <?php foreach($staffRows as $r): ?>
      <tr>
        <td><?=e($r['full_name'])?></td><td><?=e($r['username'])?></td><td><?=e($r['email']??'—')?></td>
        <td><span class="badge bg-light text-dark"><?=e(ucfirst($r['role']))?></span></td>
        <td><?=e($r['created_at'] ? date('d M Y',strtotime($r['created_at'])) : '—')?></td>
        <td><?php if((int)$r['user_id']!==(int)current_user()['user_id']): ?>
          <form method="post" class="d-inline" onsubmit="return confirm('Delete this staff account?')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete_staff"><input type="hidden" name="user_id" value="<?=(int)$r['user_id']?>"><button class="btn btn-sm btn-outline-danger" title="Delete account"><i class="bi bi-trash"></i></button></form>
        <?php else: ?><span class="text-muted small">Current user</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<div class="table-panel">
  <div class="panel-head"><div><h3>Customer accounts</h3><div class="text-muted small">Customer records and self-registered portal login details. Removing portal access does not delete orders or purchase history.</div></div><span class="badge bg-light text-dark"><?=count(array_filter($customerRows, static fn($r)=>!empty($r['account_id'])) )?> portal accounts</span></div>
  <div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>CUSTOMER</th><th>USERNAME</th><th>EMAIL</th><th>CONTACT</th><th>ACCOUNT STATUS</th><th>REGISTERED</th><th>ACTION</th></tr></thead>
    <tbody>
    <?php if(!$customerRows): ?><tr><td colspan="7" class="text-center text-muted py-4">No customer records found.</td></tr><?php endif; ?>
    <?php foreach($customerRows as $c): ?>
      <tr>
        <td><strong><?=e($c['customer_name'])?></strong><div class="text-muted small">Customer #<?= (int)$c['customer_id'] ?></div></td>
        <td><?=e($c['username']??'—')?></td><td><?=e($c['email']??'—')?></td><td><?=e($c['contact_number']??'—')?></td>
        <td><?php if($c['account_id']): ?><span class="badge bg-success-subtle text-success">Portal enabled</span><?php else: ?><span class="badge bg-secondary-subtle text-secondary">No portal login</span><?php endif; ?></td>
        <td><?=e(!empty($c['account_created_at']) ? date('d M Y',strtotime($c['account_created_at'])) : '—')?></td>
        <td><?php if($c['account_id']): ?><form method="post" class="d-inline" onsubmit="return confirm('Remove this customer’s portal login? Their customer record, orders, and purchase history will remain.')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="remove_customer_login"><input type="hidden" name="account_id" value="<?=(int)$c['account_id']?>"><button class="btn btn-sm btn-outline-danger" title="Remove portal access"><i class="bi bi-person-x"></i> Remove access</button></form><?php else: ?><span class="text-muted small">—</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php require __DIR__.'/../includes/footer.php'; ?>
