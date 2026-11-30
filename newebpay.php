<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

/**
 * 藍新金流（NewebPay）串接工具。
 * - 信用卡定期定額 [NPA-B05]：POST MerchantID_ + PostData_（AES-256-CBC / PKCS7 / hex），Version 1.5
 * - 修改委託狀態 [NPA-B051]：/MPG/period/AlterStatus，Version 1.0（需向藍新申請開通）
 * - MPG 單次付款：POST MerchantID + TradeInfo + TradeSha（SHA256("HashKey=..&TradeInfo&HashIV=..") 大寫）+ Version
 * 金鑰來源（優先順序）：環境變數／site-config.php → 私有資料夾 newebpay.php（後台「設定」頁寫入，權限 0600）。
 */
const NWP_HOSTS = ['test' => 'https://ccore.newebpay.com', 'prod' => 'https://core.newebpay.com'];

function nwpConfig(): array {
    static $cfg;
    if ($cfg !== null) return $cfg;
    $file = [];
    try {
        db();
        $path = ($GLOBALS['bf_private_dir'] ?? '') . '/newebpay.php';
        if (($GLOBALS['bf_private_dir'] ?? '') !== '' && is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) $file = $loaded;
        }
    } catch (Throwable) {
    }
    $pick = static fn(string $k) => bfEnv($k) !== '' ? bfEnv($k) : (is_scalar($file[$k] ?? null) ? (string)$file[$k] : '');
    $env = $pick('NEWEBPAY_ENV') === 'prod' ? 'prod' : 'test';
    $cfg = [
        'merchant' => $pick('NEWEBPAY_MERCHANT_ID'),
        'key' => $pick('NEWEBPAY_HASH_KEY'),
        'iv' => $pick('NEWEBPAY_HASH_IV'),
        'env' => $env,
        'mpg_version' => $pick('NEWEBPAY_MPG_VERSION') ?: '2.0',
        'source' => bfEnv('NEWEBPAY_MERCHANT_ID') !== '' ? 'env' : ($file ? 'file' : ''),
    ];
    return $cfg;
}
function nwpReady(?array $c = null): bool {
    $c ??= nwpConfig();
    return preg_match('/^[A-Za-z0-9]{3,15}$/D', $c['merchant']) === 1 && strlen($c['key']) === 32 && strlen($c['iv']) === 16;
}
function nwpHost(?array $c = null): string { return NWP_HOSTS[($c ?? nwpConfig())['env']]; }

function nwpSaveConfig(array $values): void {
    db();
    $dir = $GLOBALS['bf_private_dir'] ?? '';
    if ($dir === '') throw new DomainException('私有資料夾無法使用，請稍後再試。');
    $file = $dir . '/newebpay.php';
    $code = "<?php\ndeclare(strict_types=1);\nif (realpath(\$_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }\nreturn " . var_export($values, true) . ";\n";
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
    if (@file_put_contents($tmp, $code, LOCK_EX) === false) throw new DomainException('金流設定儲存失敗。');
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) { @unlink($tmp); throw new DomainException('金流設定儲存失敗。'); }
    @chmod($file, 0600);
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true); // 避免 OPcache 在幾秒內仍讀到舊內容
}

/** AES-256-CBC + PKCS7，輸出小寫 hex（官方範例：bin2hex(openssl_encrypt($q,'AES-256-CBC',$key,OPENSSL_RAW_DATA,$iv))）。 */
function nwpEncrypt(string $plain, string $key, string $iv): string {
    $out = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    if ($out === false) throw new RuntimeException('encrypt failed');
    return bin2hex($out);
}
/** 解密並嚴格檢查 PKCS7 填充；任何錯誤回傳 null（代表資料不是用本商店金鑰加密）。 */
function nwpDecrypt(string $hex, string $key, string $iv): ?string {
    $hex = trim($hex);
    if ($hex === '' || strlen($hex) % 32 !== 0 || !ctype_xdigit($hex)) return null;
    $raw = openssl_decrypt((string)hex2bin($hex), 'AES-256-CBC', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
    if ($raw === false || $raw === '') return null;
    $pad = ord($raw[strlen($raw) - 1]);
    if ($pad < 1 || $pad > 32 || $pad > strlen($raw) || substr($raw, -$pad) !== str_repeat(chr($pad), $pad)) return null;
    $plain = substr($raw, 0, -$pad);
    return preg_match('//u', $plain) ? $plain : null;
}
function nwpTradeSha(string $tradeInfo, string $key, string $iv): string {
    return strtoupper(hash('sha256', 'HashKey=' . $key . '&' . $tradeInfo . '&HashIV=' . $iv));
}
/** 解密結果：JSON 或 query string 都接受。 */
function nwpParse(string $plain): ?array {
    $json = json_decode($plain, true);
    if (is_array($json)) {
        if (isset($json['Result']) && is_string($json['Result'])) {
            $inner = json_decode($json['Result'], true);
            if (is_array($inner)) $json['Result'] = $inner;
        }
        return $json;
    }
    parse_str($plain, $out);
    return $out ?: null;
}

/** 商品名稱只允許中英數、空白、底線（定期定額 ProdDesc 規格）。 */
function nwpDesc(string $s): string { return mb_substr(preg_replace('/[^\p{Han}A-Za-z0-9 _]/u', ' ', $s) ?? '', 0, 40); }

/**
 * 定期定額建立委託參數。
 * $firstCharge：'now'（立即扣第一期，PeriodStartType=2）或 'Y-m-d'（試用到期日扣第一期；先做十元驗證，PeriodStartType=1）。
 * 週期日：M → 扣款日的「日」（01–31，月底自動以最後一天）；Y → MMDD。
 * 依官方範例：11/15 建立、PeriodPoint=05、StartType=2 → 11/15 先扣，之後每月 5 日。因此「立即扣款」時 PeriodPoint 用今天。
 */
function nwpPeriodFields(array $o, array $c, int $now): array {
    $tz = new DateTimeZone('Asia/Taipei');
    $today = (new DateTimeImmutable('@' . $now))->setTimezone($tz);
    $start = $o['first'] === 'now' ? $today : new DateTimeImmutable($o['first'], $tz);
    if ($start->format('Y-m-d') <= $today->format('Y-m-d')) { $start = $today; $o['first'] = 'now'; }
    $annual = $o['cycle'] === 'annual';
    $point = $annual ? ($start->format('md') === '0229' ? '0228' : $start->format('md')) : $start->format('d');
    return [
        'RespondType' => 'JSON',
        'TimeStamp' => (string)$now,
        'Version' => '1.5',
        'LangType' => 'zh-Tw',
        'MerOrderNo' => $o['order_no'],
        'ProdDesc' => nwpDesc($o['desc']),
        'PeriodAmt' => (string)$o['amount'],
        'PeriodType' => $annual ? 'Y' : 'M',
        'PeriodPoint' => $point,
        'PeriodStartType' => $o['first'] === 'now' ? '2' : '1',
        'PeriodTimes' => $annual ? '20' : '99',
        'ReturnURL' => $o['return_url'],
        'PeriodMemo' => mb_substr($o['memo'] ?? '', 0, 120),
        'PayerEmail' => mb_substr($o['email'], 0, 50),
        'EmailModify' => '0',
        'PaymentInfo' => 'N',
        'OrderInfo' => 'N',
        'NotifyURL' => $o['notify_url'],
        'BackURL' => $o['back_url'],
    ];
}
function nwpPeriodForm(array $fields, array $c): array {
    return ['action' => nwpHost($c) . '/MPG/period', 'fields' => [
        'MerchantID_' => $c['merchant'],
        'PostData_' => nwpEncrypt(http_build_query($fields), $c['key'], $c['iv']),
    ]];
}

/** MPG 單次付款（年繳一次付清；信用卡、ATM 轉帳、超商代碼依商店已啟用的支付方式顯示）。 */
function nwpMpgFields(array $o, array $c, int $now): array {
    return [
        'MerchantID' => $c['merchant'],
        'RespondType' => 'JSON',
        'TimeStamp' => (string)$now,
        'Version' => $c['mpg_version'],
        'LangType' => 'zh-tw',
        'MerchantOrderNo' => $o['order_no'],
        'Amt' => (string)$o['amount'],
        'ItemDesc' => mb_substr($o['desc'], 0, 50),
        'Email' => $o['email'],
        'EmailModify' => '0',
        'LoginType' => '0',
        'ReturnURL' => $o['return_url'],
        'NotifyURL' => $o['notify_url'],
        'ClientBackURL' => $o['back_url'],
        'CREDIT' => '1',
        'VACC' => '1',
        'CVS' => (int)$o['amount'] <= 20000 ? '1' : '0',
        'ExpireDate' => (new DateTimeImmutable('@' . ($now + 3 * 86400)))->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Ymd'),
    ];
}
function nwpMpgForm(array $fields, array $c): array {
    $info = nwpEncrypt(http_build_query($fields), $c['key'], $c['iv']);
    return ['action' => nwpHost($c) . '/MPG/mpg_gateway', 'fields' => [
        'MerchantID' => $c['merchant'],
        'TradeInfo' => $info,
        'TradeSha' => nwpTradeSha($info, $c['key'], $c['iv']),
        'Version' => $c['mpg_version'],
    ]];
}

/**
 * 解析藍新回傳（ReturnURL／NotifyURL 共用）。回傳 ['type'=>'period'|'mpg', 'data'=>array] 或 null（驗證失敗）。
 * - 定期定額：欄位 Period（加密）。能用本商店金鑰解出合法 JSON 才算有效。
 * - MPG：欄位 TradeInfo + TradeSha，先比對 SHA256 再解密。
 */
function nwpReadCallback(array $post, ?array $c = null): ?array {
    $c ??= nwpConfig();
    if (!nwpReady($c)) return null;
    $period = $post['Period'] ?? $post['period'] ?? null;
    if (is_string($period)) {
        $plain = nwpDecrypt($period, $c['key'], $c['iv']);
        $data = $plain !== null ? nwpParse($plain) : null;
        if (!$data || !isset($data['Status'])) return null;
        $mid = $data['Result']['MerchantID'] ?? $c['merchant'];
        if (!hash_equals($c['merchant'], (string)$mid)) return null;
        return ['type' => 'period', 'data' => $data];
    }
    $info = $post['TradeInfo'] ?? null; $sha = $post['TradeSha'] ?? null;
    if (is_string($info) && is_string($sha)) {
        if (!hash_equals(nwpTradeSha($info, $c['key'], $c['iv']), strtoupper($sha))) return null;
        $plain = nwpDecrypt($info, $c['key'], $c['iv']);
        $data = $plain !== null ? nwpParse($plain) : null;
        if (!$data || !isset($data['Status'])) return null;
        if (!hash_equals($c['merchant'], (string)($data['Result']['MerchantID'] ?? ''))) return null;
        return ['type' => 'mpg', 'data' => $data];
    }
    return null;
}

/** 終止定期定額委託（需向藍新申請開通「修改委託狀態」）。回傳 [ok, message]。 */
function nwpTerminate(string $merOrderNo, string $periodNo, int $now, ?array $c = null): array {
    $c ??= nwpConfig();
    if (!nwpReady($c) || !function_exists('curl_init')) return [false, '金流未設定或主機不支援 cURL'];
    $q = http_build_query(['RespondType' => 'JSON', 'Version' => '1.0', 'MerOrderNo' => $merOrderNo, 'PeriodNo' => $periodNo, 'AlterType' => 'terminate', 'TimeStamp' => (string)$now]);
    $ch = curl_init(nwpHost($c) . '/MPG/period/AlterStatus');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => http_build_query(['MerchantID_' => $c['merchant'], 'PostData_' => nwpEncrypt($q, $c['key'], $c['iv'])])]);
    $body = curl_exec($ch);
    curl_close($ch);
    if (!is_string($body) || $body === '') return [false, '藍新沒有回應'];
    $outer = json_decode($body, true);
    $enc = is_array($outer) ? ($outer['period'] ?? $outer['Period'] ?? '') : $body;
    $plain = is_string($enc) ? nwpDecrypt($enc, $c['key'], $c['iv']) : null;
    $data = $plain !== null ? nwpParse($plain) : (is_array($outer) ? $outer : null);
    if (($data['Status'] ?? '') === 'SUCCESS') return [true, (string)($data['Message'] ?? '已終止')];
    return [false, (string)($data['Message'] ?? $data['Status'] ?? '終止失敗')];
}
