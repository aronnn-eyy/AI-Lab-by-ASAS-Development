<?php /* The main screen. Styles in assets/css, scripts in assets/js, HTML pieces in views/partials. */ ?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=0.9, minimum-scale=0.9, maximum-scale=0.9, user-scalable=no, viewport-fit=cover, interactive-widget=resizes-content">
<title>AI Lab by ASAS Development</title>
<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)"><meta name="theme-color" content="#272727" media="(prefers-color-scheme: dark)">
<link rel="icon" type="image/png" href="assets/img/favicon.png">
<link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css">
<link rel="stylesheet" href="assets/css/01-base.css">
<link rel="stylesheet" href="assets/css/02-api-keys.css">
<link rel="stylesheet" href="assets/css/03-usage.css">
<link rel="stylesheet" href="assets/css/04-preview.css">
<link rel="stylesheet" href="assets/css/05-chat.css">
<link rel="stylesheet" href="assets/css/06-drawer-sheets.css">
<link rel="stylesheet" href="assets/css/07-motion.css">
<link rel="stylesheet" href="assets/css/08-sidebar-menus.css">
<link rel="stylesheet" href="assets/css/09-composer-theme.css">
<link rel="stylesheet" href="assets/css/10-mobile-settings.css">
<link rel="stylesheet" href="assets/css/11-polish.css">
<link rel="stylesheet" href="assets/css/12-usage-polish.css">
<link rel="stylesheet" href="assets/css/13-white-on-blue.css">
<link rel="stylesheet" href="assets/css/14-logo-loader.css">
<link rel="stylesheet" href="assets/css/15-output-toolbar.css">
<link rel="stylesheet" href="assets/css/16-package-card.css">
<link rel="stylesheet" href="assets/css/17-pipeline-studio.css">
<link rel="stylesheet" href="assets/css/18-office.css">
</head><body>
<?php foreach (['header', 'sidebar', 'chat', 'output', 'dialogs-build', 'dialogs-settings', 'footer'] as $p) require VIEW_DIR . '/partials/' . $p . '.php'; ?>
<?php /* The only inline script: values from the server. Everything else is loaded from assets/js (the page allows no other inline script). */ ?>
<script nonce="<?= csp_nonce() ?>">
const PIPE=<?= json_encode(pipe_public()) ?>;const STACKS=<?= json_encode(stacks()) ?>;const TG=<?= json_encode(targets()) ?>;const CSRF=<?= json_encode($_SESSION['csrf']) ?>;const DEMO=false;let KS=<?= json_encode(key_state()) ?>;let HAS=KS.has;const MC=<?= json_encode(MODEL_CATALOG) ?>,MDEF=<?= json_encode(MODELS) ?>;
</script>
<script src="<?= asset_url('app') ?>"></script>
<script src="<?= asset_url('extras') ?>"></script>
</body></html>
