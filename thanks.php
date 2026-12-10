<?php
declare(strict_types=1);
require __DIR__.'/core.php';
require __DIR__.'/inquiry.php';
try { $db = db(); } catch (Throwable) { $db = null; }
$config = settings($db);
$sent = $_SESSION['contact_sent'] ?? '';
$leadEvent = $_SESSION['lead_event'] ?? '';
// 只在剛送出表單時顯示一次，重新整理不會重複觸發 Lead 事件。
unset($_SESSION['contact_sent'], $_SESSION['lead_event']);
if (!$sent) redirect('./');
$pixel = metaPixelId($config);
sendCsp($pixel !== '');
?>
<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#24112b"><title>BeautyFlow｜已收到你的名額登記</title><link rel="stylesheet" href="lp.css?v=20261210m"><?php if ($pixel): ?><script defer src="pixel.js"></script><?php endif; ?></head>
<body class="simple"<?= $pixel ? ' data-pixel="'.esc($pixel).'" data-lead-event="'.esc('lead-'.$leadEvent).'"' : '' ?>>
<header class="topbar"><div class="container topbar-inner"><a class="logo" href="./"><span class="logo-mark" aria-hidden="true">B</span>BeautyFlow</a></div></header>
<main class="container"><div class="simple-card">
<p class="done-mark" aria-hidden="true">✓</p>
<p class="eyebrow">登記完成</p>
<h1>收到了！<br>你的創始名額登記已送出。</h1>
<p class="lead">我們會照登記順序，用你留下的 LINE 或電話聯繫你，說明開通方式和創始方案條件。登記不用付款。</p>
<p class="ref">參考編號 <?= esc($sent) ?></p>
<ol class="flow"><li><span>1</span><div><b>我們聯繫你</b><small>確認店型、服務項目和使用人數。</small></div></li><li><span>2</span><div><b>帶你看實際操作</b><small>依你的店，說明預約頁和行事曆怎麼用。</small></div></li><li><span>3</span><div><b>同意了再開通</b><small>方案內容你點頭，才需要年繳。</small></div></li></ol>
<div class="stack"><?php if (!empty($config['line'])): ?><a class="btn btn-primary btn-block" href="<?= esc($config['line']) ?>" target="_blank" rel="noopener" data-pixel-event="Contact">加官方 LINE，更快聯繫</a><?php endif; ?><a class="btn btn-outline btn-block" href="./#demo">再看一次系統畫面</a></div>
</div></main><script src="https://boss168.tw/backbar.js" defer></script></body></html>
