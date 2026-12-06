<?php
/* API: exporting generated sites (ZIP download or a folder in the private data folder) and the Access backup. */
function api_package(array $in): void {
    $name = trim(preg_replace('/[^a-z0-9_-]+/i', '-', (string)($in['name'] ?? '')), '-') ?: 'MyProject_001';
    $name = substr($name, 0, 60);
    $files = []; $total = 0;
    foreach (array_slice($in['files'] ?? [], 0, 60) as $f) {
        $path = str_replace('\\', '/', (string)($f['path'] ?? '')); $body = (string)($f['content'] ?? '');
        if ($path === '' || $path[0] === '/' || strpos($path, '..') !== false || !preg_match('#^[\w./-]+$#', $path) || strlen($path) > 160) continue;   // blocks zip-slip
        $total += strlen($body); if ($total > 2000000) break;
        $files[$path] = $body;
    }
    if (!$files) fail(422, 'No valid files to package');
    if (($in['output'] ?? 'zip') === 'folder') {
        // Generated sites can contain PHP. They are written OUTSIDE the AI Lab web folder, so nothing generated can ever run inside AI Lab.
        $root = data_path('exports'); $dir = $root . DIRECTORY_SEPARATOR . $name;
        foreach ($files as $pth => $b) {
            $t = $dir . '/' . $pth;
            if (!is_dir(dirname($t)) && !@mkdir(dirname($t), 0700, true)) fail(500, 'Cannot create the export folder.');
            if (@file_put_contents($t, $b, LOCK_EX) === false) fail(500, 'Cannot write the export files.');
            @chmod($t, 0600);
        }
        audit('export_folder', ['files' => count($files)]);
        echo json_encode(['saved' => $dir . DIRECTORY_SEPARATOR, 'count' => count($files)]); return;
    }
    if (!class_exists('ZipArchive')) fail(500, 'Enable extension=zip in php.ini and restart the web server');
    $tmp = tempnam(data_path('tmp'), 'zip'); $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
    foreach ($files as $pth => $b) $z->addFromString("$name/$pth", $b);
    $z->close();
    header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="' . $name . '.zip"'); header('Content-Length: ' . filesize($tmp));
    readfile($tmp); @unlink($tmp); exit;
}
function api_access_status(array $in): void { session_write_close(); echo json_encode(ab_status()); }
function api_access_backup(array $in): void { session_write_close(); audit('backup_download', ['mode' => (string)($in['mode'] ?? 'kit')]); ab_download((string)($in['mode'] ?? 'kit')); }
