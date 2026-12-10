<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

/** 會員端（註冊／登入／帳號頁）共用版型，樣式在 account-v3.css。 */
function memberHead(string $title, string $bodyClass = '', array $pixelEvents = [], string $pixel = ''): void {
    $attrs = '';
    if ($pixel !== '') {
        $attrs .= ' data-pixel="' . esc($pixel) . '"';
        if ($pixelEvents) $attrs .= ' data-pixel-events="' . esc(json_encode($pixelEvents, JSON_UNESCAPED_UNICODE)) . '"';
    }
    ?><!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#1b0f22"><title><?= esc($title) ?>｜BeautyFlow</title><link rel="stylesheet" href="account-v3.css"><?php if ($pixel !== ''): ?><script defer src="pixel.js"></script><?php endif; ?></head><body class="ac <?= esc($bodyClass) ?>"<?= $attrs ?>><?php
}
function memberBrand(string $href = './'): string {
    return '<a class="ac-logo" href="' . esc($href) . '"><span class="ac-mark" aria-hidden="true"><i></i></span>BeautyFlow</a>';
}
function memberFoot(array $config): void {
    ?><footer class="ac-foot"><span>© <?= fmtDate(nowTs(), 'Y') ?> <?= esc($config['company'] ?? 'BeautyFlow') ?></span><nav><a href="terms.php">服務條款</a><a href="terms.php#privacy">隱私權</a><?php if (!empty($config['support_email'])): ?><a href="mailto:<?= esc($config['support_email']) ?>">客服信箱</a><?php endif; ?></nav></footer><script src="https://boss168.tw/backbar.js" defer></script></body></html><?php
}
function flash(string $kind, string $text): void { $_SESSION['flash'][] = [$kind, $text]; }
function renderFlash(array $extra = []): void {
    $items = array_merge($_SESSION['flash'] ?? [], $extra);
    unset($_SESSION['flash']);
    foreach ($items as [$kind, $text]) echo '<p class="ac-flash ac-flash-' . esc($kind) . '" role="' . ($kind === 'error' ? 'alert' : 'status') . '">' . esc($text) . '</p>';
}
