// Meta Pixel 載入器：只有 <body data-pixel="像素ID"> 時才會載入（由後台或 site-config.php 設定）。
// 不使用行內程式碼，因此網站的 CSP 不需要開放 'unsafe-inline'。
(() => {
  const id = document.body.dataset.pixel;
  if (!id || !/^\d{8,20}$/.test(id)) return;
  if (!window.fbq) {
    const n = window.fbq = function () { n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments); };
    if (!window._fbq) window._fbq = n;
    n.push = n; n.loaded = true; n.version = '2.0'; n.queue = [];
    const s = document.createElement('script');
    s.async = true; s.src = 'https://connect.facebook.net/en_US/fbevents.js';
    document.head.appendChild(s);
  }
  fbq('init', id);
  fbq('track', 'PageView');
  const lead = document.body.dataset.leadEvent;
  if (lead) fbq('track', 'Lead', {content_name: 'founder_reservation'}, {eventID: lead});
  // 伺服器端排好的事件（註冊完成 StartTrial／CompleteRegistration、付款完成 Subscribe 等），每個事件帶 eventID 方便日後與轉換 API 去重。
  try {
    const list = JSON.parse(document.body.dataset.pixelEvents || '[]');
    for (const e of list) if (e && e.n) fbq('track', e.n, e.p || {}, e.id ? {eventID: e.id} : undefined);
  } catch (_) { /* ignore */ }
  document.addEventListener('click', e => {
    const el = e.target.closest('a[data-pixel-event]');
    if (el) fbq('track', el.dataset.pixelEvent);
  });
})();
