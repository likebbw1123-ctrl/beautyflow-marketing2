<?php
declare(strict_types=1);

function experiment(PDO $db): string {
    $mode = settings($db)['hero_experiment'] ?? 'off';
    if ($mode !== 'on') return 'off';
    return $_SESSION['hero_variant'] ??= random_int(0,1) ? 'B' : 'A';
}

function experimentEvent(PDO $db,string $variant,string $id,string $event): void {
    if (!in_array($variant,['A','B'],true)) return;
    $db->exec('CREATE TABLE IF NOT EXISTS experiment_events (event_id TEXT PRIMARY KEY, variant TEXT NOT NULL, event TEXT NOT NULL)');
    $db->prepare('INSERT INTO experiment_events VALUES (?,?,?) ON CONFLICT(event_id) DO NOTHING')->execute([$id,$variant,$event]);
}

function creativeTable(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS creatives (code TEXT PRIMARY KEY, channel TEXT NOT NULL, headline TEXT NOT NULL, note TEXT NOT NULL, state TEXT NOT NULL)');
}

function saveCreative(PDO $db): void {
    creativeTable($db);
    $code = field('code',64);
    $channel = field('channel',15);
    $headline = field('headline',240);
    $state = field('state',12);
    if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$code) || !in_array($channel,['Meta','Google','ChatGPT'],true) || !$headline || !in_array($state,['draft','reviewed','archived'],true))
        throw new DomainException('請確認素材代碼、平台、標題和狀態。');
    $db->prepare('INSERT INTO creatives VALUES (?,?,?,?,?) ON CONFLICT(code) DO UPDATE SET channel=excluded.channel,headline=excluded.headline,note=excluded.note,state=excluded.state')
        ->execute([$code,$channel,$headline,field('note',1200),$state]);
}

function renderExperiments(PDO $db): void {
    creativeTable($db);
    $db->exec('CREATE TABLE IF NOT EXISTS experiment_events (event_id TEXT PRIMARY KEY, variant TEXT NOT NULL, event TEXT NOT NULL)');
    ?>
    <h2>首屏文案實驗</h2>
    <form method="post"><?= token() ?><p>A 強調保留服務時間，B 強調讓顧客自選時段。只計入同意量測的工作階段。</p>
    <label>實驗狀態<select name="mode"><option value="off">停用</option><option value="on" <?= (settings($db)['hero_experiment']??'')==='on'?'selected':'' ?>>啟用</option></select></label>
    <button class="btn" name="action" value="experiment">儲存實驗</button></form>
    <div class="scroll"><table><thead><tr><th>版本</th><th>曝光工作階段</th><th>送出詢問的工作階段</th><th>詢問率</th></tr></thead><tbody><?php
    $rows = $db->query("SELECT variant, sum(event='page_view') visits, sum(event='form_submit') leads FROM experiment_events GROUP BY variant");
    foreach($rows as $r): ?><tr><td><?= esc($r['variant']) ?></td><td><?= (int)$r['visits'] ?></td><td><?= (int)$r['leads'] ?></td><td><?= $r['visits'] ? esc(number_format(100*$r['leads']/$r['visits'],1).'%') : '—' ?></td></tr><?php endforeach; ?></tbody></table></div>
    <h2>廣告素材目錄</h2>
    <form method="post"><?= token() ?><p>素材代碼可用於 utm_content。以相同代碼儲存即可更新。</p>
    <label>素材代碼<input name="code" required maxlength="64" pattern="[a-zA-Z0-9_-]+"></label>
    <label>平台<select name="channel"><option>Meta</option><option>Google</option><option>ChatGPT</option></select></label>
    <label>標題<input name="headline" required maxlength="80"></label>
    <label>內容與素材備註<textarea name="note" maxlength="400"></textarea></label>
    <label>狀態<select name="state"><option value="draft">草稿</option><option value="reviewed">已審閱</option><option value="archived">封存</option></select></label>
    <button class="btn" name="action" value="creative">儲存素材</button></form>
    <div class="scroll"><table><thead><tr><th>代碼</th><th>平台</th><th>標題</th><th>備註</th><th>狀態</th></tr></thead><tbody>
    <?php foreach($db->query('SELECT * FROM creatives ORDER BY code') as $r): ?><tr><?php foreach($r as $value): ?><td><?= esc($value) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php
}
