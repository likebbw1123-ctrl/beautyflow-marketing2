// 結帳頁：自動送出藍新付款表單（不用行內程式碼，符合 CSP）。
(() => { const f = document.querySelector('form[data-autosubmit]'); if (f) setTimeout(() => f.submit(), 400); })();
