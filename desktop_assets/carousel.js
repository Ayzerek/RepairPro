'use strict';

for (const carousel of document.querySelectorAll('[data-rp-carousel]')) {
  const track = carousel.querySelector('.rp-carousel-track');
  const slides = [...track.querySelectorAll('.rp-slide')];
  const dots = [...carousel.querySelectorAll('[data-slide]')];
  const controls = carousel.querySelector('.rp-carousel-controls');
  const announcement = carousel.querySelector('[role="status"]');
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  let index = 0;
  let scrollTimer;
  let touch;
  let suppressClickUntil = 0;

  function select(next, announce) {
    index = next;
    slides.forEach((slide, i) => {
      const active = i === next;
      const link = slide.querySelector('a');
      if (link) link.tabIndex = active ? 0 : -1;
      slide.setAttribute('aria-hidden', String(!active));
      if (active) dots[i].setAttribute('aria-current', 'true');
      else dots[i].removeAttribute('aria-current');
    });
    if (announce) announcement.textContent = (next + 1) + ' / ' + slides.length + ' · ' + dots[next].getAttribute('aria-label');
  }

  // Snap points at either end must be clamped because the cabinet shows part of an adjacent card.
  function position(i) {
    const slide = slides[i];
    const centre = slide.offsetLeft + (slide.offsetWidth - track.clientWidth) / 2;
    return Math.max(0, Math.min(centre, track.scrollWidth - track.clientWidth));
  }

  function go(next, animate = true) {
    const destination = (next + slides.length) % slides.length;
    const focusedCard = document.activeElement.closest('.rp-slide');
    const changed = destination !== index;
    if (focusedCard && focusedCard !== slides[destination] && track.contains(focusedCard)) {
      (slides[destination].querySelector('a') || track).focus({preventScroll: true});
    }
    select(destination, changed);
    track.scrollTo({left: position(index), behavior: animate && !reducedMotion.matches ? 'smooth' : 'instant'});
  }

  controls.addEventListener('click', event => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.hasAttribute('data-step')) go(index + Number(button.dataset.step));
    else go(Number(button.dataset.slide));
  });
  carousel.addEventListener('keydown', event => {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    event.preventDefault();
    go(index + (event.key === 'ArrowLeft' ? -1 : 1));
  });
  track.addEventListener('scroll', () => {
    clearTimeout(scrollTimer);
    scrollTimer = setTimeout(() => {
      let nearest = 0;
      slides.forEach((_, i) => {
        if (Math.abs(position(i) - track.scrollLeft) < Math.abs(position(nearest) - track.scrollLeft)) nearest = i;
      });
      if (nearest !== index) select(nearest, true);
    }, 140);
  }, {passive: true});
  track.addEventListener('touchstart', event => {
    suppressClickUntil = 0;
    const finger = event.touches[0];
    touch = event.touches.length === 1 ? {x: finger.clientX, y: finger.clientY} : null;
  }, {passive: true});
  track.addEventListener('touchcancel', () => { touch = null; }, {passive: true});
  track.addEventListener('touchend', event => {
    if (!touch) return;
    const finger = event.changedTouches[0];
    const dx = finger.clientX - touch.x;
    const dy = finger.clientY - touch.y;
    touch = null;
    if (Math.abs(dx) >= 40 && Math.abs(dx) > 1.4 * Math.abs(dy)) {
      suppressClickUntil = performance.now() + 450;
      go(index + (dx < 0 ? 1 : -1));
    }
  }, {passive: true});
  track.addEventListener('click', event => {
    const touchClick = event.pointerType === 'touch' || event.sourceCapabilities?.firesTouchEvents;
    if (touchClick && performance.now() < suppressClickUntil) event.preventDefault();
  }, true);
  controls.hidden = false;
  carousel.dataset.ready = '';
  select(0, false);
  if (window.ResizeObserver) new ResizeObserver(() => go(index, false)).observe(track);
}
