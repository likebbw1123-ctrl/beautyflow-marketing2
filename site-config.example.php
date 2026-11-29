<?php
// BeautyFlow 站台設定範例。
// 使用方式：在 cPanel 檔案管理員把這個檔案「複製」一份，命名為 site-config.php（同一個資料夾），再修改下面的值。
// 更安全的做法：放到網站根目錄的上一層，命名為 .beautyflow-marketing-config.php（網頁無法直接讀到）。
// site-config.php 不會包含在更新包裡，之後覆蓋更新不會蓋掉你的設定。
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

return [
    // 1 = 同意開放「保留創始名額」線上登記。還需要到 admin.php「首頁與客服」填公司名稱、客服信箱（或 LINE 網址），並勾選「開啟正式洽詢」。
    'BF_INTAKE_APPROVED' => '0',

    // 個資告知（表單與頁尾會顯示）。請依你的公司資料修改，必要時請法律顧問確認。
    'BF_PRIVACY_NOTICE' => '【請填公司名稱】蒐集你填寫的店名、店型及 LINE ID 或手機，目的為聯繫說明 BeautyFlow 方案（行銷及客戶管理），保存至聯繫結束後一年，不會提供給第三方。你可隨時透過客服信箱或官方 LINE 要求查詢、更正或刪除資料；不提供資料將無法與你聯繫。',

    // 個資告知版本，每次修改上面文字時請改日期，會記錄在每筆名單上。
    'BF_PRIVACY_VERSION' => '2026-12-01',

    // （選填）Meta Pixel ID（只有數字）。也可以改在 admin.php「廣告追蹤設定」填寫並選「正式啟用」。留空 = 不載入 Pixel。
    'BF_META_PIXEL_ID' => '',

    // （選填）洽詢去重金鑰，留空會自動產生並存在網頁目錄外的私有資料夾。
    'BF_INTAKE_KEY' => '',
];
