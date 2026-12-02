'use strict';

for (const carousel of document.querySelectorAll('[data-rp-carousel]')) {
  const track = carousel.querySelector('.rp-carousel-track');
  const slides = [...track.querySelectorAll('.rp-slide')];
  const dots = [...carousel.querySelectorAll('[data-slide]')];
  const controls = carousel.querySelector('.rp-carousel-controls');
  const announcement = carousel.querySelector('[role="status"]');
  const rotation = controls.querySelector('[data-rotation]');
  const rotationLabel = rotation.querySelector('[data-rotation-label]');
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const intervalMs = 6000;
  let rotationChoice = null;
  let rotationTimer;
  let suspended = false;
  let hovered = window.matchMedia('(hover: hover)').matches && carousel.matches(':hover');
  let overRotation = hovered && rotation.matches(':hover');
  let playFromControl = false;
  let autoScroll = false;
  let index = 0;
  let scrollTimer;
  let touch;
  let suppressClickUntil = 0;

  function enabled() {
    return rotationChoice ?? !reducedMotion.matches;
  }

  function canRotate() {
    const focused = document.activeElement;
    const reading = carousel.contains(focused) && !(playFromControl && focused === rotation);
    const pointing = hovered && !(playFromControl && overRotation);
    return enabled() && !suspended && !document.hidden && !touch && !reading && !pointing;
  }

  function scheduleRotation() {
    clearTimeout(rotationTimer);
    if (!canRotate()) return;
    rotationTimer = setTimeout(() => {
      if (canRotate()) go(index + 1, true, true);
      scheduleRotation();
    }, intervalMs);
  }

  function updateRotation() {
    const on = enabled();
    rotation.toggleAttribute('data-paused', !on);
    rotationLabel.textContent = on ? 'Кідірту' : 'Ойнату';
    rotation.setAttribute('aria-label', on ? 'Автоматты ауысуды кідірту' : 'Автоматты ауысуды қосу');
    scheduleRotation();
  }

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

  function go(next, animate = true, automatic = false) {
    const destination = (next + slides.length) % slides.length;
    const focusedCard = document.activeElement.closest('.rp-slide');
    const changed = destination !== index;
    if (!automatic && focusedCard && focusedCard !== slides[destination] && track.contains(focusedCard)) {
      (slides[destination].querySelector('a') || track).focus({preventScroll: true});
    }
    autoScroll = automatic;
    select(destination, changed && !automatic);
    const smooth = animate && !reducedMotion.matches && destination === next;
    track.scrollTo({left: position(index), behavior: smooth ? 'smooth' : 'instant'});
  }

  controls.addEventListener('click', event => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button === rotation) {
      rotationChoice = !enabled();
      playFromControl = rotationChoice;
      updateRotation();
      return;
    }
    if (button.hasAttribute('data-step')) go(index + Number(button.dataset.step));
    else go(Number(button.dataset.slide));
    scheduleRotation();
  });
  carousel.addEventListener('keydown', event => {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    event.preventDefault();
    go(index + (event.key === 'ArrowLeft' ? -1 : 1));
    scheduleRotation();
  });
  track.addEventListener('scroll', () => {
    clearTimeout(scrollTimer);
    scrollTimer = setTimeout(() => {
      let nearest = 0;
      slides.forEach((_, i) => {
        if (Math.abs(position(i) - track.scrollLeft) < Math.abs(position(nearest) - track.scrollLeft)) nearest = i;
      });
      if (nearest !== index) select(nearest, !autoScroll);
      autoScroll = false;
    }, 140);
  }, {passive: true});
  track.addEventListener('touchstart', event => {
    suppressClickUntil = 0;
    const finger = event.touches[0];
    touch = event.touches.length === 1 ? {x: finger.clientX, y: finger.clientY} : null;
    clearTimeout(rotationTimer);
  }, {passive: true});
  track.addEventListener('touchcancel', () => { touch = null; scheduleRotation(); }, {passive: true});
  track.addEventListener('touchend', event => {
    if (!touch) { scheduleRotation(); return; }
    const finger = event.changedTouches[0];
    const dx = finger.clientX - touch.x;
    const dy = finger.clientY - touch.y;
    touch = null;
    if (Math.abs(dx) >= 40 && Math.abs(dx) > 1.4 * Math.abs(dy)) {
      suppressClickUntil = performance.now() + 450;
      go(index + (dx < 0 ? 1 : -1));
    }
    scheduleRotation();
  }, {passive: true});
  track.addEventListener('click', event => {
    const touchClick = event.pointerType === 'touch' || event.sourceCapabilities?.firesTouchEvents;
    if (touchClick && performance.now() < suppressClickUntil) event.preventDefault();
  }, true);
  controls.hidden = false;
  carousel.dataset.ready = '';
  select(0, false);
  carousel.addEventListener('pointerover', event => {
    if (event.pointerType === 'touch') return;
    const onControl = rotation.contains(event.target);
    if (!hovered || overRotation !== onControl) {
      hovered = true;
      overRotation = onControl;
      scheduleRotation();
    }
  });
  carousel.addEventListener('pointerleave', event => {
    if (event.pointerType !== 'touch') { hovered = overRotation = false; scheduleRotation(); }
  });
  carousel.addEventListener('focusin', scheduleRotation);
  carousel.addEventListener('focusout', () => queueMicrotask(scheduleRotation));
  document.addEventListener('visibilitychange', scheduleRotation);
  reducedMotion.addEventListener('change', updateRotation);
  const observer = window.ResizeObserver ? new ResizeObserver(() => go(index, false, true)) : null;
  observer?.observe(track);
  window.addEventListener('pagehide', () => {
    suspended = true;
    clearTimeout(rotationTimer);
    clearTimeout(scrollTimer);
    observer?.disconnect();
  });
  window.addEventListener('pageshow', () => {
    suspended = false;
    observer?.observe(track);
    scheduleRotation();
  });
  updateRotation();
}
