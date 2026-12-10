<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/receiving.php';
require_login();
ensure_scan_tables($pdo);

$pageTitle = 'Receive product';
$active = 'products';
$tab = 'receive';
$q = trim($_GET['q'] ?? '');
$uid = (int)current_user()['user_id'];
$canReceive = in_array(current_user()['role'], ['admin', 'warehouse'], true);

/* ---------- Actions: start / cancel / confirm a receiving session ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canReceive) { http_response_code(403); exit('Access denied.'); }
    if (!csrf_valid($_POST['csrf'] ?? null)) { flash('Security check failed. Please try again.', 'danger'); redirect('/electrotrack/serials/'); }
    $action = $_POST['action'] ?? '';

    if ($action === 'start') {
        $pid = (int)($_POST['product_id'] ?? 0);
        $chk = $pdo->prepare("SELECT barcode FROM products WHERE product_id=? AND tracking_type='serialized'");
        $chk->execute([$pid]);
        $prow = $chk->fetch();
        if (!$prow) { flash('Choose a serialized product first.', 'danger'); redirect('/electrotrack/serials/'); }
        $needsCheck = trim((string)$prow['barcode']) !== '';   // no barcode saved = nothing to check against
        $pdo->prepare("UPDATE scan_sessions SET status='cancelled' WHERE user_id=? AND status='open'")->execute([$uid]);
        $pdo->prepare("INSERT INTO scan_sessions(token,product_id,supplier_id,warehouse_id,user_id,product_verified,expires_at)
                       VALUES(?,?,?,?,?,?,DATE_ADD(NOW(), INTERVAL 4 HOUR))")
            ->execute([bin2hex(random_bytes(16)), $pid, null, ((int)($_POST['warehouse_id'] ?? 0)) ?: null, $uid, $needsCheck ? 0 : 1]);
        redirect('/electrotrack/serials/');
    }

    $sid = (int)($_POST['session_id'] ?? 0);
    $ss = $pdo->prepare("SELECT * FROM scan_sessions WHERE session_id=? AND user_id=? AND status='open'");
    $ss->execute([$sid, $uid]);
    $sess = $ss->fetch();
    if (!$sess) { flash('That receiving session is no longer open.', 'danger'); redirect('/electrotrack/serials/'); }

    if ($action === 'cancel') {
        $pdo->prepare("UPDATE scan_sessions SET status='cancelled' WHERE session_id=?")->execute([$sid]);
        flash('Receiving session cancelled. Nothing was saved.', 'secondary');
        redirect('/electrotrack/serials/');
    }
    if ($action === 'confirm') {
        $it = $pdo->prepare("SELECT serial_number FROM scan_items WHERE session_id=? ORDER BY scan_id");
        $it->execute([$sid]);
        try {
            $n = post_stock_in($pdo, $uid, (int)$sess['product_id'], null,
                               $sess['warehouse_id'] ? (int)$sess['warehouse_id'] : null, $it->fetchAll(PDO::FETCH_COLUMN));
            $pdo->prepare("UPDATE scan_sessions SET status='completed' WHERE session_id=?")->execute([$sid]);
            flash($n . ' units received and saved.');
        } catch (RuntimeException $e) {
            flash($e->getMessage(), 'danger');
        }
        redirect('/electrotrack/serials/');
    }
    redirect('/electrotrack/serials/');
}

/* ---------- Data for the page ---------- */
$products   = $pdo->query("SELECT product_id,product_name,brand,model,barcode FROM products WHERE tracking_type='serialized' ORDER BY product_name")->fetchAll();
$suppliers  = $pdo->query("SELECT supplier_id,supplier_name FROM suppliers ORDER BY supplier_name")->fetchAll();
$warehouses = $pdo->query("SELECT warehouse_id,warehouse_name FROM warehouses ORDER BY warehouse_name")->fetchAll();

$sess = null;
if ($canReceive) {
    $st = $pdo->prepare("SELECT s.*,p.product_name,p.brand,p.model,w.warehouse_name,(s.expires_at > NOW()) AS live
        FROM scan_sessions s JOIN products p ON p.product_id=s.product_id
        LEFT JOIN warehouses w ON w.warehouse_id=s.warehouse_id
        WHERE s.user_id=? AND s.status='open' ORDER BY s.session_id DESC LIMIT 1");
    $st->execute([$uid]);
    $sess = $st->fetch() ?: null;
}

// Address the phone should use. localhost is useless to a phone, so find this computer's real network address.
// A UDP "connect" sends no data; it only asks the OS which adapter it would use to reach the internet/router,
// which skips virtual adapters (VirtualBox 192.168.56.x, WSL, VPN) that a phone cannot reach.
function lan_ip(): ?string {
    foreach (['udp://8.8.8.8:53', 'udp://1.1.1.1:53'] as $target) {
        $sock = @stream_socket_client($target, $errno, $errstr, 1);
        if ($sock) {
            $name = (string)stream_socket_get_name($sock, false);
            fclose($sock);
            $ip = explode(':', $name)[0];
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !str_starts_with($ip, '127.') && !str_starts_with($ip, '169.254.')) return $ip;
        }
    }
    $ip = @gethostbyname((string)gethostname());
    return ($ip && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !str_starts_with($ip, '127.')) ? $ip : null;
}
$hostOnly = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
$port = (int)($_SERVER['SERVER_PORT'] ?? 80);
if (in_array($hostOnly, ['localhost', '127.0.0.1', '[::1]', '::1'], true) && ($ip = lan_ip())) $hostOnly = $ip;
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$phoneBase = $scheme . '://' . $hostOnly . (in_array($port, [80, 443], true) ? '' : ':' . $port);

$sql = "SELECT s.*,p.product_name,p.brand,p.model,w.warehouse_name FROM serial_numbers s JOIN products p ON p.product_id=s.product_id LEFT JOIN warehouses w ON w.warehouse_id=s.warehouse_id";
if ($q !== '') {
    $st = $pdo->prepare($sql . " WHERE s.serial_number LIKE ? OR p.product_name LIKE ? ORDER BY s.serial_id DESC LIMIT 150");
    $st->execute(["%$q%", "%$q%"]);
    $rows = $st->fetchAll();
} else {
    $rows = $pdo->query($sql . " ORDER BY s.serial_id DESC LIMIT 150")->fetchAll();
}
require __DIR__.'/../includes/header.php';
?>
<div class="page-heading"><div><div class="eyebrow">PRODUCTS / RECEIVE</div><h1>Receive product</h1><p>Choose a product, pair your phone, and scan each unit's serial barcode.</p></div></div>
<?php require __DIR__.'/../includes/product_tabs.php'; ?>
<div class="alert alert-info py-2 small">If these units belong to a purchase you recorded, use <a href="/electrotrack/purchases/">Procurement → Receive items</a> to update that purchase's received quantity and inventory together. Use this standalone receiving screen for stock that is not linked to a purchase record.</div>

<?php if ($canReceive && !$sess): ?>
<div class="content-card mb-3" style="max-width:820px">
  <h6 class="mb-3">Start receiving</h6>
  <form method="post" class="row g-2 align-items-end">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="start">
    <div class="col-md-5"><label class="form-label">Product</label>
      <select name="product_id" class="form-select" required>
        <option value="">Select a serialized product</option>
        <?php foreach ($products as $p): ?><option value="<?= (int)$p['product_id'] ?>"><?= e($p['product_name'].' · '.$p['brand'].' '.$p['model'].($p['barcode'] ? '  (barcode on file)' : '')) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-md-5"><label class="form-label">Warehouse</label>
      <select name="warehouse_id" class="form-select">
        <?php foreach ($warehouses as $w): ?><option value="<?= (int)$w['warehouse_id'] ?>"><?= e($w['warehouse_name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-md-2"><button class="btn btn-primary w-100">Start</button></div>
  </form>
  <?php if (!$products): ?><div class="form-text text-danger mt-2">No serialized products yet. Add one on the Products tab first.</div><?php endif; ?>
  <div class="form-text mt-2">Products with a barcode on file are checked: the phone must scan the product's box barcode before its serial numbers. Add or edit a product's barcode on the Products tab.</div>
</div>
<?php endif; ?>

<?php if ($sess): ?>
<div class="row g-3 mb-3">
  <div class="col-lg-5">
    <div class="content-card h-100">
      <div class="d-flex justify-content-between align-items-start">
        <div><div class="text-muted small">Receiving</div><h6 class="mb-1"><?= e($sess['product_name'].' · '.$sess['brand'].' '.$sess['model']) ?></h6>
        <div class="text-muted small"><?= e($sess['warehouse_name'] ?? 'No warehouse') ?></div></div>
        <span class="badge text-bg-secondary" id="phoneBadge">Phone not connected</span>
      </div>
      <?php if (!(int)$sess['live']): ?><div class="alert alert-warning py-2 small mt-3 mb-0">This session expired, so phones can no longer scan. You can still confirm what was scanned, or cancel and start again.</div><?php endif; ?>
      <div id="verifyBox" class="alert alert-secondary py-2 small mt-3 mb-0">Checking product...</div>
      <hr>
      <div class="fw-semibold mb-2">Pair your phone</div>
      <div class="d-flex gap-3 align-items-center flex-wrap">
        <div id="qr" style="width:170px;height:170px"></div>
        <div class="flex-grow-1" style="min-width:180px">
          <label class="form-label small mb-1">This computer's address (check it matches your Wi-Fi)</label>
          <input id="base" class="form-control form-control-sm mb-1" value="<?= e($phoneBase) ?>">
          <button type="button" id="httpsBtn" class="btn btn-outline-secondary btn-sm mb-2">Use https (for live camera)</button>
          <div id="httpWarn" class="small text-warning-emphasis mb-2" style="display:none">This is an http address: the phone can only scan from photos. For live scanning open the system through XAMPP Apache and use https.</div>
          <div class="small text-muted">Scan the QR with the phone camera. Phone and computer must be on the same Wi-Fi.</div>
          <a class="small" id="phoneLink" href="#" target="_blank">Open scanner on this computer</a>
        </div>
      </div>
      <hr>
      <label class="form-label small mb-1">Or scan here (USB scanner or typing, then Enter)</label>
      <input id="scanInput" class="form-control" placeholder="Serial number" autocomplete="off">
      <div id="msg" class="small mt-2" style="min-height:20px"></div>
    </div>
  </div>
  <div class="col-lg-7">
    <div class="content-card h-100">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 class="mb-0">Scanned units: <span id="count">0</span></h6>
        <span class="text-muted small">Updates live</span>
      </div>
      <ul class="list-group mb-3" id="list" style="max-height:300px;overflow:auto"><li class="list-group-item text-muted">Waiting for scans...</li></ul>
      <div class="d-flex gap-2 flex-wrap">
        <form method="post" id="confirmForm" class="m-0">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="confirm"><input type="hidden" name="session_id" value="<?= (int)$sess['session_id'] ?>">
          <button class="btn btn-primary" id="confirmBtn" disabled>Confirm and save stock</button>
        </form>
        <form method="post" class="m-0" onsubmit="return confirm('Cancel this session? Scanned units will not be saved.')">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="session_id" value="<?= (int)$sess['session_id'] ?>">
          <button class="btn btn-light">Cancel session</button>
        </form>
      </div>
    </div>
  </div>
</div>
<script src="/electrotrack/assets/js/vendor/qrcode.js"></script>
<script>
(function () {
  const TOKEN = <?= json_encode($sess['token']) ?>, SID = <?= (int)$sess['session_id'] ?>, CSRF = <?= json_encode(csrf_token()) ?>;
  const list = document.getElementById('list'), count = document.getElementById('count'), confirmBtn = document.getElementById('confirmBtn');
  const badge = document.getElementById('phoneBadge'), msg = document.getElementById('msg'), input = document.getElementById('scanInput');
  const baseEl = document.getElementById('base'), link = document.getElementById('phoneLink');

  function drawQr() {
    const url = baseEl.value.replace(/\/+$/, '') + '/electrotrack/scanner/phone.php?t=' + TOKEN;
    const qr = qrcode(0, 'M'); qr.addData(url); qr.make();
    const box = document.getElementById('qr');
    box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
    const svg = box.querySelector('svg'); if (svg) { svg.style.width = '170px'; svg.style.height = '170px'; }
    link.href = location.origin + '/electrotrack/scanner/phone.php?t=' + TOKEN;
    try { localStorage.setItem('et_phone_base', baseEl.value); } catch (e) {}
    var w = document.getElementById('httpWarn'); if (w) w.style.display = /^http:/.test(baseEl.value) ? 'block' : 'none';
  }
  try { const saved = localStorage.getItem('et_phone_base'); if (saved && /^https?:\/\//.test(saved)) baseEl.value = saved; } catch (e) {}
  baseEl.addEventListener('input', drawQr); drawQr();

  const verifyBox = document.getElementById('verifyBox'), httpsBtn = document.getElementById('httpsBtn'), httpWarn = document.getElementById('httpWarn');
  httpsBtn.addEventListener('click', () => {
    const host = baseEl.value.replace(/^https?:\/\//, '').replace(/[:\/].*$/, '');
    baseEl.value = 'https://' + host; drawQr();
  });
  function showVerify(d) {
    verifyBox.innerHTML = '';
    if (d.verified) {
      verifyBox.className = 'alert alert-success py-2 small mt-3 mb-0';
      verifyBox.textContent = 'Product check passed. Serial numbers can be scanned.';
    } else {
      verifyBox.className = 'alert alert-warning py-2 small mt-3 mb-0';
      verifyBox.append('Waiting for the phone to scan this product\'s box barcode. ');
      const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm btn-outline-secondary ms-1'; b.textContent = 'Skip product check';
      b.addEventListener('click', async () => {
        if (!confirm('Skip the check? Serial numbers will be accepted without confirming the product barcode.')) return;
        const fd = new FormData(); fd.append('action', 'skip'); fd.append('id', SID); fd.append('csrf', CSRF);
        const r = await fetch('/electrotrack/api/scan_session.php', { method: 'POST', body: fd }); if (r.ok) refresh();
      });
      verifyBox.append(b);
    }
  }
  function say(t, ok) { msg.textContent = t; msg.className = 'small mt-2 ' + (ok ? 'text-success' : 'text-danger'); }
  function render(d) {
    count.textContent = d.count;
    confirmBtn.disabled = d.count === 0;
    showVerify(d);
    httpWarn.style.display = /^http:/.test(baseEl.value) ? 'block' : 'none';
    badge.textContent = d.phone_connected ? 'Phone connected' : 'Phone not connected';
    badge.className = 'badge ' + (d.phone_connected ? 'text-bg-success' : 'text-bg-secondary');
    list.innerHTML = '';
    if (!d.items.length) { list.innerHTML = '<li class="list-group-item text-muted">Waiting for scans...</li>'; return; }
    d.items.forEach(it => {
      const li = document.createElement('li'); li.className = 'list-group-item d-flex justify-content-between align-items-center';
      const left = document.createElement('span'); left.textContent = it.serial;
      const t = document.createElement('small'); t.className = 'text-muted ms-2'; t.textContent = it.at; left.append(t);
      const rm = document.createElement('button'); rm.type = 'button'; rm.className = 'btn btn-sm btn-outline-danger'; rm.textContent = 'Remove';
      rm.addEventListener('click', async () => {
        const fd = new FormData(); fd.append('action', 'remove'); fd.append('id', SID); fd.append('item_id', it.id); fd.append('csrf', CSRF);
        const r = await fetch('/electrotrack/api/scan_session.php', { method: 'POST', body: fd });
        if (r.ok) render(await r.json());
      });
      li.append(left, rm); list.append(li);
    });
  }
  async function refresh() {
    try {
      const r = await fetch('/electrotrack/api/scan_session.php?action=list&id=' + SID);
      if (r.status === 404) { location.reload(); return; }
      const d = await r.json(); if (d.ok) { if (d.status !== 'open') { location.reload(); return; } render(d); }
    } catch (e) {}
  }
  refresh(); setInterval(refresh, 2000);

  input.addEventListener('keydown', async e => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    const code = input.value.trim(); input.value = ''; if (!code) return;
    const fd = new FormData(); fd.append('t', TOKEN); fd.append('action', 'add'); fd.append('src', 'pc'); fd.append('serial', code);
    try {
      const r = await fetch('/electrotrack/api/scan_add.php', { method: 'POST', body: fd }); const d = await r.json();
      say(d.message || '', d.ok); refresh();
    } catch (err) { say('Could not reach the server.', false); }
    input.focus();
  });
})();
</script>
<?php endif; ?>

<div class="table-panel">
  <div class="panel-head"><h3>Registered units</h3>
    <form class="table-tools"><input class="form-control form-control-sm" name="q" value="<?= e($q) ?>" placeholder="Search serial or product"><button class="btn btn-outline-secondary btn-sm">Search</button></form>
  </div>
  <table class="table"><thead><tr><th>SERIAL NUMBER</th><th>PRODUCT</th><th>WAREHOUSE</th><th>STATUS</th><th>QR LABEL</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr>
    <td><b><?= e($r['serial_number']) ?></b></td>
    <td><?= e($r['product_name'].' '.$r['brand'].' '.$r['model']) ?></td>
    <td><?= e($r['warehouse_name'] ?? '—') ?></td>
    <td><span class="status <?= e($r['status']) ?>"><?= e(ucfirst($r['status'])) ?></span></td>
    <td><a target="_blank" href="/electrotrack/serials/qr.php?id=<?= (int)$r['serial_id'] ?>">View QR</a></td>
  </tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="5"><div class="empty-state">No units registered yet. Start receiving above and scan your first unit.</div></td></tr><?php endif; ?>
  </tbody></table>
</div>
<?php require __DIR__.'/../includes/footer.php'; ?>
