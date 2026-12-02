for (const container of document.querySelectorAll('[data-rp-map]')) {
  const endpoint = new URL(container.dataset.mapUrl, location.href);
  if (endpoint.origin !== location.origin) continue;
  const plane = document.createElement('div');
  plane.className = 'rp-map-plane';
  plane.setAttribute('aria-label', 'Курьердің картадағы орны');
  plane.hidden = true;
  const info = document.createElement('p');
  info.className = 'rp-map-info';
  info.textContent = 'Курьердің орны тексерілуде…';
  const ref = document.createElement('a');
  ref.className = 'rp-map-ref';
  ref.target = '_blank';
  ref.rel = 'noopener noreferrer';
  ref.hidden = true;
  container.replaceChildren(plane, info, ref);
  let map, dot, radius, timer, stopped = false;
  function hidePosition(message) {
    if (map) { map.remove(); map = null; dot = null; radius = null; }
    plane.hidden = ref.hidden = true;
    ref.removeAttribute('href');
    info.textContent = message;
  }
  function update(state) {
    const p = state.sharing && state.location;
    if (!p || !Number.isFinite(Number(p.lat)) || !Number.isFinite(Number(p.lon))) {
      hidePosition(state.sharing ? 'Курьердің алғашқы координаты күтілуде.' : 'Қазір курьердің орны бөлісілмеген.');
      return;
    }
    const position = [Number(p.lat), Number(p.lon)];
    ref.textContent = position.map(v => v.toFixed(5)).join(', ') + ' · OpenStreetMap-та ашу ↗';
    ref.href = 'https://www.openstreetmap.org/?mlat=' + position[0] + '&mlon=' + position[1] + '#map=16/' + position.join('/');
    ref.hidden = false;
    const age = Math.max(0, Number(p.age_seconds) || 0);
    info.textContent = (age < 60 ? 'Бір минутқа жетпей жаңарды' : Math.floor(age / 60) + ' мин бұрын жаңарды') +
      ' · Дәлдігі шамамен ' + Math.round(p.accuracy) + ' м';
    if (!window.L) return;
    plane.hidden = false;
    if (!map) {
      map = L.map(plane, {scrollWheelZoom: false}).setView(position, 16);
      L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19, referrerPolicy: 'origin',
        attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors'
      }).addTo(map);
      radius = L.circle(position, {radius: p.accuracy, color: '#157353', weight: 1, fillOpacity: .10}).addTo(map);
      dot = L.circleMarker(position, {radius: 9, weight: 3, color: '#fff', fillColor: '#116850', fillOpacity: 1})
        .bindTooltip('Курьер').addTo(map);
    } else {
      const follow = map.getBounds().contains(dot.getLatLng());
      dot.setLatLng(position);
      radius.setLatLng(position).setRadius(p.accuracy);
      if (follow && !map.getBounds().pad(-.15).contains(position)) map.panTo(position);
    }
  }
  async function poll() {
    try {
      const response = await fetch(endpoint, {cache: 'no-store', credentials: 'same-origin', headers: {Accept: 'application/json'}});
      if (!response.ok) throw new Error();
      const state = await response.json();
      if (!stopped) update(state);
    } catch {
      if (!stopped) hidePosition('Курьердің орнын жаңарту мүмкін болмады.');
    } finally {
      if (!stopped) timer = setTimeout(poll, document.hidden ? 30000 : 8000);
    }
  }
  poll();
  window.addEventListener('pagehide', () => { stopped = true; clearTimeout(timer); });
  window.addEventListener('pageshow', (event) => { if (event.persisted && stopped) { stopped = false; poll(); } });
}
