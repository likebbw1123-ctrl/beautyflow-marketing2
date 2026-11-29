(() => {
  if (document.body.dataset.measure !== '1') return;
  const csrf = document.body.dataset.token;
  const record = event => navigator.sendBeacon('./', new URLSearchParams({csrf, action: 'event', event}));
  record('page_view');
  document.addEventListener('click', e => {
    const link = e.target.closest('a[data-event]');
    if (link) record(link.dataset.event);
  });
})();