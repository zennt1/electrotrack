<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app.php';
require_login();
$userId=(int)current_user()['user_id'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!csrf_valid($_POST['csrf']??null)) json_out(['error'=>'Invalid security token.'],403);
    $action=$_POST['action']??'';
    if($action==='read'){
        $id=(int)($_POST['id']??0);
        $q=$pdo->prepare('UPDATE notifications SET is_read=1,read_at=NOW() WHERE notification_id=? AND user_id=?');
        $q->execute([$id,$userId]);
    }elseif($action==='all'){
        $q=$pdo->prepare('UPDATE notifications SET is_read=1,read_at=NOW() WHERE user_id=? AND is_read=0');
        $q->execute([$userId]);
    }else json_out(['error'=>'Unknown action.'],400);
    json_out(['ok'=>true]);
}
$q=$pdo->prepare('SELECT notification_id,title,message,notification_type,target_url,is_read,DATE_FORMAT(created_at,"%b %e, %Y · %l:%i %p") AS created_at FROM notifications WHERE user_id=? ORDER BY created_at DESC,notification_id DESC LIMIT 30');
$q->execute([$userId]);$items=$q->fetchAll();
$c=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');$c->execute([$userId]);
json_out(['items'=>$items,'unread'=>(int)$c->fetchColumn()]);
