<?php
// Used by the admin's Receive product page: live list of scans and removing a wrong scan.
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/receiving.php';
require_role(['admin','warehouse']);
ensure_scan_tables($pdo);

$action = (string)($_REQUEST['action'] ?? 'list');
$sid = (int)($_REQUEST['id'] ?? 0);
$uid = (int)current_user()['user_id'];

// A user can only touch their own sessions.
$own = $pdo->prepare("SELECT status,product_verified,(expires_at > NOW()) AS live,
        (last_seen IS NOT NULL AND TIMESTAMPDIFF(SECOND,last_seen,NOW()) <= 15) AS phone
        FROM scan_sessions WHERE session_id=? AND user_id=? LIMIT 1");
$own->execute([$sid, $uid]);
$s = $own->fetch();
if (!$s) json_out(['ok' => false, 'message' => 'Session not found.'], 404);

if ($action === 'remove') {
    if (!csrf_valid($_POST['csrf'] ?? null)) json_out(['ok' => false, 'message' => 'Security check failed. Reload the page.'], 403);
    if ($s['status'] !== 'open') json_out(['ok' => false, 'message' => 'Session is not open.'], 409);
    $pdo->prepare("DELETE FROM scan_items WHERE scan_id=? AND session_id=?")->execute([(int)($_POST['item_id'] ?? 0), $sid]);
}

if ($action === 'skip') {
    if (!csrf_valid($_POST['csrf'] ?? null)) json_out(['ok' => false, 'message' => 'Security check failed. Reload the page.'], 403);
    if ($s['status'] === 'open') {
        $pdo->prepare("UPDATE scan_sessions SET product_verified=1 WHERE session_id=?")->execute([$sid]);
        $s['product_verified'] = 1;
    }
}

$items = $pdo->prepare("SELECT scan_id,serial_number,scanned_at FROM scan_items WHERE session_id=? ORDER BY scan_id DESC");
$items->execute([$sid]);
$rows = $items->fetchAll();
json_out([
    'ok' => true,
    'status' => $s['status'],
    'live' => (bool)$s['live'],
    'verified' => (int)$s['product_verified'] === 1,
    'phone_connected' => (bool)$s['phone'],
    'count' => count($rows),
    'items' => array_map(fn($r) => ['id' => (int)$r['scan_id'], 'serial' => $r['serial_number'], 'at' => substr($r['scanned_at'], 11, 8)], $rows),
]);
