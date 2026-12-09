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

  // 手機底部固定按鈕：首屏按鈕、最後的 CTA／表單、頁尾在畫面上時先藏起來，避免擋住內容與頁尾
  const sticky = document.querySelector('[data-sticky]');
  if (sticky && 'IntersectionObserver' in window) {
    const watched = [document.querySelector('.hero-actions'), document.getElementById('reserve'), document.querySelector('.final-grid'), document.querySelector('.footer')].filter(Boolean);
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

// 上方導覽：捲動超過一點點後加上毛玻璃底；只有這段 JS 正常執行時，導覽才改成固定在頂端（html.nav-fx）
(() => {
  const bar = document.querySelector('body.lp .topbar');
  if (!bar) return;
  document.documentElement.classList.add('nav-fx');
  let ticking = false;
  const update = () => { ticking = false; bar.classList.toggle('is-scrolled', window.scrollY > 16); };
  update();
  window.addEventListener('scroll', () => { if (!ticking) { ticking = true; requestAnimationFrame(update); } }, { passive: true });
})();
