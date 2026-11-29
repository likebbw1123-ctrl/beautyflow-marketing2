<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }
require_once __DIR__.'/ad-preview.php';

interface AdReportingProvider {
    public function performance(string $startDate, string $endDate): iterable;
}

function deliveryTable(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS deliveries (channel TEXT NOT NULL, event_id TEXT NOT NULL REFERENCES events(id), status TEXT NOT NULL, attempts INTEGER NOT NULL, updated TEXT NOT NULL, PRIMARY KEY(channel,event_id))");
}
function saveChannels(PDO $db): void {
    $db->beginTransaction();
    foreach (CHANNELS as $channel) {
        $tag = field($channel.'_tag',120);
        if ($tag && !preg_match('/^[A-Za-z0-9_\/-]+$/D',$tag)) throw new DomainException('追蹤代碼格式有誤。');
        $mode = field($channel.'_mode',10);
        // Meta Pixel 可設為「正式啟用」：前台會載入 pixel.js，送出 PageView／Lead／Contact 事件。
        if ($channel === 'meta_pixel' && $mode === 'live') {
            if (!preg_match('/^[0-9]{8,20}$/D',$tag)) throw new DomainException('Meta Pixel 正式啟用需要填入數字像素 ID。');
        } else {
            $mode = $mode === 'mock' ? 'mock' : 'off';
        }
        put($db,$channel.'_tag',$tag);
        put($db,$channel.'_mode',$mode);
    }
    $db->commit();
}
function simulate(PDO $db, string $channel, string $event, string $outcome): void {
    if (!in_array($channel,CHANNELS,true) || $channel === 'openai_reporting' || (settings($db)[$channel.'_mode'] ?? '') !== 'mock') throw new DomainException('請先啟用事件管道模擬模式。');
    if (!in_array($outcome,['success','failure'],true)) throw new DomainException('請選擇模擬結果。');
    $q = $db->prepare('SELECT name FROM events WHERE id=?');
    $q->execute([$event]);
    $name = $q->fetchColumn();
    if ($name === false) throw new DomainException('找不到事件。');
    $preview = adPreview($channel,$name);
    if (!$preview) throw new DomainException('此事件尚未設定適用的轉換格式。');
    $status = $outcome === 'success' ? '模擬成功' : '模擬失敗';
    deliveryTable($db);
    $q = $db->prepare("INSERT INTO deliveries VALUES (?,?,?,1,?) ON CONFLICT(channel,event_id)
        DO UPDATE SET status=excluded.status, attempts=attempts+1, updated=excluded.updated
        WHERE deliveries.status='模擬失敗'");
    $q->execute([$channel,$event,$status,gmdate('c')]);
    $_SESSION['ad_preview'] = $preview;
}
function renderChannels(PDO $db): void {
    deliveryTable($db);
    $cfg = settings($db);
    $events = $db->query('SELECT id,name,created FROM events ORDER BY created DESC LIMIT 40')->fetchAll();
    $labels = array_combine(CHANNELS,['Meta Pixel','Meta Conversions API','GA4','Google Ads Conversion Tracking','Google Enhanced Conversions','OpenAI Pixel','OpenAI Conversions API','OpenAI 廣告報表']);
    ?>
    <h2>廣告追蹤設定</h2><form method="post"><?= token() ?><p>Meta Pixel 填入像素 ID 並選「正式啟用」後，前台會送出 PageView、Lead（完成登記）與 Contact（點官方 LINE）事件；其他管道目前僅能模擬。模擬不會送出網站或洽詢資料。</p><div class="grid">
    <?php foreach($labels as $channel=>$label): ?><div class="card"><h3><?= esc($label) ?></h3><label>模式<select name="<?= $channel ?>_mode"><option value="off">停用</option><option value="mock" <?= ($cfg[$channel.'_mode']??'')==='mock'?'selected':'' ?>>模擬</option><?php if ($channel === 'meta_pixel'): ?><option value="live" <?= ($cfg[$channel.'_mode']??'')==='live'?'selected':'' ?>>正式啟用（前台載入 Pixel）</option><?php endif; ?></select></label><label>公開追蹤代碼<input name="<?= $channel ?>_tag" value="<?= esc($cfg[$channel.'_tag']??'') ?>" maxlength="120"></label></div><?php endforeach; ?></div>
    <button class="btn" name="action" value="channels">儲存追蹤設定</button></form>
    <?php if ($events): ?><form method="post"><?= token() ?><h3>模擬事件傳送</h3><label>管道<select name="channel"><?php foreach(array_slice($labels,0,-1) as $channel=>$label): ?><option value="<?= $channel ?>"><?= esc($label) ?></option><?php endforeach; ?></select></label><label>事件<select name="event_id"><?php foreach($events as $e): ?><option value="<?= esc($e['id']) ?>"><?= esc($e['name'].' · '.$e['created']) ?></option><?php endforeach; ?></select></label><label>模擬結果<select name="outcome"><option value="success">成功</option><option value="failure">暫時失敗</option></select></label><button class="btn alt" name="action" value="simulate">模擬送出或重試</button></form><?php endif; ?>
        <?php if (isset($_SESSION['ad_preview'])): ?>
    <details><summary>最近一次測試格式（固定合成值）</summary><div class="scroll"><pre><?= esc(json_encode($_SESSION['ad_preview'],JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre></div></details>
    <?php unset($_SESSION['ad_preview']); endif; ?>
    <h3>最近傳送紀錄</h3><div class="scroll"><table><thead><tr><th>管道</th><th>事件</th><th>狀態</th><th>嘗試次數</th><th>更新</th></tr></thead><tbody>
    <?php foreach($db->query('SELECT d.*,e.name FROM deliveries d JOIN events e ON e.id=d.event_id ORDER BY d.updated DESC LIMIT 40') as $r): ?><tr><?php foreach([$labels[$r['channel']],$r['name'],$r['status'],$r['attempts'],$r['updated']] as $value): ?><td><?= esc($value) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
    </tbody></table></div><?php
}
