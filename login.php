<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/billing.php';
require __DIR__ . '/member-ui.php';

try { $db = bdb(); } catch (Throwable) { $db = null; }
$config = $db ? bizConfig($db) : plan(DEFAULTS);
if ($db && currentMember($db)) redirect('account.php');
$error = ''; $email = '';
if ($db && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf();
        $email = strtolower(field('email', 180));
        $password = field('password', 256);
        if (!throttle($db, 'member-login', 20)) throw new DomainException('嘗試次數過多，請一小時後再試。');
        $q = $db->prepare('SELECT * FROM members WHERE email=?'); $q->execute([$email]);
        $m = $q->fetch();
        // 帳號不存在時也跑一次 password_verify，避免以回應時間猜測帳號
        $ok = password_verify($password, $m['pass_hash'] ?? '$2y$12$CkqXv6n1Vs1.c7fdrEOjSuYSO0t6.38VvKEfT1JuOHwjOJlnrBXdq');
        if (!$m || !$ok) throw new DomainException('Email 或密碼不正確。');
        if ($m['status'] !== 'active') throw new DomainException('這個帳號已停用，請聯絡客服。');
        if (password_needs_rehash($m['pass_hash'], PASSWORD_DEFAULT)) {
            $db->prepare('UPDATE members SET pass_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $m['id']]);
            $m = memberById($db, (int)$m['id']);
        }
        $db->prepare('UPDATE members SET last_login=? WHERE id=?')->execute([nowTs(), $m['id']]);
        loginMember($m);
        redirect('account.php');
    } catch (DomainException $e) {
        $error = $e->getMessage();
    }
}
memberHead('登入', 'ac-auth ac-auth-solo');
?>
<main class="auth auth-solo">
<section class="auth-card">
<?= memberBrand() ?>
<h2>登入店家帳號</h2>
<p class="muted">還沒有帳號？<a href="signup.php">免費試用 <?= (int)$config['trial_days'] ?> 天</a></p>
<?php renderFlash($error ? [['error', $error]] : []); ?>
<form method="post" class="ac-form">
<?= token() ?>
<label>Email<input type="email" name="email" required maxlength="180" autocomplete="email" inputmode="email" value="<?= esc($email) ?>"></label>
<label>密碼<input type="password" name="password" required maxlength="256" autocomplete="current-password"></label>
<button class="ac-btn ac-btn-primary ac-btn-block" type="submit">登入</button>
<p class="ac-micro"><a href="forgot.php">忘記密碼？</a></p>
</form>
</section>
</main>
<?php memberFoot($config);
