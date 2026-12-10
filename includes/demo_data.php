<?php
// Demo catalog used by admin/demo.php and the printable barcode sheet.
// Laptops and computers only. Prices are sample figures in pesos.

/** Completes a 12-digit base into a valid 13-digit EAN-13 (adds the check digit). */
function ean13(string $base12): string {
    $sum = 0;
    foreach (str_split($base12) as $i => $d) $sum += (int)$d * ($i % 2 === 0 ? 1 : 3);
    return $base12 . ((10 - $sum % 10) % 10);
}
function demo_catalog(): array {
    $rows = [
        ['IdeaPad 3 15 (Demo)',      'Lenovo', 'IdeaPad 3 15IAU7', 'Laptops',           32990, 2, 'LEN', [1, 2, 3, 3, 4, 5], 4],
        ['15s Laptop (Demo)',        'HP',     '15s-fq5000',       'Laptops',           29990, 2, 'HPL', [1, 1, 2, 2, 3, 3], 3],
        ['Vivobook 15 (Demo)',       'ASUS',   'X1504ZA',          'Laptops',           31990, 2, 'ASU', [0, 1, 1, 3, 2, 2], 2],
        ['Aspire 5 (Demo)',          'Acer',   'A515-57',          'Laptops',           34990, 2, 'ACE', [1, 1, 1, 2, 1, 3], 1],
        ['OptiPlex 3000 SFF (Demo)', 'Dell',   'OptiPlex 3000',    'Desktop Computers', 28990, 2, 'OPT', [2, 2, 1, 2, 3, 1], 5],
        ['All-in-One 24 (Demo)',     'HP',     '24-cb1000',        'All-in-One PCs',    38990, 1, 'AIO', [0, 1, 1, 1, 2, 1], 1],
    ];
    $out = [];
    foreach ($rows as $i => [$name, $brand, $model, $cat, $price, $min, $code, $sales, $leave]) {
        $out[] = ['name' => $name, 'brand' => $brand, 'model' => $model, 'category' => $cat, 'price' => $price, 'min' => $min,
                  'prefix' => "DEMO-$code", 'serial_prefix' => "DEMO-$code-", 'count' => 5,
                  'barcode' => ean13(sprintf('2001000000%02d', $i + 1)),
                  'code' => $code, 'sales' => $sales, 'leave' => $leave];   // sales/leave drive the optional sample history
    }
    return $out;
}
function demo_serials(array $item): array {
    $out = [];
    for ($i = 1; $i <= $item['count']; $i++) $out[] = sprintf('%s-%04d', $item['prefix'], $i);
    return $out;
}
