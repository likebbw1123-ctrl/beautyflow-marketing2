<?php
declare(strict_types=1);
require __DIR__.'/core.php';

$hash = adminHash();
$admin = $_SESSION['admin'] ?? '';
if (!$hash || !is_string($admin) || !hash_equals(hash('sha256',$hash),$admin)) {
    http_response_code(404);
    exit;
}
header('X-Robots-Tag: noindex, nofollow');
const CHECK_TOPICS = ['booking'=>'手機預約','founder'=>'創始方案','staff'=>'多人管理','support'=>'開通與售後'];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf();
        $industry = field('industry',30);
        $intent = field('intent',30);
        if (!in_array($industry,INDUSTRIES,true) || !isset(CHECK_TOPICS[$intent])) throw new DomainException('請選擇有效的產業和主題。');
        $id = field('submission',32);
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !hash_equals($_SESSION['inquiry_check_id'] ?? '',$id)) throw new DomainException('請重新開啟表單再送出。');
        unset($_SESSION['inquiry_check_id']);
        $_SESSION['inquiry_check_result'] = strtoupper(substr($id,0,10));
        redirect('inquiry-check.php');
    } catch (DomainException $e) {
        $error = $e->getMessage();
    }
}
$result = $_SESSION['inquiry_check_result'] ?? '';
unset($_SESSION['inquiry_check_result']);
$_SESSION['inquiry_check_id'] ??= bin2hex(random_bytes(16));
?>
<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>BeautyFlow｜內部詢問演練</title><link rel="stylesheet" href="admin-v3.css"></head>
<body class="adm adm-login"><main class="login"><form method="post" class="login-card"><?= token() ?><input type="hidden" name="submission" value="<?= esc($_SESSION['inquiry_check_id']) ?>">
<p class="login-brand"><span class="mark"></span>BeautyFlow</p>
<h1>內部詢問演練</h1><p class="muted">僅檢查表單與回覆流程，結果保留於當前工作階段。</p>
<?php if ($result): ?><p class="alert alert-ok" role="status">演練完成，參考編號 <?= esc($result) ?>。</p><?php endif; ?>
<?php if ($error): ?><p class="alert alert-bad" role="alert"><?= esc($error) ?></p><?php endif; ?>
<label class="fld"><span>產業</span><select name="industry" required><option value="">請選擇</option><?php foreach(INDUSTRIES as $item): ?><option><?= esc($item) ?></option><?php endforeach; ?></select></label>
<label class="fld"><span>主題</span><select name="intent" required><option value="">請選擇</option><?php foreach(CHECK_TOPICS as $key=>$label): ?><option value="<?= esc($key) ?>"><?= esc($label) ?></option><?php endforeach; ?></select></label>
<button class="b b-primary b-block">送出演練</button><a class="crumb" href="admin.php?view=leads">← 返回後台</a></form></main></body></html>