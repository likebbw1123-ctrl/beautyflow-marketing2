<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/billing.php';
require __DIR__ . '/member-ui.php';

try { $db = bdb(); } catch (Throwable) { http_response_code(503); exit('系統維護中，請稍後再試。'); }
lifecycleTick($db);
$config = bizConfig($db);
$member = currentMember($db);
if (!$member) redirect('login.php');
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf();
        $action = field('action', 20);
        if ($action === 'logout') {
            unset($_SESSION['member']);
            session_regenerate_id(true);
            redirect('login.php');
        }
        if ($action === 'cancel') {
            [, $msg] = cancelAutoRenew($db, $member, 'member');
            flash('ok', $msg);
        }
        if ($action === 'profile') {
            $shop = field('shop', 60); $owner = field('owner', 40); $phone = field('phone', 20);
            if ($shop === '' || $owner === '') throw new DomainException('店名和稱呼不能空白。');
            if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{8,20}$/D', $phone)) throw new DomainException('電話格式不正確。');
            $db->prepare('UPDATE members SET shop=?, owner=?, phone=? WHERE id=?')->execute([$shop, $owner, $phone, $member['id']]);
            flash('ok', '資料已更新。');
        }
        if ($action === 'password') {
            if (!throttle($db, 'member-pw', 10)) throw new DomainException('嘗試次數過多，請稍後再試。');
            if (!password_verify(field('current', 256), $member['pass_hash'])) throw new DomainException('目前密碼不正確。');
            $new = field('new', 256);
            if (mb_strlen($new) < 8) throw new DomainException('新密碼至少 8 個字元。');
            $db->prepare('UPDATE members SET pass_hash=? WHERE id=?')->execute([password_hash($new, PASSWORD_DEFAULT), $member['id']]);
            loginMember(memberById($db, (int)$member['id']));
            flash('ok', '密碼已更新。');
        }
        redirect('account.php');
    } catch (DomainException $e) {
        $error = $e->getMessage();
    }
}
$now = nowTs();
$s = memberState($member, $now);
$payReady = nwpReady();
$issue = paymentIssue($db, $member);
[$annualAmt, $annualFounder] = annualPrice($db, $config, $member);
$left = foundersLeft($db, $config);
$q = $db->prepare("SELECT * FROM payments WHERE member_id=? ORDER BY created DESC LIMIT 24"); $q->execute([$member['id']]);
$payments = $q->fetchAll();
$extra = [];
$pay = is_string($_GET['pay'] ?? null) ? $_GET['pay'] : '';
$payMsg = ['paid' => ['ok', '付款成功，謝謝你！收據已寄到你的信箱。'], 'bound' => ['ok', '信用卡綁定完成，試用結束當天才會開始扣款。'], 'pending' => ['info', '已取得繳費資訊，完成繳費後系統會自動開通（通常幾分鐘內）。'], 'failed' => ['error', '付款沒有完成，可以再試一次或換一張卡。'], 'duplicate' => ['ok', '這筆付款已經處理完成。']];
if (isset($payMsg[$pay])) $extra[] = $payMsg[$pay];
if ($error) $extra[] = ['error', $error];
$pixelEvents = $_SESSION['pixel_events'] ?? [];
unset($_SESSION['pixel_events']);
if ($pay === 'paid' && $payments && $payments[0]['status'] === 'success' && (int)$payments[0]['created'] > $now - 3600) {
    $pixelEvents[] = ['n' => 'Subscribe', 'p' => ['value' => (int)$payments[0]['amount'], 'currency' => 'TWD'], 'id' => 'pay-' . substr(hash('sha256', $payments[0]['id']), 0, 16)];
} elseif ($pay === 'bound' && $s['auto']) {
    $pixelEvents[] = ['n' => 'AddPaymentInfo', 'p' => ['value' => (int)$member['renew_amount'], 'currency' => 'TWD'], 'id' => 'bind-' . substr(hash('sha256', $member['period_order']), 0, 16)];
}
$pixel = metaPixelId($config);
sendCsp($pixel !== '' && $pixelEvents);
$nextCharge = $s['auto'] ? ($s['state'] === 'trial' ? (int)$member['trial_ends'] : max((int)$member['paid_until'], (int)$member['trial_ends'])) : 0;
$cycleLabel = static fn($c) => $c === 'annual' ? '年繳' : '月繳';
memberHead('我的帳號', 'ac-app', $pixelEvents, $pixelEvents ? $pixel : '');
?>
<header class="ac-top"><div class="ac-wrap ac-top-in">
<?= memberBrand('account.php') ?>
<form method="post" class="ac-top-user"><?= token() ?><span class="ac-shop"><?= esc($member['shop']) ?></span><button class="ac-link" name="action" value="logout">登出</button></form>
</div></header>
<main class="ac-wrap ac-main">
<?php renderFlash($extra); ?>
<section class="status st-<?= esc($s['state']) ?>" aria-labelledby="st-title">
<div class="status-main">
<p class="status-tag"><?= esc($s['label']) ?></p>
<?php if ($s['state'] === 'trial'): ?>
<h1 id="st-title">試用還有 <b><?= $s['days_left'] ?></b> 天</h1>
<p class="status-sub">到 <?= fmtDate((int)$member['trial_ends']) ?> 為止，所有功能都能使用。<?= $s['auto'] ? '已綁定自動續訂，試用到期當天才扣第一期。' : '想繼續用專業版，到期前綁卡即可，試用期間不扣款。' ?></p>
<div class="days" role="img" aria-label="試用第 <?= $s['trial_day'] ?> 天，共 <?= $s['trial_total'] ?> 天"><?php for ($i = 1; $i <= $s['trial_total']; $i++): ?><i class="<?= $i < $s['trial_day'] ? 'done' : ($i === $s['trial_day'] ? 'now' : '') ?>"></i><?php endfor; ?></div>
<p class="days-cap"><span>第 1 天</span><span>今天：第 <?= $s['trial_day'] ?> 天</span><span>第 <?= $s['trial_total'] ?> 天</span></p>
<?php elseif ($s['state'] === 'paid'): ?>
<h1 id="st-title">專業版使用中</h1>
<p class="status-sub"><?= $s['auto'] ? $cycleLabel($member['cycle']) . ' ' . money((int)$member['renew_amount']) . '，下次扣款 ' . fmtDate($nextCharge) . '。' : '使用期限到 ' . fmtDate((int)$member['paid_until']) . '（一次付清，不會自動續扣）。' ?></p>
<?php elseif ($s['state'] === 'grace'): ?>
<h1 id="st-title">扣款處理中</h1>
<p class="status-sub">本期扣款還在處理，服務照常使用。若 <?= fmtDate($s['expiry'] + GRACE_DAYS * DAY) ?> 前仍未成功，帳號會改為免費版。</p>
<?php else: ?>
<h1 id="st-title">目前是免費版</h1>
<p class="status-sub">可使用 <?= (int)$config['free_staff'] ?> 位人員、每月 <?= (int)$config['free_booking_cap'] ?> 筆預約，資料都完整保留。升級專業版就能解除限制。</p>
<?php endif; ?>
</div>
<ul class="status-facts">
<li><span>人員數</span><b><?= $s['full_access'] ? '不限' : (int)$config['free_staff'] . ' 位' ?></b></li>
<li><span>每月預約</span><b><?= $s['full_access'] ? '不限' : (int)$config['free_booking_cap'] . ' 筆' ?></b></li>
<li><span>自動續訂</span><b><?= $s['auto'] ? '已開啟' : '未開啟' ?></b></li>
</ul>
</section>

<?php if ($member['cancel_pending']): ?><p class="ac-flash ac-flash-info">你已取消自動續訂，我們正在完成終止作業，之後不會再扣款。</p><?php endif; ?>

<section class="ac-card app-entry">
<div><h2>你的預約系統</h2><p class="muted"><?= $config['app_url'] ? '設定服務項目、營業時間，把預約連結貼到 LINE 和 IG。' : '預約系統入口開放後會顯示在這裡，並寄信通知你。' ?></p></div>
<?php if ($config['app_url']): ?><a class="ac-btn ac-btn-dark" href="<?= esc($config['app_url']) ?>" target="_blank" rel="noopener">進入預約系統 →</a><?php endif; ?>
</section>

<?php if ($issue): ?><p class="ac-flash ac-flash-error">最近一次自動扣款沒有成功。請在下方重新綁定信用卡，<?= GRACE_DAYS ?> 天內完成服務不會中斷，舊的扣款設定會自動停止。</p><?php endif; ?>
<?php if ($s['auto'] && !$issue): ?>
<section class="ac-card sub-card" id="upgrade">
<div><h2>自動續訂</h2><p>專業版 <?= $cycleLabel($member['cycle']) ?> <b><?= money((int)$member['renew_amount']) ?></b><?= (int)$member['founder'] ? '（創始店家價）' : '' ?>・下次扣款 <b><?= fmtDate($nextCharge) ?></b></p></div>
<details class="ac-confirm"><summary class="ac-btn ac-btn-ghost">取消自動續訂</summary>
<form method="post"><?= token() ?><p>取消後不會再扣款，目前方案可以用到 <?= fmtDate(max((int)$member['paid_until'], (int)$member['trial_ends'])) ?>，之後改為免費版，資料保留。</p><button class="ac-btn ac-btn-danger" name="action" value="cancel">確定取消</button></form></details>
</section>
<?php else: ?>
<section class="upgrade" id="upgrade" aria-labelledby="up-title">
<div class="up-head"><h2 id="up-title"><?= $issue ? '重新綁定信用卡' : ($s['state'] === 'trial' ? '試用期間綁卡，到期才扣款' : '升級專業版') ?></h2>
<p class="muted"><?= $s['state'] === 'trial' ? '現在綁定只做卡片驗證（藍新會做一筆 10 元授權後立即取消），第一期在 ' . fmtDate((int)$member['trial_ends']) . ' 扣款。' : ($s['state'] === 'paid' ? '目前方案到期後才開始扣款。' : '付款完成立即開通，隨時可以取消續訂。') ?></p></div>
<?php if (!$payReady): ?><p class="ac-flash ac-flash-info">線上付款即將開放。開放後你可以直接在這裡升級，我們也會寄信通知你。</p><?php endif; ?>
<div class="plans">
<form class="plan" method="post" action="checkout.php"><?= token() ?><input type="hidden" name="plan" value="monthly">
<h3>月繳</h3><p class="plan-price"><?= money((int)$config['price_monthly']) ?><small>／月</small></p>
<ul><li>人員、預約數不限</li><li>每月自動扣款，隨時取消</li></ul>
<button class="ac-btn ac-btn-ghost ac-btn-block" <?= $payReady ? '' : 'disabled' ?>><?= $s['state'] === 'trial' ? '綁卡，到期後月繳' : '選擇月繳' ?></button></form>
<form class="plan plan-best" method="post" action="checkout.php"><?= token() ?><input type="hidden" name="plan" value="annual">
<p class="plan-flag"><?= $annualFounder ? '創始店家 8 折' : '最划算' ?></p>
<h3>年繳</h3><p class="plan-price"><?= money($annualAmt) ?><small>／年</small></p>
<?php if ($annualFounder): ?><p class="plan-was">原價 <s><?= money((int)$config['price_annual']) ?></s>・<?= (int)$member['founder'] ? '你已是創始店家' : '創始名額剩 ' . $left . ' / ' . (int)$config['founder_slots'] ?></p><?php else: ?><p class="plan-was">比月繳一年省 <?= money(12 * (int)$config['price_monthly'] - $annualAmt) ?></p><?php endif; ?>
<ul><li>人員、預約數不限</li><li>每年自動扣款，隨時取消</li></ul>
<button class="ac-btn ac-btn-primary ac-btn-block" <?= $payReady ? '' : 'disabled' ?>><?= $s['state'] === 'trial' ? '綁卡，到期後年繳' : '選擇年繳' ?></button>
</form>
</div>
<form method="post" action="checkout.php" class="once"><?= token() ?><input type="hidden" name="plan" value="annual_once"><span>不想綁定自動扣款？</span><button class="ac-link" <?= $payReady ? '' : 'disabled' ?>>年繳一次付清 <?= money($annualAmt) ?>（信用卡／ATM／超商）→</button></form>
<p class="fine">付款由藍新金流處理，本站不會看到或保存你的卡號。</p>
</section>
<?php endif; ?>

<section class="ac-grid">
<div class="ac-card">
<h2>付款紀錄</h2>
<?php if (!$payments): ?><p class="muted">還沒有付款紀錄。</p><?php else: ?>
<ul class="pay-list"><?php foreach ($payments as $p): ?><li><span><b><?= money((int)$p['amount']) ?></b><small><?= fmtDate((int)$p['created'], 'Y/m/d H:i') ?></small></span><span class="pill <?= $p['status'] === 'success' ? 'pill-ok' : 'pill-bad' ?>"><?= $p['status'] === 'success' ? '成功' : '失敗' ?></span></li><?php endforeach; ?></ul>
<?php endif; ?>
</div>
<div class="ac-card">
<h2>店家資料</h2>
<form method="post" class="ac-form"><?= token() ?>
<label>店名<input name="shop" required maxlength="60" value="<?= esc($member['shop']) ?>"></label>
<label>稱呼<input name="owner" required maxlength="40" value="<?= esc($member['owner']) ?>"></label>
<label>手機<input name="phone" maxlength="20" value="<?= esc($member['phone']) ?>"></label>
<p class="muted small">登入 Email：<?= esc($member['email']) ?></p>
<button class="ac-btn ac-btn-ghost" name="action" value="profile">儲存</button></form>
<details class="ac-more"><summary>修改密碼</summary>
<form method="post" class="ac-form"><?= token() ?>
<label>目前密碼<input type="password" name="current" required maxlength="256" autocomplete="current-password"></label>
<label>新密碼<input type="password" name="new" required minlength="8" maxlength="256" autocomplete="new-password"></label>
<button class="ac-btn ac-btn-ghost" name="action" value="password">更新密碼</button></form></details>
</div>
</section>
</main>
<?php memberFoot($config);
