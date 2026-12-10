<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }
function reviewSite(): bool {
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    return $root !== false && dirname(__DIR__) === $root && preg_match('/^beautyflow-marketing[0-9a-z-]*$/D', basename(__DIR__)) === 1;
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
// 預設 CSP；啟用 Meta Pixel 的頁面會呼叫 sendCsp(true) 覆寫成允許 Facebook 網域的版本。
// script-src 另允許 https://boss168.tw：「← 回 BOSS168」返回按鈕（backbar.js），只在從 boss168.tw 進來時顯示。
function sendCsp(bool $pixel = false): void {
    $fb = $pixel ? ' https://connect.facebook.net' : '';
    $fbImg = $pixel ? ' https://www.facebook.com' : '';
    $fbConnect = $pixel ? ' https://www.facebook.com https://connect.facebook.net' : '';
    // backbar.js 把樣式以行內 <style> 放進 Shadow DOM，仍受本頁 style-src 管；用雜湊只放行這一段樣式，不開 'unsafe-inline'。
    $bbStyle = 'sha256-DR+l8bgw87YzpXekjksFpbyWpq8XV7fiGkA3WOtIvtQ=';
    header("Content-Security-Policy: default-src 'self'; img-src 'self'$fbImg; style-src 'self' '$bbStyle'; script-src 'self' https://boss168.tw$fb; connect-src 'self'$fbConnect; form-action 'self'; frame-ancestors 'none'; base-uri 'none'", true);
}
sendCsp();
header('Cache-Control: no-store');
// 金流回呼（notify.php / return.php）定義 BF_NO_SESSION：不開 session，避免跨站 POST 時覆蓋使用者的登入 Cookie。
if (!defined('BF_NO_SESSION')) {
    ini_set('session.use_strict_mode', '1');
    session_name('beautyflow_marketing');
    session_set_cookie_params(['path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $_SESSION['visit'] ??= bin2hex(random_bytes(16));
}

const INDUSTRIES = ['美容', '美甲', '美睫', 'SPA', '其他'];
const STAGES = ['新詢問','已聯絡','有效詢問','洽談中','已成交','未成交'];
const SOURCES = ['utm_source','utm_medium','utm_campaign','utm_content','utm_term'];
const DEFAULTS = ['regular'=>'18000','founder'=>'9800','slots'=>'10','line'=>''];
const CHANNELS = ['meta_pixel','meta_capi','ga4','google_ads','google_enhanced','openai_pixel','openai_capi','openai_reporting'];
function esc(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function field(string $key, int $max): string {
    $value = trim(is_string($_POST[$key] ?? null) ? $_POST[$key] : '');
    if (strlen($value) > $max || !preg_match('//u', $value)) throw new DomainException('欄位格式或長度有誤。');
    return $value;
}
function csrf(): void {
    if (!hash_equals($_SESSION['csrf'], field('csrf', 64))) { http_response_code(403); exit('請重新整理頁面。'); }
}
function token(): string { return '<input type="hidden" name="csrf" value="' . esc($_SESSION['csrf']) . '">'; }
/**
 * 站台設定：環境變數優先，其次讀取同資料夾的 site-config.php（不隨更新包覆蓋，請由 site-config.example.php 複製）。
 * 也可放在網站根目錄上一層的 .beautyflow-marketing-config.php（更安全，不在網頁目錄內）。
 */
function siteConfig(): array {
    static $config;
    if ($config !== null) return $config;
    $config = [];
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
    foreach ([$root ? dirname($root) . '/.beautyflow-marketing-config.php' : '', __DIR__ . '/site-config.php'] as $file) {
        if ($file && is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) $config += $loaded;
        }
    }
    return $config;
}
function bfEnv(string $name): string {
    $value = getenv($name);
    if ($value !== false && $value !== '') return $value;
    $value = siteConfig()[$name] ?? '';
    return is_scalar($value) ? (string)$value : '';
}
/** Meta Pixel ID：後台「廣告追蹤設定」把 Meta Pixel 設為「正式啟用」，或在 site-config.php 填 BF_META_PIXEL_ID。未設定時完全不載入。 */
function metaPixelId(array $config): string {
    $id = (($config['meta_pixel_mode'] ?? '') === 'live') ? (string)($config['meta_pixel_tag'] ?? '') : '';
    if ($id === '') $id = bfEnv('BF_META_PIXEL_ID');
    return preg_match('/^[0-9]{8,20}$/D', $id) ? $id : '';
}
function db(): PDO {
    static $db;
    if ($db) return $db;
    $root = realpath($_SERVER['DOCUMENT_ROOT']);
    $dir = getenv('BF_DATA_DIR') ?: (!str_contains(__DIR__, 'codex-deploy-test') || !$root ? '' :
        dirname($root) . '/.beautyflow-marketing-test-' . substr(hash('sha256', __DIR__), 0, 20));
    if (!$dir && reviewSite()) $dir = dirname($root) . '/.' . (basename(__DIR__) === 'beautyflow-marketing' ? 'beautyflow-marketing' : basename(__DIR__)) . '-review';
    if (!$dir || (!$root)) throw new RuntimeException('Private storage is not configured');
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true)) || !($real = realpath($dir))) throw new RuntimeException('Private storage unavailable');
    $normalize = static fn($path) => strtolower(str_replace('\\', '/', $path));
    if (str_starts_with($normalize($real) . '/', $normalize($root) . '/')) throw new RuntimeException('Private storage is inside document root');
    umask(0077);
    $GLOBALS['bf_private_dir'] = $real;
    $connection = new PDO('sqlite:' . $real . '/marketing.sqlite', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $connection->exec("PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;
        CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS leads (id TEXT PRIMARY KEY, created TEXT NOT NULL, shop TEXT NOT NULL, industry TEXT NOT NULL, contact TEXT NOT NULL, phone TEXT NOT NULL, line TEXT NOT NULL, need TEXT NOT NULL, source TEXT NOT NULL, attribution TEXT NOT NULL, privacy TEXT NOT NULL, ads_opt_in INTEGER NOT NULL, stage TEXT NOT NULL DEFAULT '新詢問');
        CREATE TABLE IF NOT EXISTS events (id TEXT PRIMARY KEY, name TEXT NOT NULL, created TEXT NOT NULL, source TEXT NOT NULL, value INTEGER, lead TEXT REFERENCES leads(id));
        CREATE TABLE IF NOT EXISTS receipts (reference TEXT PRIMARY KEY, lead TEXT NOT NULL REFERENCES leads(id), kind TEXT NOT NULL, value INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS spend (source TEXT PRIMARY KEY, amount INTEGER NOT NULL, clicks INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS throttles (id TEXT PRIMARY KEY, hits INTEGER NOT NULL);");
    return $db = $connection;
}
function throttle(PDO $db, string $action, int $max): bool {
    $id = date('YmdH') . ':' . $action . ':' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
    $db->prepare('DELETE FROM throttles WHERE id < ?')->execute([date('YmdH',time()-7200)]);
    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO throttles VALUES (?,1) ON CONFLICT(id) DO UPDATE SET hits=hits+1')->execute([$id]);
        $q = $db->prepare('SELECT hits FROM throttles WHERE id=?');
        $q->execute([$id]);
        $hits = (int)$q->fetchColumn();
        $q->closeCursor();
        $db->commit();
        return $hits <= $max;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
function settings(?PDO $db): array {
    return ($db ? $db->query('SELECT name,value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) : []) + DEFAULTS;
}
function put(PDO $db, string $k, string $v): void {
    $db->prepare('INSERT INTO settings VALUES (?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value')->execute([$k,$v]);
}
function track(PDO $db, string $id, string $name, string $source, ?string $lead = null, ?int $value = null): void {
    $db->prepare('INSERT INTO events VALUES (?,?,?,?,?,?) ON CONFLICT(id) DO NOTHING')->execute([$id,$name,gmdate('c'),$source,$value,$lead]);
}
/** 洽詢去重用金鑰：優先使用設定值（≥32 字元）；否則自動產生並存在網頁目錄外的私有資料夾。 */
function intakeKey(): string {
    $key = bfEnv('BF_INTAKE_KEY');
    if (strlen($key) >= 32) return $key;
    try { db(); } catch (Throwable) { return ''; }
    $file = ($GLOBALS['bf_private_dir'] ?? '') . '/intake.key';
    if (!($GLOBALS['bf_private_dir'] ?? '')) return '';
    if (!is_file($file)) @file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX);
    $key = is_file($file) ? trim((string)file_get_contents($file)) : '';
    return strlen($key) >= 32 ? $key : '';
}
function visitSource(): string { return $_SESSION['utm']['utm_source'] ?? 'direct'; }
function redirect(string $url): never { header('Location: ' . $url,true,303); exit; }
function integerField(string $name, int $min, int $max): int {
    $v = filter_var(field($name, 12), FILTER_VALIDATE_INT, ['options'=>['min_range'=>$min,'max_range'=>$max]]);
    if ($v === false) throw new DomainException('請輸入範圍內的整數。');
    return $v;
}

/** 管理密碼雜湊：私有資料夾的 admin-hash.php 優先，其次 BF_ADMIN_HASH，再其次 review-config.php。 */
function adminHash(?string $set = null): string {
    static $hash = null;
    if ($set !== null) return $hash = $set;
    if ($hash !== null) return $hash;
    $fromFile = '';
    try {
        db();
        $file = ($GLOBALS['bf_private_dir'] ?? '') . '/admin-hash.php';
        if (($GLOBALS['bf_private_dir'] ?? '') !== '' && is_file($file)) {
            $loaded = require $file;
            if (is_string($loaded) && $loaded !== '' && password_get_info($loaded)['algoName'] !== 'unknown') $fromFile = $loaded;
        }
    } catch (Throwable) {
    }
    if ($fromFile !== '') return $hash = $fromFile;
    $env = bfEnv('BF_ADMIN_HASH');
    if ($env !== '' && password_get_info($env)['algoName'] !== 'unknown') return $hash = $env;
    if (reviewSite() && is_file(__DIR__ . '/review-config.php')) {
        $loaded = require __DIR__ . '/review-config.php';
        if (is_string($loaded) && $loaded !== '' && password_get_info($loaded)['algoName'] !== 'unknown') return $hash = $loaded;
    }
    return $hash = '';
}
function saveAdminHash(string $newHash): void {
    if (password_get_info($newHash)['algoName'] === 'unknown') throw new DomainException('密碼更新失敗，請稍後再試。');
    db();
    $dir = $GLOBALS['bf_private_dir'] ?? '';
    if ($dir === '') throw new DomainException('密碼更新失敗，請稍後再試。');
    $file = $dir . '/admin-hash.php';
    $code = "<?php\ndeclare(strict_types=1);\nif (realpath(\$_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }\nreturn " . var_export($newHash, true) . ";\n";
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(8));
    if (@file_put_contents($tmp, $code, LOCK_EX) === false) throw new DomainException('密碼更新失敗，請稍後再試。');
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        throw new DomainException('密碼更新失敗，請稍後再試。');
    }
    @chmod($file, 0600);
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true); // 避免 OPcache 在幾秒內仍讀到舊內容
    adminHash($newHash);
}

