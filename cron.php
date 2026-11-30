<?php
declare(strict_types=1);
// 選用：cPanel Cron 每小時呼叫一次，例如
//   curl -fsS "https://網域/beautyflow-marketing2/cron.php?key=金鑰" >/dev/null
// 金鑰在後台「設定 → 自動排程」。沒有設定 cron 也沒關係：每次有人造訪網站時會自動檢查（最多每 10 分鐘一次）。
const BF_NO_SESSION = true;
require __DIR__ . '/core.php';
require __DIR__ . '/billing.php';

header('Content-Type: text/plain; charset=utf-8');
$key = cronKey();
if ($key === '' || !is_string($_GET['key'] ?? null) || !hash_equals($key, $_GET['key'])) { http_response_code(404); exit; }
$sent = lifecycleTick(bdb(), true);
echo 'OK ' . $sent . ' mail(s) ' . fmtDate(nowTs(), 'Y-m-d H:i');
