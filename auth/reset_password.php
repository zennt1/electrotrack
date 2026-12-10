<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
$type = $_SESSION['otp_verified_type'] ?? '';
$id = (int)($_SESSION['otp_verified_id'] ?? 0);
if (!in_array($type, ['staff','customer'], true) || $id < 1 || empty($_SESSION['otp_verified_at']) || time() - (int)$_SESSION['otp_verified_at'] > 600) {
    unset($_SESSION['otp_verified_type'], $_SESSION['otp_verified_id'], $_SESSION['otp_verified_at']);
    redirect('/electrotrack/auth/forgot_password.php');
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf'] ?? null)) $error = 'Your session expired. Refresh and try again.';
    else {
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (strlen($password) < 8 || $password !== $confirm) {
            $error = 'Passwords must match and contain at least 8 characters.';
        } else {
            $pdo->beginTransaction();
            try {
                if ($type === 'customer') {
                    $pdo->prepare('UPDATE customer_portal_accounts SET password_hash=? WHERE account_id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
                    $pdo->prepare('DELETE FROM customer_password_reset_otps WHERE account_id=?')->execute([$id]);
                } else {
                    $pdo->prepare('UPDATE users SET password=? WHERE user_id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
                    $pdo->prepare('DELETE FROM password_reset_otps WHERE user_id=?')->execute([$id]);
                }
                $pdo->commit();
                unset($_SESSION['otp_verified_type'], $_SESSION['otp_verified_id'], $_SESSION['otp_verified_at']);
                redirect('/electrotrack/auth/login.php?reset=1');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('ElectroTrack password reset error: '.$e->getMessage());
                $error = 'Could not update your password. Please try again.';
            }
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Choose new password · ElectroTrack</title><link href="/electrotrack/assets/css/vendor/bootstrap.min.css" rel="stylesheet"><link href="/electrotrack/assets/css/style.css" rel="stylesheet"></head><body class="login-page"><div class="login-card <?= $error?'form-shake':'' ?>"><a class="brand" href="/electrotrack/auth/login.php"><span class="brand-mark">⚙</span><span>Electro<span>Track</span></span></a><h1>Choose a new password</h1><p>Your email has been verified. Create a new password below.</p><?php if($error):?><div class="alert alert-danger small"><?=e($error)?></div><?php endif;?><form method="post" data-animate-form novalidate><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><div class="mb-3"><label class="form-label">New password</label><div class="password-wrap"><input class="form-control <?= $error?'server-invalid':'' ?>" id="newPassword" type="password" name="password" minlength="8" required autocomplete="new-password"><button class="password-toggle" type="button" data-toggle-password="newPassword"><i class="bi bi-eye"></i></button></div></div><div class="mb-4"><label class="form-label">Confirm new password</label><input class="form-control" type="password" name="confirm_password" minlength="8" required autocomplete="new-password"></div><button class="btn btn-primary w-100">Update password</button></form></div><script src="/electrotrack/assets/js/app.js"></script></body></html>
