<?php
declare(strict_types=1);
// 藍新 NotifyURL：幕後通知（MPG 付款完成、定期定額建立結果與每期授權結果）。可重複呼叫，以交易序號去重。
const BF_NO_SESSION = true;
require __DIR__ . '/core.php';
require __DIR__ . '/billing.php';

header('Content-Type: text/plain; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('POST only'); }
try {
    $db = bdb();
    $r = processGatewayCallback($db, $_POST, 'notify');
    if (!$r['ok']) { http_response_code(400); exit('REJECTED'); }
    echo 'OK';
} catch (Throwable $e) {
    error_log('BeautyFlow notify: ' . $e->getMessage());
    http_response_code(500);
    echo 'ERROR';
}
