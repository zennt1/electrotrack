<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
if (current_user()) redirect('/electrotrack/');
if (!empty($_SESSION['customer_portal'])) redirect('/electrotrack/customer/');
$error = '';
$success = isset($_GET['reset']) ? 'Your password has been updated. You can now sign in.' : '';
$flashNotice = take_flash();
// Keep the throttle table compact without retaining old sign-in metadata indefinitely.
$pdo->exec('DELETE FROM login_attempts WHERE updated_at < DATE_SUB(NOW(), INTERVAL 7 DAY)');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf'] ?? null)) $error = 'Your session expired. Refresh the page and try again.';
    else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $attemptKey = hash('sha256', strtolower($username) . '|' . (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $throttle = $pdo->prepare('SELECT attempts, locked_until, window_started_at FROM login_attempts WHERE attempt_key=? LIMIT 1');
        $throttle->execute([$attemptKey]);
        $attemptState = $throttle->fetch();
        if ($attemptState && !empty($attemptState['locked_until']) && strtotime($attemptState['locked_until']) > time()) {
            $error = 'Too many sign-in attempts. Please wait 15 minutes before trying again.';
        } else {
        // Check all account types through this one sign-in form. A successful
        // match determines the destination dashboard from the account type.
        $q = $pdo->prepare("SELECT user_id,full_name,username,password,role FROM users WHERE username=? LIMIT 1");
        $q->execute([$username]); $u = $q->fetch();
        if ($u && password_verify($password, $u['password'])) {
            $pdo->prepare('DELETE FROM login_attempts WHERE attempt_key=?')->execute([$attemptKey]);
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            unset($_SESSION['customer_portal'], $_SESSION['supplier_portal']);
            unset($u['password']); $_SESSION['user'] = $u;
            $_SESSION['login_success'] = true;
            redirect('/electrotrack/');
        }
        $q = $pdo->prepare("SELECT a.account_id,a.customer_id,a.username,a.password_hash,a.profile_photo,c.customer_name FROM customer_portal_accounts a JOIN customers c ON c.customer_id=a.customer_id WHERE a.username=? LIMIT 1");
        $q->execute([$username]); $a = $q->fetch();
        if ($a && password_verify($password, $a['password_hash'])) {
            $pdo->prepare('DELETE FROM login_attempts WHERE attempt_key=?')->execute([$attemptKey]);
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            unset($_SESSION['user'], $_SESSION['login_success'], $_SESSION['supplier_portal']);
            $_SESSION['customer_portal'] = ['account_id'=>(int)$a['account_id'],'customer_id'=>(int)$a['customer_id'],'username'=>$a['username'],'name'=>$a['customer_name'],'profile_photo'=>$a['profile_photo']];
            redirect('/electrotrack/customer/');
        }
        }
        $error = 'Incorrect username or password. Please try again.';
        $now = new DateTimeImmutable('now');
        if (!$attemptState || (new DateTimeImmutable($attemptState['window_started_at'])) < $now->modify('-15 minutes')) {
            $saveAttempt = $pdo->prepare('INSERT INTO login_attempts(attempt_key,attempts,window_started_at,locked_until) VALUES(?,1,NOW(),NULL) ON DUPLICATE KEY UPDATE attempts=1,window_started_at=NOW(),locked_until=NULL');
            $saveAttempt->execute([$attemptKey]);
        } else {
            $count = (int)$attemptState['attempts'] + 1;
            $lockedUntil = $count >= 5 ? $now->modify('+15 minutes')->format('Y-m-d H:i:s') : null;
            $saveAttempt = $pdo->prepare('UPDATE login_attempts SET attempts=?,locked_until=? WHERE attempt_key=?');
            $saveAttempt->execute([$count,$lockedUntil,$attemptKey]);
        }
        }
    }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sign in · ElectroTrack</title><link href="/electrotrack/assets/css/vendor/bootstrap.min.css" rel="stylesheet"><link href="/electrotrack/assets/css/vendor/bootstrap-icons/bootstrap-icons.min.css" rel="stylesheet"><link href="/electrotrack/assets/css/style.css" rel="stylesheet"></head><body class="login-page">
<div class="login-card <?= $error ? 'form-shake' : '' ?>"><a class="brand" href="#"><span class="brand-mark"><i class="bi bi-cpu"></i></span><span>Electro<span>Track</span></span></a><h1>Welcome back</h1><p>Sign in to continue to your ElectroTrack dashboard.</p>
<?php if($flashNotice): ?><div class="alert alert-<?=e($flashNotice['type'])?> py-2 small"><?=e($flashNotice['message'])?></div><?php endif; ?>
<?php if($success): ?><div class="alert alert-success py-2 small"><?=e($success)?></div><?php endif; ?>
<?php if($error): ?><div class="alert alert-danger py-2 small" role="alert"><?=e($error)?></div><?php endif; ?>
<form method="post" data-animate-form novalidate><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><div class="mb-3"><label class="form-label">Username</label><input class="form-control <?= $error?'server-invalid':'' ?>" name="username" required autofocus autocomplete="username" value="<?=e($_POST['username']??'')?>"></div><div class="mb-3"><label class="form-label">Password</label><div class="password-wrap"><input class="form-control <?= $error?'server-invalid':'' ?>" id="loginPassword" type="password" name="password" required autocomplete="current-password"><button class="password-toggle" type="button" data-toggle-password="loginPassword" aria-label="Show password"><i class="bi bi-eye"></i></button></div></div><div class="text-end mb-4"><a class="small-link" href="/electrotrack/auth/forgot_password.php">Forgot password?</a></div><button class="btn btn-primary w-100 py-2" type="submit">Sign in</button></form><div class="auth-bottom mt-3 text-center"><a href="/electrotrack/auth/register.php">Create account</a></div>
</div><script src="/electrotrack/assets/js/app.js"></script></body></html>
