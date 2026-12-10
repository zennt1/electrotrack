<?php
$tab = $tab ?? 'products';
$tabs = [
    'products'  => ['/electrotrack/products/',  'bi-box-seam', 'Product catalog'],
    'inventory' => ['/electrotrack/inventory/', 'bi-inboxes',  'Inventory'],
    'receive'   => ['/electrotrack/serials/',   'bi-upc-scan', 'Receive product'],
];
?>
<ul class="nav nav-pills mb-3 flex-wrap gap-1">
<?php foreach ($tabs as $key => [$href, $icon, $label]): ?>
<li class="nav-item"><a class="nav-link py-1 px-3 <?= $tab === $key ? 'active' : '' ?>" href="<?= $href ?>"><i class="bi <?= $icon ?> me-1"></i><?= $label ?></a></li>
<?php endforeach; ?>
</ul>
