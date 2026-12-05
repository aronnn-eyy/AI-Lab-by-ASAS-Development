<?php
/* AI Lab by ASAS Development: front controller. The code lives in app/, the screens in views/, the styles and scripts in assets/. */
require __DIR__ . '/app/bootstrap.php';

if (isset($_GET['api'])) { api_dispatch(); exit; }
if (($_GET['lock'] ?? '') === '1' && access_required() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { access_lock(); header('Location: ./'); exit; }
if (access_required() && !access_unlocked()) {
    $error = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_GET['unlock']) ? access_try_unlock() : '';
    if (access_unlocked()) { header('Location: ./'); exit; }
    require VIEW_DIR . '/unlock.php'; exit;
}
require VIEW_DIR . '/app.php';
