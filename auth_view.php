<?php
if (!isset($authRegister)) { http_response_code(404); exit; }
$title = $authRegister ? 'Аккаунт ашу' : 'Жүйеге кіру';
$escape = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$old = static fn($name) => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
if (!$authRegister) { require_once __DIR__.'/desktop_assets/carousel.php'; }
?>
<!doctype html>
<html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $title ?> · RepairPro</title>
<link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/auth.css">
<?php if (!$authRegister): ?><link rel="stylesheet" href="desktop_assets/carousel.css"><script defer src="desktop_assets/carousel.js"></script><?php endif; ?>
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
    <nav class="auth-nav"><span><?= $authRegister ? 'Аккаунтыңыз бар ма?' : 'Алғаш рет кіріп тұрсыз ба?' ?></span>
      <a href="<?= $authRegister ? 'login2.php' : 'register.php' ?>"><?= $authRegister ? 'Кіру' : 'Тіркелу' ?> ↗</a></nav>
    <div class="auth-body"><h1><?= $title ?></h1>
    <?php if (!empty($error)): ?><p role="alert" class="auth-error"><?= $escape($error) ?></p><?php endif; ?>
    <?php if (!empty($success)): ?><p role="status" class="auth-ok"><?= $escape($success) ?><br><a href="login2.php">Кабинетке кіру →</a></p>
    <?php else: ?>
    <form method="post">
      <div class="auth-fields">
      <?php if ($authRegister): ?><label>Аты-жөніңіз<input name="full_name" autocomplete="name" required maxlength="100" value="<?= $escape($old('full_name')) ?>"></label><?php endif; ?>
      <label>Электрондық пошта<input type="email" name="email" autocomplete="<?= $authRegister ? 'email' : 'username' ?>" placeholder="aty@example.kz" required value="<?= $escape($old('email')) ?>"></label>
      <?php if ($authRegister): ?><label>Телефон нөмірі<input type="tel" name="phone" autocomplete="tel" placeholder="+7 700 000 00 00" value="<?= $escape($old('phone')) ?>"></label><?php endif; ?>
      <label for="auth-password">Құпиясөз</label><div class="pass" style="margin-top:-12px"><input id="auth-password" type="password" name="password" autocomplete="<?= $authRegister ? 'new-password' : 'current-password' ?>" required><button hidden type="button" class="reveal" aria-controls="auth-password" aria-pressed="false">Көрсету</button></div>
      <?php if ($authRegister): ?><label>Аккаунт түрі<select name="role"><option value="client">Клиент</option><option value="master" <?= $old('role') === 'master' ? 'selected' : '' ?>>Шебер</option></select></label><?php endif; ?>
      </div>
      <button class="auth-submit" type="submit"><?= $authRegister ? 'Тіркелу' : 'Кіру' ?><span aria-hidden="true">→</span></button>
    </form><?php endif; ?></div>
    <footer class="auth-help"><a href="docs/RepairPro-guide.docx" download>RepairPro нұсқаулығы <span>DOCX ↓</span></a></footer>
  </section>
</main></body></html>
