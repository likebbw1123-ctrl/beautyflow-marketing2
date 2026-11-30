<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/delivery.php';
require __DIR__ . '/inquiry.php';
require __DIR__ . '/billing.php';

header('X-Robots-Tag: noindex, nofollow');
$error = '';
$hash = adminHash();
try { $db = bdb(); } catch (Throwable) { $db = null; }
$enabled = $db && $hash && password_get_info($hash)['algoName'] !== 'unknown';
if (!$enabled) http_response_code(503);
$isAdmin = static fn() => $enabled && hash_equals(hash('sha256', $hash), (string)($_SESSION['admin'] ?? ''));
const VIEWS = ['dashboard' => '總覽', 'members' => '會員', 'payments' => '付款', 'leads' => '詢問名單', 'ads' => '廣告成效', 'settings' => '設定'];
$view = is_string($_GET['view'] ?? null) && (isset(VIEWS[$_GET['view']]) || $_GET['view'] === 'member') ? $_GET['view'] : 'dashboard';
$back = 'admin.php' . ($view !== 'dashboard' ? '?view=' . $view : '');

if ($enabled && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf();
        $action = field('action', 30);
        if ($action === 'login') {
            if (!throttle($db, 'login', 12) || !password_verify(field('password', 256), $hash)) throw new DomainException('登入失敗或嘗試次數過多。');
            session_regenerate_id(true);
            $_SESSION['admin'] = hash('sha256', $hash);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            redirect('admin.php');
        }
        if (!$isAdmin()) { http_response_code(403); exit; }
        $notice = '已儲存';
        $memberId = 0;
        switch ($action) {
            case 'logout':
                unset($_SESSION['admin']);
                session_regenerate_id(true);
                redirect('admin.php');
            case 'password':
                if (!throttle($db, 'password', 8)) throw new DomainException('嘗試次數過多，請稍後再試。');
                $current = field('current_password', 256); $new = field('new_password', 256); $confirm = field('new_password_confirm', 256);
                if (!password_verify($current, $hash)) throw new DomainException('目前密碼不正確。');
                if (strlen($new) < 10) throw new DomainException('新密碼至少需要 10 個字元。');
                if ($new !== $confirm) throw new DomainException('兩次輸入的新密碼不一致。');
                $newHash = password_hash($new, PASSWORD_DEFAULT);
                saveAdminHash($newHash);
                $hash = $newHash;
                session_regenerate_id(true);
                $_SESSION['admin'] = hash('sha256', $newHash);
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                $notice = '密碼已更新';
                break;
            case 'billing':
                $vals = [];
                foreach (['price_monthly' => [1, 1000000], 'price_annual' => [1, 10000000], 'founder_annual' => [1, 10000000], 'founder_slots' => [0, 10000], 'trial_days' => [1, 90], 'free_staff' => [0, 100], 'free_booking_cap' => [0, 100000]] as $k => [$min, $max]) $vals[$k] = (string)integerField($k, $min, $max);
                if ((int)$vals['founder_annual'] > (int)$vals['price_annual']) throw new DomainException('創始年費不能高於正式年費。');
                $app = field('app_url', 300);
                if ($app !== '' && !preg_match('~^https://[^\s"<>]+$~D', $app)) throw new DomainException('預約系統網址需以 https:// 開頭。');
                $vals['app_url'] = $app;
                $vals['refund_policy'] = field('refund_policy', 3000);
                $vals['signup_privacy'] = field('signup_privacy', 3000);
                $wantOpen = field('signup_enabled', 4) === 'yes';
                if ($wantOpen && !signupReady(settings($db))) throw new DomainException('開放註冊前，請先在「首頁與客服」填好公司名稱與客服信箱。');
                $vals['signup_enabled'] = $wantOpen ? 'yes' : 'no';
                $db->beginTransaction();
                foreach ($vals as $k => $v) put($db, $k, $v);
                $db->commit();
                break;
            case 'mail':
                $from = field('mail_from', 180); $name = field('mail_name', 60);
                if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) throw new DomainException('寄件信箱格式不正確。');
                put($db, 'mail_from', $from); put($db, 'mail_name', $name ?: 'BeautyFlow');
                break;
            case 'mail_test':
                $cfg = bizConfig($db);
                if (!filter_var($cfg['support_email'] ?? '', FILTER_VALIDATE_EMAIL)) throw new DomainException('請先填寫客服信箱，測試信會寄到那裡。');
                $ok = deliverMail($cfg, $cfg['support_email'], 'BeautyFlow 測試信', "這是一封測試信。\n收到代表網站可以正常寄出系統信（寄件地址：" . mailFrom($cfg) . "）。\n如果在垃圾郵件匣找到，請把寄件地址加入聯絡人，並請主機商設定 SPF／DKIM。");
                $notice = $ok ? '測試信已交給主機寄出，請到 ' . $cfg['support_email'] . ' 收信（也看一下垃圾郵件匣）' : '主機拒絕寄信，請聯絡主機商確認 mail() 功能';
                break;
            case 'newebpay':
                $cur = nwpConfig();
                $mid = field('merchant', 15); $key = field('hash_key', 64); $iv = field('hash_iv', 32);
                $env = field('env', 4) === 'prod' ? 'prod' : 'test';
                $key = $key !== '' ? $key : $cur['key']; $iv = $iv !== '' ? $iv : $cur['iv'];
                if (!preg_match('/^[A-Za-z0-9]{3,15}$/D', $mid)) throw new DomainException('商店代號格式不正確。');
                if (strlen($key) !== 32) throw new DomainException('HashKey 應為 32 個字元。');
                if (strlen($iv) !== 16) throw new DomainException('HashIV 應為 16 個字元。');
                nwpSaveConfig(['NEWEBPAY_MERCHANT_ID' => $mid, 'NEWEBPAY_HASH_KEY' => $key, 'NEWEBPAY_HASH_IV' => $iv, 'NEWEBPAY_ENV' => $env]);
                $notice = '藍新金流設定已儲存（' . ($env === 'prod' ? '正式環境' : '測試環境') . '）';
                break;
            case 'run_lifecycle':
                $n = lifecycleTick($db, true);
                $notice = '已檢查所有會員，寄出 ' . $n . ' 封通知信';
                break;
            case 'member_trial': case 'member_paid': case 'member_cancel': case 'member_cancel_done': case 'member_status': case 'member_note':
                $memberId = integerField('member', 1, PHP_INT_MAX);
                $m = memberById($db, $memberId);
                if (!$m) throw new DomainException('找不到會員。');
                $now = nowTs();
                if ($action === 'member_trial') {
                    $days = integerField('days', 1, 90);
                    $db->prepare('UPDATE members SET trial_ends=? WHERE id=?')->execute([max((int)$m['trial_ends'], $now) + $days * DAY, $memberId]);
                    $notice = "試用已延長 {$days} 天";
                } elseif ($action === 'member_paid') {
                    $cycle = field('cycle', 10) === 'annual' ? 'annual' : 'monthly';
                    $ref = field('reference', 80);
                    if ($ref === '') throw new DomainException('請填寫原因或收款單號（例如藍新交易序號）。');
                    $amount = integerField('amount', 0, 10000000);
                    $db->beginTransaction();
                    $order = ['member_id' => $memberId, 'order_no' => 'MANUAL', 'kind' => 'manual'];
                    if (!recordPayment($db, 'manual:' . hash('sha256', $ref), $order, $amount, 'success', $ref, 0, '後台手動開通', 0, $now)) { $db->rollBack(); throw new DomainException('這個單號已經登記過。'); }
                    $until = extendPaid($db, $m, $cycle, $now);
                    $db->prepare('UPDATE payments SET covers_until=? WHERE id=?')->execute([$until, 'manual:' . hash('sha256', $ref)]);
                    $db->commit();
                    $notice = '已開通專業版到 ' . fmtDate($until);
                } elseif ($action === 'member_cancel') {
                    [$ok, $msg] = cancelAutoRenew($db, $m, 'admin');
                    $notice = $ok ? '已終止藍新委託並取消續訂' : '已取消續訂，但需到藍新後台手動終止委託（' . $m['period_no'] . '）';
                } elseif ($action === 'member_cancel_done') {
                    $db->prepare('UPDATE members SET cancel_pending=0 WHERE id=?')->execute([$memberId]);
                    $db->prepare("UPDATE orders SET status='terminated', updated=? WHERE order_no=?")->execute([$now, $m['period_order']]);
                    $notice = '已標記為藍新委託已終止';
                } elseif ($action === 'member_status') {
                    $db->prepare('UPDATE members SET status=? WHERE id=?')->execute([$m['status'] === 'active' ? 'suspended' : 'active', $memberId]);
                    $notice = $m['status'] === 'active' ? '帳號已停用' : '帳號已恢復';
                } else {
                    $db->prepare('UPDATE members SET note=? WHERE id=?')->execute([field('note', 2000), $memberId]);
                }
                $back = 'admin.php?view=member&id=' . $memberId;
                break;
            case 'settings':
                $regular = integerField('regular', 1, 10000000); $founder = integerField('founder', 1, $regular);
                $slots = integerField('slots', 0, 10000); $line = field('line', 200);
                if ($line && !preg_match('~^https://(?:lin\.ee/[A-Za-z0-9_-]+|line\.me/R/ti/p/[A-Za-z0-9@%._-]+)$~D', $line)) throw new DomainException('請輸入官方 LINE 聯絡網址。');
                $db->beginTransaction();
                foreach (compact('regular', 'founder', 'slots', 'line') as $k => $v) put($db, $k, (string)$v);
                $db->commit();
                break;
            case 'storefront':
                $company = field('company', 240); $support = field('support_email', 180); $copy = field('sales_copy', 10);
                if ($support && !filter_var($support, FILTER_VALIDATE_EMAIL)) throw new DomainException('請輸入有效客服信箱。');
                if (!in_array($copy, ['gloves', 'booking', 'care'], true)) throw new DomainException('請選擇首頁主標。');
                $request = field('intake', 4) === 'yes';
                if ($request && !inquiryReady(['company' => $company, 'support_email' => $support, 'line' => settings($db)['line']])) throw new DomainException('正式收件尚未取得核准設定。可先儲存客服與文案，再申請開放。');
                $db->beginTransaction();
                foreach (['company' => $company, 'support_email' => $support, 'hero_copy' => $copy, 'inquiry_enabled' => $request ? 'yes' : 'no'] as $k => $v) put($db, $k, $v);
                $db->commit();
                break;
            case 'stage': case 'receipt':
                $id = field('lead', 32);
                $q = $db->prepare('SELECT source FROM leads WHERE id=?'); $q->execute([$id]); $source = $q->fetchColumn();
                if ($source === false) throw new DomainException('找不到詢問。');
                $db->beginTransaction();
                if ($action === 'stage') {
                    $stage = field('stage', 30);
                    if (!in_array($stage, STAGES, true)) throw new DomainException('洽談狀態錯誤。');
                    $db->prepare('UPDATE leads SET stage=? WHERE id=?')->execute([$stage, $id]);
                    $db->exec('CREATE TABLE IF NOT EXISTS lead_notes (lead TEXT PRIMARY KEY REFERENCES leads(id), note TEXT NOT NULL)');
                    $db->prepare('INSERT INTO lead_notes VALUES (?,?) ON CONFLICT(lead) DO UPDATE SET note=excluded.note')->execute([$id, field('note', 1800)]);
                    if ($stage === '有效詢問') track($db, $id . ':qualified_lead', 'qualified_lead', $source, $id);
                } else {
                    if (reviewSite()) throw new DomainException('對外驗收期間停用收款紀錄。');
                    $kind = field('kind', 10); $ref = field('reference', 80);
                    if (!in_array($kind, ['payment', 'renewal'], true) || !$ref) throw new DomainException('請填寫實際收款單號。');
                    $amount = integerField('amount', 1, 100000000);
                    $q = $db->prepare('INSERT INTO receipts VALUES (?,?,?,?) ON CONFLICT(reference) DO NOTHING');
                    $q->execute([$ref, $id, $kind, $amount]);
                    if ($q->rowCount() !== 1) throw new DomainException('收款單號已經使用。');
                    track($db, hash('sha256', $ref) . ':' . $kind, $kind, $source, $id, $amount);
                }
                $db->commit();
                break;
            case 'spend':
                $source = field('source', 80);
                if (!$source) throw new DomainException('請填寫廣告來源。');
                $db->prepare('INSERT INTO spend VALUES (?,?,?) ON CONFLICT(source) DO UPDATE SET amount=excluded.amount,clicks=excluded.clicks')->execute([$source, integerField('amount', 0, 100000000), integerField('clicks', 0, 100000000)]);
                break;
            case 'experiment': put($db, 'hero_experiment', field('mode', 4) === 'on' ? 'on' : 'off'); break;
            case 'creative': saveCreative($db); break;
            case 'channels': saveChannels($db); break;
            case 'simulate': simulate($db, field('channel', 35), field('event_id', 120), field('outcome', 12)); break;
            default: throw new DomainException('未知的操作。');
        }
        $_SESSION['notice'] = $notice;
        redirect($back);
    } catch (Throwable $e) {
        if ($db && $db->inTransaction()) $db->rollBack();
        $error = $e instanceof DomainException ? $e->getMessage() : '處理失敗，請稍後再試。';
        if (!($e instanceof DomainException)) error_log('BeautyFlow admin: ' . $e->getMessage());
    }
}
$admin = $isAdmin();
if ($admin) {
    // 記住正式網址，供信件連結與藍新回傳網址使用（不依賴訪客請求的 Host 標頭）
    if (bfEnv('BF_SITE_URL') === '' && (settings($db)['site_base'] ?? '') !== requestBase()) put($db, 'site_base', requestBase());
    lifecycleTick($db);
}
$config = $admin ? bizConfig($db) : [];
$notice = '';
if ($admin && is_string($_SESSION['notice'] ?? null)) { $notice = $_SESSION['notice']; unset($_SESSION['notice']); }

/* CSV 匯出 */
if ($admin && isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    $out = fopen('php://output', 'w');
    $safe = static fn($v) => preg_match('/^[\x00-\x20]*[=+\-@]|^[\t\r\n]/', (string)$v) ? "'" . $v : $v;
    echo "\xEF\xBB\xBF";
    if ($_GET['csv'] === 'members') {
        header('Content-Disposition: attachment; filename="beautyflow-members.csv"');
        fputcsv($out, ['註冊時間', '店名', '稱呼', 'Email', '電話', '店型', '狀態', '試用到期', '付費到期', '自動續訂', '方案', '創始店家', '來源'], ',', '"', '');
        foreach ($db->query('SELECT * FROM members ORDER BY created DESC') as $m) {
            $s = memberState($m);
            fputcsv($out, array_map($safe, [fmtDate((int)$m['created'], 'Y-m-d H:i'), $m['shop'], $m['owner'], $m['email'], $m['phone'], $m['industry'], $s['label'], fmtDate((int)$m['trial_ends']), fmtDate((int)$m['paid_until']), $m['auto_renew'] ? '是' : '否', $m['cycle'], $m['founder'] ? '是' : '否', $m['source']]), ',', '"', '');
        }
        exit;
    }
    header('Content-Disposition: attachment; filename="beautyflow-leads.csv"');
    $db->exec('CREATE TABLE IF NOT EXISTS lead_notes (lead TEXT PRIMARY KEY REFERENCES leads(id), note TEXT NOT NULL)');
    fputcsv($out, ['時間', '店家', '產業', '聯絡人', '電話', 'LINE ID', '需求', '來源', 'UTM', '洽談狀態', '隱私版本', '業務備註'], ',', '"', '');
    foreach ($db->query("SELECT l.*,coalesce(n.note,'') note FROM leads l LEFT JOIN lead_notes n ON n.lead=l.id ORDER BY created DESC") as $row) {
        fputcsv($out, array_map(static fn($k) => $safe($row[$k]), ['created', 'shop', 'industry', 'contact', 'phone', 'line', 'need', 'source', 'attribution', 'stage', 'privacy', 'note']), ',', '"', '');
    }
    exit;
}

/* ───────── 版面 ───────── */
function adminIcon(string $k): string {
    $p = ['dashboard' => '<path d="M4 13h6V4H4zm10 7h6V11h-6zM4 20h6v-5H4zm10-11h6V4h-6z"/>', 'members' => '<path d="M16 11a4 4 0 1 0-4-4 4 4 0 0 0 4 4zM8 12a3 3 0 1 0-3-3 3 3 0 0 0 3 3zm8 2c-2.7 0-8 1.3-8 4v2h16v-2c0-2.7-5.3-4-8-4zM8 14c-.3 0-.7 0-1.1.1A4.7 4.7 0 0 1 9 18v2H1v-2c0-2.2 4.5-4 7-4z"/>', 'payments' => '<path d="M3 6h18a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1zm-1 4h20M6 15h4" fill="none" stroke="currentColor" stroke-width="1.8"/>', 'leads' => '<path d="M4 5h16v11H7l-3 3z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>', 'ads' => '<path d="M4 19V9m6 10V5m6 14v-7m4 7H2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>', 'settings' => '<path d="M12 15.5A3.5 3.5 0 1 0 8.5 12a3.5 3.5 0 0 0 3.5 3.5zm7.4-2.5a7.5 7.5 0 0 0 0-2l2-1.6-2-3.4-2.4 1a7.6 7.6 0 0 0-1.7-1L15 3h-4l-.3 2.5a7.6 7.6 0 0 0-1.7 1l-2.4-1-2 3.4 2 1.6a7.5 7.5 0 0 0 0 2l-2 1.6 2 3.4 2.4-1a7.6 7.6 0 0 0 1.7 1L11 21h4l.3-2.5a7.6 7.6 0 0 0 1.7-1l2.4 1 2-3.4z" fill="none" stroke="currentColor" stroke-width="1.6"/>'];
    return '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="currentColor">' . ($p[$k] ?? '') . '</svg>';
}
function stateChip(string $state, string $label): string { return '<span class="chip chip-' . esc($state) . '">' . esc($label) . '</span>'; }
function kpi(string $label, string $value, string $hint = '', string $tone = ''): string {
    return '<div class="kpi ' . esc($tone) . '"><p class="kpi-label">' . esc($label) . '</p><p class="kpi-value">' . $value . '</p>' . ($hint !== '' ? '<p class="kpi-hint">' . esc($hint) . '</p>' : '') . '</div>';
}
?>
<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#140b19"><title>BeautyFlow 後台</title><link rel="stylesheet" href="admin-v3.css"></head>
<body class="adm<?= $admin ? '' : ' adm-login' ?>">
<?php if (!$enabled): ?>
<main class="login"><div class="login-card"><p class="login-brand"><span class="mark"></span>BeautyFlow</p><h1>後台暫時無法使用</h1><p class="muted">資料庫或管理密碼尚未設定，請稍後再試。</p></div></main>
<?php elseif (!$admin): ?>
<main class="login"><form method="post" class="login-card"><?= token() ?><input type="hidden" name="action" value="login">
<p class="login-brand"><span class="mark"></span>BeautyFlow</p>
<h1>管理後台</h1><p class="muted">輸入管理密碼登入。</p>
<?php if ($error): ?><p class="alert alert-bad" role="alert"><?= esc($error) ?></p><?php endif; ?>
<label class="fld"><span>管理密碼</span><input type="password" name="password" required maxlength="256" autocomplete="current-password" autofocus></label>
<button class="b b-primary b-block">登入</button></form></main>
<?php else:
$now = nowTs();
$members = $db->query('SELECT * FROM members ORDER BY created DESC')->fetchAll();
$counts = ['trial' => 0, 'paid' => 0, 'grace' => 0, 'free' => 0];
$mrr = 0.0; $trialEnded = 0; $converted = 0; $boundTrials = 0;
$lastPay = [];
foreach ($db->query("SELECT member_id, amount FROM payments WHERE status='success' ORDER BY created") as $p) $lastPay[(int)$p['member_id']] = (int)$p['amount'];
foreach ($members as &$m) {
    $m['_s'] = memberState($m, $now);
    $st = $m['_s']['state'];
    if ($m['status'] === 'active') $counts[$st]++;
    if ($st === 'trial' && $m['auto_renew']) $boundTrials++;
    if (in_array($st, ['paid', 'grace'], true) && $m['status'] === 'active') {
        $amt = $m['auto_renew'] ? (int)$m['renew_amount'] : ($lastPay[(int)$m['id']] ?? 0);
        $mrr += $m['cycle'] === 'annual' ? $amt / 12 : $amt;
    }
    if ((int)$m['trial_ends'] <= $now) { $trialEnded++; if (isset($lastPay[(int)$m['id']])) $converted++; }
}
unset($m);
$monthStart = (new DateTimeImmutable('@' . $now))->setTimezone(tz())->modify('first day of this month')->setTime(0, 0)->getTimestamp();
$q = $db->prepare("SELECT coalesce(sum(amount),0) FROM payments WHERE status='success' AND created>=?"); $q->execute([$monthStart]);
$monthRevenue = (int)$q->fetchColumn();
$cancelPending = array_values(array_filter($members, static fn($m) => (int)$m['cancel_pending'] === 1));
$payReady = nwpReady(); $nwp = nwpConfig();
$navCounts = ['members' => count($members)];
?>
<aside class="side" aria-label="後台選單">
<a class="side-brand" href="admin.php"><span class="mark"></span><span>BeautyFlow<small>管理後台</small></span></a>
<nav class="side-nav"><?php foreach (VIEWS as $k => $label): $on = $view === $k || ($view === 'member' && $k === 'members'); ?><a href="admin.php<?= $k === 'dashboard' ? '' : '?view=' . $k ?>" class="<?= $on ? 'on' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= adminIcon($k) ?><span><?= esc($label) ?></span><?php if (isset($navCounts[$k])): ?><em><?= $navCounts[$k] ?></em><?php endif; ?></a><?php endforeach; ?></nav>
<div class="side-foot">
<span class="env <?= $payReady ? ($nwp['env'] === 'prod' ? 'env-live' : 'env-test') : 'env-off' ?>"><?= $payReady ? ($nwp['env'] === 'prod' ? '藍新・正式環境' : '藍新・測試環境') : '藍新・未設定' ?></span>
<a href="./" target="_blank" rel="noopener">開啟落地頁 ↗</a>
<form method="post"><?= token() ?><button class="linkish" name="action" value="logout">登出</button></form>
</div>
</aside>
<main class="main">
<header class="main-head"><h1><?= esc($view === 'member' ? '會員詳情' : VIEWS[$view]) ?></h1><p class="muted"><?= fmtDate($now, 'Y/m/d H:i') ?>（台北時間）</p></header>
<?php if ($error): ?><p class="alert alert-bad" role="alert"><?= esc($error) ?></p><?php endif; ?>
<?php if ($notice): ?><p class="alert alert-ok" role="status"><?= esc($notice) ?></p><?php endif; ?>
<?php if ($cancelPending && $view !== 'member'): ?><div class="alert alert-warn"><b>有 <?= count($cancelPending) ?> 筆取消續訂需要到藍新後台手動終止委託：</b><?php foreach ($cancelPending as $m): ?> <a href="?view=member&id=<?= (int)$m['id'] ?>"><?= esc($m['shop']) ?>（<?= esc($m['period_no']) ?>）</a><?php endforeach; ?></div><?php endif; ?>

<?php if ($view === 'dashboard'):
$checks = [
    ['公司名稱', !empty($config['company']), $config['company'] ? '目前：' . $config['company'] . '（跑廣告前請確認是真實公司名稱）' : '尚未填寫', 'settings#store'],
    ['客服信箱', (bool)filter_var($config['support_email'] ?? '', FILTER_VALIDATE_EMAIL), $config['support_email'] ?: '尚未填寫', 'settings#store'],
    ['開放自助試用', signupOpen($config), signupOpen($config) ? '已開放，落地頁顯示「免費試用」' : '尚未開放，落地頁維持原本的登記表', 'settings#plans'],
    ['藍新金流', $payReady, $payReady ? '已設定（' . ($nwp['env'] === 'prod' ? '正式' : '測試') . '環境）' : '尚未填商店代號與金鑰，會員暫時無法付款', 'settings#newebpay'],
    ['寄件信箱', ($config['mail_from'] ?? '') !== '', ($config['mail_from'] ?? '') ?: '未設定，暫用 ' . mailFrom($config), 'settings#mail'],
];
$days = []; for ($i = 13; $i >= 0; $i--) { $d = fmtDate($now - $i * DAY, 'm/d'); $days[$d] = 0; }
foreach ($members as $m) { $d = fmtDate((int)$m['created'], 'm/d'); if (isset($days[$d]) && (int)$m['created'] > $now - 14 * DAY) $days[$d]++; }
$peak = max(1, max($days));
$recentPay = $db->query("SELECT p.*, m.shop FROM payments p JOIN members m ON m.id=p.member_id ORDER BY p.created DESC LIMIT 8")->fetchAll();
$left = foundersLeft($db, $config);
?>
<section class="kpis">
<?= kpi('月經常性收入 MRR', 'NT$' . number_format((int)round($mrr)), '有效付費會員換算為每月', 'kpi-hero') ?>
<?= kpi('本月營收', 'NT$' . number_format($monthRevenue), '本月成功扣款合計') ?>
<?= kpi('試用中', (string)$counts['trial'], $boundTrials . ' 位已綁卡，到期自動轉付費') ?>
<?= kpi('付費會員', (string)($counts['paid'] + $counts['grace']), $counts['grace'] ? $counts['grace'] . ' 位扣款處理中' : '專業版使用中') ?>
<?= kpi('試用轉付費', $trialEnded ? number_format(100 * $converted / $trialEnded, 1) . '%' : '—', $trialEnded ? "試用已結束 {$trialEnded} 位，其中 {$converted} 位付費" : '還沒有試用到期的會員') ?>
<?= kpi('創始名額', $left . ' / ' . (int)$config['founder_slots'], '剩餘名額（依實際付款計算）') ?>
</section>
<div class="cols">
<section class="panel">
<div class="panel-head"><h2>近 14 天註冊</h2><span class="muted"><?= array_sum($days) ?> 位</span></div>
<div class="bars" role="img" aria-label="近 14 天每日註冊數"><?php foreach ($days as $d => $n): ?><div class="bar"><span class="bar-fill h-<?= (int)round($n / $peak * 20) ?>"><?php if ($n): ?><em><?= $n ?></em><?php endif; ?></span><small><?= esc(substr($d, 3)) ?></small></div><?php endforeach; ?></div>
<div class="split"><span><i class="dot dot-trial"></i>試用 <?= $counts['trial'] ?></span><span><i class="dot dot-paid"></i>付費 <?= $counts['paid'] + $counts['grace'] ?></span><span><i class="dot dot-free"></i>免費版 <?= $counts['free'] ?></span></div>
</section>
<section class="panel">
<div class="panel-head"><h2>上線檢查</h2></div>
<ul class="checks"><?php foreach ($checks as [$label, $ok, $desc, $link]): ?><li class="<?= $ok ? 'ok' : 'todo' ?>"><span class="tick" aria-hidden="true"><?= $ok ? '✓' : '!' ?></span><div><b><?= esc($label) ?></b><small><?= esc($desc) ?></small></div><a href="?view=<?= esc($link) ?>">設定</a></li><?php endforeach; ?></ul>
</section>
</div>
<section class="panel">
<div class="panel-head"><h2>最近付款</h2><a href="?view=payments">全部 →</a></div>
<?php if (!$recentPay): ?><p class="empty">還沒有付款紀錄。會員綁卡或付款後會出現在這裡。</p><?php else: ?>
<div class="tbl"><table><thead><tr><th>時間</th><th>店家</th><th>金額</th><th>狀態</th><th>期別</th></tr></thead><tbody><?php foreach ($recentPay as $p): ?><tr><td><?= fmtDate((int)$p['created'], 'm/d H:i') ?></td><td><a href="?view=member&id=<?= (int)$p['member_id'] ?>"><?= esc($p['shop']) ?></a></td><td class="num">NT$<?= number_format((int)$p['amount']) ?></td><td><?= $p['status'] === 'success' ? stateChip('paid', '成功') : stateChip('bad', '失敗') ?></td><td><?= $p['period_index'] ? '第 ' . (int)$p['period_index'] . ' 期' : esc(['period' => '定期定額', 'mpg' => '一次付清', 'manual' => '手動開通'][$p['kind']] ?? $p['kind']) ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php endif; ?>
</section>

<?php elseif ($view === 'members'):
$search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 60) : '';
$filter = is_string($_GET['s'] ?? null) && in_array($_GET['s'], ['trial', 'paid', 'grace', 'free'], true) ? $_GET['s'] : '';
$list = array_filter($members, static fn($m) => ($filter === '' || $m['_s']['state'] === $filter) && ($search === '' || mb_stripos($m['shop'] . ' ' . $m['email'] . ' ' . $m['owner'] . ' ' . $m['phone'], $search) !== false));
?>
<form class="toolbar" method="get"><input type="hidden" name="view" value="members">
<input type="search" name="q" value="<?= esc($search) ?>" placeholder="搜尋店名、Email、電話" aria-label="搜尋會員">
<div class="seg" role="group" aria-label="狀態篩選"><?php foreach (['' => '全部', 'trial' => '試用', 'paid' => '付費', 'grace' => '扣款中', 'free' => '免費版'] as $k => $label): ?><button name="s" value="<?= $k ?>" class="<?= $filter === $k ? 'on' : '' ?>"><?= $label ?></button><?php endforeach; ?></div>
<a class="b b-ghost" href="?csv=members">匯出 CSV</a></form>
<?php if (!$list): ?><p class="empty panel">沒有符合的會員。<?= $members ? '' : '開放自助試用後，新註冊的店家會出現在這裡。' ?></p><?php else: ?>
<div class="panel tbl"><table class="members"><thead><tr><th>店家</th><th>狀態</th><th>到期日</th><th>自動續訂</th><th>註冊</th><th>來源</th></tr></thead><tbody>
<?php foreach ($list as $m): $s = $m['_s']; ?><tr>
<td><a class="who" href="?view=member&id=<?= (int)$m['id'] ?>"><b><?= esc($m['shop']) ?><?= $m['founder'] ? ' <span class="chip chip-founder">創始</span>' : '' ?></b><small><?= esc($m['email']) ?></small></a></td>
<td data-l="狀態"><?= stateChip($m['status'] === 'active' ? $s['state'] : 'bad', $m['status'] === 'active' ? $s['label'] : '已停用') ?></td>
<td data-l="到期"><?= fmtDate($s['expiry']) ?><?= $s['days_left'] ? '<small>剩 ' . $s['days_left'] . ' 天</small>' : '' ?></td>
<td data-l="續訂"><?= $m['auto_renew'] ? ($m['cycle'] === 'annual' ? '年繳' : '月繳') . ' NT$' . number_format((int)$m['renew_amount']) : '—' ?></td>
<td data-l="註冊"><?= fmtDate((int)$m['created'], 'm/d') ?></td>
<td data-l="來源"><?= esc($m['source']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>

<?php elseif ($view === 'member'):
$id = (int)($_GET['id'] ?? 0);
$m = $id ? memberById($db, $id) : null;
if (!$m): ?><p class="empty panel">找不到這位會員。<a href="?view=members">回會員列表</a></p><?php else:
$s = memberState($m, $now);
$q = $db->prepare('SELECT * FROM payments WHERE member_id=? ORDER BY created DESC'); $q->execute([$id]); $pays = $q->fetchAll();
$q = $db->prepare('SELECT * FROM orders WHERE member_id=? ORDER BY created DESC LIMIT 20'); $q->execute([$id]); $ords = $q->fetchAll();
$q = $db->prepare('SELECT * FROM mail_log WHERE member_id=? ORDER BY id DESC LIMIT 20'); $q->execute([$id]); $mails = $q->fetchAll();
?>
<a class="crumb" href="?view=members">← 會員列表</a>
<section class="panel profile">
<div><h2><?= esc($m['shop']) ?> <?= stateChip($m['status'] === 'active' ? $s['state'] : 'bad', $m['status'] === 'active' ? $s['label'] : '已停用') ?><?= $m['founder'] ? ' <span class="chip chip-founder">創始店家</span>' : '' ?></h2>
<p class="muted"><?= esc($m['owner']) ?>・<a href="mailto:<?= esc($m['email']) ?>"><?= esc($m['email']) ?></a><?= $m['phone'] ? '・' . esc($m['phone']) : '' ?><?= $m['industry'] ? '・' . esc($m['industry']) : '' ?></p></div>
<dl class="facts">
<div><dt>註冊</dt><dd><?= fmtDate((int)$m['created'], 'Y/m/d H:i') ?></dd></div>
<div><dt>試用到期</dt><dd><?= fmtDate((int)$m['trial_ends']) ?></dd></div>
<div><dt>付費到期</dt><dd><?= fmtDate((int)$m['paid_until']) ?></dd></div>
<div><dt>自動續訂</dt><dd><?= $m['auto_renew'] ? ($m['cycle'] === 'annual' ? '年繳' : '月繳') . ' NT$' . number_format((int)$m['renew_amount']) : '未開啟' ?></dd></div>
<div><dt>藍新委託單號</dt><dd><?= esc($m['period_no'] ?: '—') ?></dd></div>
<div><dt>來源</dt><dd><?= esc($m['source']) ?></dd></div>
<div><dt>最後登入</dt><dd><?= fmtDate((int)$m['last_login'], 'Y/m/d H:i') ?></dd></div>
</dl>
</section>
<?php if ($m['cancel_pending']): ?><div class="alert alert-warn">會員已取消續訂，但藍新委託尚未終止。請到藍新後台「定期定額」找委託單號 <b><?= esc($m['period_no']) ?></b> 按終止，完成後按右側按鈕。<form method="post" class="inline"><?= token() ?><input type="hidden" name="member" value="<?= $id ?>"><button class="b b-ghost" name="action" value="member_cancel_done">已在藍新終止</button></form></div><?php endif; ?>
<div class="cols cols-3">
<form method="post" class="panel act"><?= token() ?><input type="hidden" name="member" value="<?= $id ?>"><h3>延長試用</h3><p class="muted">從今天或原到期日（較晚者）往後延。</p>
<div class="seg"><?php foreach ([3, 7, 14] as $d): ?><button name="days" value="<?= $d ?>" class="b b-ghost">+<?= $d ?> 天</button><?php endforeach; ?></div><input type="hidden" name="action" value="member_trial"></form>
<form method="post" class="panel act"><?= token() ?><input type="hidden" name="member" value="<?= $id ?>"><h3>手動開通專業版</h3><p class="muted">用於藍新回傳遺失或線下收款，會記一筆付款。</p>
<div class="row2"><label class="fld"><span>週期</span><select name="cycle"><option value="monthly">一個月</option><option value="annual">一年</option></select></label><label class="fld"><span>金額</span><input type="number" name="amount" min="0" required value="<?= (int)$config['price_monthly'] ?>"></label></div>
<label class="fld"><span>藍新交易序號或原因</span><input name="reference" required maxlength="80"></label><button class="b b-primary" name="action" value="member_paid">開通</button></form>
<div class="panel act"><h3>帳號</h3>
<?php if ($m['auto_renew']): ?><form method="post"><?= token() ?><input type="hidden" name="member" value="<?= $id ?>"><p class="muted">取消後不再扣款，已付期間照常使用。</p><button class="b b-danger" name="action" value="member_cancel">取消自動續訂</button></form><?php endif; ?>
<form method="post"><?= token() ?><input type="hidden" name="member" value="<?= $id ?>"><button class="b b-ghost" name="action" value="member_status"><?= $m['status'] === 'active' ? '停用帳號' : '恢復帳號' ?></button></form>
<form method="post"><?= token() ?><input type="hidden" name="member" value="<?= $id ?>"><label class="fld"><span>內部備註</span><textarea name="note" maxlength="2000" rows="3"><?= esc($m['note']) ?></textarea></label><button class="b b-ghost" name="action" value="member_note">儲存備註</button></form>
</div>
</div>
<div class="cols">
<section class="panel"><div class="panel-head"><h2>付款</h2></div><?php if (!$pays): ?><p class="empty">尚無付款。</p><?php else: ?><div class="tbl"><table><thead><tr><th>時間</th><th>金額</th><th>狀態</th><th>交易序號</th><th>涵蓋至</th></tr></thead><tbody><?php foreach ($pays as $p): ?><tr><td><?= fmtDate((int)$p['created'], 'Y/m/d H:i') ?></td><td class="num">NT$<?= number_format((int)$p['amount']) ?></td><td><?= $p['status'] === 'success' ? stateChip('paid', '成功') : stateChip('bad', '失敗') ?></td><td><?= esc($p['trade_no']) ?></td><td><?= fmtDate((int)$p['covers_until']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="panel"><div class="panel-head"><h2>系統信</h2></div><?php if (!$mails): ?><p class="empty">尚無寄信紀錄。</p><?php else: ?><ul class="feed"><?php foreach ($mails as $ml): ?><li><span class="chip <?= $ml['sent'] ? 'chip-paid' : 'chip-bad' ?>"><?= $ml['sent'] ? '已寄' : '失敗' ?></span><b><?= esc(MAIL_KINDS[$ml['kind']] ?? $ml['kind']) ?></b><small><?= fmtDate((int)$ml['created'], 'm/d H:i') ?></small></li><?php endforeach; ?></ul><?php endif; ?></section>
</div>
<?php if ($ords): ?><section class="panel"><div class="panel-head"><h2>結帳紀錄</h2></div><div class="tbl"><table><thead><tr><th>建立</th><th>訂單編號</th><th>方式</th><th>金額</th><th>首期</th><th>狀態</th></tr></thead><tbody><?php foreach ($ords as $o): ?><tr><td><?= fmtDate((int)$o['created'], 'm/d H:i') ?></td><td><?= esc($o['order_no']) ?></td><td><?= $o['kind'] === 'period' ? '定期定額' : '一次付清' ?>・<?= $o['cycle'] === 'annual' ? '年' : '月' ?></td><td class="num">NT$<?= number_format((int)$o['amount']) ?><?= $o['founder'] ? '（創始）' : '' ?></td><td><?= esc($o['first_charge'] === 'now' ? '立即' : $o['first_charge']) ?></td><td><?= esc($o['status']) ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
<?php endif; ?>

<?php elseif ($view === 'payments'):
$pays = $db->query("SELECT p.*, m.shop FROM payments p JOIN members m ON m.id=p.member_id ORDER BY p.created DESC LIMIT 300")->fetchAll();
$logs = $db->query('SELECT * FROM gateway_log ORDER BY id DESC LIMIT 60')->fetchAll();
$total = array_sum(array_map(static fn($p) => $p['status'] === 'success' ? (int)$p['amount'] : 0, $pays));
?>
<section class="kpis kpis-3"><?= kpi('本月營收', 'NT$' . number_format($monthRevenue)) ?><?= kpi('成功筆數', (string)count(array_filter($pays, static fn($p) => $p['status'] === 'success'))) ?><?= kpi('失敗筆數', (string)count(array_filter($pays, static fn($p) => $p['status'] !== 'success')), '會自動寄信請會員更新卡片') ?></section>
<section class="panel"><div class="panel-head"><h2>付款紀錄</h2><span class="muted">合計 NT$<?= number_format($total) ?></span></div>
<?php if (!$pays): ?><p class="empty">還沒有付款紀錄。</p><?php else: ?><div class="tbl"><table><thead><tr><th>時間</th><th>店家</th><th>金額</th><th>狀態</th><th>方式</th><th>交易序號</th><th>訊息</th></tr></thead><tbody><?php foreach ($pays as $p): ?><tr><td><?= fmtDate((int)$p['created'], 'Y/m/d H:i') ?></td><td><a href="?view=member&id=<?= (int)$p['member_id'] ?>"><?= esc($p['shop']) ?></a></td><td class="num">NT$<?= number_format((int)$p['amount']) ?></td><td><?= $p['status'] === 'success' ? stateChip('paid', '成功') : stateChip('bad', '失敗') ?></td><td><?= esc(['period' => '定期定額', 'mpg' => '一次付清', 'manual' => '手動'][$p['kind']] ?? $p['kind']) ?><?= $p['period_index'] ? ' 第' . (int)$p['period_index'] . '期' : '' ?></td><td><?= esc($p['trade_no']) ?></td><td><?= esc($p['message']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="panel"><div class="panel-head"><h2>金流通知紀錄</h2><span class="muted">藍新回傳的原始結果摘要（不含卡號）</span></div>
<?php if (!$logs): ?><p class="empty">尚無紀錄。</p><?php else: ?><div class="tbl"><table class="mono"><thead><tr><th>時間</th><th>來源</th><th>類型</th><th>結果</th><th>訂單</th><th>摘要</th></tr></thead><tbody><?php foreach ($logs as $l): ?><tr><td><?= fmtDate((int)$l['created'], 'm/d H:i:s') ?></td><td><?= esc($l['channel']) ?></td><td><?= esc($l['type']) ?></td><td><?= esc($l['status']) ?></td><td><?= esc($l['order_no']) ?></td><td class="wrap"><?= esc($l['summary']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>

<?php elseif ($view === 'leads'):
$db->exec('CREATE TABLE IF NOT EXISTS lead_notes (lead TEXT PRIMARY KEY REFERENCES leads(id), note TEXT NOT NULL)');
$leads = $db->query("SELECT l.*,coalesce(n.note,'') note FROM leads l LEFT JOIN lead_notes n ON n.lead=l.id ORDER BY created DESC")->fetchAll();
?>
<div class="toolbar"><p class="muted">原本「保留創始名額」表單收到的詢問，共 <?= count($leads) ?> 筆。</p><a class="b b-ghost" href="?csv=leads">匯出 CSV</a><a class="b b-ghost" href="inquiry-check.php">內部詢問演練</a></div>
<?php if (!$leads): ?><p class="empty panel">還沒有詢問。</p><?php endif; ?>
<div class="lead-list"><?php foreach ($leads as $row): ?>
<article class="panel lead">
<header><h3><?= esc($row['shop']) ?> <span class="chip"><?= esc($row['industry']) ?></span></h3><span class="muted"><?= esc(substr($row['created'], 0, 16)) ?>・<?= esc($row['source']) ?></span></header>
<p><?= esc($row['contact']) ?> <?= esc($row['phone']) ?> <?= esc($row['line']) ?></p><?php if ($row['need']): ?><p class="muted"><?= esc($row['need']) ?></p><?php endif; ?>
<form method="post" class="row-form"><?= token() ?><input type="hidden" name="lead" value="<?= esc($row['id']) ?>">
<label class="fld"><span>洽談進度</span><select name="stage"><?php foreach (STAGES as $stage): ?><option <?= $row['stage'] === $stage ? 'selected' : '' ?>><?= esc($stage) ?></option><?php endforeach; ?></select></label>
<label class="fld grow"><span>備註</span><input name="note" maxlength="600" value="<?= esc($row['note']) ?>"></label>
<button class="b b-ghost" name="action" value="stage">儲存</button></form>
<?php if (!reviewSite()): ?><details><summary>登記收款</summary><form method="post" class="row-form"><?= token() ?><input type="hidden" name="lead" value="<?= esc($row['id']) ?>"><label class="fld"><span>收款單號</span><input name="reference" maxlength="80" required></label><label class="fld"><span>類型</span><select name="kind"><option value="payment">首次收款</option><option value="renewal">續約收款</option></select></label><label class="fld"><span>金額</span><input type="number" name="amount" min="1" required></label><button class="b b-ghost" name="action" value="receipt">登記</button></form></details><?php endif; ?>
</article><?php endforeach; ?></div>

<?php elseif ($view === 'ads'):
$stats = $db->query("WITH sources AS (SELECT source FROM events UNION SELECT source FROM spend UNION SELECT source FROM members) SELECT sources.source, coalesce(s.amount,0) cost, coalesce(s.clicks,0) clicks, (SELECT count(*) FROM events e WHERE e.source=sources.source AND e.name='page_view') visits, (SELECT count(*) FROM events e WHERE e.source=sources.source AND e.name='form_submit') leads, (SELECT count(*) FROM members m WHERE m.source=sources.source) signups, (SELECT count(DISTINCT p.member_id) FROM payments p JOIN members m ON m.id=p.member_id WHERE m.source=sources.source AND p.status='success') paid, (SELECT coalesce(sum(p.amount),0) FROM payments p JOIN members m ON m.id=p.member_id WHERE m.source=sources.source AND p.status='success') revenue FROM sources LEFT JOIN spend s ON s.source=sources.source")->fetchAll();
$ratio = static fn($a, $b) => $b ? number_format($a / $b, 0) : '—';
?>
<div class="toolbar"><p class="muted">廣告來源、支出與追蹤設定。</p><a class="b b-ghost" href="?view=leads">舊版詢問名單 →</a></div>
<section class="panel"><div class="panel-head"><h2>來源成效</h2><span class="muted">依 utm_source 歸因</span></div>
<?php if (!$stats): ?><p class="empty">還沒有來源資料。廣告網址帶 utm_source 後就會出現。</p><?php else: ?>
<div class="tbl"><table><thead><tr><th>來源</th><th>造訪</th><th>試用註冊</th><th>付費會員</th><th>營收</th><th>廣告支出</th><th>每註冊成本</th><th>每付費成本</th><th>ROAS</th><th>舊表單詢問</th></tr></thead><tbody><?php foreach ($stats as $r): ?><tr><td><b><?= esc($r['source']) ?></b></td><td class="num"><?= (int)$r['visits'] ?></td><td class="num"><?= (int)$r['signups'] ?></td><td class="num"><?= (int)$r['paid'] ?></td><td class="num">NT$<?= number_format((int)$r['revenue']) ?></td><td class="num">NT$<?= number_format((int)$r['cost']) ?></td><td class="num"><?= $ratio($r['cost'], $r['signups']) ?></td><td class="num"><?= $ratio($r['cost'], $r['paid']) ?></td><td class="num"><?= $r['cost'] ? number_format($r['revenue'] / $r['cost'], 2) : '—' ?></td><td class="num"><?= (int)$r['leads'] ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<form method="post" class="panel row-form"><?= token() ?><h2 class="full">登記廣告支出</h2><p class="muted full">輸入每個來源的累計支出與點擊，同來源再次輸入會覆蓋。</p>
<label class="fld"><span>來源（utm_source）</span><input name="source" required maxlength="80" placeholder="facebook"></label><label class="fld"><span>累計支出 NT$</span><input name="amount" type="number" min="0" required></label><label class="fld"><span>累計點擊</span><input name="clicks" type="number" min="0" required></label><button class="b b-primary" name="action" value="spend">儲存</button></form>
<section class="panel legacy"><?php renderExperiments($db); ?></section>
<section class="panel legacy"><?php renderChannels($db); ?></section>

<?php elseif ($view === 'settings'):
$cronUrl = siteBase() . 'cron.php?key=' . cronKey();
$heroCopy = in_array($config['hero_copy'] ?? '', ['booking', 'care'], true) ? $config['hero_copy'] : 'gloves';
?>
<nav class="subnav"><a href="#plans">方案與試用</a><a href="#newebpay">藍新金流</a><a href="#mail">系統信</a><a href="#store">首頁與客服</a><a href="#cron">自動排程</a><a href="#security">密碼</a><a href="#legacy">舊版預購</a></nav>
<form method="post" class="panel set" id="plans"><?= token() ?>
<div class="set-head"><h2>方案與自助試用</h2><p class="muted">價格改了會立即套用在落地頁與新訂閱；已綁卡的會員維持原本金額。</p></div>
<label class="switch"><input type="checkbox" name="signup_enabled" value="yes" <?= ($config['signup_enabled'] ?? '') === 'yes' ? 'checked' : '' ?>><span class="track"></span><span><b>開放自助試用</b><small>開啟後落地頁按鈕改成「免費試用 <?= (int)$config['trial_days'] ?> 天」，客人可自行註冊。需先填好公司名稱與客服信箱。</small></span></label>
<div class="grid4">
<label class="fld"><span>月繳 NT$</span><input type="number" name="price_monthly" min="1" required value="<?= esc($config['price_monthly']) ?>"></label>
<label class="fld"><span>年繳 NT$</span><input type="number" name="price_annual" min="1" required value="<?= esc($config['price_annual']) ?>"></label>
<label class="fld"><span>創始年繳 NT$</span><input type="number" name="founder_annual" min="1" required value="<?= esc($config['founder_annual']) ?>"></label>
<label class="fld"><span>創始名額</span><input type="number" name="founder_slots" min="0" required value="<?= esc($config['founder_slots']) ?>"></label>
<label class="fld"><span>試用天數</span><input type="number" name="trial_days" min="1" max="90" required value="<?= esc($config['trial_days']) ?>"></label>
<label class="fld"><span>免費版人員數</span><input type="number" name="free_staff" min="0" required value="<?= esc($config['free_staff']) ?>"></label>
<label class="fld"><span>免費版每月預約上限</span><input type="number" name="free_booking_cap" min="0" required value="<?= esc($config['free_booking_cap']) ?>"></label>
</div>
<label class="fld"><span>預約系統入口網址（會員帳號頁的「進入預約系統」按鈕）</span><input name="app_url" type="url" maxlength="300" value="<?= esc($config['app_url']) ?>" placeholder="https://"></label>
<label class="fld"><span>退款與取消說明（顯示在服務條款，留空用預設文字）</span><textarea name="refund_policy" rows="3" maxlength="3000"><?= esc($config['refund_policy']) ?></textarea></label>
<label class="fld"><span>註冊個資告知（留空會依公司名稱與客服信箱自動產生）</span><textarea name="signup_privacy" rows="3" maxlength="3000" placeholder="<?= esc(signupPrivacy(['signup_privacy' => ''] + $config)) ?>"><?= esc($config['signup_privacy']) ?></textarea></label>
<button class="b b-primary" name="action" value="billing">儲存方案</button></form>

<form method="post" class="panel set" id="newebpay" autocomplete="off"><?= token() ?>
<div class="set-head"><h2>藍新金流</h2><p class="muted">到藍新「會員中心 → 商店管理 → 商店資料設定 → 詳細資料」複製商店代號、HashKey、HashIV。金鑰存在網站目錄外的私有資料夾，不會進 GitHub。</p></div>
<div class="status-line <?= $payReady ? 'ok' : 'off' ?>"><?= $payReady ? '已設定・' . ($nwp['env'] === 'prod' ? '正式環境（真實扣款）' : '測試環境（不會真的扣款）') . '・商店代號 ' . esc($nwp['merchant']) . ($nwp['source'] === 'env' ? '（由 site-config／環境變數提供）' : '') : '尚未設定：會員看得到方案，但付款按鈕會停用。' ?></div>
<div class="grid4">
<label class="fld"><span>環境</span><select name="env"><option value="test">測試環境 ccore</option><option value="prod" <?= $nwp['env'] === 'prod' ? 'selected' : '' ?>>正式環境 core</option></select></label>
<label class="fld"><span>商店代號 MerchantID</span><input name="merchant" maxlength="15" required value="<?= esc($nwp['merchant']) ?>"></label>
<label class="fld"><span>HashKey（32 字元）</span><input type="password" name="hash_key" maxlength="64" placeholder="<?= $nwp['key'] ? '已設定，留空不變' : '' ?>" autocomplete="new-password"></label>
<label class="fld"><span>HashIV（16 字元）</span><input type="password" name="hash_iv" maxlength="32" placeholder="<?= $nwp['iv'] ? '已設定，留空不變' : '' ?>" autocomplete="new-password"></label>
</div>
<div class="copybox"><p><b>藍新後台需要的網址</b>（程式每筆交易都會自動帶入，後台也可以填一樣的）</p>
<p>NotifyURL（幕後通知）：<code><?= esc(siteBase()) ?>notify.php</code></p>
<p>ReturnURL（付款完成返回）：<code><?= esc(siteBase()) ?>return.php</code></p>
<p class="muted small">定期定額需先在藍新申請開通「信用卡定期定額」；會員自行取消時要自動終止委託，需另外申請「修改委託狀態」API，未開通前系統會提醒你到藍新後台手動終止。</p></div>
<?php if ($nwp['source'] !== 'env'): ?><button class="b b-primary" name="action" value="newebpay">儲存金流設定</button><?php endif; ?></form>

<form method="post" class="panel set" id="mail"><?= token() ?>
<div class="set-head"><h2>系統信</h2><p class="muted">歡迎信、試用提醒、付款成功／失敗、降級通知都會自動寄出。建議用網域信箱（例如 service@你的網域），並請主機商開啟 SPF／DKIM，比較不會進垃圾郵件匣。</p></div>
<div class="grid4"><label class="fld"><span>寄件信箱</span><input type="email" name="mail_from" maxlength="180" value="<?= esc($config['mail_from']) ?>" placeholder="<?= esc(mailFrom(['mail_from' => ''] + $config)) ?>"></label>
<label class="fld"><span>寄件人名稱</span><input name="mail_name" maxlength="60" value="<?= esc($config['mail_name']) ?>"></label></div>
<div class="btns"><button class="b b-primary" name="action" value="mail">儲存</button><button class="b b-ghost" name="action" value="mail_test" formnovalidate>寄測試信到客服信箱</button></div></form>

<form method="post" class="panel set" id="store"><?= token() ?>
<div class="set-head"><h2>首頁與客服</h2></div>
<label class="fld"><span>首頁主標</span><select name="sales_copy"><option value="gloves">做到一半手套拔下來回訊息？該結束了。（預設）</option><option value="booking" <?= $heroCopy === 'booking' ? 'selected' : '' ?>>少回幾輪 LINE，讓顧客自己選時段</option><option value="care" <?= $heroCopy === 'care' ? 'selected' : '' ?>>少回幾輪 LINE，把時間留給顧客</option></select></label>
<div class="grid4"><label class="fld"><span>公司法定名稱</span><input name="company" maxlength="80" value="<?= esc($config['company'] ?? '') ?>"></label>
<label class="fld"><span>客服信箱</span><input type="email" name="support_email" maxlength="180" value="<?= esc($config['support_email'] ?? '') ?>"></label></div>
<label class="switch"><input type="checkbox" name="intake" value="yes" <?= inquiryOpen($config) ? 'checked' : '' ?>><span class="track"></span><span><b>開啟舊版洽詢表單</b><small><?= inquiryReady($config) ? '收件核准設定已就緒。開放自助試用後，落地頁會改用試用註冊，這個表單只在未開放試用時顯示。' : '尚未就緒：需在 site-config.php 設定 BF_INTAKE_APPROVED、個資告知與版本，並填好公司名稱與客服信箱或 LINE。' ?></small></span></label>
<button class="b b-primary" name="action" value="storefront">儲存首頁與客服</button></form>

<form method="post" class="panel set" id="cron"><?= token() ?>
<div class="set-head"><h2>自動排程</h2><p class="muted">試用提醒、到期降級會在有人造訪網站時自動檢查（最多每 10 分鐘一次）。想更準時，可在 cPanel「Cron Jobs」每小時執行：</p></div>
<pre class="code">curl -fsS "<?= esc($cronUrl) ?>" &gt;/dev/null</pre>
<p class="muted small">上次檢查：<?= fmtDate((int)($config['last_sweep'] ?? 0), 'Y/m/d H:i') ?>。這個網址含金鑰，請勿公開。</p>
<button class="b b-ghost" name="action" value="run_lifecycle">立即檢查一次</button></form>

<form method="post" class="panel set" id="security"><?= token() ?>
<div class="set-head"><h2>修改管理密碼</h2></div>
<div class="grid4"><label class="fld"><span>目前密碼</span><input type="password" name="current_password" required maxlength="256" autocomplete="current-password"></label>
<label class="fld"><span>新密碼（至少 10 字元）</span><input type="password" name="new_password" required minlength="10" maxlength="256" autocomplete="new-password"></label>
<label class="fld"><span>確認新密碼</span><input type="password" name="new_password_confirm" required minlength="10" maxlength="256" autocomplete="new-password"></label></div>
<button class="b b-primary" name="action" value="password">更新密碼</button></form>

<form method="post" class="panel set" id="legacy"><?= token() ?>
<div class="set-head"><h2>舊版預購方案</h2><p class="muted">只在「未開放自助試用」時，落地頁顯示的創始年費與名額。</p></div>
<div class="grid4"><?php foreach (['regular' => '正式年費', 'founder' => '創始年費', 'slots' => '優惠名額'] as $k => $label): ?><label class="fld"><span><?= $label ?></span><input type="number" name="<?= $k ?>" min="<?= $k === 'slots' ? 0 : 1 ?>" value="<?= esc($config[$k]) ?>" required></label><?php endforeach; ?>
<label class="fld"><span>LINE 聯絡網址</span><input name="line" type="url" value="<?= esc($config['line']) ?>"></label></div>
<button class="b b-ghost" name="action" value="settings">更新</button></form>
<?php endif; ?>
</main>
<nav class="tabbar" aria-label="後台選單"><?php foreach (VIEWS as $k => $label): if ($k === 'leads' || $k === 'ads') continue; $on = $view === $k || ($view === 'member' && $k === 'members'); ?><a href="admin.php<?= $k === 'dashboard' ? '' : '?view=' . $k ?>" class="<?= $on ? 'on' : '' ?>"><?= adminIcon($k) ?><span><?= esc($label) ?></span></a><?php endforeach; ?><a href="?view=ads" class="<?= in_array($view, ['ads', 'leads'], true) ? 'on' : '' ?>"><?= adminIcon('ads') ?><span>行銷</span></a></nav>
<?php endif; ?>
</body></html>
