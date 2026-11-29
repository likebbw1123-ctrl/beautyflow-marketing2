<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }
require_once __DIR__.'/experiments.php';

function inquiryReady(array $config): bool {
    $fixture = getenv('BF_INTAKE_FIXTURE') === '1'
        && PHP_SAPI === 'cli-server' && in_array($_SERVER['SERVER_NAME'] ?? '', ['127.0.0.1','::1'], true)
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
        && getenv('BF_DATA_DIR');
    // 正式收件條件：site-config.php（或環境變數）設定 BF_INTAKE_APPROVED=1、個資告知與版本；
    // 後台填好公司名稱，以及客服信箱或官方 LINE 網址。去重金鑰未設定時會自動產生。
    return $fixture || (bfEnv('BF_INTAKE_APPROVED') === '1' && intakeKey() !== ''
        && bfEnv('BF_PRIVACY_VERSION') !== '' && bfEnv('BF_PRIVACY_NOTICE') !== '' && !empty($config['company'])
        && (!empty($config['support_email']) || !empty($config['line'])));
}
function inquiryOpen(array $config): bool {
    return ($config['inquiry_enabled'] ?? '') === 'yes' && inquiryReady($config);
}
function captureCampaign(): void {
    foreach (SOURCES as $name) {
        $value = $_GET[$name] ?? null;
        // Meta 動態參數（如 {{campaign.name}}）常含中文與空白，因此放寬字元，但限制長度並排除控制字元。
        if (is_string($value) && !isset($_SESSION['utm'][$name]) && preg_match('/^[\p{L}\p{N} ._+|()\/-]{1,100}$/uD', $value)) {
            $_SESSION['utm'][$name] = strtolower(trim($value));
        }
    }
    $fbclid = $_GET['fbclid'] ?? null;
    if (is_string($fbclid) && !isset($_SESSION['utm']['fbclid']) && preg_match('/^[A-Za-z0-9_-]{8,255}$/D', $fbclid)) {
        $_SESSION['utm']['fbclid'] = $fbclid;
        $_SESSION['utm']['fbclid_at'] = time();
    }
}
function saveInquiry(PDO $db, string $id, array $values): void {
    [$shop,$industry,$contact,$phone,$line,$need] = $values;
    $normalized = preg_replace('/\D/','',$phone);
    $key = intakeKey() ?: 'loopback-fixture';
    $fingerprint = hash_hmac('sha256', strtolower($shop).'|'.($normalized !== '' ? $normalized : strtolower($line)), $key);
    $now = time();
    $db->exec('CREATE TABLE IF NOT EXISTS inquiry_guard (fingerprint TEXT PRIMARY KEY, submitted INTEGER NOT NULL)');
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM inquiry_guard WHERE submitted < ?')->execute([$now-1800]);
        $q = $db->prepare('INSERT INTO inquiry_guard VALUES (?,?) ON CONFLICT(fingerprint) DO NOTHING');
        $q->execute([$fingerprint,$now]);
        if ($q->rowCount() !== 1) throw new DomainException('這間店的名額登記已收到，我們會盡快與你聯繫。');
        $db->prepare('INSERT INTO leads VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
            $id,gmdate('c'),$shop,$industry,$contact,$phone,$line,$need,visitSource(),
            json_encode($_SESSION['utm'] ?? [],JSON_UNESCAPED_UNICODE),bfEnv('BF_PRIVACY_VERSION') ?: 'fixture-policy',0,STAGES[0],
        ]);
        track($db,$id.':form_submit','form_submit',visitSource(),$id);
        $variant = experiment($db);
        experimentEvent($db,$variant,$_SESSION['visit'].':ab-view','page_view');
        experimentEvent($db,$variant,$_SESSION['visit'].':ab-lead','form_submit');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
