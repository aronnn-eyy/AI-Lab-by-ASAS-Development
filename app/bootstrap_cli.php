<?php
/* Start-up for command-line tools and tests: same libraries as the web app, no session, no headers. */
if (!defined('APP_ROOT')) define('APP_ROOT', dirname(__DIR__));
define('APP_DIR', __DIR__); define('CONFIG_DIR', APP_ROOT . '/config'); define('VIEW_DIR', APP_ROOT . '/views');
require CONFIG_DIR . '/config.php'; require CONFIG_DIR . '/security.php';
foreach (['paths', 'crypto', 'filestore', 'http', 'access'] as $f) require APP_DIR . '/security/' . $f . '.php';
foreach (['accounts', 'profile_store', 'models', 'stacks', 'db', 'usage', 'skills', 'providers', 'pipeline_config', 'agents', 'pipeline', 'media'] as $f) require APP_DIR . '/lib/' . $f . '.php';
require APP_DIR . '/chat/chatstream.php'; require APP_DIR . '/backup/access_backup.php';
