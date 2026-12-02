<?php
$statsAdmin = ($_SESSION['role'] ?? '') === 'admin';
$statsTitle = match ($_SESSION['role'] ?? '') {
    'admin' => 'Өтінімдердің түсуі', 'master' => 'Маған бекітілген өтінімдер', default => 'Менің өтінімдерім',
}; ?>
<section class="repair-stats" data-repair-stats aria-labelledby="repair-stats-title">
  <div class="rs-top"><div><h2 id="repair-stats-title"><?=htmlspecialchars($statsTitle, ENT_QUOTES, 'UTF-8')?></h2>
    <p class="rs-sub">Тіркелген күні бойынша</p></div>
    <div class="rs-tools"><div class="rs-periods" role="group" aria-label="Статистика кезеңі"><button type="button" data-days="7" aria-pressed="true">7 күн</button><button type="button" data-days="30" aria-pressed="false">30 күн</button></div>
    <button class="rs-refresh" type="button" data-refresh aria-label="Статистиканы жаңарту" title="Статистиканы жаңарту"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 1 0-2 6M20 4v7h-7"/></svg></button></div>
  </div>
  <noscript><p>Күндер бойынша диаграмманы көру үшін браузерде JavaScript қосыңыз.</p></noscript>
  <p class="rs-message" data-message role="status">Статистика жүктелуде…</p>
  <div data-stats-content hidden>
    <div class="rs-visuals <?=$statsAdmin ? 'rs-admin' : ''?>">
      <div class="rs-trend"><div class="rs-summary"><strong data-total></strong><span>өтінім</span><span data-date-range></span></div>
        <div class="rs-chart"><span class="rs-axis" aria-hidden="true"><span data-max></span><span>0</span></span><div class="rs-bars" role="group" aria-label="Күн сайын түскен өтінімдер" data-bars></div></div>
        <div class="rs-chart-caption"><span data-first></span><span class="rs-day" data-current></span><span data-last></span></div>
      </div>
      <?php if (!$statsAdmin): ?><div class="rs-mix"><h3>Осы кезеңдегі күйі</h3><div class="rs-mix-body"><div class="rs-ring" data-mix-ring aria-hidden="true"><div></div></div><ul class="rs-key">
        <li><span>Жаңа</span><strong data-state="new">0</strong></li><li><span>Өзге күйлер</span><strong data-state="other">0</strong></li><li><span>Аяқталған</span><strong data-state="done">0</strong></li></ul></div></div><?php endif ?>
    </div>
    <div class="rs-bottom"><details><summary>Күндер кестесі</summary><div class="rs-table-wrap"><table><caption>Күні бойынша өтінім саны</caption><thead><tr><th scope="col">Күні</th><th scope="col">Өтінім саны</th></tr></thead><tbody data-table></tbody></table></div></details><span class="rs-updated" data-updated></span></div>
  </div>
</section>
