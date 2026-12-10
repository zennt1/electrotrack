<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
$type = $_SESSION['otp_account_type'] ?? '';
$id = (int)($_SESSION['otp_account_id'] ?? 0);
if (!in_array($type, ['staff','customer'], true) || $id < 1) redirect('/electrotrack/auth/forgot_password.php');
$table = $type === 'customer' ? 'customer_password_reset_otps' : 'password_reset_otps';
$idColumn = $type === 'customer' ? 'account_id' : 'user_id';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf'] ?? null)) $error = 'Your session expired. Refresh and try again.';
    else {
        $code = trim((string)($_POST['otp'] ?? ''));
        $q = $pdo->prepare("SELECT otp_id,otp_hash,expires_at,attempts FROM {$table} WHERE {$idColumn}=? ORDER BY otp_id DESC LIMIT 1");
        $q->execute([$id]);
        $row = $q->fetch();
        if (!$row || strtotime($row['expires_at']) < time()) {
            $error = 'This code has expired. Please request a new one.';
        } elseif ((int)$row['attempts'] >= 5) {
            $pdo->prepare("DELETE FROM {$table} WHERE {$idColumn}=?")->execute([$id]);
            unset($_SESSION['otp_account_type'], $_SESSION['otp_account_id']);
            $error = 'Too many incorrect attempts. Request a new code.';
        } elseif (!preg_match('/^\d{6}$/', $code) || !password_verify($code, $row['otp_hash'])) {
            $pdo->prepare('UPDATE '.$table.' SET attempts=attempts+1 WHERE otp_id=?')->execute([$row['otp_id']]);
            $error = 'The verification code is incorrect.';
        } else {
            $_SESSION['otp_verified_type'] = $type;
            $_SESSION['otp_verified_id'] = $id;
            $_SESSION['otp_verified_at'] = time();
            unset($_SESSION['otp_account_type'], $_SESSION['otp_account_id']);
            redirect('/electrotrack/auth/reset_password.php');
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Verify code · ElectroTrack</title><link href="/electrotrack/assets/css/vendor/bootstrap.min.css" rel="stylesheet"><link href="/electrotrack/assets/css/style.css" rel="stylesheet"></head><body class="login-page"><div class="login-card <?= $error?'form-shake':'' ?>"><a class="brand" href="/electrotrack/auth/login.php"><span class="brand-mark">⚙</span><span>Electro<span>Track</span></span></a><h1>Enter verification code</h1><p>We sent a 6-digit code to your registered email. It expires in 5 minutes.</p><?php if($error):?><div class="alert alert-danger small"><?=e($error)?></div><?php endif;?><form method="post" data-animate-form novalidate><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><div class="mb-4"><label class="form-label">6-digit code</label><input class="form-control text-center <?= $error?'server-invalid':'' ?>" type="text" name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></div><button class="btn btn-primary w-100">Verify code</button></form><div class="auth-bottom"><a href="/electrotrack/auth/forgot_password.php">Request another code</a></div></div><script src="/electrotrack/assets/js/app.js"></script></body></html>
