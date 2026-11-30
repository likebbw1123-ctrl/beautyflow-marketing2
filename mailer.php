<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

/**
 * 系統信：PHP mail()，純文字 UTF-8。寄件地址：後台「設定」的寄件信箱 → BF_MAIL_FROM → no-reply@網域。
 * 本機測試可設 BF_MAIL_SINK=資料夾，信件會寫成 .eml 檔而不寄出。
 * 同一封信以 dedupe 鍵去重（mail_log.dedupe UNIQUE），lifecycle 重跑也不會重寄。
 */
function mailFrom(array $config): string {
    $from = trim((string)(plan($config)['mail_from'] ?? '')) ?: bfEnv('BF_MAIL_FROM');
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $host = preg_replace('/:\d+$/', '', (string)parse_url(siteBase(), PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host ?: 'localhost');
        $from = 'no-reply@' . $host;
    }
    return $from;
}
function deliverMail(array $config, string $to, string $subject, string $body): bool {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to . $subject)) return false;
    $c = plan($config);
    $from = mailFrom($config);
    $name = preg_replace('/[\r\n"]/', '', (string)$c['mail_name']) ?: 'BeautyFlow';
    $headers = [
        'From: ' . mb_encode_mimeheader($name, 'UTF-8', 'B') . ' <' . $from . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'X-Mailer: BeautyFlow',
    ];
    $reply = $c['support_email'] ?? '';
    if ($reply && filter_var($reply, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $reply;
    $encSubject = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n");
    $encBody = chunk_split(base64_encode($body));
    $sink = getenv('BF_MAIL_SINK');
    if ($sink && in_array(PHP_SAPI, ['cli-server', 'cli'], true)) {
        @mkdir($sink, 0700, true);
        $file = rtrim($sink, '/') . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml';
        return file_put_contents($file, "To: {$to}\r\nSubject: {$encSubject}\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $encBody . "\r\n# PLAIN:\r\n# " . $subject . "\r\n" . $body) !== false;
    }
    return @mail($to, $encSubject, $encBody, implode("\r\n", $headers), '-f' . $from);
}

function money(int $n): string { return 'NT$' . number_format($n); }

/** 信件內容。$m 為會員資料列。 */
function mailTemplate(string $kind, array $m, array $v, array $config): array {
    $c = plan($config);
    $base = siteBase();
    $hi = ($m['owner'] ?: $m['shop']) . ' 你好：';
    $sign = "\n\n— BeautyFlow\n" . ($c['company'] ?? '') . ($c['support_email'] ? "｜客服信箱 " . $c['support_email'] : '') . "\n（這是系統自動寄出的信，直接回覆會寄到客服信箱）";
    $acct = $base . 'account.php';
    $cycle = static fn($x) => $x === 'annual' ? '年繳' : '月繳';
    switch ($kind) {
        case 'welcome':
            return ['歡迎加入 BeautyFlow，' . $c['trial_days'] . ' 天免費試用已開始',
                "{$hi}\n\n「{$m['shop']}」的 BeautyFlow 帳號已建立，{$c['trial_days']} 天免費試用從今天開始，到 " . fmtDate((int)$m['trial_ends']) . " 為止，期間所有功能都能使用，不用綁卡。\n\n"
                . "登入帳號：{$m['email']}\n帳號頁：{$acct}\n"
                . ($c['app_url'] ? "開始設定預約頁：{$c['app_url']}\n" : '')
                . "\n試用結束前我們會再寄信提醒你。想繼續用專業版，在帳號頁選月繳 " . money((int)$c['price_monthly']) . " 或年繳 " . money((int)$c['price_annual']) . " 即可；沒有升級的話會自動改成免費版，資料都會保留。" . $sign];
        case 'trial_reminder':
            return ["你的免費試用剩 {$v['days']} 天",
                "{$hi}\n\n「{$m['shop']}」的 BeautyFlow 免費試用將在 " . fmtDate((int)$v['ends']) . " 結束（剩 {$v['days']} 天）。\n\n"
                . "想讓客人繼續線上預約、不受人數與預約數限制，現在綁定信用卡即可，試用期間不會扣款，試用到期日才開始計費：\n"
                . "・月繳 " . money((int)$c['price_monthly']) . "／月\n・年繳 " . money((int)$c['price_annual']) . "／年\n\n"
                . "綁定：{$acct}#upgrade\n\n沒有綁卡也沒關係，試用到期後會自動改成免費版（{$c['free_staff']} 位人員、每月 {$c['free_booking_cap']} 筆預約），資料全部保留，隨時可以升級。" . $sign];
        case 'card_bound':
            $first = $v['first'] === 'now' ? '今天' : fmtDate(strtotime($v['first'] . ' 00:00:00 Asia/Taipei') ?: 0);
            return ['自動續訂設定完成',
                "{$hi}\n\n已完成信用卡綁定，方案：BeautyFlow 專業版 {$cycle($v['cycle'])} " . money((int)$v['amount']) . "。\n首期扣款日：{$first}（試用期間不扣款），之後每" . ($v['cycle'] === 'annual' ? '年' : '月') . "自動扣款。\n\n"
                . "如果不想續用，到期前在帳號頁按「取消自動續訂」即可：{$acct}" . $sign];
        case 'payment_success':
            return ['付款成功：BeautyFlow 專業版 ' . money((int)$v['amount']),
                "{$hi}\n\n我們已收到 " . money((int)$v['amount']) . "（專業版 {$cycle($v['cycle'])}），使用期限到 " . fmtDate((int)$v['until']) . "。\n"
                . ($v['auto'] ? "之後會自動續扣，隨時可以在帳號頁取消。\n" : "這是一次付清方案，到期前我們會寄信提醒你續約。\n")
                . "\n帳號頁：{$acct}" . $sign];
        case 'payment_failed':
            return ['扣款沒有成功，請更新付款方式',
                "{$hi}\n\n本期 BeautyFlow 專業版 " . money((int)$v['amount']) . " 扣款沒有成功" . ($v['reason'] ? "（{$v['reason']}）" : '') . "。\n"
                . "常見原因是信用卡到期、額度不足或發卡銀行拒絕。請到帳號頁重新綁定信用卡：{$acct}#upgrade\n\n"
                . GRACE_DAYS . " 天內完成更新，服務不會中斷；超過後帳號會改為免費版，資料仍會保留。" . $sign];
        case 'renew_reminder':
            return ['專業版將於 ' . fmtDate((int)$v['until']) . ' 到期',
                "{$hi}\n\n「{$m['shop']}」的 BeautyFlow 專業版將在 " . fmtDate((int)$v['until']) . " 到期。\n續約：{$acct}#upgrade\n\n沒有續約的話，到期後會改為免費版，資料都會保留。" . $sign];
        case 'canceled':
            return ['已取消自動續訂',
                "{$hi}\n\n已為你取消 BeautyFlow 自動續訂，之後不會再扣款。目前方案可以用到 " . fmtDate((int)$v['until']) . "，之後改為免費版，資料都會保留。\n想恢復隨時到帳號頁重新訂閱：{$acct}" . $sign];
        case 'downgraded':
            return ['你的帳號已改為免費版',
                "{$hi}\n\n「{$m['shop']}」的 BeautyFlow " . ($v['was_paid'] ? '專業版' : '免費試用') . "已到期，帳號已改為免費版：{$c['free_staff']} 位人員、每月 {$c['free_booking_cap']} 筆預約。所有資料都還在。\n\n"
                . "升級回專業版：{$acct}#upgrade（月繳 " . money((int)$c['price_monthly']) . "，年繳 " . money((int)$c['price_annual']) . "）" . $sign];
        case 'password_reset':
            return ['重設 BeautyFlow 密碼',
                "{$hi}\n\n請在 1 小時內點下面的連結重設密碼：\n{$v['link']}\n\n如果不是你本人申請，忽略這封信即可，密碼不會改變。" . $sign];
    }
    throw new InvalidArgumentException('unknown mail ' . $kind);
}
const MAIL_KINDS = ['welcome' => '歡迎信', 'trial_reminder' => '試用提醒', 'card_bound' => '綁卡完成', 'payment_success' => '付款成功', 'payment_failed' => '扣款失敗', 'renew_reminder' => '續約提醒', 'canceled' => '取消續訂', 'downgraded' => '降為免費版', 'password_reset' => '重設密碼', 'admin' => '管理通知'];

/** 寄會員信。回傳是否「這次」寄出（重複的 dedupe 鍵回傳 false）。 */
function sendMemberMail(PDO $db, array $m, string $kind, array $vars, ?string $dedupe = null): bool {
    $config = bizConfig($db);
    [$subject, $body] = mailTemplate($kind, $m, $vars, $config);
    $key = $dedupe !== null ? $m['id'] . ':' . $dedupe : null;
    $q = $db->prepare('INSERT INTO mail_log (member_id,dedupe,kind,recipient,subject,sent,created) VALUES (?,?,?,?,?,0,?) ON CONFLICT(dedupe) DO NOTHING');
    $q->execute([$m['id'], $key, $kind, $m['email'], $subject, nowTs()]);
    if ($q->rowCount() !== 1) return false;
    $id = (int)$db->lastInsertId();
    $ok = deliverMail($config, $m['email'], $subject, $body);
    $db->prepare('UPDATE mail_log SET sent=? WHERE id=?')->execute([$ok ? 1 : 0, $id]);
    return $ok;
}
function notifyAdmin(PDO $db, string $subject, string $body): void {
    $config = bizConfig($db);
    $to = $config['support_email'] ?? '';
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return;
    $ok = deliverMail($config, $to, '［BeautyFlow 後台］' . $subject, $body);
    $db->prepare('INSERT INTO mail_log (member_id,dedupe,kind,recipient,subject,sent,created) VALUES (NULL,NULL,?,?,?,?,?)')->execute(['admin', $to, $subject, $ok ? 1 : 0, nowTs()]);
}
