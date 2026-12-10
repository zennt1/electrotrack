<?php
declare(strict_types=1);
if (session_status() !== PHP_SESSION_ACTIVE) {
    // Harden the session cookie before PHP creates the session.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/electrotrack/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    // Expire abandoned sessions after 30 minutes, with a 12-hour hard limit.
    $now = time();
    if (!empty($_SESSION['last_activity']) && ($now - (int)$_SESSION['last_activity']) > 1800) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', $now - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        session_start();
    } elseif (!empty($_SESSION['created_at']) && ($now - (int)$_SESSION['created_at']) > 43200) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['created_at'] = $_SESSION['created_at'] ?? $now;
    $_SESSION['last_activity'] = $now;
}

// Baseline browser protections for all application responses.
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Frame-Options: SAMEORIGIN');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
}
date_default_timezone_set('Asia/Manila');

function e(?string $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function redirect(string $path): never {
    header('Location: ' . $path);
    exit;
}
function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}
function require_login(): void {
    if (!current_user()) redirect('/electrotrack/auth/login.php');
}
function require_role(array $roles): void {
    require_login();
    if (!in_array(current_user()['role'], $roles, true)) {
        http_response_code(403);
        exit('Access denied.');
    }
}
function flash(string $message, string $type = 'success'): void {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}
function take_flash(): ?array {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_valid(?string $token): bool {
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}
function json_out(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}



/** Create one notification for each matching staff role. Repeated event keys are safely ignored. */
function notify_inventory_roles(PDO $pdo, string $eventKey, string $title, string $message, string $type = 'info', string $url = '/electrotrack/'): void {
    $q = $pdo->prepare("SELECT user_id FROM users WHERE role IN ('admin','warehouse','sales')");
    $q->execute();
    $ins = $pdo->prepare("INSERT IGNORE INTO notifications(user_id,event_key,title,message,notification_type,target_url) VALUES(?,?,?,?,?,?)");
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        $ins->execute([(int)$uid, $eventKey, $title, $message, $type, $url]);
    }
}

/** Keep one active low-stock alert per product and user; clear it when stock recovers. */
function sync_low_stock_notifications(PDO $pdo): void {
    try {
        $rows = $pdo->query("SELECT p.product_id,p.product_name,p.minimum_stock,
            CASE WHEN p.tracking_type='quantity' THEN p.stock_quantity
                 ELSE (SELECT COUNT(*) FROM serial_numbers sn WHERE sn.product_id=p.product_id AND sn.status='available') END AS available
            FROM products p")->fetchAll();
        $users = $pdo->query("SELECT user_id FROM users WHERE role IN ('admin','warehouse')")->fetchAll(PDO::FETCH_COLUMN);
        $ins = $pdo->prepare("INSERT INTO notifications(user_id,event_key,title,message,notification_type,target_url)
            VALUES(?,?,?,?, 'warning', '/electrotrack/products/')
            ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message)");
        $clear = $pdo->prepare("DELETE FROM notifications WHERE user_id=? AND event_key=?");
        foreach ($rows as $r) {
            $key = 'low-stock-' . (int)$r['product_id'];
            foreach ($users as $uid) {
                if ((int)$r['available'] <= (int)$r['minimum_stock']) {
                    $ins->execute([(int)$uid,$key,'Low stock: '.$r['product_name'],
                        $r['product_name'].' has '.$r['available'].' unit(s) available; minimum stock is '.$r['minimum_stock'].'.']);
                } else {
                    $clear->execute([(int)$uid,$key]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Notification sync: '.$e->getMessage());
    }
}
