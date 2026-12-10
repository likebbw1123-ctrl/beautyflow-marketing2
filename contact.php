<?php
declare(strict_types=1);
require __DIR__.'/core.php';
require __DIR__.'/inquiry.php';
require __DIR__.'/reserve-form.php';
try { $db = db(); } catch (Throwable) { $db = null; }
$config = settings($db);
if (!$db || !inquiryOpen($config)) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: text/plain; charset=utf-8');
        http_response_code(405);
        exit('目前尚未開放線上登記。');
    }
    redirect('./#launch');
}
captureCampaign();
$pixel = metaPixelId($config);
sendCsp($pixel !== '');
$values = [];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf();
        $id = field('submission',32);
        if (!$id || !hash_equals($_SESSION['contact_id'] ?? '',$id)) throw new DomainException('頁面已過期，請重新整理後再送出。');
        if (field('website',200) !== '' || !throttle($db,'contact-inquiry',10)) throw new DomainException('目前無法送出，請稍後再試。');
        [$values, $phone, $line] = reserveFields();
        if (field('privacy',4) !== 'yes') throw new DomainException('請勾選同意，我們才能聯繫你。');
        // leads 表欄位：shop, industry, contact, phone, line, need（沿用原結構，後台與 CSV 不需修改）
        saveInquiry($db,$id,[$values['shop'],$values['industry'],'',$phone,$line,'保留創始名額']);
        unset($_SESSION['contact_id']);
        $_SESSION['contact_sent'] = strtoupper(substr($id,0,10));
        $_SESSION['lead_event'] = $id;
        redirect('thanks.php');
    } catch (Throwable $e) {
        $error = $e instanceof DomainException ? $e->getMessage() : '暫時無法送出，請稍後再試。';
    }
}
?>
<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#24112b"><title>BeautyFlow｜搶創始價</title><link rel="stylesheet" href="lp.css?v=20261210m"><script defer src="experience.js?v=20261210m"></script><?php if ($pixel): ?><script defer src="pixel.js"></script><?php endif; ?></head>
<body class="simple"<?= $pixel ? ' data-pixel="'.esc($pixel).'"' : '' ?>>
<header class="topbar"><div class="container topbar-inner"><a class="logo" href="./"><span class="logo-mark" aria-hidden="true">B</span>BeautyFlow</a></div></header>
<main class="container"><div class="simple-card">
<a class="back" href="./">← 返回 BeautyFlow</a>
<h1><?= (int)$config['slots'] > 0 ? '搶前 '.(int)$config['slots'].' 家創始價' : '留下聯絡方式' ?></h1>
<p class="lead gap-b">3 個欄位、30 秒填完。我們照登記順序，用你留的 LINE 或電話聯繫你、說明開通方式。</p>
<?php reserveForm($config,$values,$error); ?>
<?php if (!empty($config['line'])): ?><div class="stack"><a class="btn btn-outline btn-block" href="<?= esc($config['line']) ?>" target="_blank" rel="noopener" data-pixel-event="Contact">加官方 LINE 直接問</a></div><?php endif; ?>
</div></main><script src="https://boss168.tw/backbar.js" defer></script></body></html>
