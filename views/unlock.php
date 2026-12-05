<?php /* Shown instead of the app when an access password is set (config/security.php). */ ?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI Lab: locked</title><link rel="icon" type="image/png" href="assets/img/favicon.png">
<link rel="stylesheet" href="assets/css/unlock.css"></head><body>
<form class="box" method="post" action="?unlock=1" autocomplete="off">
  <img src="assets/img/asas-icon.png" alt="" width="56" height="56">
  <h1>AI Lab is locked</h1>
  <p>Enter the access password to continue.</p>
  <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)$_SESSION['csrf'], ENT_QUOTES) ?>">
  <input type="password" name="password" placeholder="Password" autofocus required maxlength="500" autocomplete="current-password">
  <?php if (!empty($error)): ?><div class="err" role="alert"><?= htmlspecialchars($error, ENT_QUOTES) ?></div><?php endif; ?>
  <button type="submit">Unlock</button>
</form></body></html>
