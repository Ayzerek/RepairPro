const printDocument = document.getElementById('print-document');
if (printDocument) {
  printDocument.hidden = false;
  printDocument.addEventListener('click', () => window.print());
}
const card = document.getElementById('sharing');
if (card) {
  const start = document.getElementById('geo-start');
  const stop = document.getElementById('geo-stop');
  const status = document.getElementById('geo-status');
  const csrf = card.dataset.csrf;
  const options = {enableHighAccuracy: true, maximumAge: 5000, timeout: 18000};
  let watch = null, heartbeat = null, generation = 0, lastSend = 0;
  let running = false, pending = Promise.resolve();
  function action(name, data = {}) {
    const params = new URLSearchParams({action: name, csrf, ...data});
    const send = async () => {
      const res = await fetch(location.href, {method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: {Accept: 'application/json'}, body: params});
      const body = await res.json();
      if (!res.ok || !body.ok) throw new Error(body.error || 'Серверге қосылу мүмкін болмады.');
    };
    const next = pending.then(send);
    pending = next.catch(() => {});
    return next;
  }
  function controls(active) {
    start.hidden = active;
    stop.hidden = !active;
    start.disabled = false;
  }
  function endLocal() {
    generation++;
    running = false;
    if (watch !== null) navigator.geolocation.clearWatch(watch);
    watch = null;
    clearInterval(heartbeat);
    heartbeat = null;
    controls(false);
  }
  async function stopSharing(message) {
    endLocal();
    try {
      await action('stop');
      status.textContent = message || 'Орналасқан жерді бөлісу тоқтатылды.';
    } catch {
      controls(true);
      status.textContent = 'Жаңа орын жіберу тоқтады. Соңғы орынды өшіру үшін байланысты тексеріп, «Бөлісуді тоқтату» түймесін қайта басыңыз.';
    }
  }
  function locateError(error) {
    return error.code === 1 ? 'Браузер орналасқан жерге рұқсат бермеді.' :
      'Құрылғы орынды анықтай алмады. Геолокацияны тексеріп, қайта қосыңыз.';
  }
  async function transmit(position, cycle) {
    if (!running || cycle !== generation || Date.now() - lastSend < 4000) return;
    lastSend = Date.now();
    const c = position.coords;
    try {
      await action('position', {lat: c.latitude, lon: c.longitude, accuracy: c.accuracy});
      if (running && cycle === generation) status.textContent = 'Орныңыз бөлісілуде · дәлдігі шамамен ' + Math.round(c.accuracy) + ' м.';
    } catch (e) {
      if (cycle === generation) await stopSharing(e.message);
    }
  }
  controls(card.dataset.sharing === '1');
  if (card.dataset.sharing === '1') {
    status.textContent = 'Алдыңғы сессияның соңғы орны көрінуі мүмкін. Оны тоқтатып, қажет болса қайта қосыңыз.';
  }
  start.addEventListener('click', async () => {
    if (!window.isSecureContext || !navigator.geolocation) {
      status.textContent = 'Геолокация үшін осы бетті қорғалған HTTPS сілтемесімен немесе ноутбуктегі localhost арқылы ашыңыз.';
      return;
    }
    const cycle = ++generation;
    start.disabled = true;
    status.textContent = 'Браузерге орналасқан жерді анықтауға рұқсат беріңіз…';
    let first;
    try {
      first = await new Promise((ok, fail) => navigator.geolocation.getCurrentPosition(ok, fail, options));
    } catch (e) {
      if (cycle === generation) { controls(false); status.textContent = locateError(e); }
      return;
    }
    if (cycle !== generation) return;
    try {
      await action('start');
      if (cycle !== generation) { await action('stop'); return; }
      running = true;
      controls(true);
      lastSend = 0;
      await transmit(first, cycle);
      if (!running || cycle !== generation) return;
      const report = p => transmit(p, cycle);
      const fail = e => { if (running && cycle === generation) stopSharing(locateError(e)); };
      watch = navigator.geolocation.watchPosition(report, fail, options);
      heartbeat = setInterval(() => {
        if (running && !document.hidden) navigator.geolocation.getCurrentPosition(report, fail, options);
      }, 30000);
    } catch (e) {
      endLocal();
      status.textContent = e.message;
    }
  });
  stop.addEventListener('click', () => stopSharing());
  const handoff = document.getElementById('handoff-step');
  handoff.addEventListener('submit', async event => {
    const form = event.target;
    const button = event.submitter;
    if (button?.value !== 'pickup') return;
    event.preventDefault();
    button.disabled = true;
    try {
      await action('pickup', {code: form.elements.code.value});
      // Preserve the courier's active location watch while advancing the handoff form.
      const response = await fetch(location.href, {cache: 'no-store'});
      const next = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('handoff-step');
      if (!response.ok || !next) { location.reload(); return; }
      handoff.replaceChildren(...next.childNodes);
    } catch (error) {
      let note = handoff.querySelector('[role=alert]');
      if (!note) { note = document.createElement('p'); note.className = 'error'; note.setAttribute('role', 'alert'); handoff.prepend(note); }
      note.textContent = error.message;
      button.disabled = false;
    }
  });
  window.addEventListener('pagehide', () => {
    const wasActive = running || start.disabled;
    endLocal();
    if (wasActive) navigator.sendBeacon(location.href, new URLSearchParams({csrf, action: 'stop'}));
  });
}
