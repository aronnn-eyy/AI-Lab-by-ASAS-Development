<?php
/*
 * Router for PHP's built-in web server. Start AI Lab with:
 *     php -S localhost:8000 router.php
 * The built-in server ignores .htaccess, so this file does the same job: only the app page and the public files in assets/ can be fetched.
 * Source code, config, views, database files, docs and everything else answer 404.
 */
$path = rawurldecode((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
if ($path === '/' || $path === '/index.php') { require __DIR__ . '/index.php'; return true; }
if (strpos($path, "\0") === false && strpos($path, '..') === false && strncmp($path, '/assets/', 8) === 0
    && is_file(__DIR__ . $path) && !preg_match('/\.(php|phtml|phar|sql|log|env|ini)$/i', $path)) return false;   // serve the static file
http_response_code(404);
header('Content-Type: text/plain');
echo 'Not found';
return true;
