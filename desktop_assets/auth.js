const reveal = document.querySelector('.reveal');
if (reveal) {
  reveal.hidden = false;
  reveal.addEventListener('click', () => {
    const field = document.getElementById('auth-password');
    const show = field.type === 'password';
    field.type = show ? 'text' : 'password';
    reveal.textContent = show ? 'Жасыру' : 'Көрсету';
    reveal.setAttribute('aria-pressed', String(show));
  });
}
