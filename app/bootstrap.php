<?php
/* Start-up for every request: constants, safe PHP settings, libraries, hardened session, host check, CSRF token. */
define('APP_ROOT', dirname(__DIR__));
define('APP_DIR', __DIR__);
define('CONFIG_DIR', APP_ROOT . '/config');
define('VIEW_DIR', APP_ROOT . '/views');

// Never print PHP errors to visitors: log them instead.
ini_set('display_errors', '0'); ini_set('log_errors', '1');
mb_internal_encoding('UTF-8');

require CONFIG_DIR . '/config.php';
require CONFIG_DIR . '/security.php';
foreach (['paths', 'crypto', 'filestore', 'http', 'session', 'access'] as $f) require APP_DIR . '/security/' . $f . '.php';
ini_set('error_log', data_path('logs') . DIRECTORY_SEPARATOR . 'php-errors.log');
foreach (['accounts', 'profile_store', 'models', 'stacks', 'db', 'usage', 'skills', 'providers', 'pipeline_config', 'agents', 'pipeline', 'media'] as $f) require APP_DIR . '/lib/' . $f . '.php';
require APP_DIR . '/chat/chatstream.php';
require APP_DIR . '/backup/access_backup.php';
require APP_DIR . '/api/router.php';
require APP_DIR . '/assets.php';

if (!host_allowed()) { http_response_code(400); header('Content-Type: text/plain'); audit('host_blocked', ['host' => substr((string)($_SERVER['HTTP_HOST'] ?? ''), 0, 80)]); exit("Host not allowed. Add it to SECURITY_ALLOWED_HOSTS in config/security.php."); }
if (isset($_GET['asset'])) asset_serve((string)$_GET['asset']);   // scripts need no session
security_headers(!isset($_GET['api']));
session_boot();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
accts_init();
if (isset($_GET['api']) && in_array($_GET['api'], ['config', 'account', 'profile'], true)) register_shutdown_function('prof_save');   // keep remembered profiles in step
