<?php
if (!isset($authRegister)) { http_response_code(404); exit; }
$title = $authRegister ? 'Аккаунт ашу' : 'Жүйеге кіру';
$masterPortal = !$authRegister && ($portal ?? null) === 'master';
$escape = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$old = static fn($name) => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
if (!$authRegister) {
    require_once __DIR__.'/desktop_assets/carousel.php';
    require_once __DIR__.'/courier_url.php';
    $courierEntry = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        ? 'courier_track.php' : repairCourierEntryUrl();
}
?>
<!doctype html>
<html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $title ?> · RepairPro</title>
<link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/auth.css?v=3">
<?php if (!$authRegister): ?><link rel="stylesheet" href="desktop_assets/carousel.css?v=2"><script defer src="desktop_assets/carousel.js?v=2"></script><?php endif; ?>
<script defer src="desktop_assets/auth.js"></script></head>
<body><main class="auth-shell <?= $authRegister ? 'register' : '' ?>">
  <?php if (!$authRegister): rpServiceCarousel(true); else: ?>
  <aside class="workshop" aria-label="RepairPro жөндеу орталығы">
    <img src="desktop_assets/workbench.webp" alt="" fetchpriority="high">
    <div class="rp-wordmark"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</div>
    <p class="workshop-caption">Құрылғыларды<br><span>жөндеу орталығы</span></p>
  </aside>
  <?php endif; ?>
  <section class="auth-panel">
    <?php if (!$masterPortal): ?>
    <nav class="auth-nav" aria-label="Аккаунт"><span><?= $authRegister ? 'Аккаунтыңыз бар ма?' : 'Алғаш рет кіріп тұрсыз ба?' ?></span>
      <a href="<?= $authRegister ? 'login2.php' : 'register.php' ?>"><?= $authRegister ? 'Кіру' : 'Тіркелу' ?> ↗</a></nav>
    <?php endif; ?>
    <div class="auth-body"><h1><?= $title ?></h1>
    <?php if (!$authRegister): ?>
    <nav class="auth-portals" aria-label="Кіру бөлімдері">
      <a href="login2.php?portal=client"<?= ($portal ?? null) === 'client' ? ' aria-current="page"' : '' ?>>Клиент</a>
      <a href="login2.php?portal=master"<?= $masterPortal ? ' aria-current="page"' : '' ?>>Шебер</a>
      <a href="<?= $escape($courierEntry) ?>">Курьер</a>
    </nav>
    <p class="auth-portal-help" id="portal-help"><?=
      match ($portal ?? null) {
          'master' => 'Жөндеу тапсырмаларын көру үшін шебер аккаунтыңызбен кіріңіз.',
          'client' => 'Жөндеуге жазылу және өтінімдеріңізді көру үшін кіріңіз.',
          default => 'Кабинетіңізді таңдаңыз немесе аккаунтыңызбен кіріңіз.',
      } ?></p>
    <?php endif; ?>
    <?php if (!empty($error)): ?><p role="alert" class="auth-error"><?= $escape($error) ?></p><?php endif; ?>
    <?php if (!empty($success)): ?><p role="status" class="auth-ok"><?= $escape($success) ?><br><a href="login2.php">Кабинетке кіру →</a></p>
    <?php else: ?>
    <form method="post"<?= !$authRegister ? ' aria-describedby="portal-help"' : '' ?>>
      <div class="auth-fields">
      <?php if ($authRegister): ?><label>Аты-жөніңіз<input name="full_name" autocomplete="name" required maxlength="100" value="<?= $escape($old('full_name')) ?>"></label><?php endif; ?>
      <label>Электрондық пошта<input type="email" name="email" autocomplete="<?= $authRegister ? 'email' : 'username' ?>" placeholder="aty@example.kz" required value="<?= $escape($old('email')) ?>"></label>
      <?php if ($authRegister): ?><label>Телефон нөмірі<input type="tel" name="phone" autocomplete="tel" placeholder="+7 700 000 00 00" value="<?= $escape($old('phone')) ?>"></label><?php endif; ?>
      <label for="auth-password">Құпиясөз</label><div class="pass" style="margin-top:-12px"><input id="auth-password" type="password" name="password" autocomplete="<?= $authRegister ? 'new-password' : 'current-password' ?>" required><button hidden type="button" class="reveal" aria-controls="auth-password" aria-pressed="false">Көрсету</button></div>
      </div>
      <button class="auth-submit" type="submit"><?= $authRegister ? 'Тіркелу' : 'Кіру' ?><span aria-hidden="true">→</span></button>
    </form><?php endif; ?></div>
    <footer class="auth-help"><a href="docs/RepairPro-guide.docx" download>RepairPro нұсқаулығы <span>DOCX ↓</span></a></footer>
  </section>
</main></body></html>
