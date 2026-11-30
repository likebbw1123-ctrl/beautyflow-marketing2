<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/billing.php';
require __DIR__ . '/member-ui.php';

try { $db = bdb(); } catch (Throwable) { $db = null; }
$config = $db ? bizConfig($db) : plan(DEFAULTS);
$token = is_string($_GET['t'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $_GET['t']) ? $_GET['t'] : '';
$error = ''; $done = '';
$reset = null;
if ($db && $token !== '') {
    $db->prepare('DELETE FROM password_resets WHERE expires < ?')->execute([nowTs()]);
    $q = $db->prepare('SELECT * FROM password_resets WHERE token_hash=?'); $q->execute([hash('sha256', $token)]);
    $reset = $q->fetch() ?: null;
}
if ($db && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf();
        if ($token !== '') {
            if (!$reset) throw new DomainException('連結已失效，請重新申請。');
            $new = field('password', 256);
            if (mb_strlen($new) < 8) throw new DomainException('密碼至少 8 個字元。');
            if ($new !== field('password_confirm', 256)) throw new DomainException('兩次輸入的密碼不一致。');
            $db->prepare('UPDATE members SET pass_hash=? WHERE id=?')->execute([password_hash($new, PASSWORD_DEFAULT), $reset['member_id']]);
            $db->prepare('DELETE FROM password_resets WHERE member_id=?')->execute([$reset['member_id']]);
            flash('ok', '密碼已更新，請用新密碼登入。');
            redirect('login.php');
        }
        if (!throttle($db, 'forgot', 5)) throw new DomainException('申請次數過多，請稍後再試。');
        $email = strtolower(field('email', 180));
        $q = $db->prepare("SELECT * FROM members WHERE email=? AND status='active'"); $q->execute([$email]);
        if ($m = $q->fetch()) {
            $t = bin2hex(random_bytes(32));
            $db->prepare('INSERT INTO password_resets VALUES (?,?,?)')->execute([hash('sha256', $t), $m['id'], nowTs() + 3600]);
            sendMemberMail($db, $m, 'password_reset', ['link' => siteBase() . 'forgot.php?t=' . $t]);
        }
        $done = '如果這個 Email 有註冊，重設連結已經寄出，請在 1 小時內使用。';
    } catch (DomainException $e) {
        $error = $e->getMessage();
    }
}
memberHead('重設密碼', 'ac-auth ac-auth-solo');
?>
<main class="auth auth-solo"><section class="auth-card">
<?= memberBrand() ?>
<?php if ($token !== ''): ?>
<h2>設定新密碼</h2>
<?php renderFlash($error ? [['error', $error]] : []); ?>
<?php if ($reset): ?>
<form method="post" class="ac-form"><?= token() ?>
<label>新密碼<input type="password" name="password" required minlength="8" maxlength="256" autocomplete="new-password"></label>
<label>再輸入一次<input type="password" name="password_confirm" required minlength="8" maxlength="256" autocomplete="new-password"></label>
<button class="ac-btn ac-btn-primary ac-btn-block">更新密碼</button></form>
<?php else: ?><p class="muted">這個連結已失效或已使用過。</p><a class="ac-btn ac-btn-ghost" href="forgot.php">重新申請</a><?php endif; ?>
<?php else: ?>
<h2>忘記密碼</h2>
<p class="muted">輸入註冊的 Email，我們會寄重設連結給你。</p>
<?php renderFlash(array_values(array_filter([$error ? ['error', $error] : null, $done ? ['ok', $done] : null]))); ?>
<form method="post" class="ac-form"><?= token() ?>
<label>Email<input type="email" name="email" required maxlength="180" autocomplete="email"></label>
<button class="ac-btn ac-btn-primary ac-btn-block">寄送重設連結</button>
<p class="ac-micro"><a href="login.php">回到登入</a></p></form>
<?php endif; ?>
</section></main>
<?php memberFoot($config);
