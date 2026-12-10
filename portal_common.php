<?php
require_once __DIR__.'/config/database.php';
require_once __DIR__.'/config/app.php';
function require_portal(string $type): array {
    $key = $type === 'customer' ? 'customer_portal' : 'supplier_portal';
    if (empty($_SESSION[$key]) || !is_array($_SESSION[$key])) {
        redirect('/electrotrack/'.$type.'/login.php');
    }
    return $_SESSION[$key];
}
function notify_customer_portal(PDO $pdo, int $customerId, string $eventKey, string $title, string $message, string $targetUrl): void {
    $q=$pdo->prepare('SELECT account_id FROM customer_portal_accounts WHERE customer_id=?');
    $q->execute([$customerId]);
    $ins=$pdo->prepare('INSERT INTO customer_notifications(account_id,event_key,title,message,target_url) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message),target_url=VALUES(target_url)');
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $accountId) $ins->execute([(int)$accountId,$eventKey,$title,$message,$targetUrl]);
}
function portal_header(string $title, string $type, string $active='home'): void {
    $u = $_SESSION[$type.'_portal'];
    $name = $u['name'] ?? ucfirst($type);
    $photo = $u['profile_photo'] ?? '';
    $base = '/electrotrack/'.$type.'/';
    $customerUnread=0;
    if($type==='customer' && isset($u['account_id'])) {
        $nq=$GLOBALS['pdo']->prepare('SELECT COUNT(*) FROM customer_notifications WHERE account_id=? AND is_read=0');
        $nq->execute([(int)$u['account_id']]); $customerUnread=(int)$nq->fetchColumn();
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.e($title).' · ElectroTrack</title><link href="/electrotrack/assets/css/vendor/bootstrap.min.css" rel="stylesheet"><link href="/electrotrack/assets/css/vendor/bootstrap-icons/bootstrap-icons.min.css" rel="stylesheet"><link href="/electrotrack/assets/css/style.css" rel="stylesheet"><style>.portal-avatar{width:42px;height:42px;border-radius:50%;object-fit:cover;background:#e9eefb}.portal-catalog{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:16px}.portal-product{border:1px solid #e8edf5;border-radius:14px;overflow:hidden;background:#fff}.portal-product .product-placeholder{height:180px;display:grid;place-items:center;background:#f3f6fc;color:#7890c8;font-size:42px}.portal-product-image{height:180px;background:#f7f9fc;display:grid;place-items:center;overflow:hidden}.portal-product-image img{width:100%;height:100%;object-fit:contain;padding:10px}.portal-product .card-body{padding:16px}.portal-top{display:flex;align-items:center;justify-content:space-between;gap:20px;margin-bottom:32px}.portal-user{display:flex;align-items:center;gap:12px}.portal-user .user-info{text-align:right}.portal-user .signout{display:block;font-size:12px;margin-top:4px}.portal-nav{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:28px}.portal-nav .nav-link{padding:9px 14px}.portal-order-meta{background:#f7f9fd;border-radius:10px;padding:14px;font-size:13px}</style></head><body><div class="container py-4" style="max-width:1200px"><div class="portal-top"><a class="brand text-decoration-none" href="'.$base.'"><span class="brand-mark"><i class="bi bi-cpu"></i></span><span>Electro<span>Track</span></span></a><div class="portal-user">'.($photo ? '<img class="portal-avatar" src="/electrotrack/'.e($photo).'" alt="Profile photo">' : '<div class="portal-avatar d-grid place-items-center text-center pt-2 fw-bold">'.e(strtoupper(substr($name,0,1))).'</div>').'<div class="user-info"><b>'.e($name).'</b><a class="signout" href="'.$base.'logout.php">Sign out</a></div></div></div><nav class="portal-nav nav nav-pills">';
    if ($type === 'customer') {
        foreach ([['home','Dashboard',''],['orders','Order Status','order_status.php'],['notifications','Notifications','notifications.php'],['history','Purchase history','history.php'],['profile','Profile','profile.php']] as [$key,$label,$url]) echo '<a class="nav-link '.($active===$key?'active':'').'" href="'.$base.$url.'">'.$label.($key==='notifications'&&$customerUnread?' <span class="badge text-bg-danger">'.($customerUnread>99?'99+':$customerUnread).'</span>':'').'</a>';
    } else {
        echo '<a class="nav-link '.($active==='home'?'active':''). '" href="'.$base.'">Dashboard</a><a class="nav-link '.($active==='history'?'active':'').'" href="'.$base.'history.php">Delivery history</a><a class="nav-link '.($active==='profile'?'active':'').'" href="'.$base.'profile.php">Profile</a>';
    }
    echo '</nav>';
    if (!empty($_SESSION['portal_flash'])) { $f=$_SESSION['portal_flash']; unset($_SESSION['portal_flash']); echo '<div class="alert alert-'.e($f['type']).'">'.e($f['message']).'</div>'; }
}
function portal_footer(): void { echo '</div><script src="/electrotrack/assets/js/vendor/bootstrap.bundle.min.js"></script></body></html>'; }
function portal_flash(string $message,string $type='success'): void { $_SESSION['portal_flash']=['message'=>$message,'type'=>$type]; }
