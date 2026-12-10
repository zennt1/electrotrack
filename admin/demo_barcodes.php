<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/demo_data.php';
require_role(['admin']);

$registered = array_flip($pdo->query("SELECT serial_number FROM serial_numbers WHERE serial_number LIKE 'DEMO-%'")->fetchAll(PDO::FETCH_COLUMN));
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Demo barcode sheet · ElectroTrack</title>
<style>
  body{font-family:system-ui,Segoe UI,Roboto,sans-serif;color:#172033;margin:0;padding:20px;background:#fff}
  h1{font-size:20px;margin:0 0 4px} .sub{color:#667085;font-size:13px;margin-bottom:16px}
  .bar{display:flex;gap:8px;margin-bottom:18px} button{padding:8px 14px;border:1px solid #5578e8;background:#5578e8;color:#fff;border-radius:8px;font-size:14px;cursor:pointer}
  .product{margin-top:26px;break-inside:avoid-page}
  h2{font-size:17px;margin:0} .meta{color:#667085;font-size:12px;margin:2px 0 10px}
  h3{font-size:12px;letter-spacing:.04em;color:#667085;margin:12px 0 6px;font-weight:600}
  .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:10px}
  .card{border:1px dashed #b8c2d6;border-radius:10px;padding:8px;text-align:center;break-inside:avoid;position:relative}
  .card.prod{border:2px solid #5578e8;background:#f4f7ff;max-width:300px}
  .card svg{width:100%;height:auto;max-height:120px}
  .done{opacity:.45} .tag{position:absolute;top:6px;right:8px;background:#1f9d74;color:#fff;font-size:11px;padding:2px 8px;border-radius:99px}
  .tip{background:#f2f6fc;border-radius:10px;padding:10px 14px;font-size:13px;margin-bottom:10px;line-height:1.5}
  @media print{.bar,.tip{display:none} body{padding:0} .done{opacity:1} .tag{display:none} .product{page-break-inside:avoid}}
</style></head><body>
<h1>Demo barcode sheet</h1>
<div class="sub">Each product has one product barcode (EAN-13, scanned first) and five serial number barcodes (Code 128).</div>
<div class="bar"><button onclick="window.print()">Print this sheet</button></div>
<div class="tip"><b>How to use:</b> on the phone, scan a product's <b>product barcode</b> first, then its <b>serial numbers</b>. Scanning another product's barcode or serials is rejected. Print the sheet, or show it on screen at full size with the brightness turned down a little. Hold the phone 15 to 25 cm away with the barcode flat. Serials already received are dimmed and rejected as "already registered".</div>
<?php foreach (demo_catalog() as $d): ?>
  <div class="product">
    <h2><?= e($d['name']) ?></h2>
    <div class="meta"><?= e($d['brand'].' '.$d['model']) ?></div>
    <h3>PRODUCT BARCODE (scan first)</h3>
    <div class="grid"><div class="card prod"><svg class="bc" data-code="<?= e($d['barcode']) ?>" data-format="EAN13"></svg></div></div>
    <h3>SERIAL NUMBERS (scan one per unit)</h3>
    <div class="grid">
    <?php foreach (demo_serials($d) as $sn): $got = isset($registered[$sn]); ?>
      <div class="card <?= $got ? 'done' : '' ?>"><?php if ($got): ?><span class="tag">Received</span><?php endif; ?>
        <svg class="bc" data-code="<?= e($sn) ?>" data-format="CODE128"></svg>
      </div>
    <?php endforeach; ?>
    </div>
  </div>
<?php endforeach; ?>
<script src="/electrotrack/assets/js/vendor/JsBarcode.all.min.js"></script>
<script>
document.querySelectorAll('svg.bc').forEach(function (el) {
  JsBarcode(el, el.dataset.code, { format: el.dataset.format, width: 2.2, height: 80, displayValue: true, fontSize: 16, margin: 12 });
});
</script>
</body></html>
