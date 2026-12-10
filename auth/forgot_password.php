<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/mailer.php';

$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Refresh and try again.';
    } else {
        $email = trim((string)($_POST['email'] ?? ''));
        // Keep the response identical for unknown addresses to avoid account enumeration.
        $notice = 'If the email belongs to an account, a verification code will be sent. Check your inbox and spam folder.';
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            // Customer accounts are checked first; staff/admin accounts use the same OTP flow.
            $q = $pdo->prepare('SELECT a.account_id AS reset_id, c.email FROM customer_portal_accounts a JOIN customers c ON c.customer_id=a.customer_id WHERE c.email=? ORDER BY a.account_id DESC LIMIT 1');
            $q->execute([$email]);
            $account = $q->fetch();
            $accountType = 'customer';
            $table = 'customer_password_reset_otps';
            $idColumn = 'account_id';
            if (!$account) {
                $q = $pdo->prepare('SELECT user_id AS reset_id, email FROM users WHERE email=? LIMIT 1');
                $q->execute([$email]);
                $account = $q->fetch();
                $accountType = 'staff';
                $table = 'password_reset_otps';
                $idColumn = 'user_id';
            }
            if ($account) {
                $id = (int)$account['reset_id'];
                $recent = $pdo->prepare("SELECT created_at FROM {$table} WHERE {$idColumn}=? ORDER BY otp_id DESC LIMIT 1");
                $recent->execute([$id]);
                $last = $recent->fetchColumn();
                if (!$last || strtotime((string)$last) <= time() - 60) {
                    $otp = (string)random_int(100000, 999999);
                    $hash = password_hash($otp, PASSWORD_DEFAULT);
                    $pdo->prepare("DELETE FROM {$table} WHERE {$idColumn}=?")->execute([$id]);
                    $ins = $pdo->prepare("INSERT INTO {$table}({$idColumn},otp_hash,expires_at,attempts) VALUES(?,?,DATE_ADD(NOW(), INTERVAL 5 MINUTE),0)");
                    $ins->execute([$id, $hash]);
                    $html = '<div style="font-family:Arial,sans-serif;max-width:520px"><h2>ElectroTrack password reset</h2><p>Your one-time verification code is:</p><p style="font-size:30px;font-weight:bold;letter-spacing:8px">'.htmlspecialchars($otp, ENT_QUOTES, 'UTF-8').'</p><p>This code expires in <b>5 minutes</b>. You have a limited number of attempts. If you did not request this, ignore this email.</p></div>';
                    $sent = send_electrotrack_email((string)$account['email'], 'ElectroTrack verification code', $html, "Your ElectroTrack verification code is $otp. It expires in 5 minutes.");
                    if ($sent) {
                        $_SESSION['otp_account_type'] = $accountType;
                        $_SESSION['otp_account_id'] = $id;
                        redirect('/electrotrack/auth/verify_otp.php');
                    }
                    $pdo->prepare("DELETE FROM {$table} WHERE {$idColumn}=?")->execute([$id]);
                    $error = 'We could not send the email right now. Please check the mail configuration or try again later.';
                }
            }
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Forgot password · ElectroTrack</title><link href="/electrotrack/assets/css/vendor/bootstrap.min.css" rel="stylesheet"><link href="/electrotrack/assets/css/style.css" rel="stylesheet"></head><body class="login-page"><div class="login-card <?= $error?'form-shake':'' ?>"><a class="brand" href="/electrotrack/auth/login.php"><span class="brand-mark">⚙</span><span>Electro<span>Track</span></span></a><h1>Reset your password</h1><p>Enter the email address connected to your account.</p><?php if($error):?><div class="alert alert-danger small"><?=e($error)?></div><?php elseif($notice):?><div class="alert alert-info small"><?=e($notice)?></div><?php endif;?><form method="post" data-animate-form novalidate><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><div class="mb-4"><label class="form-label">Email address</label><input class="form-control <?= $error?'server-invalid':'' ?>" type="email" name="email" required autocomplete="email"></div><button class="btn btn-primary w-100">Send verification code</button></form><div class="auth-bottom"><a href="/electrotrack/auth/login.php">Back to sign in</a></div></div><script src="/electrotrack/assets/js/app.js"></script></body></html>
