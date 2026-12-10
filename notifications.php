<?php
require_once __DIR__.'/config/database.php';require_once __DIR__.'/config/app.php';require_login();
$userId=(int)current_user()['user_id'];
if($_SERVER['REQUEST_METHOD']==='POST' && csrf_valid($_POST['csrf']??null)){
 if(($_POST['action']??'')==='all'){$q=$pdo->prepare('UPDATE notifications SET is_read=1,read_at=NOW() WHERE user_id=?');$q->execute([$userId]);}
 redirect('/electrotrack/notifications.php');
}
$q=$pdo->prepare('SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC,notification_id DESC LIMIT 200');$q->execute([$userId]);$items=$q->fetchAll();
$pageTitle='Notifications';$active='';require __DIR__.'/includes/header.php';
?>
<div class="page-heading"><div><div class="eyebrow">UPDATES</div><h1>Notifications</h1><p>Inventory alerts and important system activity.</p></div><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="all"><button class="btn btn-light btn-sm">Mark all as read</button></form></div>
<div class="content-card"><?php if(!$items):?><div class="empty-state"><i class="bi bi-bell"></i><p>No notifications yet.</p></div><?php else: foreach($items as $n):?><a class="notification-item <?= $n['is_read']?'':'unread' ?>" style="border-radius:9px" href="<?=e($n['target_url']?:'/electrotrack/')?>"><b><?=e($n['title'])?></b><p><?=e($n['message'])?></p><small><?=e(date('M j, Y g:i A',strtotime($n['created_at'])))?> · <?= $n['is_read']?'Read':'Unread' ?></small></a><?php endforeach; endif;?></div>
<?php require __DIR__.'/includes/footer.php';?>
