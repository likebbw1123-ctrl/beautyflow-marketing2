<?php
require __DIR__.'/core.php';
require __DIR__.'/delivery.php';
require __DIR__.'/inquiry.php';
$error = '';
$hash = adminHash();
try { $db = db(); } catch (Throwable) { $db = null; }
$enabled = $db && $hash && password_get_info($hash)['algoName'] !== 'unknown';
if (!$enabled) http_response_code(503);
if ($enabled && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf();
        $action = field('action',30);
        if ($action === 'login') {
            if (!throttle($db,'login',12) || !password_verify(field('password',256), $hash)) throw new DomainException('登入失敗或嘗試次數過多。');
            session_regenerate_id(true);
            $_SESSION['admin'] = hash('sha256', $hash);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            redirect('admin.php');
        }
        if (!hash_equals(hash('sha256',$hash), $_SESSION['admin'] ?? '')) { http_response_code(403); exit; }
        if ($action === 'logout') {
            unset($_SESSION['admin']);
            session_regenerate_id(true);
            redirect('admin.php');
        }
        if ($action === 'password') {
            if (!throttle($db,'password',8)) throw new DomainException('嘗試次數過多，請稍後再試。');
            $current = field('current_password',256);
            $new = field('new_password',256);
            $confirm = field('new_password_confirm',256);
            if (!password_verify($current, $hash)) throw new DomainException('目前密碼不正確。');
            if (strlen($new) < 10) throw new DomainException('新密碼至少需要 10 個字元。');
            if ($new !== $confirm) throw new DomainException('兩次輸入的新密碼不一致。');
            $newHash = password_hash($new, PASSWORD_DEFAULT);
            if ($newHash === false) throw new DomainException('密碼更新失敗，請稍後再試。');
            saveAdminHash($newHash);
            $hash = $newHash;
            session_regenerate_id(true);
            $_SESSION['admin'] = hash('sha256', $newHash);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            $_SESSION['notice'] = '密碼已更新';
            redirect('admin.php');
        }
        if ($action === 'settings') {
            $regular = integerField('regular',1,10000000); $founder = integerField('founder',1,$regular);
            $slots = integerField('slots',0,10000); $line = field('line',200);
            if ($line && !preg_match('~^https://(?:lin\.ee/[A-Za-z0-9_-]+|line\.me/R/ti/p/[A-Za-z0-9@%._-]+)$~D',$line)) throw new DomainException('請輸入官方 LINE 聯絡網址。');
            $db->beginTransaction();
            foreach (compact('regular','founder','slots','line') as $k=>$v) put($db,$k,(string)$v);
            $db->commit();
        }
        if ($action === 'storefront') {
            $company = field('company',240);
            $support = field('support_email',180);
            $copy = field('sales_copy',10);
            if ($support && !filter_var($support,FILTER_VALIDATE_EMAIL)) throw new DomainException('請輸入有效客服信箱。');
            if (!in_array($copy,['gloves','booking','care'],true)) throw new DomainException('請選擇首頁主標。');
            $request = field('intake',4) === 'yes';
            if ($request && !inquiryReady(['company'=>$company,'support_email'=>$support,'line'=>settings($db)['line']])) {
                throw new DomainException('正式收件尚未取得核准設定。可先儲存客服與文案，再申請開放。');
            }
            $db->beginTransaction();
            foreach (['company'=>$company,'support_email'=>$support,'hero_copy'=>$copy,'inquiry_enabled'=>$request?'yes':'no'] as $k=>$v) put($db,$k,$v);
            $db->commit();
        }
        if (in_array($action,['stage','receipt'],true)) {
            $id = field('lead',32);
            $q = $db->prepare('SELECT source FROM leads WHERE id=?');
            $q->execute([$id]); $source = $q->fetchColumn();
            if ($source === false) throw new DomainException('找不到詢問。');
            $db->beginTransaction();
            if ($action === 'stage') {
                $stage = field('stage',30);
                if (!in_array($stage,STAGES,true)) throw new DomainException('洽談狀態錯誤。');
                $db->prepare('UPDATE leads SET stage=? WHERE id=?')->execute([$stage,$id]);
                $db->exec('CREATE TABLE IF NOT EXISTS lead_notes (lead TEXT PRIMARY KEY REFERENCES leads(id), note TEXT NOT NULL)');
                $db->prepare('INSERT INTO lead_notes VALUES (?,?) ON CONFLICT(lead) DO UPDATE SET note=excluded.note')->execute([$id,field('note',1800)]);
                if ($stage === '有效詢問') track($db,$id.':qualified_lead','qualified_lead',$source,$id);
            } else {
                if (reviewSite()) throw new DomainException('對外驗收期間停用收款紀錄。');
                $kind = field('kind',10); $ref = field('reference',80);
                if (!in_array($kind,['payment','renewal'],true) || !$ref) throw new DomainException('請填寫實際收款單號。');
                $amount = integerField('amount',1,100000000);
                $q = $db->prepare('INSERT INTO receipts VALUES (?,?,?,?) ON CONFLICT(reference) DO NOTHING');
                $q->execute([$ref,$id,$kind,$amount]);
                if ($q->rowCount() !== 1) throw new DomainException('收款單號已經使用。');
                track($db,hash('sha256',$ref).':'.$kind,$kind,$source,$id,$amount);
            }
            $db->commit();
        }
        if ($action === 'spend') {
            $source = field('source',80);
            if (!$source) throw new DomainException('請填寫廣告來源。');
            $db->prepare('INSERT INTO spend VALUES (?,?,?) ON CONFLICT(source) DO UPDATE SET amount=excluded.amount,clicks=excluded.clicks')->execute([$source,integerField('amount',0,100000000),integerField('clicks',0,100000000)]);
        }
        if ($action === 'experiment') put($db,'hero_experiment',field('mode',4)==='on'?'on':'off');
        if ($action === 'creative') saveCreative($db);
        if ($action === 'channels') saveChannels($db);
        if ($action === 'simulate') simulate($db,field('channel',35),field('event_id',120),field('outcome',12));
        redirect('admin.php');
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $error = $e instanceof DomainException ? $e->getMessage() : '處理失敗，請稍後再試。';
    }
}
$admin = $enabled && hash_equals(hash('sha256',$hash), $_SESSION['admin'] ?? '');
$leads = [];
if ($admin) {
    $db->exec('CREATE TABLE IF NOT EXISTS lead_notes (lead TEXT PRIMARY KEY REFERENCES leads(id), note TEXT NOT NULL)');
    $leads = $db->query("SELECT l.*,coalesce(n.note,'') note FROM leads l LEFT JOIN lead_notes n ON n.lead=l.id ORDER BY created DESC")->fetchAll();
}
if ($admin && isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="beautyflow-leads.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output','w');
    fputcsv($out, ['時間','店家','產業','聯絡人','電話','LINE ID','需求','來源','UTM','洽談狀態','隱私版本','業務備註'],',','"','');
    foreach ($leads as $row) {
        $values = array_map(static fn($k) => preg_match('/^[\x00-\x20]*[=+\-@]|^[\t\r\n]/',$row[$k]) ? "'".$row[$k] : $row[$k],
            ['created','shop','industry','contact','phone','line','need','source','attribution','stage','privacy','note']);
        fputcsv($out,$values,',','"','');
    }
    exit;
}
$config = settings($admin ? $db : null);
$notice = '';
if ($admin && is_string($_SESSION['notice'] ?? null) && $_SESSION['notice'] !== '') {
    $notice = $_SESSION['notice'];
    unset($_SESSION['notice']);
}
?>
<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>BeautyFlow｜銷售管理</title><link rel="stylesheet" href="style.css"></head><body>
<header><nav><a class="brand" href="./">BeautyFlow</a><a href="./">銷售頁</a></nav></header><main class="wrap"><section class="pad"><h1>銷售管理</h1>
<?php if ($error): ?><p class="notice" role="alert"><?= esc($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="notice" role="status"><?= esc($notice) ?></p><?php endif; ?>
<?php if (!$enabled): ?><p class="notice">目前無法登入，請稍後再試。</p>
<?php elseif (!$admin): ?><form method="post" class="narrow"><?= token() ?><input type="hidden" name="action" value="login"><label>管理密碼<input type="password" name="password" required maxlength="256" autocomplete="current-password"></label><button class="btn">登入</button></form>
<?php else: ?>
<form method="post"><?= token() ?><button class="btn alt" name="action" value="logout">登出</button> <a class="btn alt" href="?csv=1">下載 CSV</a> <a class="btn alt" href="inquiry-check.php">內部詢問演練</a></form>
<form method="post" class="narrow"><?= token() ?><h2>修改密碼</h2><label>目前密碼<input type="password" name="current_password" required maxlength="256" autocomplete="current-password"></label><label>新密碼<input type="password" name="new_password" required minlength="10" maxlength="256" autocomplete="new-password"></label><label>確認新密碼<input type="password" name="new_password_confirm" required minlength="10" maxlength="256" autocomplete="new-password"></label><button class="btn" name="action" value="password">更新密碼</button></form>
<h2>詢問名單</h2><p>共 <?= count($leads) ?> 筆詢問</p>
<div class="scroll"><table><thead><tr><th>店家</th><th>聯絡</th><th>需求與來源</th><th>洽談與收款</th></tr></thead><tbody>
<?php foreach($leads as $row): ?><tr><td><?= esc($row['shop']) ?><br><?= esc($row['industry']) ?><br><?= esc($row['created']) ?></td><td><?= esc($row['contact']) ?><br><?= esc($row['phone']) ?><br><?= esc($row['line']) ?></td><td><?= esc($row['need']) ?><br><?= esc($row['source']) ?><br><?= esc($row['attribution']) ?></td><td><form method="post"><?= token() ?><input type="hidden" name="lead" value="<?= esc($row['id']) ?>"><label>洽談進度<select name="stage"><?php foreach(STAGES as $stage): ?><option <?= $row['stage']===$stage ? 'selected' : '' ?>><?= esc($stage) ?></option><?php endforeach; ?></select></label><label>業務備註<textarea name="note" maxlength="600"><?= esc($row['note']) ?></textarea></label><button class="btn alt" name="action" value="stage">儲存狀態</button></form>
<?php if (!reviewSite()): ?><form method="post"><?= token() ?><input type="hidden" name="lead" value="<?= esc($row['id']) ?>"><label>實際收款單號<input name="reference" maxlength="80" required></label><label>類型<select name="kind"><option value="payment">首次收款</option><option value="renewal">續約收款</option></select></label><label>金額（NT$）<input type="number" name="amount" min="1" required></label><button class="btn alt" name="action" value="receipt">登記已收款</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
<div class="grid"><form method="post"><?= token() ?><h2>預購設定</h2><?php foreach(['regular'=>'正式年費','founder'=>'創始年費','slots'=>'優惠名額'] as $key=>$label): ?><label><?= $label ?><input type="number" name="<?= $key ?>" min="<?= $key==='slots'?0:1 ?>" value="<?= esc($config[$key]) ?>" required></label><?php endforeach; ?><label>LINE 聯絡網址<input name="line" type="url" value="<?= esc($config['line']) ?>"></label><button class="btn" name="action" value="settings">更新預購方案</button></form>
<form method="post"><?= token() ?><h2>廣告支出</h2><p>按 UTM 來源輸入累計金額與點擊數。再次輸入相同來源會更新累計值。</p><label>來源<input name="source" required maxlength="80"></label><label>累計支出（NT$）<input name="amount" type="number" min="0" required></label><label>累計點擊<input name="clicks" type="number" min="0" required></label><button class="btn" name="action" value="spend">儲存支出</button></form></div>
<form method="post"><?= token() ?><h2>首頁與客服</h2>
<?php $heroCopy = in_array($config['hero_copy'] ?? '', ['booking','care'], true) ? $config['hero_copy'] : 'gloves'; ?><label>首頁主標<select name="sales_copy"><option value="gloves">做到一半手套拔下來回訊息？該結束了。（預設）</option><option value="booking" <?= $heroCopy==='booking'?'selected':'' ?>>少回幾輪 LINE，讓顧客自己選時段</option><option value="care" <?= $heroCopy==='care'?'selected':'' ?>>少回幾輪 LINE，把時間留給顧客</option></select></label>
<label>公司法定名稱<input name="company" maxlength="80" value="<?= esc($config['company']??'') ?>"></label>
<label>客服信箱<input type="email" name="support_email" maxlength="180" value="<?= esc($config['support_email']??'') ?>"></label>
<label class="check"><input type="checkbox" name="intake" value="yes" <?= inquiryOpen($config)?'checked':'' ?>>開啟正式洽詢</label>
<p><?= inquiryReady($config)?'收件核准設定已就緒。':'尚未就緒：需在 site-config.php 設定 BF_INTAKE_APPROVED、個資告知與版本，並在此填好公司名稱，以及客服信箱或 LINE 聯絡網址。' ?></p>
<button class="btn" name="action" value="storefront">儲存首頁與客服</button></form>
<h2>來源成效</h2><div class="scroll"><table><thead><tr><?php foreach(['來源','到站工作階段','詢問','站內詢問率','有效詢問','首次收款數','收入','廣告支出','CPC','CPL','CPA','ROAS'] as $label): ?><th><?= $label ?></th><?php endforeach; ?></tr></thead><tbody><?php
$stats = $db->query("WITH sources AS (SELECT source FROM events UNION SELECT source FROM spend) SELECT sources.source, coalesce(s.amount,0) cost, coalesce(s.clicks,0) clicks, count(CASE WHEN e.name='page_view' THEN 1 END) visits, count(CASE WHEN e.name='form_submit' THEN 1 END) leads, count(CASE WHEN e.name='qualified_lead' THEN 1 END) qualified, count(CASE WHEN e.name='payment' THEN 1 END) paid, coalesce(sum(e.value),0) revenue FROM sources LEFT JOIN events e ON e.source=sources.source LEFT JOIN spend s ON s.source=sources.source GROUP BY sources.source");
$ratio = static fn($a,$b) => $b ? number_format($a/$b,2) : '—';
foreach($stats as $r): ?><tr><?php foreach([$r['source'],$r['visits'],$r['leads'],($r['visits'] ? number_format(100*$r['leads']/$r['visits'],1).'%' : '—'),$r['qualified'],$r['paid'],$r['revenue'],$r['cost'],$ratio($r['cost'],$r['clicks']),$ratio($r['cost'],$r['leads']),$ratio($r['cost'],$r['paid']),$ratio($r['revenue'],$r['cost'])] as $value): ?><td><?= esc($value) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
<?php renderExperiments($db); renderChannels($db); ?>
<?php endif; ?></section></main></body></html>
