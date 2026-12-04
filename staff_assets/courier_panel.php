<?php
// Included only after the staff request and its private courier state have been authorized.
if (!isset($courier, $id, $csrf) || !is_array($courier)) return;
$canIssue = !empty($courier['can_issue']);
$invite = $courier['invite_token'] ?? null;
$route = serviceLink(['view'=>'courier']);
$eventLabels = [
    'requested'=>'Курьер сұралды','assigned'=>'Курьер тағайындалды','picked_up'=>'Клиент құрылғыны берді',
    'delivered'=>'Сервиске жеткізілді','received'=>'Сервис құрылғыны қабылдады','cancelled'=>'Курьер шақыруы тоқтатылды',
    'sharing_started'=>'Орналасқан жерді бөлісу басталды','sharing_stopped'=>'Орналасқан жерді бөлісу тоқтатылды',
    'invite_issued'=>'Курьер сілтемесі берілді','invite_revoked'=>'Курьер сілтемесі қайтарылды',
    'pickup_reopened'=>'Құрылғыны алып кету қайта ашылды'
];
$actorLabels = ['admin'=>'Әкімші','master'=>'Шебер','courier'=>'Курьер','client'=>'Клиент','system'=>'Жүйе'];
?>
<?php if ($canIssue): ?>
<section class="box" id="courier-invitation"><h2>Курьерге сілтеме беру</h2>
  <?php if ($invite): require_once dirname(__DIR__).'/courier_url.php'; $inviteUrl = repairCourierUrl($invite); ?>
    <label class="field">Жеке сілтеме<input id="courier-invite-link" data-invite-link type="text" readonly value="<?=e($inviteUrl)?>"></label>
    <div class="row"><button class="secondary" data-copy-invite type="button">Сілтемені көшіру</button><span class="hint" data-copy-result role="status"></span></div>
    <p class="hint gap">Жарамдылық мерзімі · <?=e($courier['invite_until'])?></p>
  <?php endif ?>
  <div class="row gap">
    <form method="post" action="<?=e($route)?>" <?=$invite ? 'onsubmit="return confirm(\'Бұрынғы сілтеме өшіріледі. Жаңа сілтеме жасайсыз ба?\')"' : ''?>><?php hiddenFields($csrf,'invite',$id); ?><button><?=$invite ? 'Сілтемені жаңарту' : 'Жеке сілтеме жасау'?></button></form>
    <?php if ($invite): ?><form method="post" action="<?=e($route)?>" onsubmit="return confirm('Курьердің кіруін және орналасқан жерін бөлісуін тоқтатасыз ба?')"><?php hiddenFields($csrf,'revoke_invite',$id); ?><button class="danger-btn">Сілтемені қайтарып алу</button></form><?php endif ?>
  </div>
  <?php if ($courier['courier_status'] === 'assigned'): ?><p class="hint gap">Курьер сілтемені ашып, құрылғыны алған кезде клиент берген растау кодын енгізеді.</p><?php endif ?>
</section>
<?php else: ?>
<section class="box" id="courier-invitation"><h2>Курьердің шақыру сілтемесі</h2>
  <?php if ($courier['courier_status'] === 'requested' && !empty($r['payment_required']) && empty($r['accepted_at'])): ?>
    <p>Әкімші банк төлемін растаған соң курьерді тағайындап, шақыру сілтемесін жасай аласыз.</p>
  <?php elseif ($courier['courier_status'] === 'requested'): ?>
    <p>Осы өтінімде «Курьерді тағайындау» түймесін басыңыз. Содан кейін жеке сілтеме жасай аласыз.</p>
  <?php else: ?>
    <p>Осы өтінімнің қазіргі күйінде алып кету сілтемесі жабық. Жеткізу тарихында бұрынғы әрекеттер көрсетіледі.</p>
  <?php endif ?>
</section>
<?php endif ?>
<?php if ($canIssue): $point=$courier['location']; ?>
<section class="box"><h2>Курьердің орналасқан жері</h2>
  <div class="rp-courier-map" data-rp-map data-map-url="<?=e(serviceLink(['tracking'=>1,'id'=>$id]))?>" data-lat="<?=e($point['lat'] ?? '')?>" data-lon="<?=e($point['lon'] ?? '')?>" data-accuracy="<?=e($point['accuracy'] ?? '')?>"></div>
</section>
<?php endif ?>
<?php if ($courier['events']): ?>
<section class="box"><h2>Жеткізу тарихы</h2><ol class="courier-history">
  <?php foreach (array_reverse($courier['events']) as $event): ?><li><div><strong><?=e($eventLabels[$event['event']] ?? $event['event'])?></strong><span><?=e($actorLabels[$event['actor']] ?? $event['actor'])?></span></div><time><?=e($event['at'])?></time></li><?php endforeach ?>
</ol></section>
<?php endif ?>
