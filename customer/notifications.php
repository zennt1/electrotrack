<?php
require_once __DIR__.'/../portal_common.php';
$u=require_portal('customer');$accountId=(int)$u['account_id'];
if($_SERVER['REQUEST_METHOD']==='POST' && csrf_valid($_POST['csrf']??null)){
 $q=$pdo->prepare('UPDATE customer_notifications SET is_read=1,read_at=NOW() WHERE account_id=? AND is_read=0');$q->execute([$accountId]);
 redirect('/electrotrack/customer/notifications.php');
}
$q=$pdo->prepare('SELECT notification_id,title,message,target_url,is_read,created_at FROM customer_notifications WHERE account_id=? ORDER BY created_at DESC,notification_id DESC LIMIT 200');$q->execute([$accountId]);$items=$q->fetchAll();
$pdo->prepare('UPDATE customer_notifications SET is_read=1,read_at=NOW() WHERE account_id=?')->execute([$accountId]);
portal_header('Notifications','customer','notifications');?>
<div class="page-heading"><div><div class="eyebrow">CUSTOMER ORDERING PORTAL</div><h1>Notifications</h1><p>Order updates and messages from our team.</p></div><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><button class="btn btn-light btn-sm">Mark all as read</button></form></div>
<div class="content-card"><?php if(!$items):?><div class="empty-state"><i class="bi bi-bell"></i><p>No notifications yet.</p></div><?php else:foreach($items as $n):?><a class="notification-item <?= $n['is_read']?'':'unread' ?>" href="<?=e($n['target_url']?:'/electrotrack/customer/order_status.php')?>"><b><?=e($n['title'])?></b><p><?=e($n['message'])?></p><small><?=e(date('M j, Y g:i A',strtotime($n['created_at'])))?></small></a><?php endforeach;endif;?></div>
<?php portal_footer();?>
