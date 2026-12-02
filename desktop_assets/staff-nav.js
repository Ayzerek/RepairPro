(() => {
  const toggle = document.querySelector('.staff-menu-btn');
  if (!toggle) return;
  document.documentElement.classList.add('staff-js');
  const setOpen = open => toggle.setAttribute('aria-expanded', String(open));
  toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
      setOpen(false);
      toggle.focus();
    }
  });
  const link = document.querySelector('[data-invite-link]');
  const copy = document.querySelector('[data-copy-invite]');
  if (link && copy) {
    link.value = new URL(link.value, document.baseURI).href;
    copy.addEventListener('click', async () => {
      const result = document.querySelector('[data-copy-result]');
      try {
        await navigator.clipboard.writeText(link.value);
        result.textContent = 'Сілтеме көшірілді.';
      } catch {
        link.focus();
        link.select();
        result.textContent = 'Көшіру үшін Ctrl+C басыңыз.';
      }
    });
  }
})();
