(() => {
  // 系統畫面放大（按鈕與圖片都可開啟同一個對話框）
  for (const trigger of document.querySelectorAll('[data-open-dialog]')) {
    const dialog = document.getElementById(trigger.dataset.openDialog);
    if (!dialog || typeof dialog.showModal !== 'function') continue;
    const close = dialog.querySelector('[data-close-dialog]');
    if (close && !close.dataset.bound) { close.dataset.bound = '1'; close.addEventListener('click', () => dialog.close()); }
    if (!dialog.dataset.bound) {
      dialog.dataset.bound = '1';
      dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });
    }
    trigger.hidden = false;
    trigger.addEventListener('click', () => { dialog.returnFocus = trigger; dialog.showModal(); });
    dialog.addEventListener('close', () => dialog.returnFocus && dialog.returnFocus.focus());
  }

  // 送出時鎖住按鈕，避免重複送出
  for (const form of document.querySelectorAll('form[data-reserve-form]')) {
    form.addEventListener('submit', () => {
      const button = form.querySelector('button[type=submit]');
      if (button) { button.disabled = true; button.textContent = '送出中…'; }
    });
  }

  // 手機底部固定按鈕：首屏按鈕還看得到、或表單在畫面上時先藏起來，避免擋住首圖與表單
  const sticky = document.querySelector('[data-sticky]');
  if (sticky && 'IntersectionObserver' in window) {
    const watched = [document.querySelector('.hero-actions'), document.getElementById('reserve')].filter(Boolean);
    const visible = new Set();
    const update = () => sticky.classList.toggle('is-hidden', visible.size > 0);
    const io = new IntersectionObserver(entries => {
      for (const entry of entries) entry.isIntersecting ? visible.add(entry.target) : visible.delete(entry.target);
      update();
    });
    watched.forEach(el => io.observe(el));
    if (watched.length) sticky.classList.add('is-hidden');
  }
})();

// 捲動淡入：只在支援 IntersectionObserver 且未要求減少動態時啟用；未載入 JS 時內容照常顯示。
(() => {
  const items = document.querySelectorAll('[data-reveal]');
  if (!items.length || !('IntersectionObserver' in window)) return;
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  document.documentElement.classList.add('js');
  const io = new IntersectionObserver(entries => {
    for (const entry of entries) if (entry.isIntersecting) { entry.target.classList.add('is-in'); io.unobserve(entry.target); }
  }, {rootMargin: '0px 0px -8% 0px', threshold: 0.08});
  items.forEach(el => io.observe(el));
  // 從網址錨點或按鈕跳到表單時，確保目標立即可見
  const showTarget = () => {
    const t = location.hash.length > 1 ? document.getElementById(location.hash.slice(1)) : null;
    if (!t) return;
    if (t.matches('[data-reveal]')) t.classList.add('is-in');
    t.querySelectorAll('[data-reveal]').forEach(el => el.classList.add('is-in'));
  };
  window.addEventListener('hashchange', showTarget); showTarget();
})();
