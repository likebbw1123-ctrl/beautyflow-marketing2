/* BeautyFlow 捲動進場（自寫，無第三方）
   - 放在 <head> 同步載入，先替 <html> 加上 .js，CSS 才會把 [data-reveal] 先藏起來；沒有 JS 或要求減少動態時完全不介入。
   - 元素一進畫面就加上 .is-in（0.6s、無起跑延遲）；同一批、同一排同時進畫面的卡片依序差 90ms。
   - 只動 transform / opacity（樣式在 lp.css）。 */
(() => {
  const root = document.documentElement;
  const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (reduce || !('IntersectionObserver' in window)) return;
  root.classList.add('js');

  const STEP = 90;      // 同批卡片的間隔（毫秒）
  const MAX_STEPS = 5;  // 最多排 5 張，避免尾端等太久
  const show = (el, delay) => {
    if (delay) el.style.setProperty('--stagger', delay + 'ms');
    el.classList.add('is-in');
    // 動畫結束後移除延遲，之後的 hover 等互動不會被延遲
    setTimeout(() => el.style.removeProperty('--stagger'), 900 + delay);
  };

  const start = () => {
    const items = document.querySelectorAll('[data-reveal]');
    if (!items.length) return;
    const io = new IntersectionObserver(entries => {
      const entering = entries.filter(e => e.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top || a.boundingClientRect.left - b.boundingClientRect.left);
      // 只在「同一個父層」的兄弟之間排序（同一排卡片），不同區塊互不等待
      const seen = new Map();
      entering.forEach(e => {
        const n = seen.get(e.target.parentElement) || 0; seen.set(e.target.parentElement, n + 1);
        show(e.target, Math.min(n, MAX_STEPS) * STEP); io.unobserve(e.target);
      });
      // 已經捲過頭（例如用錨點直接跳到下方）的元素，直接顯示，不留空白
      for (const e of entries) if (!e.isIntersecting && e.boundingClientRect.bottom < 0) { show(e.target, 0); io.unobserve(e.target); }
    }, {rootMargin: '0px 0px -48px 0px', threshold: 0});
    items.forEach(el => io.observe(el));

    // 網址帶錨點（#reserve 等）時，目標區塊立即可見
    const showTarget = () => {
      const t = location.hash.length > 1 ? document.getElementById(decodeURIComponent(location.hash.slice(1))) : null;
      if (!t) return;
      [t, ...t.querySelectorAll('[data-reveal]')].filter(el => el.matches('[data-reveal]')).forEach(el => show(el, 0));
    };
    window.addEventListener('hashchange', showTarget); showTarget();
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
