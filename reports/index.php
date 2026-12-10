<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/exports.php';
require_login();
$pageTitle = 'Reports';
$active = 'reports';
$isAdmin = current_user()['role'] === 'admin';
$byStatus = $pdo->query("SELECT status,COUNT(*) total FROM serial_numbers GROUP BY status")->fetchAll();
$byProduct = $pdo->query("SELECT p.product_name, p.tracking_type, CASE WHEN p.tracking_type='quantity' THEN p.stock_quantity ELSE COUNT(s.serial_id) END units FROM products p LEFT JOIN serial_numbers s ON s.product_id=p.product_id GROUP BY p.product_id,p.product_name,p.tracking_type,p.stock_quantity ORDER BY units DESC")->fetchAll();
$groups = [];
foreach (export_datasets() as $k => $d) $groups[$d['group']][$k] = $d;
$zipOk = class_exists('ZipArchive');
require __DIR__.'/../includes/header.php';
?>
<div class="page-heading"><div><div class="eyebrow">ANALYTICS</div><h1>Reports</h1><p>Inventory status, product-level unit counts and data downloads.</p></div><button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print report</button></div>

<div class="dashboard-grid">
  <div class="panel"><div class="panel-head"><h3>Serialized unit status</h3></div><div class="chart-wrap"><canvas id="statusChart"></canvas></div></div>
  <div class="table-panel"><div class="panel-head"><h3>Units by product</h3></div>
    <table class="table"><thead><tr><th>PRODUCT</th><th>TRACKING</th><th>CURRENT UNITS</th></tr></thead><tbody>
    <?php foreach ($byProduct as $r): ?><tr><td><?= e($r['product_name']) ?></td><td><?= e(ucfirst($r['tracking_type'])) ?></td><td><?= (int)$r['units'] ?></td></tr><?php endforeach; ?>
    <?php if (!$byProduct): ?><tr><td colspan="3"><div class="empty-state">No products yet.</div></td></tr><?php endif; ?>
    </tbody></table></div>
</div>

<?php if ($isAdmin): ?>
<div class="content-card mt-3" id="downloads">
  <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-3">
    <div><h6 class="mb-1">Download data</h6>
      <div class="text-muted small">Choose a category and a file type. CSV opens in Excel or Google Sheets; TXT opens in Notepad as an easy-to-read table.</div></div>
    <div class="d-flex align-items-end gap-2 flex-wrap">
      <div><label class="form-label small mb-1">From (optional)</label><input type="date" id="dlFrom" class="form-control form-control-sm"></div>
      <div><label class="form-label small mb-1">To (optional)</label><input type="date" id="dlTo" class="form-control form-control-sm"></div>
    </div>
  </div>
  <div class="small text-muted mb-3">The date range applies to sales, receiving and history downloads (marked with <i class="bi bi-calendar3"></i>). Products, inventory, units and contacts are always the current list.</div>

  <?php foreach ($groups as $g => $items): ?>
  <div class="fw-semibold mb-2 mt-3"><?= e($g) ?></div>
  <div class="list-group mb-1">
    <?php foreach ($items as $k => $d): ?>
    <div class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
      <div><b><?= e($d['title']) ?></b><?php if ($d['dated']): ?> <i class="bi bi-calendar3 text-muted small" title="Uses the date range"></i><?php endif; ?>
        <div class="text-muted small"><?= e($d['desc']) ?></div></div>
      <div class="d-flex gap-2">
        <a class="btn btn-outline-primary btn-sm js-dl" data-dated="<?= $d['dated'] ? 1 : 0 ?>" href="/electrotrack/reports/export.php?dataset=<?= e($k) ?>&format=csv"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
        <a class="btn btn-outline-secondary btn-sm js-dl" data-dated="<?= $d['dated'] ? 1 : 0 ?>" href="/electrotrack/reports/export.php?dataset=<?= e($k) ?>&format=txt"><i class="bi bi-filetype-txt me-1"></i>TXT</a>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endforeach; ?>

  <div class="fw-semibold mb-2 mt-4">Everything at once</div>
  <div class="list-group">
    <div class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
      <div><b>All data</b><div class="text-muted small">Every category above, <?= $zipOk ? 'as one text file or a ZIP of CSV files sorted into folders.' : 'as one text file with a section for each category.' ?></div></div>
      <div class="d-flex gap-2">
        <a class="btn btn-primary btn-sm js-dl" data-dated="1" href="/electrotrack/reports/export.php?dataset=all&format=txt"><i class="bi bi-download me-1"></i>All data (TXT)</a>
        <?php if ($zipOk): ?><a class="btn btn-primary btn-sm js-dl" data-dated="1" href="/electrotrack/reports/export.php?dataset=all&format=zip"><i class="bi bi-file-earmark-zip me-1"></i>All data (ZIP of CSVs)</a><?php endif; ?>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  var from = document.getElementById('dlFrom'), to = document.getElementById('dlTo');
  function update() {
    document.querySelectorAll('.js-dl').forEach(function (a) {
      var base = a.getAttribute('href').split('&from=')[0].split('&to=')[0];
      if (a.dataset.dated === '1') {
        if (from.value) base += '&from=' + from.value;
        if (to.value) base += '&to=' + to.value;
      }
      a.setAttribute('href', base);
    });
  }
  from.addEventListener('change', update); to.addEventListener('change', update);
})();
</script>
<?php endif; ?>

<script>
new Chart(document.getElementById('statusChart'), {
  type: 'doughnut',
  data: { labels: <?= json_encode(array_column($byStatus, 'status')) ?>,
          datasets: [{ data: <?= json_encode(array_map('intval', array_column($byStatus, 'total'))) ?>,
                       backgroundColor: ['#6484ed', '#43b99a', '#f0b35d', '#d97c7c', '#9b8bd8'], borderWidth: 0 }] },
  options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
});
</script>
<?php require __DIR__.'/../includes/footer.php'; ?>
