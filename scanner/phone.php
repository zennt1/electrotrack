<?php
// Phone scanner for a paired receiving session. No login; the secret token in the link is the credential.
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/receiving.php';
ensure_scan_tables($pdo);

$token = (string)($_GET['t'] ?? '');
$info = null;
if (preg_match('/^[a-f0-9]{32}$/', $token)) {
    $st = $pdo->prepare("SELECT s.status,(s.expires_at > NOW()) AS live,p.product_name,p.brand,p.model
                         FROM scan_sessions s JOIN products p ON p.product_id=s.product_id WHERE s.token=? LIMIT 1");
    $st->execute([$token]);
    $info = $st->fetch() ?: null;
}
$valid = $info && $info['status'] === 'open' && (int)$info['live'];
$product = $info ? trim($info['product_name'] . ' · ' . $info['brand'] . ' ' . $info['model'], ' ·') : '';
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Phone scanner · ElectroTrack</title>
<style>
  :root{--ink:#172033;--muted:#7a869a;--blue:#5578e8;--ok:#1f9d74;--bad:#d64545;--bg:#eef3fa}
  *{box-sizing:border-box}
  body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--ink);padding:14px;max-width:520px;margin-inline:auto}
  .card{background:#fff;border-radius:16px;padding:16px;margin-bottom:12px;box-shadow:0 1px 3px rgba(20,30,60,.08)}
  .eyebrow{font-size:12px;letter-spacing:.04em;color:var(--muted);font-weight:600}
  h1{font-size:18px;margin:4px 0 0}
  .count{font-size:52px;font-weight:700;line-height:1;margin:6px 0 0}
  .steps{display:flex;gap:8px;margin-top:12px}
  .step{flex:1;border-radius:12px;padding:10px;background:#f3f5fa;color:var(--muted);font-size:13px;line-height:1.3}
  .step b{display:block;font-size:14px;margin-bottom:2px}
  .step.now{background:#e4eafb;color:#233a8f;outline:2px solid var(--blue)}
  .step.done{background:#e3f6ef;color:#116b4e}
  #result{border-radius:14px;padding:14px;margin-top:12px;font-size:16px;font-weight:600;line-height:1.35;background:#f3f5fa;color:var(--muted);transition:background .15s}
  #result.ok{background:var(--ok);color:#fff} #result.bad{background:var(--bad);color:#fff}
  #result small{display:block;font-weight:500;opacity:.9;margin-top:2px}
  button,.btn{width:100%;border:0;border-radius:12px;padding:14px;font-size:16px;font-weight:600;background:var(--blue);color:#fff;margin-top:8px;text-align:center;display:block;font-family:inherit}
  button.alt,.btn.alt{background:#e4eafb;color:#2c4bb8}
  #reader{width:100%;margin-top:8px;display:none;border-radius:12px;overflow:hidden}
  .note{font-size:13px;color:var(--muted);margin-top:8px;line-height:1.45}
  .warn{background:#fff6e0;border:1px solid #f0d38a;color:#6a4e00;border-radius:12px;padding:12px;font-size:13px;margin-top:8px;display:none;line-height:1.5}
  .warn ol{margin:6px 0 0;padding-left:20px}
  ul{list-style:none;padding:0;margin:8px 0 0} li{padding:8px 0;border-top:1px solid #edf0f5;font-size:14px;word-break:break-all}
  .dead{text-align:center;padding:30px 10px}
  #hiddenReader{position:absolute;left:-9999px;top:0;width:640px;height:480px;overflow:hidden}
</style></head><body>
<?php if (!$valid): ?>
  <div class="card dead"><h1>Session unavailable</h1>
  <p class="note"><?= $info ? 'This receiving session has ended or expired.' : 'This link is not valid.' ?> Ask the admin to show a new QR code on the Receive product page.</p></div>
<?php else: ?>
  <div class="card">
    <div class="eyebrow">Receiving</div>
    <h1><?= e($product) ?></h1>
    <div class="count" id="count">0</div>
    <div class="note" style="margin-top:2px">units scanned in this batch</div>
    <div class="steps">
      <div class="step now" id="step1"><b>1. Product</b><span id="step1t">Scan the product barcode on the box</span></div>
      <div class="step" id="step2"><b>2. Serials</b><span>Scan each unit's serial number</span></div>
    </div>
    <div id="result">Ready. Point the camera at a barcode.</div>
  </div>
  <div class="card">
    <div id="reader"></div>
    <div id="hiddenReader"></div>
    <button id="camBtn">Start camera</button>
    <label class="btn alt" for="photo" id="photoBtn">Scan from a photo instead</label>
    <input type="file" id="photo" accept="image/*" capture="environment" style="display:none">
    <div class="warn" id="httpsWarn"><b>Live camera is switched off by your browser</b> because this page is not on a secure (https) address. To scan live, ask the admin to open the system with an https address, or on Android Chrome allow this address once:
      <ol><li>Open <b>chrome://flags</b></li><li>Search <b>Insecure origins treated as secure</b></li><li>Add this site's address, set to Enabled, and relaunch Chrome</li></ol>
      Until then you can use <b>Scan from a photo</b>: take a close, sharp picture of one barcode.</div>
    <div class="note">Every scan is checked against the product and sent to the admin's computer. The admin confirms and saves the batch there.</div>
  </div>
  <div class="card"><div class="eyebrow">Last scans</div><ul id="last"><li style="border:0;color:#7a869a">Nothing scanned yet.</li></ul></div>

<script src="/electrotrack/assets/js/vendor/html5-qrcode.min.js"></script>
<script src="/electrotrack/assets/js/vendor/zbar-wasm.js"></script>
<script>
(function () {
  const TOKEN = <?= json_encode($token) ?>;
  const $ = id => document.getElementById(id);
  const result = $('result'), countEl = $('count'), lastEl = $('last');
  let dead = false, scanner = null, lastCode = '', lastTime = 0, busy = false;

  function say(text, ok, sub) {
    result.className = ok === null ? '' : (ok ? 'ok' : 'bad');
    result.textContent = text;
    if (sub) { const s = document.createElement('small'); s.textContent = sub; result.append(s); }
  }
  function feedback(ok) {
    if (navigator.vibrate) navigator.vibrate(ok ? 60 : [80, 60, 80]);
    try {
      const c = new (window.AudioContext || window.webkitAudioContext)(), o = c.createOscillator();
      o.frequency.value = ok ? 880 : 220; o.connect(c.destination); o.start();
      setTimeout(() => { o.stop(); c.close(); }, ok ? 90 : 250);
    } catch (e) {}
  }
  async function api(action, serial) {
    const fd = new FormData();
    fd.append('t', TOKEN); fd.append('action', action); fd.append('src', 'phone');
    if (serial) fd.append('serial', serial);
    const r = await fetch('/electrotrack/api/scan_add.php', { method: 'POST', body: fd });
    return r.json();
  }
  function setSteps(d) {
    const s1 = $('step1'), s2 = $('step2');
    if (d.verified) {
      s1.className = 'step done';
      $('step1t').textContent = d.has_barcode ? 'Right product confirmed' : 'No product barcode saved, check skipped';
      s2.className = 'step now';
    } else {
      s1.className = 'step now'; s2.className = 'step';
      $('step1t').textContent = 'Scan the product barcode on the box';
    }
  }
  function show(d) {
    if (typeof d.count === 'number') countEl.textContent = d.count;
    if (typeof d.verified === 'boolean') setSteps(d);
    if (d.last) {
      lastEl.innerHTML = '';
      if (!d.last.length) lastEl.innerHTML = '<li style="border:0;color:#7a869a">Nothing scanned yet.</li>';
      d.last.forEach(s => { const li = document.createElement('li'); li.textContent = s; lastEl.append(li); });
    }
    if (d.state && d.state !== 'open') endSession(d.message);
  }
  function endSession(text) {
    dead = true; say(text || 'Session ended.', false);
    stopZbarLoop(); if (scanner) { scanner.stop().catch(() => {}); }
    document.querySelectorAll('button,label.btn').forEach(b => b.style.display = 'none');
  }
  async function submit(code) {
    code = String(code || '').trim();
    if (!code || busy || dead) return;
    busy = true;
    try {
      const d = await api('add', code);
      show(d);
      if (d.state === 'open') {
        feedback(d.ok);
        const head = d.ok ? (d.code === 'verified' ? 'Success: right product' : 'Success') : 'Not accepted';
        say(head, d.ok, d.message);
      }
    } catch (e) { feedback(false); say('No connection to the computer', false, 'Check that your phone is on the same Wi-Fi.'); }
    busy = false;
  }

  // ---- scanner configuration ----
  const FORMATS = () => [
    Html5QrcodeSupportedFormats.CODE_128, Html5QrcodeSupportedFormats.CODE_39,
    Html5QrcodeSupportedFormats.EAN_13, Html5QrcodeSupportedFormats.EAN_8,
    Html5QrcodeSupportedFormats.UPC_A, Html5QrcodeSupportedFormats.UPC_E,
    Html5QrcodeSupportedFormats.ITF, Html5QrcodeSupportedFormats.CODABAR,
    Html5QrcodeSupportedFormats.QR_CODE ];
  const cfg = () => ({ verbose: false, formatsToSupport: FORMATS(),
    experimentalFeatures: { useBarCodeDetectorIfSupported: true } });

  const secure = window.isSecureContext && navigator.mediaDevices && navigator.mediaDevices.getUserMedia;
  const camBtn = $('camBtn'), reader = $('reader');
  if (!secure) { camBtn.style.display = 'none'; $('httpsWarn').style.display = 'block'; }

  const hasZbar = typeof zbarWasm !== 'undefined';
  let zTimer = null, zBusy = false;
  function onCode(code) {
    const now = Date.now();
    if (code === lastCode && now - lastTime < 2500) return;   // same code read repeatedly
    lastCode = code; lastTime = now; submit(code);
  }
  function startZbarLoop() {
    if (!hasZbar) return;
    const c = document.createElement('canvas'), g = c.getContext('2d', { willReadFrequently: true });
    zTimer = setInterval(async () => {
      const v = reader.querySelector('video');
      if (!v || v.readyState < 2 || !v.videoWidth || zBusy) return;
      zBusy = true;
      try {
        const k = Math.min(1, 1280 / Math.max(v.videoWidth, v.videoHeight));
        c.width = Math.round(v.videoWidth * k); c.height = Math.round(v.videoHeight * k);
        g.drawImage(v, 0, 0, c.width, c.height);
        const syms = await zbarWasm.scanImageData(g.getImageData(0, 0, c.width, c.height));
        if (syms.length) onCode(syms[0].decode());
      } catch (e) {}
      zBusy = false;
    }, 250);
  }
  function stopZbarLoop() { if (zTimer) { clearInterval(zTimer); zTimer = null; } }

  camBtn.addEventListener('click', async () => {
    if (scanner) {
      stopZbarLoop();
      await scanner.stop().catch(() => {}); scanner.clear(); scanner = null;
      reader.style.display = 'none'; camBtn.textContent = 'Start camera'; return;
    }
    reader.style.display = 'block';
    scanner = new Html5Qrcode('reader', cfg());
    const constraints = { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 }, advanced: [{ focusMode: 'continuous' }] };
    try {
      await scanner.start({ facingMode: 'environment' }, {
        fps: 10, videoConstraints: constraints,
        qrbox: (w, h) => ({ width: Math.floor(Math.min(w * 0.92, 340)), height: Math.floor(Math.min(h * 0.55, 170)) })
      }, onCode);
      startZbarLoop();
      camBtn.textContent = 'Stop camera';
    } catch (err) { stopZbarLoop(); scanner = null; reader.style.display = 'none'; say('Camera unavailable', false, String(err)); }
  });

  // ---- photo scan: shrink the photo and try several crops until a barcode is found ----
  async function toBitmap(file) {
    if (window.createImageBitmap) { try { return await createImageBitmap(file); } catch (e) {} }
    return await new Promise((res, rej) => {
      const img = new Image(); img.onload = () => res(img); img.onerror = rej; img.src = URL.createObjectURL(file);
    });
  }
  function variant(bmp, maxSide, crop, rotate) {
    const sw = bmp.width, sh = bmp.height;
    const cw = Math.round(sw * crop), ch = Math.round(sh * crop);
    const sx = Math.round((sw - cw) / 2), sy = Math.round((sh - ch) / 2);
    const k = Math.min(1, maxSide / Math.max(cw, ch));
    const w = Math.max(1, Math.round(cw * k)), h = Math.max(1, Math.round(ch * k));
    const c = document.createElement('canvas');
    c.width = rotate ? h : w; c.height = rotate ? w : h;
    const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);
    if (rotate) { g.translate(c.width / 2, c.height / 2); g.rotate(Math.PI / 2); g.drawImage(bmp, sx, sy, cw, ch, -w / 2, -h / 2, w, h); }
    else g.drawImage(bmp, sx, sy, cw, ch, 0, 0, w, h);
    return new Promise(res => c.toBlob(b => res(new File([b], 'p.png', { type: 'image/png' })), 'image/png'));
  }
  async function decodeWithZbar(bmp) {
    if (typeof zbarWasm === 'undefined') return null;
    for (const [side, crop, rot] of [[2000, 1, false], [1200, 1, false], [3000, 1, false], [2000, 0.6, false], [1600, 1, true]]) {
      try {
        const f = await variant(bmp, side, crop, rot), b = await createImageBitmap(f);
        const c = document.createElement('canvas'); c.width = b.width; c.height = b.height;
        const g = c.getContext('2d', { willReadFrequently: true }); g.drawImage(b, 0, 0);
        const syms = await zbarWasm.scanImageData(g.getImageData(0, 0, c.width, c.height));
        if (syms.length) return syms[0].decode();
      } catch (e) { /* try the next variant */ }
    }
    return null;
  }
  async function decodePhoto(file) {
    const bmp = await toBitmap(file);
    const z = await decodeWithZbar(bmp);
    if (z) return z;
    const s = new Html5Qrcode('hiddenReader', cfg());
    const tries = [[1600, 1, false], [1000, 1, false], [1600, 0.6, false], [1000, 0.6, false], [1600, 1, true], [1000, 1, true], [2400, 0.45, false]];
    try {
      for (const [side, crop, rot] of tries) {
        try { return await s.scanFile(await variant(bmp, side, crop, rot), false); } catch (e) { /* try the next variant */ }
      }
    } finally { try { s.clear(); } catch (e) {} }
    throw new Error('not found');
  }
  const photo = $('photo');
  photo.addEventListener('change', async () => {
    const file = photo.files && photo.files[0];
    if (!file) return;
    say('Reading photo...', null);
    try { await submit(await decodePhoto(file)); }
    catch (e) { feedback(false); say('No barcode found in that photo', false, 'Get closer, keep the barcode flat and sharp, and try again.'); }
    photo.value = '';
  });

  // Keep-alive: lets the admin see the phone is connected, shows the current step, notices when the session ends.
  async function ping() { if (dead) return; try { show(await api('ping')); } catch (e) {} }
  ping(); setInterval(ping, 5000);
})();
</script>
<?php endif; ?>
</body></html>
