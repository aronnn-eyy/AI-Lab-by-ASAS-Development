<?php
/*
 * Script bundle. The scripts are kept as small files in assets/js (so they are easy to read and edit) but the browser needs them as ONE
 * classic script, because the code was written to call functions defined further down. This joins them in file-name order and serves the
 * result with a content hash in the URL (cache for a year, refreshed automatically after any edit). Files 01-12 are the app, 13+ run after the footer.
 */
function asset_files(string $group): array {
    $all = glob(APP_ROOT . '/assets/js/*.js') ?: []; sort($all);
    return array_values(array_filter($all, fn($f) => ($group === 'extras') === ((int)basename($f) >= 13)));
}
function asset_version(string $group): string {
    $h = '';
    foreach (asset_files($group) as $f) $h .= basename($f) . filemtime($f) . filesize($f);
    return substr(hash('sha256', $h), 0, 12);
}
function asset_url(string $group): string { return '?asset=' . $group . '&v=' . asset_version($group); }
function asset_serve(string $group): void {
    if (!in_array($group, ['app', 'extras'], true)) { http_response_code(404); exit; }
    $v = asset_version($group); $etag = '"' . $v . '"';
    header('Content-Type: application/javascript; charset=utf-8'); header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=31536000, immutable'); header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
    foreach (asset_files($group) as $f) { echo "/* " . basename($f) . " */\n"; readfile($f); echo "\n"; }
    exit;
}
