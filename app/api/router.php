<?php
/* API front door: one place that applies every check before any handler runs. */
foreach (['keys', 'plugins', 'usage', 'pipeline', 'media', 'chat', 'export'] as $f) require_once __DIR__ . '/' . $f . '.php';

const API_ROUTES = [
    // keys, accounts, models
    'config' => 'api_config', 'account' => 'api_account', 'profile' => 'api_profile', 'model' => 'api_model', 'reveal' => 'api_reveal',
    'plugin_search' => 'api_plugin_search', 'skills' => 'api_skills', 'skills_match' => 'api_skills_match',
    // usage monitor
    'usage' => 'api_usage', 'usage_reset' => 'api_usage_reset', 'usage_probe' => 'api_usage_probe',
    // build pipeline
    'run' => 'api_run', 'test' => 'api_test', 'begin' => 'api_begin', 'step' => 'api_step', 'finish' => 'api_finish', 'load' => 'api_load', 'history' => 'api_history', 'pipeline_config' => 'api_pipeline_config',
    // pictures, video, preview
    'image' => 'api_media_gen', 'video_start' => 'api_media_gen', 'video_poll' => 'api_media_gen', 'media_jpeg' => 'api_media_jpeg',
    'media' => 'api_media', 'preview_put' => 'api_preview_put', 'preview' => 'api_preview',
    // resumable chat
    'chat' => 'api_chat', 'chat_stop' => 'api_chat_stop', 'chat_stream' => 'api_chat_stream', 'chat_status' => 'api_chat_status', 'chat_history' => 'api_chat_history',
    // export and backup
    'package' => 'api_package', 'access_status' => 'api_access_status', 'access_backup' => 'api_access_backup',
];
const API_RAW = ['media', 'preview', 'chat_stream', 'package', 'access_backup'];   // replies that are not JSON

function api_dispatch(): void {
    $api = (string)($_GET['api'] ?? '');
    if (!in_array($api, API_RAW, true)) { header('Content-Type: application/json'); header('Cache-Control: no-store'); }
    if (!isset(API_ROUTES[$api])) fail(404, 'Unknown endpoint');
    if (!access_unlocked()) fail(401, 'locked', ['locked' => true]);
    if (!rate_hit('api', defined('SECURITY_RATE_API_PER_MIN') ? SECURITY_RATE_API_PER_MIN : 600, 60)) fail(429, 'Too many requests. Slow down for a minute.');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        if (!origin_ok() || !csrf_ok()) { audit('csrf_failed', ['api' => $api]); fail(403, 'bad csrf'); }
    } elseif ($method !== 'GET' && $method !== 'HEAD') fail(405, 'Method not allowed');
    $raw = (string)file_get_contents('php://input', false, null, 0, 16000001);
    if (strlen($raw) > 16000000) fail(413, 'Request too large');
    $in = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($in)) $in = [];
    try { (API_ROUTES[$api])($in); }
    catch (Throwable $e) {
        audit('api_error', ['api' => $api, 'type' => get_class($e)]);
        error_log('[ai-lab] ' . $api . ': ' . $e->getMessage());
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
        echo json_encode(['error' => 'Something went wrong on the server.' . (ini_get('display_errors') ? ' ' . $e->getMessage() : '')]);
    }
}
