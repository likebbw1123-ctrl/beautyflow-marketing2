<?php
declare(strict_types=1);
require __DIR__.'/core.php';
require __DIR__.'/inquiry.php';
require __DIR__.'/reserve-form.php';
require __DIR__.'/billing.php';

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code(405);
    exit('請返回 BeautyFlow 首頁。');
}
try { $db = db(); } catch (Throwable) { $db = null; }
$config = settings($db);
$biz = plan($config);
// 自助試用模式：後台開放後，首頁 CTA 改為「免費試用」並顯示月繳／年繳方案；未開放時維持原本登記流程。
$saas = $db && signupOpen($config);
if ($db) lifecycleTick($db);
$open = !$saas && $db && inquiryOpen($config);
$pixel = metaPixelId($config);
sendCsp($pixel !== '');
captureCampaign();
// 首頁主標：後台「首頁主標」存在 hero_copy；未設定時用新的預設主標 gloves，舊的 booking／care 仍可選。
$copy = in_array($config['hero_copy'] ?? '', ['booking', 'care'], true) ? $config['hero_copy'] : 'gloves';
if ($open || $saas) {
    try {
        track($db,$_SESSION['visit'].':page_view','page_view',visitSource());
        $variant = experiment($db);
        experimentEvent($db,$variant,$_SESSION['visit'].':ab-view','page_view');
        if ($variant !== 'off') $copy = $variant === 'B' ? 'care' : 'booking';
    } catch (Throwable) {
        // The storefront remains available during a reporting failure.
    }
}
$plans = [];
foreach (['regular', 'founder'] as $tier) {
    $annual = (int)$config[$tier];
    $plans[$tier] = [
        'annual' => $annual,
        'monthly' => $annual / 12,
        'daily' => $annual / 365,
    ];
}
$equivalent = static fn(float $amount): string => number_format($amount, $amount < 1 ? 3 : 0);
$hasFounder = (int)$config['slots'] > 0;
$highlight = $plans[$hasFounder ? 'founder' : 'regular'];
$savings = $plans['regular']['annual'] - $plans['founder']['annual'];
$heroAmount = $equivalent($highlight['daily']);
$belowHalfCoffee = round($highlight['daily']) < 30;
$line = (string)($config['line'] ?? '');
$reserveOpen = $open && $hasFounder;
$ctaHref = $open ? '#reserve' : ($line ?: '#demo');
$ctaLabel = $reserveOpen ? '搶前 '.(int)$config['slots'].' 家創始價' : ($open ? '留下聯絡方式' : ($line ? '加 LINE 問創始價' : '先看系統畫面'));
$ctaShort = $reserveOpen ? '搶創始價' : ($open ? '留下聯絡' : ($line ? '加 LINE 詢問' : '先看畫面'));
$trialDays = (int)$biz['trial_days'];
$foundersLeft = $saas ? foundersLeft($db, $config) : 0;
$priceMonthly = (int)$biz['price_monthly']; $priceAnnual = (int)$biz['price_annual']; $founderAnnual2 = (int)$biz['founder_annual'];
if ($saas) { $ctaHref = 'signup.php'; $ctaLabel = '免費試用 '.$trialDays.' 天'; $ctaShort = '免費試用'; }
// 社會證明：取得店家同意的真實回饋後，把下行改成 true，並替換 #proof 區塊內的佔位文字。
$showProof = false;
$siteUrl = 'https://demo3.alliance168.com/' . basename(__DIR__) . '/';
?>
<!doctype html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="description" content="做到一半還要拔手套回 LINE？BeautyFlow 讓客人用手機 24 小時自己選服務和時段，你在同一份行事曆接單。<?= $saas ? '免費試用 '.$trialDays.' 天，不用綁卡。' : '' ?><?= !$saas && $hasFounder ? '創始店家年費 NT$'.number_format($plans['founder']['annual']).'，限前 '.(int)$config['slots'].' 家。' : '' ?>">
<meta name="robots" content="<?= bfEnv('BF_INDEX_APPROVED') === '1' && bfEnv('BF_TERMS_NOTICE') && $open ? 'index,follow' : 'noindex,follow' ?>"><link rel="canonical" href="<?= $siteUrl ?>">
<meta property="og:title" content="做到一半手套拔下來回訊息？該結束了。｜BeautyFlow">
<meta property="og:description" content="讓預約自己發生，你的手只留給客人。客人手機自選時段，店家一份行事曆接單。<?= $hasFounder ? "創始店家限前 ".(int)$config["slots"]." 家，" : "" ?>不用綁卡。">
<meta property="og:url" content="<?= $siteUrl ?>">
<meta property="og:site_name" content="BeautyFlow">
<meta property="og:locale" content="zh_TW">
<meta property="og:type" content="website">
<meta property="og:image" content="<?= $siteUrl ?>assets/og-v2.jpg">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="戴著手套做美甲的美甲師，桌上手機亮起。BeautyFlow：做到一半手套拔下來回訊息？該結束了。">
<meta name="twitter:card" content="summary_large_image">
<meta name="theme-color" content="#24112b">
<title>BeautyFlow｜讓預約自己發生・美業線上預約</title>
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link rel="preload" href="assets/fonts/NotoSansTC-lp.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="lp.css?v=20261210m">
<script src="reveal.js?v=20261210m"></script>
<script defer src="experience.js?v=20261210m"></script>
<?php if ($pixel): ?><script defer src="pixel.js"></script><?php endif; ?>
</head>
<?php
$ctaAttr = $ctaHref === $line ? ' target="_blank" rel="noopener" data-pixel-event="Contact"' : '';
$slots = (int)$config['slots'];
$founderAnnual = number_format($plans['founder']['annual']);
$regularAnnual = number_format($plans['regular']['annual']);
$ctaMicro = $reserveOpen ? '30 秒填完・不用綁卡・不會自動扣款' : ($open ? '3 個欄位・不用付款' : ($line ? '直接在 LINE 問，不用填表' : '不用登入，直接看真實畫面'));
if ($saas) $ctaMicro = '不用信用卡・1 分鐘開好帳號・沒升級自動轉免費版';
?>
<body class="lp"<?= $pixel ? ' data-pixel="'.esc($pixel).'"' : '' ?>>
<a class="skip" href="#main">跳至主要內容</a>
<header class="topbar"><nav class="container topbar-inner" aria-label="主要導覽">
<a class="logo" href="./"><span class="logo-mark" aria-hidden="true">B</span>BeautyFlow</a>
<div class="topbar-links"><a href="#compare">為什麼換</a><a href="#demo">系統畫面</a><a href="#pricing"><?= $saas ? '方案價格' : '創始價' ?></a><a href="#faq">常見問題</a></div>
<div class="topbar-cta"><?php if ($saas): ?><a class="topbar-login" href="login.php">登入</a><?php endif; ?><a class="btn btn-sm btn-light" href="<?= esc($ctaHref) ?>"<?= $ctaAttr ?>><?= esc($ctaShort) ?></a></div>
</nav></header>

<main id="main">
<!-- ① 首屏 -->
<section class="hero">
<div class="hero-glow" aria-hidden="true"></div>
<div class="container hero-grid">
<div class="hero-copy" data-hero>
<?php if ($saas): ?><p class="pill"><span class="pill-dot" aria-hidden="true"></span><?= $trialDays ?> 天免費試用・不用綁卡<?= $foundersLeft > 0 ? '・創始店家剩 '.$foundersLeft.' 名' : '' ?></p>
<?php else: ?><?php if ($hasFounder): ?><p class="pill"><span class="pill-dot" aria-hidden="true"></span><?= $reserveOpen ? '創始店家招募中' : '創始店家方案' ?>・限前 <?= $slots ?> 家</p><?php else: ?><p class="pill">美容・美甲・美睫・SPA 線上預約</p><?php endif; ?><?php endif; ?>
<?php if ($copy === 'care'): ?>
<h1>少回幾輪 LINE，<br><em>把時間留給顧客。</em></h1>
<p class="hero-lead">服務、價格、可約時段放在同一頁。客人用手機自己約，你在同一份行事曆接單。</p>
<?php elseif ($copy === 'booking'): ?>
<h1>少回幾輪 LINE，<br><em>讓顧客自己選時段。</em></h1>
<p class="hero-lead">服務、價格、可約時段放在同一頁。客人用手機自己約，你在同一份行事曆接單。</p>
<?php else: ?>
<h1>做到一半<br>手套拔下來回訊息？<br><em>該結束了。</em></h1>
<p class="hero-lead">BeautyFlow 讓預約自己發生，<br>你的手只留給客人。</p>
<?php endif; ?>
<div class="hero-actions">
<a class="btn btn-primary btn-lg" href="<?= esc($ctaHref) ?>"<?= $ctaAttr ?>><?= esc($ctaLabel) ?><span class="btn-arrow" aria-hidden="true">→</span></a>
<?php if ($ctaHref === '#demo'): ?><a class="btn btn-ghost btn-lg" href="#pricing">看創始價</a><?php else: ?><a class="btn btn-ghost btn-lg" href="#demo">看系統畫面</a><?php endif; ?>
</div>
<p class="cta-micro"><?= esc($ctaMicro) ?></p>
<?php if ($saas): ?>
<ul class="hero-trust" aria-label="重點">
<li>全功能試用 <?= $trialDays ?> 天</li><li>不用綁信用卡</li><li>沒升級自動轉免費版</li>
</ul>
<p class="hero-price">專業版 <strong>NT$<?= number_format($priceMonthly) ?></strong> / 月起<span>年繳換算每天約 NT$<?= number_format($priceAnnual / 365) ?></span></p>
<?php else: ?>
<ul class="hero-trust" aria-label="重點">
<li>客人 24 小時自己約</li><li>一份行事曆接全部</li><li>同意方案才付款</li>
</ul>
<p class="hero-price"><?= $hasFounder ? '創始店家年費' : '年費' ?> <strong>NT$<?= number_format($highlight['annual']) ?></strong><?php if ($hasFounder && $savings > 0): ?> <s>NT$<?= $regularAnnual ?></s><?php endif; ?><span>換算每天約 NT$<?= $heroAmount ?></span></p>
<?php endif; ?>
</div>
<div class="hero-visual" data-hero="visual" aria-hidden="true">
<div class="arch"><picture><source srcset="assets/hero-v2.webp" type="image/webp"><img src="assets/hero-v2.jpg" width="720" height="900" fetchpriority="high" alt=""></picture></div>
<div class="device-phone hero-phone"><div class="phone-notch"></div><img src="assets/booking.png" width="354" height="436" alt=""></div>
<div class="float-card fc-1"><span class="fc-icon">✓</span><span><b>客人自己選時段</b><small>半夜也能約</small></span></div>
<div class="float-card fc-2"><span class="fc-icon fc-cal">▦</span><span><b>自動排進行事曆</b><small>不用再抄一次</small></span></div>
</div>
</div>
</section>

<!-- ② 痛點 → 解法 -->
<section class="section" id="compare">
<div class="container">
<div class="head center" data-reveal><p class="eyebrow">這些畫面，你一定不陌生</p><h2>手上在做指甲，<br class="br-m">手機一直在響。</h2><p>不是你不夠勤快，是預約不該靠你一則一則回。</p></div>
<div class="compare">
<article class="compare-card before" data-reveal="left">
<p class="tag tag-muted">現在：預約全靠 LINE</p>
<div class="chat" aria-label="LINE 對話示意">
<p class="bubble in">請問週六下午還有空嗎？</p>
<p class="bubble out">2 點有人了，4 點可以嗎？</p>
<p class="bubble in">4 點有點晚…那週日呢？</p>
<p class="bubble out">週日 11 點可以，要做哪一項？</p>
<p class="bubble in">價目表可以再傳一次嗎？</p>
<p class="typing"><span></span><span></span><span></span></p>
</div>
<ul class="cons"><li>手套拔了又戴，只為回一句「幾點有空」</li><li>聊天紀錄散在各處，一不小心同一時段約了兩位</li><li>打烊了還在對 LINE，排明天的行程</li><li>客人放鳥，要翻半天紀錄才知道約過誰</li></ul>
<p class="fine">對話為示意情境。</p>
</article>
<div class="compare-arrow" aria-hidden="true">→</div>
<article class="compare-card after" data-reveal="right">
<p class="tag tag-rose">換成 BeautyFlow：丟一個連結就好</p>
<ol class="flow">
<li><span>1</span><div><b>客人點開你的預約頁</b><small>服務、價格、要做多久，一眼看懂</small></div></li>
<li><span>2</span><div><b>自己挑日期和時段</b><small>預約頁 24 小時開著，打烊後也能約</small></div></li>
<li><span>3</span><div><b>直接進你的行事曆</b><small>今天排了誰、幾點來，一個畫面看完</small></div></li>
</ol>
<ul class="pros"><li>做服務時專心做服務，不用邊做邊回</li><li>每筆預約都在同一份行事曆，不再東一筆西一筆</li><li>要找哪一筆，翻訂單清單就有</li></ul>
</article>
</div>
</div>
</section>

<!-- ③ 三步驟 -->
<section class="section section-cream" id="how">
<div class="container">
<div class="head center" data-reveal><p class="eyebrow">上手只要三步</p><h2>設定一次，<br class="br-m">預約自己進來。</h2></div>
<ol class="steps3">
<li data-reveal><span class="step-num">01</span><h3>把服務放上去</h3><p>項目、價格、要做多久，整理成一頁好讀的預約頁。</p></li>
<li data-reveal><span class="step-num">02</span><h3>把連結丟出去</h3><p>放進 LINE、IG、粉專。客人自己點、自己選。</p></li>
<li data-reveal><span class="step-num">03</span><h3>打開行事曆看今天</h3><p>誰幾點來、做什麼，一眼看完；要查單筆就翻訂單清單。</p></li>
</ol>
<p class="center-cta" data-reveal><a class="btn btn-primary btn-lg" href="<?= esc($ctaHref) ?>"<?= $ctaAttr ?>><?= esc($ctaLabel) ?><span class="btn-arrow" aria-hidden="true">→</span></a><small><?= esc($ctaMicro) ?></small></p>
</div>
</section>

<!-- ④ 實際畫面 -->
<section class="section section-dark" id="demo">
<div class="container">
<div class="head center" data-reveal><p class="eyebrow eyebrow-light">不是概念圖，是真的系統</p><h2>客人這樣約，<br class="br-m">你這樣接。</h2><p>以下是實際系統畫面（示範資料），點一下可以放大。</p></div>
<div class="showcase">
<figure class="show-phone" data-reveal="left">
<button class="device-phone device-btn" type="button" data-open-dialog="booking-experience" aria-label="放大查看手機預約畫面"><span class="phone-notch"></span><img src="assets/booking.png" width="354" height="436" loading="lazy" alt="手機預約頁的服務、價目及服務時間"></button>
<figcaption><b>客人端｜手機上自己約</b><span>看服務價目 → 挑日期時段 → 填資料確認</span></figcaption>
</figure>
<figure class="show-laptop" data-reveal="right">
<button class="device-laptop device-btn" type="button" data-open-dialog="calendar-experience" aria-label="放大查看店家行事曆畫面"><span class="laptop-screen"><span class="laptop-bar"><i></i><i></i><i></i></span><img src="assets/booking-admin.png" width="884" height="570" loading="lazy" alt="店家後台的預約行事曆"></span><span class="laptop-base"></span></button>
<figcaption><b>店家端｜一份行事曆接全部</b><span>日／週／月切換 → 每天排了誰一眼看完 → 訂單清單查單筆</span></figcaption>
</figure>
</div>
<dialog class="experience-dialog" id="booking-experience" aria-labelledby="booking-title">
<h3 id="booking-title">客人端：先選服務</h3><p>客人先看清楚服務和要做多久，下一步再挑時段。下圖是手機預約頁的服務選擇畫面。</p>
<img src="assets/booking.png" width="354" height="436" loading="lazy" alt="可選擇的服務和價目">
<button class="btn btn-dark" type="button" data-close-dialog autofocus>關閉</button>
</dialog>
<dialog class="experience-dialog" id="calendar-experience" aria-labelledby="calendar-title">
<h3 id="calendar-title">店家端：一份行事曆</h3><p>在行事曆看店裡所有預約，要核對單筆就到訂單清單。下圖是店家行事曆畫面。</p>
<img src="assets/booking-admin.png" width="884" height="570" loading="lazy" alt="店家的預約行事曆畫面">
<button class="btn btn-dark" type="button" data-close-dialog autofocus>關閉</button>
</dialog>
<ul class="industries" aria-label="適用店型"><li data-reveal><b>美容</b>護理項目多，時間長短先講清楚</li><li data-reveal><b>美甲</b>單色、設計款、卸甲，客人自己選</li><li data-reveal><b>美睫</b>接睫、維護分開約，不用來回問</li><li data-reveal><b>SPA</b>課程多長、哪天有空，同一頁看完</li></ul>
</div>
</section>

<?php if ($showProof): ?>
<!-- 社會證明佔位：只放取得同意的真實店家回饋，不要使用虛構姓名或數字。 -->
<section class="section" id="proof"><div class="container">
<div class="head center"><p class="eyebrow">店家怎麼說</p><h2>【待填入：真實店家回饋標題】</h2></div>
<div class="proof-grid"><blockquote class="card"><p>【待填入：店家原話】</p><footer>【店名／店型，需取得同意】</footer></blockquote></div>
</div></section>
<?php endif; ?>

<?php if ($saas): ?>
<!-- ⑤ 方案（自助試用模式） -->
<section class="section" id="pricing">
<div class="container">
<div class="head center" data-reveal><p class="eyebrow">方案與價格</p><h2>先免費用 <?= $trialDays ?> 天，<br class="br-m">滿意再付費。</h2><p>試用期間所有功能都開放。到期沒升級，帳號自動改成免費版，資料全部留著。</p></div>
<div class="plans3">
<article class="plan3" data-reveal>
<h3>免費試用</h3>
<p class="plan3-price">NT$0<span><?= $trialDays ?> 天</span></p>
<p class="plan3-note">不用信用卡，註冊完馬上能用</p>
<ul class="checks"><li>專業版全部功能</li><li>人員數、預約數不限</li><li>到期前寄信提醒，不會偷偷扣款</li></ul>
<a class="btn btn-outline btn-block" href="signup.php">開始免費試用</a>
</article>
<article class="plan3" data-reveal>
<h3>專業版・月繳</h3>
<p class="plan3-price">NT$<?= number_format($priceMonthly) ?><span>/ 月</span></p>
<p class="plan3-note">每月自動扣款，隨時取消</p>
<ul class="checks"><li>專屬手機預約頁＋服務價目</li><li>客人 24 小時自己選時段</li><li>店家行事曆＋預約訂單清單</li></ul>
<a class="btn btn-dark btn-block" href="signup.php">先試用，再決定</a>
</article>
<article class="plan3 is-best" data-reveal>
<p class="ribbon"><?= $foundersLeft > 0 ? '創始店家 8 折・剩 '.$foundersLeft.' 名' : '年繳最划算' ?></p>
<h3>專業版・年繳</h3>
<?php if ($foundersLeft > 0): ?><p class="plan3-price">NT$<?= number_format($founderAnnual2) ?><span>/ 年</span></p><p class="plan3-note">原價 <s>NT$<?= number_format($priceAnnual) ?></s>・換算每月約 NT$<?= number_format($founderAnnual2 / 12) ?></p>
<?php else: ?><p class="plan3-price">NT$<?= number_format($priceAnnual) ?><span>/ 年</span></p><p class="plan3-note">換算每月約 NT$<?= number_format($priceAnnual / 12) ?>，比月繳一年省 NT$<?= number_format(12 * $priceMonthly - $priceAnnual) ?></p><?php endif; ?>
<ul class="checks"><li>月繳的全部功能</li><li>一年只付一次</li><?php if ($foundersLeft > 0): ?><li>創始價續約維持不變</li><?php else: ?><li>隨時取消續訂</li><?php endif; ?></ul>
<a class="btn btn-primary btn-block" href="signup.php">免費試用 <?= $trialDays ?> 天<span class="btn-arrow" aria-hidden="true">→</span></a>
</article>
</div>
<p class="caption">試用到期未升級：免費版可用 <?= (int)$biz['free_staff'] ?> 位人員、每月 <?= (int)$biz['free_booking_cap'] ?> 筆預約。付款由藍新金流處理，本站不保存卡號。<?php if ($foundersLeft > 0): ?>創始名額依實際完成訂閱的順序計算，數字即時更新。<?php endif; ?></p>
</div>
</section>

<?php else: ?>
<!-- ⑤ 創始價 -->
<section class="section" id="pricing">
<div class="container">
<div class="head center" data-reveal><p class="eyebrow"><?= $hasFounder ? '創始店家方案' : '年費方案' ?></p><h2><?= $hasFounder ? '前 '.$slots.' 家，<br class="br-m">用創始價開始。' : '一次年繳，<br class="br-m">費用清清楚楚。' ?></h2><p><?= $hasFounder ? '創始店家年費 NT$'.$founderAnnual.'，正式年費 NT$'.$regularAnnual.'。名額照登記順序，滿了就恢復正式年費。' : '開通前會提供完整方案與服務條款。' ?></p></div>
<?php $tier = $hasFounder ? 'founder' : 'regular'; $plan = $plans[$tier]; ?>
<div class="pricing">
<article class="price-card<?= $hasFounder ? ' is-founder' : '' ?>" data-reveal="left">
<?php if ($hasFounder): ?><p class="ribbon">限前 <?= $slots ?> 家</p><?php endif; ?>
<h3><?= $hasFounder ? '創始店家方案' : '正式年費方案' ?></h3>
<?php if ($hasFounder && $savings > 0): ?><p class="price-was">正式年費 <s>NT$<?= $regularAnnual ?></s></p><?php endif; ?>
<p class="price-now"><small>NT$</small><?= number_format($plan['annual']) ?><span>/ 年</span></p>
<p class="price-eq">換算每月約 NT$<?= $equivalent($plan['monthly']) ?>・每天約 NT$<?= $equivalent($plan['daily']) ?></p>
<?php if ($hasFounder && $savings > 0): ?><p class="price-save">比正式年費省 NT$<?= number_format($savings) ?>（約 <?= round($savings / $plans['regular']['annual'] * 100) ?>%）</p><?php endif; ?>
<ul class="checks"><li>你的專屬手機預約頁＋服務價目</li><li>客人 24 小時自己選時段</li><li>店家行事曆＋預約訂單清單</li></ul>
<?php if ($open): ?><a class="btn btn-primary btn-block" href="#reserve"><?= esc($ctaLabel) ?><span class="btn-arrow" aria-hidden="true">→</span></a><p class="btn-micro"><?= esc($ctaMicro) ?></p>
<?php elseif ($line): ?><a class="btn btn-primary btn-block" href="<?= esc($line) ?>" target="_blank" rel="noopener" data-pixel-event="Contact">加 LINE 問創始價</a>
<?php else: ?><a class="btn btn-dark btn-block" href="#demo">先看系統畫面</a><?php endif; ?>
<?php if ($hasFounder): ?><p class="fine">創始價以名額保留順序為準，額滿後以正式年費計算。續約價格與服務條款會在開通前提供。</p><?php endif; ?>
</article>
<aside class="guarantee" data-reveal="right">
<h3>先卡位，不用先掏錢</h3>
<ul class="assure">
<li><span aria-hidden="true">◇</span><div><b>不用綁卡</b><small>只留店名、店型、LINE ID 或手機，就能保留名額。</small></div></li>
<li><span aria-hidden="true">◇</span><div><b>填表不收錢</b><small>也不會自動扣款。我們照登記順序聯繫你。</small></div></li>
<li><span aria-hidden="true">◇</span><div><b>看懂方案再付款</b><small>方案內容你同意了，才一次年繳。</small></div></li>
</ul>
<?php if (!$hasFounder): ?><p class="fine">創始店家優惠目前已額滿或暫停受理。</p><?php endif; ?>
</aside>
</div>
<p class="caption">每天、每月金額以年費除以 365 天、12 個月換算，四捨五入僅供比較。</p>
</div>
</section>

<?php endif; ?>
<!-- ⑥ FAQ -->
<section class="section section-cream" id="faq">
<div class="container faq-wrap">
<div class="head" data-reveal="left"><p class="eyebrow">下手前，先問清楚</p><h2>常見問題</h2></div>
<div class="faq">
<?php if ($saas): ?>
<details data-reveal><summary>試用要綁信用卡嗎？到期會自動扣款嗎？</summary><p>不用綁卡。<?= $trialDays ?> 天到期前我們會寄信提醒你；沒有綁卡就不會扣款，帳號自動改成免費版，資料都會保留。</p></details>
<details data-reveal><summary>我已經用 LINE 接單了，還需要這個嗎？</summary><p>可以一起用。把預約連結貼在 LINE、IG，讓客人先自己看服務和時段；需要個別聊的，照樣用 LINE。</p></details>
<details data-reveal><summary>怎麼付款？可以隨時取消嗎？</summary><p>月繳或年繳都用信用卡自動扣款（藍新金流），年繳也可以選一次付清（信用卡、ATM、超商）。在「我的帳號」按一下就能取消續訂，已付的期間照常使用。</p></details>
<details data-reveal><summary>試用期間就綁卡，會馬上扣錢嗎？</summary><p>不會。綁卡時藍新會做一筆 10 元驗證並立即取消，第一期在試用到期日才扣款，試用天數不會少。</p></details>
<details data-reveal><summary>免費版能做什麼？</summary><p>免費版可用 <?= (int)$biz['free_staff'] ?> 位人員、每月 <?= (int)$biz['free_booking_cap'] ?> 筆預約，適合剛起步的個人工作室。人數或預約變多，再升級專業版就好。</p></details>
<?php if ($foundersLeft > 0): ?><details data-reveal><summary>創始店家價是什麼？</summary><p>前 <?= (int)$biz['founder_slots'] ?> 家年繳訂閱的店家，年費 NT$<?= number_format($founderAnnual2) ?>（原價 NT$<?= number_format($priceAnnual) ?>），續約維持同價。目前剩 <?= $foundersLeft ?> 名，以完成訂閱的順序計算。</p></details><?php endif; ?>
<?php else: ?>
<details data-reveal><summary>我已經用 LINE 接單了，還需要這個嗎？</summary><p>可以一起用。把預約連結丟給客人，讓他們先自己看服務和時段；需要個別聊的，照樣用 LINE 聯絡。</p></details>
<details data-reveal><summary>保留名額要付錢或綁卡嗎？</summary><p>不用。<?= $open ? '<a href="#reserve">填表保留名額</a>' : '保留名額' ?>只要店名、店型和 LINE ID 或手機，確認方案內容後才需要年繳。</p></details>
<details data-reveal><summary>可以月付或每天付嗎？</summary><p>頁面上的每月、每天金額是年費換算，方便你比較。收費方式規劃為一次年繳。</p></details>
<details data-reveal><summary>多家分店、好幾位美容師能用嗎？</summary><p>聯繫時告訴我們店數和要使用的人員，我們會說明適合的開通方式。</p></details>
<details data-reveal><summary>創始價第二年還有嗎？</summary><p>續約價格和適用條件會在開通前講清楚，以開通前提供的方案內容為準。</p></details>
<details data-reveal><summary>現在還搶得到創始名額嗎？</summary><p><?php if ($open): ?>可以。<a href="#reserve">填表</a>就能保留，創始價照填表順序計算，限前 <?= $slots ?> 家。<?php elseif ($line): ?>可以先<a href="<?= esc($line) ?>" target="_blank" rel="noopener">加官方 LINE</a>詢問名額。<?php else: ?>名額登記即將開放，可以先<a href="#demo">看看系統畫面</a>。<?php endif; ?></p></details>
<?php endif; ?>
</div>
</div>
</section>

<!-- ⑦ 最後行動 -->
<section class="section final" id="launch">
<div class="container final-grid">
<?php if ($saas): ?>
<div class="final-copy" data-reveal="left">
<p class="eyebrow eyebrow-light"><?= $trialDays ?> 天免費試用</p>
<h2>下一個拔手套回訊息的，<br><em>不該是你。</em></h2>
<p>今天開好帳號，今晚就把預約連結丟給客人。<?= $trialDays ?> 天內不滿意，什麼都不用做。</p>
<ul class="final-points"><li>不用綁卡</li><li>到期前提醒</li><li>資料永遠保留</li></ul>
</div>
<div class="form-shell trial-card" data-reveal="right">
<p class="form-title">開始免費試用<span>約 1 分鐘</span></p>
<ol class="trial-steps"><li><b>填店名、Email、密碼</b><small>手機選填，不用信用卡</small></li><li><b>立刻進入帳號</b><small>試用天數、方案一目了然</small></li><li><b>滿意再升級</b><small>月繳 NT$<?= number_format($priceMonthly) ?>／年繳 NT$<?= number_format($foundersLeft > 0 ? $founderAnnual2 : $priceAnnual) ?></small></li></ol>
<a class="btn btn-primary btn-block btn-lg" href="signup.php">免費試用 <?= $trialDays ?> 天<span class="btn-arrow" aria-hidden="true">→</span></a>
<p class="btn-micro">已經有帳號？<a href="login.php">登入</a></p>
</div>
<?php else: ?>
<div class="final-copy" data-reveal="left">
<p class="eyebrow eyebrow-light"><?= $hasFounder ? '創始店家・限前 '.$slots.' 家' : 'BeautyFlow' ?></p>
<?php if ($open && $hasFounder): ?>
<h2>下一個拔手套回訊息的，<br><em>不該是你。</em></h2>
<p>填 3 個欄位先卡位，不用付款。我們照登記順序，用你留的 LINE 或電話聯繫你。</p>
<?php elseif ($open): ?>
<h2>留下聯絡方式，<br><em>我們說明適合的方案。</em></h2>
<p>3 個欄位、不用付款。我們照填表順序，用你留的 LINE 或電話聯繫你。</p>
<?php else: ?>
<h2>讓預約自己發生，<br><em>手只留給客人。</em></h2>
<p>線上登記開放前，先看看客人怎麼約、你怎麼接。</p>
<?php endif; ?>
<ul class="final-points"><li>不用綁卡</li><li>不會自動扣款</li><li>同意方案才年繳</li></ul>
<?php if ($line && $open): ?><p class="line-alt">想先問清楚？<a href="<?= esc($line) ?>" target="_blank" rel="noopener" data-pixel-event="Contact">加官方 LINE 直接問</a></p><?php endif; ?>
</div>
<?php if ($open): ?>
<div class="form-shell" id="reserve" data-reveal="right">
<p class="form-title"><?= $hasFounder ? '搶創始價' : '留下聯絡方式' ?><span><?= $hasFounder ? '30 秒填完' : '3 個欄位' ?></span></p>
<?php reserveForm($config); ?>
</div>
<?php elseif ($line): ?>
<div class="form-shell closed" data-reveal="right"><p class="form-title">想先問創始價？</p><p>加官方 LINE，直接問名額和開通方式。</p><div class="stack"><a class="btn btn-primary btn-block" href="<?= esc($line) ?>" target="_blank" rel="noopener" data-pixel-event="Contact">加 LINE 問創始價</a><a class="btn btn-outline btn-block" href="#demo">先看系統畫面</a></div></div>
<?php else: ?>
<div class="form-shell closed" data-reveal="right"><p class="form-title">名額登記準備中</p><p>線上登記開放後就能卡位。現在先看看系統畫面和創始價。</p><div class="stack"><a class="btn btn-primary btn-block" href="#demo">先看系統畫面</a><a class="btn btn-outline btn-block" href="#pricing">看創始價</a></div></div>
<?php endif; ?>
<?php endif; ?>
</div>
</section>

<section class="section section-slim" id="about"><div class="container about">
<div data-reveal="left"><p class="eyebrow">關於 BeautyFlow</p><h2>只做一件事：<br>讓美業預約變簡單。</h2></div>
<p data-reveal="right">BeautyFlow 專做美容、美甲、美睫與 SPA 的預約。從客人第一次點開服務，到你交班對行程，把每天重複的瑣事收進同一個地方。</p>
</div></section>

<section class="section section-slim privacy" id="privacy"><div class="container reading"><h2>隱私與使用說明</h2>
<dl class="terms"><div><dt>瀏覽與體驗</dt><dd>瀏覽商品資訊及系統畫面無須登入或填寫聯絡資料。<?= $saas ? '訂閱付款由藍新金流處理，本站不保存信用卡號。完整內容見<a href="terms.php">服務條款與隱私權</a>。' : '本站不收取任何付款。' ?></dd></div>
<div><dt>Cookie</dt><dd>網站使用維持網站運作所需的 Cookie。<?php if ($pixel): ?>本站使用 Meta Pixel 衡量廣告成效，Meta 可能透過 Cookie 接收瀏覽與登記事件（不含你填寫的表單內容）。<?php endif; ?>系統畫面使用示範資料。</dd></div>
<?php if ($open || $saas): ?><div><dt>公司及客服</dt><dd><?= esc($config['company'] ?? '') ?> <?php if (!empty($config['support_email'])): ?><a href="mailto:<?= esc($config['support_email']) ?>"><?= esc($config['support_email']) ?></a><?php endif; ?></dd></div><div><dt>個資告知</dt><dd><?= esc(bfEnv('BF_PRIVACY_NOTICE') ?: '') ?></dd></div><?php if (bfEnv('BF_TERMS_NOTICE')): ?><div><dt>服務條款</dt><dd><?= esc(bfEnv('BF_TERMS_NOTICE')) ?></dd></div><?php endif; ?><?php else: ?><div><dt>正式服務</dt><dd>開放線上登記時，會同時提供個資告知及客服資訊。開通前會提供適用方案與服務條款。</dd></div><?php endif; ?></dl>
</div></section>
</main>
<footer class="footer"><div class="container footer-inner"><a class="logo" href="./"><span class="logo-mark" aria-hidden="true">B</span>BeautyFlow</a><nav aria-label="頁尾"><a href="#about">關於品牌</a><a href="#privacy">隱私與使用說明</a><?php if ($saas): ?><a href="login.php">會員登入</a><a href="terms.php">服務條款</a><?php endif; ?><a href="<?= $saas ? 'signup.php' : ($open ? '#reserve' : '#launch') ?>"><?= $saas ? '免費試用' : ($reserveOpen ? '搶創始價' : '方案與開通') ?></a></nav></div></footer>
<div class="sticky-cta" aria-label="快速操作" data-sticky>
<?php if ($saas): ?><div class="sticky-info"><b>免費試用 <?= $trialDays ?> 天</b><small>不用綁卡・之後 NT$<?= number_format($priceMonthly) ?>/月起</small></div><?php else: ?><div class="sticky-info"><b>NT$<?= number_format($highlight['annual']) ?> / 年</b><small><?= $hasFounder ? '創始價・限前 '.$slots.' 家' : '不用綁卡' ?></small></div><?php endif; ?>
<a class="btn btn-primary" href="<?= esc($ctaHref) ?>"<?= $ctaAttr ?>><?= esc($ctaShort) ?><span class="btn-arrow" aria-hidden="true">→</span></a>
</div>
<script src="https://boss168.tw/backbar.js" defer></script></body></html>
