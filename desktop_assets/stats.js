(() => {
  const root = document.querySelector('[data-repair-stats]');
  if (!root) return;
  const find = selector => root.querySelector(selector);
  const content = find('[data-stats-content]');
  const notice = find('[data-message]');
  const bars = find('[data-bars]');
  const remoteRing = document.querySelector('[data-stats-admin-ring]');
  const months = ['қаңтар','ақпан','наурыз','сәуір','мамыр','маусым','шілде','тамыз','қыркүйек','қазан','қараша','желтоқсан'];
  const shortMonths = ['қаң.','ақп.','нау.','сәу.','мам.','мау.','шіл.','там.','қыр.','қаз.','қар.','жел.'];
  const timeFormat = new Intl.DateTimeFormat('kk-KZ', {hour:'2-digit', minute:'2-digit', second:'2-digit', timeZone:'Asia/Almaty'});
  function dayLabel(date, full = false) {
    const [year, month, day] = date.split('-').map(Number);
    return full ? day+' '+months[month-1]+' '+year : day+' '+shortMonths[month-1];
  }
  let period = 7, request, pending = false, stopped = false, selectedDay, previousSeries;

  function selectBar(button) {
    const current = bars.querySelector('[tabindex="0"]');
    if (current) current.tabIndex = -1;
    button.tabIndex = 0;
    selectedDay = button.dataset.date;
    find('[data-current]').textContent = button.getAttribute('aria-label');
  }
  function drawSeries(entries) {
    const signature = JSON.stringify(entries);
    if (signature === previousSeries) return;
    const focusWasInside = bars.contains(document.activeElement);
    const peak = Math.max(1, ...entries.map(([,n]) => n));
    find('[data-max]').textContent = peak;
    find('[data-first]').textContent = dayLabel(entries[0][0]);
    find('[data-last]').textContent = dayLabel(entries.at(-1)[0]);
    const plot = document.createDocumentFragment(), rows = document.createDocumentFragment();
    for (const [day, n] of entries) {
      const b = document.createElement('button');
      const label = dayLabel(day);
      b.type = 'button';
      b.className = 'rs-bar';
      b.tabIndex = -1;
      b.dataset.date = day;
      b.dataset.empty = String(!n);
      b.style.setProperty('--height', (n*100/peak)+'%');
      b.setAttribute('aria-label', label+' · '+n+' өтінім');
      b.title = b.getAttribute('aria-label');
      plot.append(b);
      const row = document.createElement('tr');
      const heading = document.createElement('th'), count = document.createElement('td');
      heading.scope = 'row';
      heading.textContent = dayLabel(day, true);
      count.textContent = n;
      row.append(heading, count);
      rows.append(row);
    }
    bars.replaceChildren(plot);
    find('[data-table]').replaceChildren(rows);
    const chosen = [...bars.children].find(b => b.dataset.date === selectedDay) || bars.lastElementChild;
    selectBar(chosen);
    if (focusWasInside) chosen.focus({preventScroll:true});
    previousSeries = signature;
  }
  function updateRing(ring, data) {
    const first = data.total ? data.states.new * 100 / data.total : 0;
    const second = data.total ? (data.states.new + data.states.other) * 100 / data.total : 0;
    ring.style.setProperty('--new-end', first+'%');
    ring.style.setProperty('--active-end', second+'%');
    ring.classList.toggle('none', !data.total);
  }
  async function refresh(force = false) {
    if (stopped || document.hidden || (pending && !force)) return;
    request?.abort();
    const active = new AbortController();
    request = active;
    pending = true;
    try {
      const response = await fetch('stats_data.php?days='+period, {credentials:'same-origin', cache:'no-store', signal:active.signal, headers:{Accept:'application/json'}});
      if (active !== request) return;
      if (response.status === 401 || response.status === 403) {
        stopped = true;
        content.hidden = true;
        if (remoteRing) remoteRing.hidden = true;
        throw new Error('Сессия аяқталды. Кабинетке қайта кіріңіз.');
      }
      if (!response.ok) throw new Error('Статистиканы жаңарту мүмкін болмады. Қайталап көріңіз.');
      const data = await response.json();
      if (active !== request || data.days !== period) return;
      const entries = Object.entries(data.series);
      drawSeries(entries);
      find('[data-total]').textContent = data.total;
      find('[data-date-range]').textContent = dayLabel(entries[0][0])+' – '+dayLabel(entries.at(-1)[0]);
      const ring = remoteRing?.querySelector('.status-ring') || find('[data-mix-ring]');
      if (ring) updateRing(ring, data);
      const key = remoteRing || root;
      for (const [state, n] of Object.entries(data.states)) {
        const output = key.querySelector('[data-state="'+state+'"]');
        if (output) output.textContent = n;
      }
      if (remoteRing) {
        remoteRing.querySelector('.status-ring strong').textContent = data.total;
        remoteRing.querySelector('.status-ring small').textContent = period+' күнде';
        remoteRing.hidden = false;
      }
      find('[data-updated]').textContent = 'Жаңартылды '+timeFormat.format(new Date(data.updated_at));
      content.hidden = false;
      notice.textContent = '';
    } catch (error) {
      if (active === request && error.name !== 'AbortError') {
        notice.textContent = error instanceof TypeError ? 'Сервермен байланыс үзілді. Қайта жаңартыңыз.' : error.message;
      }
    } finally {
      if (active === request) pending = false;
    }
  }
  bars.addEventListener('focusin', e => { if (e.target.matches('button')) selectBar(e.target); });
  bars.addEventListener('click', e => { if (e.target.matches('button')) selectBar(e.target); });
  bars.addEventListener('keydown', e => {
    if (!e.target.matches('button')) return;
    const target = {ArrowLeft:e.target.previousElementSibling, ArrowRight:e.target.nextElementSibling, Home:bars.firstElementChild, End:bars.lastElementChild}[e.key];
    if (target) { e.preventDefault(); target.focus(); }
  });
  for (const button of root.querySelectorAll('[data-days]')) button.addEventListener('click', () => {
    const next = Number(button.dataset.days);
    if (next === period) return;
    period = next;
    selectedDay = null;
    content.hidden = true;
    if (remoteRing) remoteRing.hidden = true;
    notice.textContent = 'Статистика жүктелуде…';
    for (const b of root.querySelectorAll('[data-days]')) b.setAttribute('aria-pressed', String(b === button));
    refresh(true);
  });
  find('[data-refresh]').addEventListener('click', () => refresh(true));
  setInterval(() => refresh(), 30000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
  window.addEventListener('focus', () => refresh());
  window.addEventListener('pageshow', event => { if (event.persisted) { stopped = false; refresh(true); } });
  refresh();
})();
