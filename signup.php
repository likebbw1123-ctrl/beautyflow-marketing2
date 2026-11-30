<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/inquiry.php';
require __DIR__ . '/billing.php';
require __DIR__ . '/member-ui.php';

try { $db = bdb(); } catch (Throwable) { $db = null; }
$config = $db ? bizConfig($db) : plan(DEFAULTS);
lifecycleTick($db);
if ($db && currentMember($db)) redirect('account.php');
captureCampaign();
$open = $db && signupOpen($config);
$error = '';
$values = ['shop' => '', 'owner' => '', 'email' => '', 'phone' => '', 'industry' => ''];
if ($open && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf();
        if (field('website', 100) !== '') throw new DomainException('送出失敗，請重新整理後再試。');
        foreach (['shop' => 60, 'owner' => 40, 'phone' => 20, 'industry' => 20] as $k => $max) $values[$k] = field($k, $max);
        $values['email'] = strtolower(field('email', 180));
        $password = field('password', 256);
        if ($values['shop'] === '' || $values['owner'] === '') throw new DomainException('請填寫店名和你的稱呼。');
        if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) throw new DomainException('請輸入有效的 Email。');
        if ($values['phone'] !== '' && !preg_match('/^[0-9+\-\s()]{8,20}$/D', $values['phone'])) throw new DomainException('電話格式不正確（可以留空）。');
        if ($values['industry'] !== '' && !in_array($values['industry'], INDUSTRIES, true)) throw new DomainException('請選擇店型。');
        if (mb_strlen($password) < 8) throw new DomainException('密碼至少 8 個字元。');
        if (field('consent', 4) !== 'yes') throw new DomainException('請先勾選同意服務條款與個資告知。');
        if (!throttle($db, 'signup', 6)) throw new DomainException('註冊次數過多，請稍後再試。');
        $q = $db->prepare('SELECT 1 FROM members WHERE email=?'); $q->execute([$values['email']]);
        if ($q->fetchColumn()) throw new DomainException('這個 Email 已經註冊過了，請直接登入。');
        $now = nowTs();
        $trialEnds = $now + (int)$config['trial_days'] * DAY;
        $db->prepare('INSERT INTO members (email,pass_hash,shop,owner,phone,industry,created,trial_ends,source,attribution,privacy) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$values['email'], password_hash($password, PASSWORD_DEFAULT), $values['shop'], $values['owner'], $values['phone'], $values['industry'], $now, $trialEnds, visitSource(), json_encode($_SESSION['utm'] ?? [], JSON_UNESCAPED_UNICODE), privacyVersion($config)]);
        $member = memberById($db, (int)$db->lastInsertId());
        track($db, 'signup:' . $member['id'], 'signup', visitSource());
        sendMemberMail($db, $member, 'welcome', [], 'welcome');
        loginMember($member);
        $_SESSION['pixel_events'][] = ['n' => 'StartTrial', 'p' => ['value' => 0, 'currency' => 'TWD', 'predicted_ltv' => (int)$config['price_annual']], 'id' => 'trial-' . $member['id']];
        $_SESSION['pixel_events'][] = ['n' => 'CompleteRegistration', 'p' => ['content_name' => 'free_trial'], 'id' => 'reg-' . $member['id']];
        flash('ok', '帳號建立完成！' . $config['trial_days'] . ' 天免費試用已開始，歡迎信已寄到 ' . $member['email'] . '。');
        redirect('account.php');
    } catch (DomainException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('signup: ' . $e->getMessage());
        $error = '系統忙碌中，請稍後再試。';
    }
}
$left = $db ? foundersLeft($db, $config) : 0;
memberHead('免費試用 ' . $config['trial_days'] . ' 天', 'ac-auth');
?>
<main class="auth">
<section class="auth-aside" aria-label="試用內容">
<?= memberBrand() ?>
<p class="auth-kicker"><?= (int)$config['trial_days'] ?> 天免費試用・不用綁卡</p>
<h1>今晚開始，<br>預約交給連結。</h1>
<p class="auth-lead">建好帳號就能用全部功能。試用到期沒升級，會自動改成免費版，不會扣你一毛錢。</p>
<ol class="auth-steps">
<li><b>1 分鐘建帳號</b><span>店名、Email、密碼，就這樣。</span></li>
<li><b><?= (int)$config['trial_days'] ?> 天完整試用</b><span>人數、預約數都不設限。</span></li>
<li><b>滿意再升級</b><span>月繳 <?= money((int)$config['price_monthly']) ?>，或年繳 <?= money((int)$config['price_annual']) ?>。</span></li>
</ol>
<?php if ($left > 0): ?><p class="auth-founder">創始店家年繳 8 折 <?= money((int)$config['founder_annual']) ?>／年・目前剩 <b><?= $left ?></b> 名</p><?php endif; ?>
</section>
<section class="auth-card">
<?php if (!$open): ?>
<h2>註冊即將開放</h2>
<p class="muted">自助試用還在準備中，開放後就能在這裡建立帳號。</p>
<a class="ac-btn ac-btn-ghost" href="./">回到首頁</a>
<?php else: ?>
<h2>建立你的店家帳號</h2>
<p class="muted">已經有帳號？<a href="login.php">登入</a></p>
<?php renderFlash($error ? [['error', $error]] : []); ?>
<form method="post" class="ac-form" novalidate>
<?= token() ?>
<div class="hp" aria-hidden="true"><label>網站<input name="website" tabindex="-1" autocomplete="off"></label></div>
<label>店名<input name="shop" required maxlength="60" autocomplete="organization" value="<?= esc($values['shop']) ?>" placeholder="例如：小樹美甲"></label>
<div class="ac-row">
<label>你的稱呼<input name="owner" required maxlength="40" autocomplete="name" value="<?= esc($values['owner']) ?>" placeholder="例如：林小姐"></label>
<label>店型<select name="industry"><option value="">選填</option><?php foreach (INDUSTRIES as $i): ?><option <?= $values['industry'] === $i ? 'selected' : '' ?>><?= esc($i) ?></option><?php endforeach; ?></select></label>
</div>
<label>Email（登入帳號）<input type="email" name="email" required maxlength="180" autocomplete="email" inputmode="email" value="<?= esc($values['email']) ?>" placeholder="you@example.com"></label>
<label>密碼<input type="password" name="password" required minlength="8" maxlength="256" autocomplete="new-password" placeholder="至少 8 個字元"></label>
<label><span>手機 <small class="opt">選填</small></span><input name="phone" maxlength="20" autocomplete="tel" inputmode="tel" value="<?= esc($values['phone']) ?>" placeholder="0912 345 678"></label>
<label class="ac-check"><input type="checkbox" name="consent" value="yes" required><span>我已閱讀並同意<a href="terms.php" target="_blank" rel="noopener">服務條款</a>與下方個資告知。</span></label>
<details class="ac-note"><summary>個資告知</summary><p><?= esc(signupPrivacy($config)) ?></p></details>
<button class="ac-btn ac-btn-primary ac-btn-block" type="submit">開始 <?= (int)$config['trial_days'] ?> 天免費試用</button>
<p class="ac-micro">不用信用卡・試用期間不會扣款</p>
</form>
<?php endif; ?>
</section>
</main>
<?php memberFoot($config);
