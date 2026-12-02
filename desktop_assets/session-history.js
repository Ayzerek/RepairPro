// Recheck access when a browser restores a private page from its history cache.
window.addEventListener('pagehide', event => {
  if (event.persisted) document.documentElement.style.visibility = 'hidden';
});
window.addEventListener('pageshow', event => {
  if (event.persisted) window.location.reload();
});
