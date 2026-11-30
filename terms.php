<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/billing.php';
require __DIR__ . '/member-ui.php';

try { $db = bdb(); $config = bizConfig($db); } catch (Throwable) { $config = plan(DEFAULTS); }
$company = trim((string)($config['company'] ?? '')) ?: 'BeautyFlow 營運者';
$refund = trim($config['refund_policy']) ?: '取消自動續訂後不再扣款，已付款期間可使用至期滿。如對扣款有疑問，請於扣款日起 7 日內來信客服，我們會依個案及相關法令處理。';
memberHead('服務條款與隱私權', 'ac-doc');
?>
<header class="ac-top"><div class="ac-wrap ac-top-in"><?= memberBrand() ?><a class="ac-link" href="signup.php">免費試用</a></div></header>
<main class="ac-wrap ac-doc-main">
<h1>服務條款</h1>
<p class="muted">服務提供者：<?= esc($company) ?><?= !empty($config['support_email']) ? '｜客服信箱 ' . esc($config['support_email']) : '' ?></p>
<ol class="doc">
<li><h2>服務內容</h2><p>BeautyFlow 提供美業線上預約、行事曆與訂單管理等功能（以下稱「本服務」）。功能可能持續更新，重大變更會提前公告。</p></li>
<li><h2>免費試用</h2><p>新帳號享 <?= (int)$config['trial_days'] ?> 天免費試用，試用期間不需要綁定信用卡，也不會收費。每家店限試用一次。</p></li>
<li><h2>方案與費用</h2><p>專業版月繳 <?= money((int)$config['price_monthly']) ?>／月、年繳 <?= money((int)$config['price_annual']) ?>／年（新台幣）。創始店家優惠限前 <?= (int)$config['founder_slots'] ?> 名年繳訂閱，年費 <?= money((int)$config['founder_annual']) ?>，以付款完成或綁卡成功的順序計算，額滿即止；續約期間維持相同價格。</p></li>
<li><h2>自動續訂</h2><p>選擇月繳或年繳並綁定信用卡後，系統會於每期到期日透過藍新金流自動扣款，直到你取消為止。試用期間綁卡者，第一期於試用到期日扣款；綁卡時藍新金流會進行一筆 10 元授權驗證並立即取消。你可以隨時在「我的帳號」取消自動續訂。</p></li>
<li><h2>到期與免費版</h2><p>試用或付費期間結束且未續訂時，帳號會自動改為免費版（<?= (int)$config['free_staff'] ?> 位人員、每月 <?= (int)$config['free_booking_cap'] ?> 筆預約），資料會保留，升級後即恢復完整功能。</p></li>
<li><h2>退款與取消</h2><p><?= nl2br(esc($refund)) ?></p></li>
<li><h2>帳號安全</h2><p>請妥善保管你的密碼。帳號內的預約與顧客資料屬於你的店家，我們僅為提供本服務而處理。</p></li>
</ol>
<h1 id="privacy">隱私權與個資告知</h1>
<p><?= esc(signupPrivacy($config)) ?></p>
</main>
<?php memberFoot($config);
