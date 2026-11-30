<?php
declare(strict_types=1);
// 藍新 ReturnURL：付款人完成付款後由瀏覽器 Form Post 回來。不開 session（跨站 POST 不帶 Cookie），處理後轉回帳號頁。
const BF_NO_SESSION = true;
require __DIR__ . '/core.php';
require __DIR__ . '/billing.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('account.php');
$status = 'failed';
try {
    $db = bdb();
    $r = processGatewayCallback($db, $_POST, 'return');
    $status = $r['ok'] ? $r['status'] : 'failed';
} catch (Throwable $e) {
    error_log('BeautyFlow return: ' . $e->getMessage());
}
if (!in_array($status, ['paid', 'bound', 'pending', 'failed', 'duplicate'], true)) $status = 'failed';
redirect('account.php?pay=' . $status . '#upgrade');
