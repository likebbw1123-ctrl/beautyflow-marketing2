<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

/** 「保留創始名額」短表單（首頁與 contact.php 共用）。只有 3 個欄位：店名、店型、LINE ID 或手機。 */
function reserveForm(array $config, array $values = [], string $error = ''): void {
    $_SESSION['contact_id'] ??= bin2hex(random_bytes(16));
    $values += ['shop' => '', 'industry' => '', 'reach' => ''];
    $notice = bfEnv('BF_PRIVACY_NOTICE') ?: '你留下的資料只用於聯繫說明 BeautyFlow 創始方案，不會提供給第三方。';
    ?>
<form class="surface inquiry-form reserve-form" method="post" action="contact.php" data-reserve-form>
<?= token() ?><input type="hidden" name="submission" value="<?= esc($_SESSION['contact_id']) ?>">
<?php if ($error): ?><p class="notice" role="alert"><?= esc($error) ?></p><?php endif; ?>
<label>店名<input name="shop" value="<?= esc($values['shop']) ?>" required maxlength="60" autocomplete="organization" placeholder="例如：○○美甲工作室"></label>
<label>店型<select name="industry" required><option value="">請選擇</option><?php foreach (INDUSTRIES as $item): ?><option <?= $item === $values['industry'] ? 'selected' : '' ?>><?= esc($item) ?></option><?php endforeach; ?></select></label>
<label>LINE ID 或手機<input name="reach" value="<?= esc($values['reach']) ?>" required maxlength="40" autocomplete="tel" inputmode="text" placeholder="例如：@beautyshop 或 0912345678"></label>
<div class="hp" aria-hidden="true"><label>網站<input name="website" tabindex="-1" autocomplete="off"></label></div>
<label class="check"><input type="checkbox" name="privacy" value="yes" required>我同意 BeautyFlow 使用以上資料聯繫我說明方案。</label>
<details class="privacy-note"><summary>個資告知</summary><p><?= esc($notice) ?></p></details>
<button class="button reserve-submit" type="submit"><?= (int)($config['slots'] ?? 0) > 0 ? '搶前 '.(int)$config['slots'].' 家創始價 →' : '送出聯絡方式' ?></button>
<p class="form-fine">30 秒填完・不用綁卡・不會自動扣款。我們照填表順序聯繫你。</p>
</form>
<?php
}

/** 解析並驗證短表單，回傳 [values, phone, line]。 */
function reserveFields(): array {
    $values = [];
    foreach (['shop' => 180, 'industry' => 30, 'reach' => 60] as $name => $limit) $values[$name] = field($name, $limit);
    if (!preg_match('/^.{1,60}$/us', $values['shop'])) throw new DomainException('請填寫店名。', 1);
    if (!in_array($values['industry'], INDUSTRIES, true)) throw new DomainException('請選擇店型。', 1);
    $compact = preg_replace('/\s+/u', '', $values['reach']);
    $digits = preg_replace('/\D/', '', $compact);
    $phone = $line = '';
    if (preg_match('/^[+0-9()-]{8,24}$/D', $compact) && strlen($digits) >= 8) {
        $phone = $compact;
    } elseif (preg_match('/^@?[A-Za-z0-9._-]{3,40}$/D', $values['reach'])) {
        $line = $values['reach'];
    } else {
        throw new DomainException('請填寫正確的 LINE ID 或手機號碼。', 1);
    }
    return [$values, $phone, $line];
}
