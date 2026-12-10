<?php
require_once __DIR__ . '/../config/app.php';
require_login();
$pageTitle = $pageTitle ?? 'Dashboard';
$active = $active ?? '';
$user = current_user();
$profileQuery = $pdo->prepare("SELECT profile_photo,job_title FROM users WHERE user_id=?");
$profileQuery->execute([(int)$user['user_id']]);
$userProfile = $profileQuery->fetch() ?: [];
$flashMessage = take_flash();
$loginSuccess = !empty($_SESSION['login_success']);
sync_low_stock_notifications($pdo);
$notificationCountQ = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');
$notificationCountQ->execute([(int)$user['user_id']]);
$notificationUnread = (int)$notificationCountQ->fetchColumn();
unset($_SESSION['login_success']);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?> · ElectroTrack</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
<link href="/electrotrack/assets/css/vendor/bootstrap.min.css" rel="stylesheet">
<link href="/electrotrack/assets/css/vendor/bootstrap-icons/bootstrap-icons.min.css" rel="stylesheet">
<link href="/electrotrack/assets/css/style.css" rel="stylesheet">
<script src="/electrotrack/assets/js/vendor/chart.umd.min.js"></script>
</head>
<body>
<div class="app-shell">
<aside class="sidebar" id="sidebar">
  <a class="brand" href="/electrotrack/"><span class="brand-mark"><i class="bi bi-cpu"></i></span><span>Electro<span>Track</span></span></a>
  <div class="nav-caption">WORKSPACE</div>
  <nav class="side-nav">
    <a class="<?= $active==='dashboard'?'active':'' ?>" href="/electrotrack/"><i class="bi bi-grid-1x2"></i>Dashboard</a>
    <a class="<?= in_array($active,['products','inventory','receive'],true)?'active':'' ?>" href="/electrotrack/products/"><i class="bi bi-box-seam"></i>Products</a>
    <a class="<?= $active==='customers'?'active':'' ?>" href="/electrotrack/customers/"><i class="bi bi-people"></i>Customers</a>
    <?php if (in_array($user['role'], ['admin','sales'], true)): ?><a class="<?= $active==='orders'?'active':'' ?>" href="/electrotrack/admin/customer_orders.php"><i class="bi bi-clipboard-check"></i>Order Requests</a><?php endif; ?>
    <a class="<?= in_array($active,['sales','movements'],true)?'active':'' ?>" href="/electrotrack/sales/"><i class="bi bi-arrow-left-right"></i>Sales & Inventory Activity</a>
    <a class="<?= $active==='reports'?'active':'' ?>" href="/electrotrack/reports/"><i class="bi bi-bar-chart"></i>Reports</a>
  </nav>
  <div class="nav-caption mt-4">PREFERENCES</div>
  <nav class="side-nav">
    <?php if ($user['role']==='admin'): ?><a class="<?= $active==='users'?'active':'' ?>" href="/electrotrack/admin/users.php"><i class="bi bi-person-gear"></i>User management</a><?php endif; ?>
    <a class="<?= $active==='profile'?'active':'' ?>" href="/electrotrack/profile.php"><i class="bi bi-person-circle"></i>My profile</a>
    <a href="/electrotrack/auth/logout.php"><i class="bi bi-box-arrow-left"></i>Sign out</a>
  </nav>
</aside>
<main class="main-area">
<header class="topbar">
  <button class="btn icon-btn d-lg-none" id="menuToggle"><i class="bi bi-list"></i></button>
  <div class="search-wrap"><i class="bi bi-search"></i><input id="globalSearch" type="search" placeholder="Search products, serial numbers..."></div>
  <div class="top-actions">
    <div class="notification-wrap">
    <button class="icon-btn notification" id="notificationToggle" type="button" title="Notifications" aria-expanded="false">
      <i class="bi bi-bell"></i><span id="notificationBadge" class="<?= $notificationUnread ? '' : 'd-none' ?>"><?= $notificationUnread > 99 ? '99+' : $notificationUnread ?></span>
    </button>
    <div class="notification-menu" id="notificationMenu" hidden>
      <div class="notification-menu-head"><strong>Notifications</strong><button type="button" id="markAllNotifications">Mark all read</button></div>
      <div id="notificationItems" class="notification-items"><div class="notification-empty">Loading notifications…</div></div>
      <a class="notification-footer" href="/electrotrack/notifications.php">View notification history</a>
    </div>
  </div>
    <a class="user-chip user-chip-link" href="/electrotrack/profile.php" title="Edit profile"><div class="avatar"><?php if (!empty($userProfile['profile_photo'])): ?><img src="/electrotrack/<?= e($userProfile['profile_photo']) ?>" alt="Profile"><?php else: ?><?= e(strtoupper(substr($user['full_name'],0,1))) ?><?php endif; ?></div><div class="user-meta"><b><?= e($user['full_name']) ?></b><small><?= e($userProfile['job_title'] ?: ucfirst($user['role'])) ?></small></div></a>
  </div>
</header>
<style>
.notification-wrap{position:relative}.notification{cursor:pointer;padding:8px}.notification span{position:absolute;min-width:17px;height:17px;padding:0 4px;display:grid;place-items:center;border-radius:20px;background:#e85d75;color:#fff;font:600 9px Inter,sans-serif;right:-5px;top:-4px;border:2px solid #fff}.notification-menu{position:absolute;right:0;top:42px;width:min(360px,88vw);background:#fff;border:1px solid #e9edf4;border-radius:13px;box-shadow:0 16px 40px #17203320;z-index:1000;overflow:hidden}.notification-menu-head{display:flex;align-items:center;justify-content:space-between;padding:13px 15px;border-bottom:1px solid #eef1f5;font-size:12px}.notification-menu-head button{border:0;background:none;color:#5578e8;font-size:10px}.notification-items{max-height:350px;overflow:auto}.notification-item{display:block;padding:12px 15px;border-bottom:1px solid #f1f3f7;text-decoration:none;color:#263248}.notification-item.unread{background:#f5f8ff}.notification-item b{font-size:11px;display:block}.notification-item small{display:block;color:#8490a3;font-size:10px;margin-top:4px}.notification-item p{font-size:10px;margin:4px 0 0;color:#657186}.notification-empty{padding:25px;text-align:center;color:#9aa4b4;font-size:11px}.notification-footer{display:block;padding:11px;text-align:center;font-size:10px;text-decoration:none;color:#5578e8;background:#fafbfe}
</style>
<script>
document.addEventListener('DOMContentLoaded',function(){
 const toggle=document.getElementById('notificationToggle'), menu=document.getElementById('notificationMenu');
 if(!toggle||!menu)return;
 const list=document.getElementById('notificationItems'),badge=document.getElementById('notificationBadge');
 const csrf=<?= json_encode(csrf_token()) ?>;
 async function load(){
  try{
   const r=await fetch('/electrotrack/api/notifications.php',{headers:{'Accept':'application/json'},cache:'no-store'});
   const d=await r.json(); badge.textContent=d.unread>99?'99+':d.unread;badge.classList.toggle('d-none',!d.unread);
   list.innerHTML='';
   if(!d.items.length){list.innerHTML='<div class="notification-empty">You are all caught up.</div>';return;}
   d.items.forEach(n=>{const a=document.createElement('a');a.className='notification-item'+(n.is_read?'':' unread');a.href=n.target_url||'/electrotrack/';const b=document.createElement('b');b.textContent=n.title;const p=document.createElement('p');p.textContent=n.message;const sm=document.createElement('small');sm.textContent=n.created_at;a.append(b,p,sm);a.addEventListener('click',()=>{if(!n.is_read)fetch('/electrotrack/api/notifications.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'csrf='+encodeURIComponent(csrf)+'&action=read&id='+encodeURIComponent(n.notification_id)});});list.append(a);});
  }catch(e){list.innerHTML='<div class="notification-empty">Unable to load notifications.</div>';}
 }
 toggle.addEventListener('click',()=>{menu.hidden=!menu.hidden;toggle.setAttribute('aria-expanded',String(!menu.hidden));if(!menu.hidden)load();});
 // Keep the admin badge fresh while the dashboard is open so customer messages surface promptly.
 load(); window.setInterval(load,20000);
 document.addEventListener('click',e=>{if(!e.target.closest('.notification-wrap'))menu.hidden=true;});
 document.getElementById('markAllNotifications').addEventListener('click',async()=>{await fetch('/electrotrack/api/notifications.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'csrf='+encodeURIComponent(csrf)+'&action=all'});load();});
});
</script>
<div class="content-area">
<?php if ($loginSuccess): ?><div class="success-toast" role="status"><i class="bi bi-check-circle-fill"></i><span>Login successful. Welcome back, <?= e($user['full_name']) ?>!</span></div><?php endif; ?>
<?php if ($flashMessage): ?><div class="alert alert-<?= e($flashMessage['type']) ?> alert-dismissible fade show"><?= e($flashMessage['message']) ?><button class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
