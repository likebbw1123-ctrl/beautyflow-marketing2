<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/billing.php';
require __DIR__ . '/member-ui.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('account.php');
try { $db = bdb(); } catch (Throwable) { http_response_code(503); exit('系統維護中，請稍後再試。'); }
$member = currentMember($db);
if (!$member) redirect('login.php');
csrf();
$config = bizConfig($db);
try {
    if (!throttle($db, 'checkout', 20)) throw new DomainException('操作太頻繁，請稍後再試。');
    $form = createCheckout($db, $member, field('plan', 20), $config);
} catch (DomainException $e) {
    flash('error', $e->getMessage());
    redirect('account.php#upgrade');
}
$host = parse_url($form['action'], PHP_URL_SCHEME) . '://' . parse_url($form['action'], PHP_URL_HOST);
header("Content-Security-Policy: default-src 'self'; img-src 'self'; style-src 'self' 'sha256-DR+l8bgw87YzpXekjksFpbyWpq8XV7fiGkA3WOtIvtQ='; script-src 'self' https://boss168.tw; form-action 'self' $host; frame-ancestors 'none'; base-uri 'none'", true);
memberHead('前往付款', 'ac-auth ac-auth-solo');
?>
<main class="auth auth-solo"><section class="auth-card ac-center">
<?= memberBrand('account.php') ?>
<div class="spinner" aria-hidden="true"></div>
<h2>正在前往藍新金流付款頁</h2>
<p class="muted">付款頁由藍新金流提供，本站不會看到你的卡號。如果沒有自動跳轉，請按下方按鈕。</p>
<form method="post" action="<?= esc($form['action']) ?>" id="nwp-form" data-autosubmit>
<?php foreach ($form['fields'] as $k => $v): ?><input type="hidden" name="<?= esc($k) ?>" value="<?= esc($v) ?>"><?php endforeach; ?>
<button class="ac-btn ac-btn-primary ac-btn-block" type="submit">前往付款</button>
</form>
<p class="ac-micro"><a href="account.php">取消，回到帳號頁</a></p>
</section></main>
<script src="checkout.js"></script>
<?php memberFoot($config);
