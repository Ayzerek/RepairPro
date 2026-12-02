<?php
function rpStaffIcon(string $name, string $class = ''): string
{
    return '<svg class="staff-icon ' . htmlspecialchars($class, ENT_QUOTES) . '" aria-hidden="true" focusable="false" viewBox="0 0 24 24"><use href="desktop_assets/staff-icons.svg#' . rawurlencode($name) . '"></use></svg>';
}

function rpStaffSidebar(array $groups, string $current, string $home, string $roleLabel, string $exitLink, string $exitLabel): void
{ ?>
  <aside class="staff-side">
    <div class="staff-brand-row"><a class="staff-brand" href="<?=htmlspecialchars($home, ENT_QUOTES)?>"><span class="rp-symbol" aria-hidden="true"></span><span class="rp-wordmark">RepairPro</span></a>
      <button type="button" class="staff-menu-btn" aria-controls="staff-menu" aria-expanded="false" aria-label="Мәзірді ашу"><?=rpStaffIcon('menu')?></button></div>
    <div class="staff-side-body" id="staff-menu"><nav class="staff-nav" aria-label="<?=htmlspecialchars($roleLabel, ENT_QUOTES)?>">
      <?php foreach ($groups as $label=>$links): ?>
      <div class="staff-nav-group"><p><?=htmlspecialchars($label, ENT_QUOTES)?></p>
        <?php foreach ($links as $item): [$key, $text, $href, $icon] = $item; ?>
        <a href="<?=htmlspecialchars($href, ENT_QUOTES)?>" <?=$key === $current ? 'aria-current="page"' : ''?>><?=rpStaffIcon($icon)?><span><?=htmlspecialchars($text, ENT_QUOTES)?></span></a>
        <?php endforeach ?>
      </div><?php endforeach ?>
    </nav>
    <div class="staff-side-foot"><span class="staff-role"><?=rpStaffIcon('user')?> <?=htmlspecialchars($roleLabel, ENT_QUOTES)?></span><a href="<?=htmlspecialchars($exitLink, ENT_QUOTES)?>"><?=rpStaffIcon($exitLabel === 'Шығу' ? 'logout' : 'back')?> <?=htmlspecialchars($exitLabel, ENT_QUOTES)?></a></div>
    </div>
  </aside>
<?php }
