<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }
require_once __DIR__ . '/newebpay.php';
require_once __DIR__ . '/mailer.php';

/* ───────── 方案與設定 ───────── */
const PLAN_DEFAULTS = [
    'price_monthly' => '399', 'price_annual' => '3990', 'founder_annual' => '3192', 'founder_slots' => '10',
    'trial_days' => '14', 'free_staff' => '1', 'free_booking_cap' => '30',
    'signup_enabled' => 'no', 'mail_from' => '', 'mail_name' => 'BeautyFlow', 'app_url' => '',
    'refund_policy' => '', 'signup_privacy' => '', 'company' => '', 'support_email' => '', 'line' => '',
];
const DAY = 86400;
const GRACE_DAYS = 3;          // 預期扣款日後的寬限天數（等待藍新通知）
const REMIND_FROM_DAY = 10;    // 試用第 10 天起寄綁卡提醒
const RENEW_REMIND_DAYS = 7;   // 一次付清年繳：到期前 7 天提醒

function plan(array $config): array { return $config + PLAN_DEFAULTS; }
function bizConfig(PDO $db): array { return plan(settings($db)); }

/** 現在時間。本機測試（php -S 於 127.0.0.1 且 BF_TEST_CLOCK=1）可用私有資料夾的 test-clock 檔覆寫。 */
function nowTs(?int $set = null): int {
    static $fixed = null;
    if ($set !== null) { $fixed = $set; return $set; }
    if ($fixed !== null) return $fixed;
    if (getenv('BF_TEST_CLOCK') === '1' && getenv('BF_DATA_DIR') && in_array(PHP_SAPI, ['cli-server', 'cli'], true)) {
        $f = rtrim((string)getenv('BF_DATA_DIR'), '/') . '/test-clock';
        if (is_file($f) && ($v = (int)trim((string)file_get_contents($f))) > 0) return $v;
    }
    return time();
}
function tz(): DateTimeZone { static $z; return $z ??= new DateTimeZone('Asia/Taipei'); }
function fmtDate(int $ts, string $f = 'Y/m/d'): string { return $ts > 0 ? (new DateTimeImmutable('@' . $ts))->setTimezone(tz())->format($f) : '—'; }
/** 加一個週期（月繳：下個月同一天，月底自動對齊；年繳：明年同一天）。 */
function addCycle(int $ts, string $cycle, int $n = 1): int {
    $d = (new DateTimeImmutable('@' . $ts))->setTimezone(tz());
    $months = $cycle === 'annual' ? 12 * $n : $n;
    $y = (int)$d->format('Y'); $m = (int)$d->format('n') + $months; $day = (int)$d->format('j');
    $y += intdiv($m - 1, 12); $m = ($m - 1) % 12 + 1;
    $day = min($day, (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), tz()))->format('t'));
    return $d->setDate($y, $m, $day)->getTimestamp();
}

function billingSchema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS members (
        id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, pass_hash TEXT NOT NULL,
        shop TEXT NOT NULL, owner TEXT NOT NULL, phone TEXT NOT NULL DEFAULT '', industry TEXT NOT NULL DEFAULT '',
        created INTEGER NOT NULL, trial_ends INTEGER NOT NULL, paid_until INTEGER NOT NULL DEFAULT 0,
        cycle TEXT NOT NULL DEFAULT '', auto_renew INTEGER NOT NULL DEFAULT 0, period_order TEXT NOT NULL DEFAULT '', period_no TEXT NOT NULL DEFAULT '',
        renew_amount INTEGER NOT NULL DEFAULT 0, founder INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'active',
        cancel_pending INTEGER NOT NULL DEFAULT 0, source TEXT NOT NULL DEFAULT '', attribution TEXT NOT NULL DEFAULT '{}',
        privacy TEXT NOT NULL DEFAULT '', last_login INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '');
    CREATE TABLE IF NOT EXISTS orders (
        order_no TEXT PRIMARY KEY, member_id INTEGER NOT NULL REFERENCES members(id), kind TEXT NOT NULL, cycle TEXT NOT NULL,
        amount INTEGER NOT NULL, founder INTEGER NOT NULL DEFAULT 0, first_charge TEXT NOT NULL DEFAULT 'now', status TEXT NOT NULL,
        created INTEGER NOT NULL, updated INTEGER NOT NULL, period_no TEXT NOT NULL DEFAULT '', message TEXT NOT NULL DEFAULT '');
    CREATE TABLE IF NOT EXISTS payments (
        id TEXT PRIMARY KEY, member_id INTEGER NOT NULL REFERENCES members(id), order_no TEXT NOT NULL, amount INTEGER NOT NULL,
        status TEXT NOT NULL, kind TEXT NOT NULL, trade_no TEXT NOT NULL DEFAULT '', period_index INTEGER NOT NULL DEFAULT 0,
        message TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, covers_until INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE IF NOT EXISTS mail_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT, member_id INTEGER, dedupe TEXT UNIQUE, kind TEXT NOT NULL, recipient TEXT NOT NULL,
        subject TEXT NOT NULL, sent INTEGER NOT NULL, created INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS gateway_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT, created INTEGER NOT NULL, channel TEXT NOT NULL, type TEXT NOT NULL,
        status TEXT NOT NULL, order_no TEXT NOT NULL DEFAULT '', summary TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS password_resets (token_hash TEXT PRIMARY KEY, member_id INTEGER NOT NULL, expires INTEGER NOT NULL);
    CREATE INDEX IF NOT EXISTS payments_member ON payments(member_id, created);
    CREATE INDEX IF NOT EXISTS orders_member ON orders(member_id, created);");
    $done = true;
}
function bdb(): PDO { $db = db(); billingSchema($db); return $db; }

/* ───────── 網址 ───────── */
/** 由目前請求推得的網址（只在管理者登入後台時用來記住正式網址）。 */
function requestBase(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = preg_match('/^[A-Za-z0-9.:-]+$/D', $_SERVER['HTTP_HOST'] ?? '') ? $_SERVER['HTTP_HOST'] : 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/';
}
/**
 * 對外網址（信件連結、藍新 ReturnURL／NotifyURL）。優先順序：BF_SITE_URL → 管理者登入後台時記下的網址 → 目前請求。
 * 不直接信任每個請求的 Host 標頭，避免「重設密碼信」被偽造網域攔截。
 */
function siteBase(): string {
    $fixed = bfEnv('BF_SITE_URL');
    if ($fixed !== '') return rtrim($fixed, '/') . '/';
    try {
        $saved = (string)(settings(db())['site_base'] ?? '');
        if (preg_match('~^https?://[A-Za-z0-9.:-]+/~', $saved)) return $saved;
    } catch (Throwable) {
    }
    return requestBase();
}

/* ───────── 註冊開放條件 ───────── */
function signupReady(array $config): bool { return trim((string)($config['company'] ?? '')) !== '' && filter_var($config['support_email'] ?? '', FILTER_VALIDATE_EMAIL); }
function signupOpen(array $config): bool { return (plan($config)['signup_enabled'] === 'yes') && signupReady($config); }
function signupPrivacy(array $config): string {
    $c = plan($config);
    if (trim($c['signup_privacy']) !== '') return $c['signup_privacy'];
    return ($c['company'] ?? '本公司') . '（BeautyFlow 營運者）依個人資料保護法，蒐集你填寫的店名、姓名、Email 與電話，用於建立帳號、提供 BeautyFlow 服務、付款與帳務通知及客服聯繫。資料保存至服務終止後依法令需要的期間。你可以來信 ' . ($c['support_email'] ?? '') . ' 查詢、更正或要求刪除。信用卡資料由藍新金流處理，本站不保存卡號。';
}
function privacyVersion(array $config): string { return 'signup-' . substr(hash('sha256', signupPrivacy($config)), 0, 10); }

/* ───────── 會員狀態 ───────── */
function memberById(PDO $db, int $id): ?array {
    $q = $db->prepare('SELECT * FROM members WHERE id=?'); $q->execute([$id]);
    return $q->fetch() ?: null;
}
/**
 * 依時間算出會員目前狀態：
 *  paid   付費期間內；trial 試用中；grace 已到期但已綁定自動扣款、等待扣款通知（仍可使用）；free 免費版
 */
function memberState(array $m, ?int $now = null): array {
    $now ??= nowTs();
    $trialEnds = (int)$m['trial_ends']; $paidUntil = (int)$m['paid_until'];
    $expiry = max($trialEnds, $paidUntil);
    if ($paidUntil > $now) $state = 'paid';
    elseif ($trialEnds > $now) $state = 'trial';
    elseif ((int)$m['auto_renew'] === 1 && $now < $expiry + GRACE_DAYS * DAY) $state = 'grace';
    else $state = 'free';
    $trialDays = max(1, (int)round(($trialEnds - (int)$m['created']) / DAY));
    return [
        'state' => $state,
        'expiry' => $expiry,
        'days_left' => $state === 'trial' ? (int)ceil(($trialEnds - $now) / DAY) : ($state === 'paid' ? (int)ceil(($paidUntil - $now) / DAY) : 0),
        'trial_day' => min($trialDays, max(1, (int)floor(($now - (int)$m['created']) / DAY) + 1)),
        'trial_total' => $trialDays,
        'auto' => (int)$m['auto_renew'] === 1,
        'label' => ['paid' => '專業版', 'trial' => '免費試用中', 'grace' => '扣款處理中', 'free' => '免費版'][$state],
        'full_access' => $state !== 'free',
    ];
}
function entitlements(array $m, array $config, ?int $now = null): array {
    $s = memberState($m, $now); $c = plan($config);
    return $s['full_access'] ? ['staff' => null, 'bookings' => null] : ['staff' => (int)$c['free_staff'], 'bookings' => (int)$c['free_booking_cap']];
}

/* ───────── 創始名額（真實計數） ───────── */
function foundersUsed(PDO $db, ?int $now = null): int {
    $now ??= nowTs();
    $paid = (int)$db->query('SELECT count(*) FROM members WHERE founder=1')->fetchColumn();
    $q = $db->prepare("SELECT count(*) FROM orders o JOIN members m ON m.id=o.member_id WHERE o.founder=1 AND o.status='pending' AND o.created>? AND m.founder=0");
    $q->execute([$now - 1800]);
    return $paid + (int)$q->fetchColumn();
}
function foundersLeft(PDO $db, array $config): int { return max(0, (int)plan($config)['founder_slots'] - foundersUsed($db)); }
function annualPrice(PDO $db, array $config, array $member): array {
    $c = plan($config);
    if ((int)$member['founder'] === 1 || foundersLeft($db, $config) > 0) return [(int)$c['founder_annual'], true];
    return [(int)$c['price_annual'], false];
}

/* ───────── 會員登入 ───────── */
function memberSessionKey(array $m): string { return hash('sha256', $m['id'] . '|' . $m['pass_hash']); }
function loginMember(array $m): void {
    session_regenerate_id(true);
    $_SESSION['member'] = ['id' => (int)$m['id'], 'k' => memberSessionKey($m)];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
function currentMember(PDO $db): ?array {
    $s = $_SESSION['member'] ?? null;
    if (!is_array($s) || !isset($s['id'], $s['k'])) return null;
    $m = memberById($db, (int)$s['id']);
    if (!$m || $m['status'] !== 'active' || !hash_equals(memberSessionKey($m), (string)$s['k'])) { unset($_SESSION['member']); return null; }
    return $m;
}
function emailField(string $key): string {
    $v = strtolower(field($key, 180));
    if (!filter_var($v, FILTER_VALIDATE_EMAIL)) throw new DomainException('請輸入有效的 Email。');
    return $v;
}

/* ───────── 金流訂單 ───────── */
function newOrderNo(): string { return 'BF' . fmtDate(nowTs(), 'ymdHis') . strtoupper(bin2hex(random_bytes(3))); }
function logGateway(PDO $db, string $channel, string $type, string $status, string $order, string $summary): void {
    $db->prepare('INSERT INTO gateway_log (created,channel,type,status,order_no,summary) VALUES (?,?,?,?,?,?)')->execute([nowTs(), $channel, $type, $status, $order, mb_substr($summary, 0, 500)]);
    $db->exec('DELETE FROM gateway_log WHERE id NOT IN (SELECT id FROM gateway_log ORDER BY id DESC LIMIT 500)');
}
/** 建立結帳。$plan: monthly | annual（定期定額）| annual_once（MPG 一次付清）。回傳要自動送出的表單。 */
function createCheckout(PDO $db, array $member, string $planKey, array $config): array {
    $c = nwpConfig();
    if (!nwpReady($c)) throw new DomainException('線上付款尚未開放，請稍後再試。');
    if (!in_array($planKey, ['monthly', 'annual', 'annual_once'], true)) throw new DomainException('請選擇方案。');
    if ($planKey !== 'annual_once' && (int)$member['auto_renew'] === 1 && !paymentIssue($db, $member)) throw new DomainException('你已經設定自動續訂，不需要重複訂閱。');
    $p = plan($config);
    $now = nowTs();
    $cycle = $planKey === 'monthly' ? 'monthly' : 'annual';
    [$amount, $founder] = $cycle === 'annual' ? annualPrice($db, $config, $member) : [(int)$p['price_monthly'], false];
    $state = memberState($member, $now);
    // 試用中／付費期間內：首期在到期日扣款（先十元驗證）；其餘立即扣款。
    $base = max((int)$member['trial_ends'], (int)$member['paid_until']);
    $first = $base > $now + DAY ? fmtDate($base, 'Y-m-d') : 'now';
    $order = newOrderNo();
    $kind = $planKey === 'annual_once' ? 'mpg' : 'period';
    $db->prepare('INSERT INTO orders (order_no,member_id,kind,cycle,amount,founder,first_charge,status,created,updated) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$order, $member['id'], $kind, $cycle, $amount, $founder ? 1 : 0, $kind === 'mpg' ? 'now' : $first, 'pending', $now, $now]);
    $base = siteBase();
    $o = ['order_no' => $order, 'amount' => $amount, 'cycle' => $cycle, 'first' => $first, 'email' => $member['email'],
        'desc' => 'BeautyFlow 專業版 ' . ($cycle === 'annual' ? '年繳' : '月繳') . ($founder ? ' 創始店家' : ''),
        'memo' => $member['shop'], 'return_url' => $base . 'return.php', 'notify_url' => $base . 'notify.php', 'back_url' => $base . 'account.php'];
    logGateway($db, 'checkout', $kind, 'created', $order, "member {$member['id']} {$planKey} NT\${$amount}" . ($kind === 'period' ? " first={$first}" : ''));
    return $kind === 'mpg' ? nwpMpgForm(nwpMpgFields($o, $c, $now), $c) : nwpPeriodForm(nwpPeriodFields($o, $c, $now), $c);
}
/** 目前的自動扣款最近一次是否失敗（需要換卡）。 */
function paymentIssue(PDO $db, array $m): bool {
    if ((int)$m['auto_renew'] !== 1 || $m['period_order'] === '') return false;
    $q = $db->prepare('SELECT status FROM payments WHERE order_no=? ORDER BY created DESC, rowid DESC LIMIT 1');
    $q->execute([$m['period_order']]);
    return $q->fetchColumn() === 'failed';
}
function findOrder(PDO $db, string $orderNo): ?array {
    $q = $db->prepare('SELECT * FROM orders WHERE order_no=?'); $q->execute([$orderNo]);
    return $q->fetch() ?: null;
}

/**
 * 處理藍新回呼（ReturnURL 與 NotifyURL 共用，可重複呼叫：以交易序號去重）。
 * 回傳 ['ok'=>bool,'order'=>?string,'status'=>'paid'|'bound'|'failed'|'pending'|'ignored','message'=>string]
 */
function processGatewayCallback(PDO $db, array $post, string $channel): array {
    $cb = nwpReadCallback($post);
    if (!$cb) {
        logGateway($db, $channel, '?', 'rejected', '', '無法驗證的回呼（解密或簽章失敗）');
        return ['ok' => false, 'order' => null, 'status' => 'ignored', 'message' => '驗證失敗'];
    }
    $data = $cb['data']; $r = is_array($data['Result'] ?? null) ? $data['Result'] : [];
    $success = ($data['Status'] ?? '') === 'SUCCESS';
    $orderNo = (string)($r['MerchantOrderNo'] ?? $r['MerOrderNo'] ?? '');
    $order = $orderNo !== '' ? findOrder($db, $orderNo) : null;
    $summary = json_encode(array_intersect_key($r + ['Status' => $data['Status'] ?? '', 'Message' => $data['Message'] ?? ''],
        array_flip(['Status', 'Message', 'MerchantOrderNo', 'OrderNo', 'TradeNo', 'PeriodNo', 'AuthTimes', 'AlreadyTimes', 'TotalTimes', 'PeriodAmt', 'AuthAmt', 'Amt', 'RespondCode', 'PaymentType', 'NextAuthDate', 'CardNo'])), JSON_UNESCAPED_UNICODE);
    if (!$order) {
        logGateway($db, $channel, $cb['type'], 'unknown_order', $orderNo, (string)$summary);
        return ['ok' => false, 'order' => $orderNo, 'status' => 'ignored', 'message' => '找不到訂單'];
    }
    $member = memberById($db, (int)$order['member_id']);
    if (!$member) return ['ok' => false, 'order' => $orderNo, 'status' => 'ignored', 'message' => '找不到會員'];
    $now = nowTs();
    $db->beginTransaction();
    try {
        $result = $cb['type'] === 'mpg' ? applyMpg($db, $order, $member, $data, $r, $success, $now) : applyPeriod($db, $order, $member, $data, $r, $success, $now);
        logGateway($db, $channel, $cb['type'], $result['status'], $orderNo, (string)$summary);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if (!empty($result['mail'])) {
        $fresh = memberById($db, (int)$member['id']);
        foreach ($result['mail'] as [$kind, $vars, $dedupe]) sendMemberMail($db, $fresh, $kind, $vars, $dedupe);
    }
    // 換卡：新委託成立後終止舊委託（避免重複扣款）；API 未開通時提醒管理者手動終止。
    if (!empty($result['replaced'])) {
        [$oldOrder, $oldPeriod] = $result['replaced'];
        [$ok, $msg] = $oldPeriod !== '' ? nwpTerminate($oldOrder, $oldPeriod, $now) : [false, '無委託單號'];
        $db->prepare('UPDATE orders SET status=?, updated=? WHERE order_no=?')->execute([$ok ? 'terminated' : 'replaced', $now, $oldOrder]);
        logGateway($db, 'replace', 'period', $ok ? 'terminated' : 'manual_needed', $oldOrder, $msg);
        if (!$ok) notifyAdmin($db, '請到藍新後台終止舊的定期定額委託', "會員 {$member['shop']}（{$member['email']}）已換卡建立新委託，舊委託需要終止以免重複扣款：\n舊委託單號 PeriodNo：{$oldPeriod}\n舊商店訂單編號：{$oldOrder}");
    }
    unset($result['mail'], $result['replaced']);
    return $result + ['ok' => true, 'order' => $orderNo];
}
function recordPayment(PDO $db, string $id, array $order, int $amount, string $status, string $tradeNo, int $index, string $msg, int $covers, int $now): bool {
    $q = $db->prepare('INSERT INTO payments (id,member_id,order_no,amount,status,kind,trade_no,period_index,message,created,covers_until) VALUES (?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(id) DO NOTHING');
    $q->execute([$id, $order['member_id'], $order['order_no'], $amount, $status, $order['kind'], $tradeNo, $index, mb_substr($msg, 0, 200), $now, $covers]);
    return $q->rowCount() === 1;
}
function extendPaid(PDO $db, array $member, string $cycle, int $now): int {
    $base = max((int)$member['paid_until'], (int)$member['trial_ends'], $now);
    // 寬限期內才收到扣款：從原到期日接續計算，不讓會員多付。
    $until = addCycle($base, $cycle);
    // cycle 代表「續訂週期」：已有自動續訂時不被一次付清／手動開通覆蓋
    $db->prepare("UPDATE members SET paid_until=?, cycle=CASE WHEN auto_renew=1 AND cycle<>'' THEN cycle ELSE ? END WHERE id=?")->execute([$until, $cycle, $member['id']]);
    return $until;
}
function applyPeriod(PDO $db, array $order, array $member, array $data, array $r, bool $success, int $now): array {
    $mail = [];
    $isSetup = isset($r['PeriodType']) || isset($r['DateArray']) || isset($r['AuthTimes']);
    $amount = (int)($r['AuthAmt'] ?? $r['PeriodAmt'] ?? 0);
    if ($amount !== 0 && $amount !== (int)$order['amount']) return ['status' => 'amount_mismatch', 'message' => '金額不符'];
    $periodNo = (string)($r['PeriodNo'] ?? $order['period_no']);
    if ($isSetup) {
        if (!$success) {
            $db->prepare("UPDATE orders SET status='failed', message=?, updated=? WHERE order_no=? AND status='pending'")->execute([(string)($data['Message'] ?? ''), $now, $order['order_no']]);
            return ['status' => 'failed', 'message' => (string)($data['Message'] ?? '授權失敗')];
        }
        $db->prepare("UPDATE orders SET status='active', period_no=?, message=?, updated=? WHERE order_no=?")->execute([$periodNo, (string)($data['Message'] ?? ''), $now, $order['order_no']]);
        $replaced = ((int)$member['auto_renew'] === 1 && $member['period_order'] !== '' && $member['period_order'] !== $order['order_no']) ? [$member['period_order'], $member['period_no']] : null;
        $db->prepare('UPDATE members SET auto_renew=1, period_order=?, period_no=?, renew_amount=?, cycle=?, cancel_pending=0 WHERE id=?')
            ->execute([$order['order_no'], $periodNo, $order['amount'], $order['cycle'], $member['id']]);
        if ((int)$order['founder'] === 1) $db->prepare('UPDATE members SET founder=1 WHERE id=?')->execute([$member['id']]);
        $member = memberById($db, (int)$member['id']);
        // PeriodStartType=2 時建立結果同時包含首期授權（TradeNo + RespondCode 00）
        $charged = !empty($r['TradeNo']) && ($r['RespondCode'] ?? '') === '00' && $order['first_charge'] === 'now';
        if ($charged) {
            if (recordPayment($db, 'nwp:' . $r['TradeNo'], $order, (int)$order['amount'], 'success', (string)$r['TradeNo'], 1, (string)($data['Message'] ?? ''), 0, $now)) {
                $until = extendPaid($db, $member, $order['cycle'], $now);
                $db->prepare('UPDATE payments SET covers_until=? WHERE id=?')->execute([$until, 'nwp:' . $r['TradeNo']]);
                $mail[] = ['payment_success', ['amount' => (int)$order['amount'], 'until' => $until, 'cycle' => $order['cycle'], 'auto' => true], 'pay:' . $r['TradeNo']];
            }
            return ['status' => 'paid', 'message' => '付款成功', 'mail' => $mail, 'replaced' => $replaced];
        }
        $mail[] = ['card_bound', ['amount' => (int)$order['amount'], 'first' => $order['first_charge'], 'cycle' => $order['cycle']], 'bound:' . $order['order_no']];
        return ['status' => 'bound', 'message' => '已綁定自動扣款', 'mail' => $mail, 'replaced' => $replaced];
    }
    // 每期授權結果 [NPA-N050]
    $index = (int)($r['AlreadyTimes'] ?? 0);
    $tradeNo = (string)($r['TradeNo'] ?? '');
    if ($success && ($r['RespondCode'] ?? '00') === '00' && $tradeNo !== '') {
        if ($order['status'] === 'pending') $db->prepare("UPDATE orders SET status='active', period_no=?, updated=? WHERE order_no=?")->execute([$periodNo, $now, $order['order_no']]);
        if (!recordPayment($db, 'nwp:' . $tradeNo, $order, (int)$order['amount'], 'success', $tradeNo, $index, (string)($data['Message'] ?? ''), 0, $now)) return ['status' => 'duplicate', 'message' => '已處理'];
        $until = extendPaid($db, $member, $order['cycle'], $now);
        $db->prepare('UPDATE payments SET covers_until=? WHERE id=?')->execute([$until, 'nwp:' . $tradeNo]);
        $mail[] = ['payment_success', ['amount' => (int)$order['amount'], 'until' => $until, 'cycle' => $order['cycle'], 'auto' => (int)$member['auto_renew'] === 1], 'pay:' . $tradeNo];
        return ['status' => 'paid', 'message' => '扣款成功', 'mail' => $mail];
    }
    $key = 'fail:' . ($r['OrderNo'] ?? ($order['order_no'] . '_' . $index));
    if (!recordPayment($db, $key, $order, (int)$order['amount'], 'failed', $tradeNo, $index, (string)($data['Message'] ?? $data['Status'] ?? ''), 0, $now)) return ['status' => 'duplicate', 'message' => '已處理'];
    $mail[] = ['payment_failed', ['amount' => (int)$order['amount'], 'reason' => (string)($data['Message'] ?? '')], $key];
    return ['status' => 'failed', 'message' => '扣款失敗', 'mail' => $mail];
}
function applyMpg(PDO $db, array $order, array $member, array $data, array $r, bool $success, int $now): array {
    $amount = (int)($r['Amt'] ?? 0);
    if ($amount !== (int)$order['amount']) return ['status' => 'amount_mismatch', 'message' => '金額不符'];
    $tradeNo = (string)($r['TradeNo'] ?? '');
    if (!$success) {
        // ATM／超商取號（尚未付款）也會先回傳；只有明確失敗才標記。
        $db->prepare("UPDATE orders SET message=?, updated=? WHERE order_no=?")->execute([(string)($data['Message'] ?? ''), $now, $order['order_no']]);
        return ['status' => 'failed', 'message' => (string)($data['Message'] ?? '付款未完成')];
    }
    if (in_array($r['PaymentType'] ?? '', ['VACC', 'CVS', 'BARCODE'], true) && empty($r['PayTime'])) {
        return ['status' => 'pending', 'message' => '已取號，等待繳費'];
    }
    if ($tradeNo === '' || !recordPayment($db, 'nwp:' . $tradeNo, $order, $amount, 'success', $tradeNo, 1, (string)($data['Message'] ?? ''), 0, $now)) {
        return ['status' => 'duplicate', 'message' => '已處理'];
    }
    $db->prepare("UPDATE orders SET status='paid', updated=? WHERE order_no=?")->execute([$now, $order['order_no']]);
    if ((int)$order['founder'] === 1) $db->prepare('UPDATE members SET founder=1 WHERE id=?')->execute([$member['id']]);
    $until = extendPaid($db, $member, 'annual', $now);
    $db->prepare('UPDATE payments SET covers_until=? WHERE id=?')->execute([$until, 'nwp:' . $tradeNo]);
    return ['status' => 'paid', 'message' => '付款成功', 'mail' => [['payment_success', ['amount' => $amount, 'until' => $until, 'cycle' => 'annual', 'auto' => false], 'pay:' . $tradeNo]]];
}

/** 取消自動續訂：先呼叫藍新終止委託；若商店尚未開通該 API，標記待人工終止並通知管理者。 */
function cancelAutoRenew(PDO $db, array $member, string $by): array {
    if ((int)$member['auto_renew'] !== 1) return [true, '目前沒有自動續訂。'];
    [$ok, $msg] = $member['period_no'] !== '' ? nwpTerminate($member['period_order'], $member['period_no'], nowTs()) : [false, '尚無委託單號'];
    $db->prepare('UPDATE members SET auto_renew=0, cancel_pending=? WHERE id=?')->execute([$ok ? 0 : 1, $member['id']]);
    $db->prepare("UPDATE orders SET status=?, updated=? WHERE order_no=?")->execute([$ok ? 'terminated' : 'cancel_pending', nowTs(), $member['period_order']]);
    logGateway($db, 'cancel', 'period', $ok ? 'terminated' : 'cancel_pending', $member['period_order'], "by {$by}: {$msg}");
    $fresh = memberById($db, (int)$member['id']);
    sendMemberMail($db, $fresh, 'canceled', ['until' => max((int)$member['paid_until'], (int)$member['trial_ends'])], 'cancel:' . $member['period_order']);
    if (!$ok) notifyAdmin($db, '請到藍新後台終止定期定額委託', "會員 {$member['shop']}（{$member['email']}）已取消自動續訂，但系統無法自動終止委託（{$msg}）。\n請登入藍新後台終止委託：\n委託單號 PeriodNo：{$member['period_no']}\n商店訂單編號：{$member['period_order']}\n完成後到 BeautyFlow 後台會員頁按「已在藍新終止」。");
    return [$ok, $ok ? '已取消自動續訂。' : '已取消自動續訂，我們會在 1 個工作天內完成終止作業。'];
}

/* ───────── 生命週期（延遲執行：每次有人造訪最多 10 分鐘跑一次；或 cron.php） ───────── */
function lifecycleTick(?PDO $db, bool $force = false): int {
    if (!$db) return 0;
    try {
        billingSchema($db);
        $now = nowTs();
        $last = (int)(settings($db)['last_sweep'] ?? 0);
        if (!$force && $last > $now - 600 && $last <= $now) return 0;
        put($db, 'last_sweep', (string)$now);
        return lifecycleSweep($db, $now);
    } catch (Throwable $e) {
        error_log('BeautyFlow lifecycle: ' . $e->getMessage());
        return 0;
    }
}
function lifecycleSweep(PDO $db, int $now): int {
    $sent = 0;
    $rows = $db->query("SELECT * FROM members WHERE status='active'")->fetchAll();
    foreach ($rows as $m) {
        $s = memberState($m, $now);
        $trialEnds = (int)$m['trial_ends'];
        // 1) 試用第 10 天起、尚未綁卡：提醒綁卡（每位會員一次）
        if ($s['state'] === 'trial' && !$s['auto'] && (int)$m['paid_until'] <= $now && $now >= (int)$m['created'] + REMIND_FROM_DAY * DAY) {
            $sent += sendMemberMail($db, $m, 'trial_reminder', ['days' => $s['days_left'], 'ends' => $trialEnds], 'trial_reminder:' . $trialEnds) ? 1 : 0;
        }
        // 2) 一次付清年繳：到期前 7 天提醒續約
        if ($s['state'] === 'paid' && !$s['auto'] && (int)$m['paid_until'] - $now <= RENEW_REMIND_DAYS * DAY) {
            $sent += sendMemberMail($db, $m, 'renew_reminder', ['until' => (int)$m['paid_until']], 'renew:' . $m['paid_until']) ? 1 : 0;
        }
        // 3) 已到期且未付款：降為免費版（資料保留），通知一次
        if ($s['state'] === 'free' && $s['expiry'] > 0 && $s['expiry'] <= $now) {
            $wasPaid = (int)$m['paid_until'] > 0;
            if ((int)$m['auto_renew'] === 1) {
                // 寬限期已過仍未收到扣款：視為扣款失敗，停止期待自動扣款
                $db->prepare('UPDATE members SET auto_renew=0 WHERE id=?')->execute([$m['id']]);
                logGateway($db, 'lifecycle', 'period', 'overdue', $m['period_order'], "member {$m['id']} 寬限期後仍未收到扣款");
                $m['auto_renew'] = 0;
            }
            $sent += sendMemberMail($db, $m, 'downgraded', ['was_paid' => $wasPaid], 'down:' . $s['expiry']) ? 1 : 0;
        }
    }
    return $sent;
}

/** cron 金鑰：BF_CRON_KEY 或私有資料夾自動產生。 */
function cronKey(): string {
    $k = bfEnv('BF_CRON_KEY');
    if (strlen($k) >= 24) return $k;
    try { db(); } catch (Throwable) { return ''; }
    $dir = $GLOBALS['bf_private_dir'] ?? '';
    if ($dir === '') return '';
    $f = $dir . '/cron.key';
    if (!is_file($f)) @file_put_contents($f, bin2hex(random_bytes(20)), LOCK_EX);
    $k = is_file($f) ? trim((string)file_get_contents($f)) : '';
    return strlen($k) >= 24 ? $k : '';
}
