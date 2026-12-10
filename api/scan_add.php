<?php
// Receives scans for a receiving session. No login: the long random session token is the credential,
// and it only allows adding scans to that one open session.
//
// Receiving works in two steps:
//   1. Scan the PRODUCT barcode (box barcode). It must match the product chosen on the computer.
//      (Skipped automatically when the product has no barcode saved.)
//   2. Scan each unit's SERIAL barcode. Serials must not be a product barcode, must match the
//      product's serial prefix (if one is set), and must not already exist.
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/receiving.php';
ensure_scan_tables($pdo);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'state' => 'invalid', 'message' => 'POST only.'], 405);

$token = (string)($_POST['t'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $token)) json_out(['ok' => false, 'state' => 'invalid', 'message' => 'Invalid session link.'], 404);

$st = $pdo->prepare("SELECT s.session_id,s.status,s.product_id,s.product_verified,(s.expires_at > NOW()) AS live,
                            p.product_name,p.brand,p.model,p.barcode,p.serial_prefix
                     FROM scan_sessions s JOIN products p ON p.product_id=s.product_id WHERE s.token=? LIMIT 1");
$st->execute([$token]);
$s = $st->fetch();
if (!$s) json_out(['ok' => false, 'state' => 'invalid', 'message' => 'Unknown session. Ask for a new QR code.'], 404);
if ($s['status'] !== 'open') json_out(['ok' => false, 'state' => 'closed', 'message' => 'This receiving session has ended.']);
if (!(int)$s['live']) json_out(['ok' => false, 'state' => 'expired', 'message' => 'This session expired. Ask for a new QR code.']);

$sid = (int)$s['session_id'];
$product = trim($s['product_name'] . ' · ' . $s['brand'] . ' ' . $s['model'], ' ·');
$action = (string)($_POST['action'] ?? 'ping');
$fromPhone = (($_POST['src'] ?? '') === 'phone');
if ($fromPhone) $pdo->prepare("UPDATE scan_sessions SET last_seen=NOW() WHERE session_id=?")->execute([$sid]);

$verified = (int)$s['product_verified'] === 1;
$hasBarcode = trim((string)$s['barcode']) !== '';
$prefix = trim((string)$s['serial_prefix']);
$message = ''; $ok = true; $code = 'ok';

if ($action === 'add') {
    $scan = trim((string)($_POST['serial'] ?? ''));
    $count = (int)$pdo->query("SELECT COUNT(*) FROM scan_items WHERE session_id=$sid")->fetchColumn();

    // Does this code belong to some product as its product barcode?
    $other = null;
    if ($scan !== '' && strlen($scan) <= 150) {
        $bq = $pdo->prepare("SELECT product_id,product_name,brand,model FROM products WHERE barcode=? LIMIT 1");
        $bq->execute([$scan]);
        $other = $bq->fetch() ?: null;
    }

    if ($scan === '' || strlen($scan) > 150 || preg_match('/[\x00-\x1F]/', $scan)) {
        $ok = false; $code = 'invalid'; $message = 'That code could not be read. Try again.';
    } elseif (!$verified) {
        // Step 1: this scan must be the product barcode.
        if ($other && (int)$other['product_id'] === (int)$s['product_id']) {
            $pdo->prepare("UPDATE scan_sessions SET product_verified=1 WHERE session_id=?")->execute([$sid]);
            $verified = true; $code = 'verified';
            $message = 'Right product confirmed. Now scan each unit\'s serial number.';
        } elseif ($other) {
            $ok = false; $code = 'wrong_product';
            $message = 'Wrong product. That barcode is for ' . trim($other['product_name'] . ' ' . $other['brand'] . ' ' . $other['model']) . ', but you are receiving ' . $s['product_name'] . '.';
        } else {
            $ok = false; $code = 'need_product';
            $message = 'Scan the product barcode on the box first, not a serial number.';
        }
    } elseif ($other) {
        $ok = false; $code = 'product_barcode';
        $message = ((int)$other['product_id'] === (int)$s['product_id'])
            ? 'Product already confirmed. Scan the unit\'s serial number now.'
            : 'That is the product barcode of ' . $other['product_name'] . ', not a serial number.';
    } elseif ($prefix !== '' && stripos($scan, $prefix) !== 0) {
        $ok = false; $code = 'wrong_serial';
        $message = "This serial does not belong to {$s['product_name']} (its serials start with $prefix).";
    } elseif ($count >= 500) {
        $ok = false; $code = 'full'; $message = 'Batch limit reached (500). Confirm this batch first.';
    } else {
        $q = $pdo->prepare("SELECT 1 FROM serial_numbers WHERE serial_number=? LIMIT 1");
        $q->execute([$scan]);
        if ($q->fetchColumn()) {
            $ok = false; $code = 'registered'; $message = "$scan is already registered in the system.";
        } else {
            try {
                $pdo->prepare("INSERT INTO scan_items(session_id,serial_number) VALUES(?,?)")->execute([$sid, $scan]);
                $message = "Added $scan";
            } catch (PDOException $e) {
                $ok = false; $code = 'duplicate'; $message = "$scan was already scanned in this batch.";
            }
        }
    }
}

$count = (int)$pdo->query("SELECT COUNT(*) FROM scan_items WHERE session_id=$sid")->fetchColumn();
$last = $pdo->query("SELECT serial_number FROM scan_items WHERE session_id=$sid ORDER BY scan_id DESC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
json_out([
    'ok' => $ok, 'code' => $code, 'state' => 'open', 'message' => $message, 'count' => $count, 'product' => $product,
    'verified' => $verified, 'has_barcode' => $hasBarcode, 'prefix' => $prefix, 'last' => $last,
]);
