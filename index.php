
<?php
require_once __DIR__.'/config/database.php';
require_once __DIR__.'/config/app.php';

if (!empty($_SESSION['customer_portal'])) redirect('/electrotrack/customer/');
if (!empty($_SESSION['supplier_portal'])) redirect('/electrotrack/supplier/');
if (!current_user()) redirect('/electrotrack/auth/login.php');

$pageTitle = 'Dashboard';
$active = 'dashboard';

$totalProducts = (int)$pdo->query(
    "SELECT COUNT(*) FROM products"
)->fetchColumn();

$totalSerials = (int)$pdo->query(
    "SELECT COUNT(*) FROM serial_numbers"
)->fetchColumn();

$availableSerials = (int)$pdo->query(
    "SELECT COUNT(*) FROM serial_numbers WHERE status='available'"
)->fetchColumn();
$availableQuantity = (int)$pdo->query(
    "SELECT COALESCE(SUM(stock_quantity),0) FROM products WHERE tracking_type='quantity'"
)->fetchColumn();
$available = $availableSerials + $availableQuantity;

$sold = (int)$pdo->query(
    "SELECT COUNT(*) FROM serial_numbers WHERE status='sold'"
)->fetchColumn();

/* Low-stock products across serialized and quantity-tracked inventory. */
$low = (int)$pdo->query("
    SELECT COUNT(*)
    FROM (
        SELECT p.product_id
        FROM products p
        LEFT JOIN serial_numbers s
            ON s.product_id = p.product_id
            AND s.status = 'available'
        GROUP BY p.product_id, p.minimum_stock, p.tracking_type, p.stock_quantity
        HAVING CASE WHEN p.tracking_type = 'quantity'
                    THEN p.stock_quantity
                    ELSE COUNT(s.serial_id) END <= p.minimum_stock
    ) x
")->fetchColumn();

/* RECENT TRANSACTIONS */
$recent = $pdo->query("
    SELECT
        t.transaction_id,
        t.transaction_type,
        t.transaction_date,
        t.status,
        u.full_name,
        COALESCE(
            c.customer_name,
            s.supplier_name,
            'Inventory adjustment'
        ) AS party
    FROM transactions t
    JOIN users u ON u.user_id = t.user_id
    LEFT JOIN customers c ON c.customer_id = t.customer_id
    LEFT JOIN suppliers s ON s.supplier_id = t.supplier_id
    ORDER BY t.transaction_id DESC
    LIMIT 6
")->fetchAll();

/* LAST 6 MONTHS (real history, oldest first) */
$monthKeys = []; $monthLabels = [];
for ($i = 5; $i >= 0; $i--) {
    $d = new DateTime('first day of this month');
    $d->modify("-$i month");
    $monthKeys[] = $d->format('Y-m');
    $monthLabels[] = $d->format('M Y');
}
$since = $monthKeys[0] . '-01';

/* UNITS RECEIVED vs SOLD PER MONTH (bar graph) */
$recv = array_fill_keys($monthKeys, 0);
$soldM = array_fill_keys($monthKeys, 0);
$st = $pdo->prepare("
    SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') ym, t.transaction_type tt, SUM(ti.quantity) q
    FROM transactions t JOIN transaction_items ti ON ti.transaction_id = t.transaction_id
    WHERE t.status = 'posted' AND t.transaction_type IN ('stock_in','sale') AND t.transaction_date >= ?
    GROUP BY ym, tt");
$st->execute([$since]);
foreach ($st as $r) {
    if ($r['tt'] === 'stock_in' && isset($recv[$r['ym']])) $recv[$r['ym']] = (int)$r['q'];
    if ($r['tt'] === 'sale' && isset($soldM[$r['ym']])) $soldM[$r['ym']] = (int)$r['q'];
}
$barHasData = array_sum($recv) + array_sum($soldM) > 0;

/* MOST PURCHASED PRODUCTS PER MONTH (line graph): top 5 by units sold */
$perProduct = [];
$st = $pdo->prepare("
    SELECT p.product_id, p.product_name, DATE_FORMAT(t.transaction_date,'%Y-%m') ym, SUM(ti.quantity) q
    FROM transactions t
    JOIN transaction_items ti ON ti.transaction_id = t.transaction_id
    JOIN products p ON p.product_id = ti.product_id
    WHERE t.status = 'posted' AND t.transaction_type = 'sale' AND t.transaction_date >= ?
    GROUP BY p.product_id, p.product_name, ym");
$st->execute([$since]);
foreach ($st as $r) {
    $pid = (int)$r['product_id'];
    $perProduct[$pid]['name'] = $r['product_name'];
    $perProduct[$pid]['m'][$r['ym']] = (int)$r['q'];
}
uasort($perProduct, fn($a, $b) => array_sum($b['m']) <=> array_sum($a['m']));
$perProduct = array_slice($perProduct, 0, 5, true);
$lineSets = [];
foreach ($perProduct as $pr) {
    $lineSets[] = ['label' => $pr['name'], 'data' => array_map(fn($k) => $pr['m'][$k] ?? 0, $monthKeys)];
}

/* CALENDAR: posted activity per day (stock received / sales / other) */
$calData = [];
$st = $pdo->query("SELECT DATE(transaction_date) d, transaction_type tt, COUNT(*) c FROM transactions
                   WHERE status = 'posted' AND transaction_date >= DATE_SUB(CURDATE(), INTERVAL 18 MONTH) GROUP BY d, tt");
foreach ($st as $r) {
    $k = $r['tt'] === 'stock_in' ? 'in' : ($r['tt'] === 'sale' ? 'sale' : 'other');
    $calData[$r['d']][$k] = (int)$r['c'] + ($calData[$r['d']][$k] ?? 0);
}
$todayIso = date('Y-m-d');

require __DIR__.'/includes/header.php';
?>

<div class="page-heading">
    <div>
        <div class="eyebrow">WORKSPACE</div>
        <h1>Dashboard</h1>
        <p>Here's what's happening across your electronics inventory.</p>
    </div>
</div>

<div class="metric-grid">

    <div class="metric-card metric-hover" tabindex="0">
        <div class="metric-top">
            Total products
            <span class="metric-icon"><i class="bi bi-box-seam"></i></span>
        </div>
        <div class="metric-value"><?= number_format($totalProducts) ?></div>
        <div class="metric-foot">Registered product models</div>
    </div>

    <div class="metric-card metric-hover" tabindex="0">
        <div class="metric-top">
            Available units
            <span class="metric-icon"><i class="bi bi-check2-circle"></i></span>
        </div>
        <div class="metric-value"><?= number_format($available) ?></div>
        <div class="metric-foot">
            <span class="positive">●</span> Serialized and quantity-tracked stock
        </div>
    </div>

    <div class="metric-card metric-hover" tabindex="0">
        <div class="metric-top">
            Sold units
            <span class="metric-icon"><i class="bi bi-cart-check"></i></span>
        </div>
        <div class="metric-value"><?= number_format($sold) ?></div>
        <div class="metric-foot">Tracked as sold</div>
    </div>

    <div class="metric-card metric-hover" tabindex="0">
        <div class="metric-top">
            Low-stock products
            <span class="metric-icon"><i class="bi bi-exclamation-circle"></i></span>
        </div>
        <div class="metric-value"><?= number_format($low) ?></div>
        <div class="metric-foot">Includes all tracking types</div>
    </div>

</div>

<div class="dashboard-grid">

    <section>

        <div class="panel">
            <div class="panel-head">
                <h3>Inventory activity</h3>
                <small>Units received vs sold, last 6 months</small>
            </div>
            <?php if (!$barHasData): ?>
            <div class="empty-state" style="padding:36px 10px"><i class="bi bi-bar-chart"></i>No stock movement in the last 6 months yet.</div>
            <?php else: ?>
            <div class="chart-wrap"><canvas id="activityChart"></canvas></div>
            <?php endif; ?>
        </div>

        <div class="panel">
            <div class="panel-head">
                <h3>Most purchased products</h3>
                <small>Units sold each month, top 5</small>
            </div>
            <?php if (!$lineSets): ?>
            <div class="empty-state" style="padding:36px 10px"><i class="bi bi-graph-up"></i>No sales in the last 6 months yet. Sell a unit to see trends here.</div>
            <?php else: ?>
            <div class="chart-wrap" style="height:240px"><canvas id="topChart"></canvas></div>
            <?php endif; ?>
        </div>

    </section>

    <section>

        <div class="panel cal-panel">
            <div class="panel-head" style="margin-bottom:8px">
                <h3>Calendar</h3>
                <button type="button" class="cal-today" id="calToday">Today</button>
            </div>
            <div class="cal-nav">
                <button type="button" class="cal-arrow" id="calPrev" aria-label="Previous month"><i class="bi bi-chevron-left"></i></button>
                <b id="calTitle"></b>
                <button type="button" class="cal-arrow" id="calNext" aria-label="Next month"><i class="bi bi-chevron-right"></i></button>
            </div>
            <div class="cal-grid cal-week"><span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span></div>
            <div class="cal-grid" id="calDays"></div>
            <div class="cal-detail" id="calDetail"></div>
            <div class="cal-legend"><span><i class="dot dot-in"></i>Stock received</span><span><i class="dot dot-sale"></i>Sales</span></div>
        </div>

        <div class="table-panel">

            <div class="panel-head">
                <h3>Recent transaction history</h3>
                <a href="/electrotrack/sales/"
                   class="text-decoration-none small">
                    View all
                </a>
            </div>

            <table class="table">
                <thead>
                    <tr>
                        <th>TRANSACTION</th>
                        <th>DATE</th>
                        <th>STATUS</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (!$recent): ?>
                    <tr>
                        <td colspan="3">
                            <div class="empty-state">
                                <i class="bi bi-receipt"></i>
                                No transactions yet
                            </div>
                        </td>
                    </tr>
                    <?php endif; ?>

                    <?php foreach ($recent as $r): ?>
                    <tr>
                        <td>
                            <b>
                                <?= e(ucwords(str_replace('_', ' ', $r['transaction_type']))) ?>
                            </b>
                            <div class="text-muted">
                                <?= e($r['party']) ?>
                            </div>
                        </td>

                        <td>
                            <?= e(date('d M Y', strtotime($r['transaction_date']))) ?>
                        </td>

                        <td>
                            <span class="status <?= e($r['status']) ?>">
                                <?= e(ucfirst($r['status'])) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>

                </tbody>
            </table>

        </div>

    </section>

</div>

<script>
(function () {
    var PALETTE = ['#5578e8', '#42c6c4', '#f59e0b', '#ef6b8a', '#8b5cf6'];
    var months = <?= json_encode($monthLabels) ?>;
    var small = { font: { size: 11 } };

    var act = document.getElementById('activityChart');
    if (act) new Chart(act, {
        type: 'bar',
        data: { labels: months, datasets: [
            { label: 'Units received', data: <?= json_encode(array_values($recv)) ?>, backgroundColor: '#5578e8', borderRadius: 5, maxBarThickness: 26 },
            { label: 'Units sold', data: <?= json_encode(array_values($soldM)) ?>, backgroundColor: '#42c6c4', borderRadius: 5, maxBarThickness: 26 }
        ] },
        options: { responsive: true, maintainAspectRatio: false,
            plugins: { legend: { labels: { boxWidth: 10, font: { size: 11 } } } },
            scales: { x: { grid: { display: false }, ticks: small },
                      y: { beginAtZero: true, grid: { color: '#f0f2f6' }, ticks: { font: { size: 11 }, precision: 0 } } } }
    });

    var top = document.getElementById('topChart');
    if (top) new Chart(top, {
        type: 'line',
        data: { labels: months, datasets: <?= json_encode($lineSets) ?>.map(function (d, i) {
            return { label: d.label, data: d.data, borderColor: PALETTE[i % 5], backgroundColor: PALETTE[i % 5],
                     tension: .3, borderWidth: 2, pointRadius: 3, pointHoverRadius: 5 };
        }) },
        options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
            plugins: { legend: { labels: { boxWidth: 10, font: { size: 11 } } } },
            scales: { x: { grid: { display: false }, ticks: small },
                      y: { beginAtZero: true, grid: { color: '#f0f2f6' }, ticks: { font: { size: 11 }, precision: 0 },
                           title: { display: true, text: 'Units sold', font: { size: 11 } } } } }
    });

    /* ---- small calendar ---- */
    var DATA = <?= json_encode((object)$calData) ?>;
    var TODAY = <?= json_encode($todayIso) ?>;
    var t = TODAY.split('-');
    var view = new Date(+t[0], +t[1] - 1, 1), picked = TODAY;
    var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    var DAYS = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    function iso(y, m, d) { return y + '-' + String(m + 1).padStart(2, '0') + '-' + String(d).padStart(2, '0'); }
    function plural(n, w) { return n + ' ' + w + (n === 1 ? '' : 's'); }

    function detail() {
        var p = picked.split('-'), d = new Date(+p[0], +p[1] - 1, +p[2]), a = DATA[picked] || {}, parts = [];
        if (a.in) parts.push(plural(a.in, 'stock receipt'));
        if (a.sale) parts.push(plural(a.sale, 'sale'));
        if (a.other) parts.push(plural(a.other, 'adjustment'));
        document.getElementById('calDetail').innerHTML = '';
        var b = document.createElement('b'); b.textContent = DAYS[d.getDay()] + ', ' + d.getDate() + ' ' + MONTHS[d.getMonth()].slice(0, 3);
        var s = document.createElement('span'); s.textContent = parts.length ? parts.join(', ') : 'No activity';
        document.getElementById('calDetail').append(b, s);
    }
    function draw() {
        var y = view.getFullYear(), m = view.getMonth();
        document.getElementById('calTitle').textContent = MONTHS[m] + ' ' + y;
        var grid = document.getElementById('calDays'); grid.innerHTML = '';
        var first = new Date(y, m, 1).getDay(), days = new Date(y, m + 1, 0).getDate();
        for (var i = 0; i < first; i++) grid.appendChild(document.createElement('span'));
        for (var d = 1; d <= days; d++) {
            var key = iso(y, m, d), a = DATA[key], b = document.createElement('button');
            b.type = 'button'; b.className = 'cal-day' + (key === TODAY ? ' today' : '') + (key === picked ? ' picked' : '');
            var n = document.createElement('span'); n.textContent = d; b.appendChild(n);
            var dots = document.createElement('i'); dots.className = 'dots';
            if (a && a.in) { var x = document.createElement('i'); x.className = 'dot dot-in'; dots.appendChild(x); }
            if (a && (a.sale || a.other)) { var z = document.createElement('i'); z.className = 'dot dot-sale'; dots.appendChild(z); }
            b.appendChild(dots);
            (function (k) { b.addEventListener('click', function () { picked = k; draw(); }); })(key);
            grid.appendChild(b);
        }
        detail();
    }
    document.getElementById('calPrev').addEventListener('click', function () { view = new Date(view.getFullYear(), view.getMonth() - 1, 1); draw(); });
    document.getElementById('calNext').addEventListener('click', function () { view = new Date(view.getFullYear(), view.getMonth() + 1, 1); draw(); });
    document.getElementById('calToday').addEventListener('click', function () { view = new Date(+t[0], +t[1] - 1, 1); picked = TODAY; draw(); });
    draw();
})();
</script>

<?php require __DIR__.'/includes/footer.php'; ?>
