<?php
/*
 * Private data folder.
 * Everything the app stores (encryption key, pictures, usage log, exports, sessions, logs) lives in ONE folder that is
 * OUTSIDE the web folder:   ~/.ai-lab   (Windows: C:\Users\<you>\.ai-lab).   Override with the AI_LAB_DATA environment variable.
 * Nothing in this folder is ever served by the web server; pictures are only reachable through ?api=media, which decrypts them for the signed-in session.
 */
function data_dir(): string {
    static $d = null;
    if ($d !== null) return $d;
    $e = (string)(getenv('AI_LAB_DATA') ?: '');
    if ($e === '') {
        $h = (string)(getenv('HOME') ?: (getenv('USERPROFILE') ?: ''));
        $e = $h !== '' ? rtrim($h, '/\\') . DIRECTORY_SEPARATOR . '.ai-lab' : dirname(APP_ROOT) . DIRECTORY_SEPARATOR . '.ai-lab-data';
    }
    return $d = rtrim($e, '/\\');
}
/** A sub-folder of the data folder (created private, mode 0700, with a deny-all guard for Apache). */
function data_path(string $sub = '', bool $make = true): string {
    $base = data_dir();
    $p = $sub === '' ? $base : $base . DIRECTORY_SEPARATOR . trim($sub, '/\\');
    if ($make && !is_dir($p)) { @mkdir($p, 0700, true); @chmod($p, 0700); }
    if ($make && is_dir($base) && !is_file($base . DIRECTORY_SEPARATOR . '.htaccess')) data_guard($base);
    return $p;
}
/** If the data folder was ever placed inside the web root, these files keep Apache (and humans listing folders) out. */
function data_guard(string $dir): void {
    @file_put_contents($dir . DIRECTORY_SEPARATOR . '.htaccess', "# AI Lab private data. Never serve.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\nOptions -Indexes\n");
    @file_put_contents($dir . DIRECTORY_SEPARATOR . 'index.html', '');
}
/** True when the data folder sits inside the project or the web server's document root (not recommended). */
function data_dir_exposed(): bool {
    $d = @realpath(data_dir()); if ($d === false) $d = data_dir();
    $d = str_replace('\\', '/', $d);
    $roots = [str_replace('\\', '/', (string)APP_ROOT)];
    if (!empty($_SERVER['DOCUMENT_ROOT'])) $roots[] = str_replace('\\', '/', (string)@realpath($_SERVER['DOCUMENT_ROOT']));
    foreach ($roots as $r) if ($r !== '' && ($d === $r || strpos($d . '/', rtrim($r, '/') . '/') === 0)) return true;
    return false;
}
/** Joins a base folder and an untrusted file name; returns '' unless the name is a plain file name (no folders, no dots tricks). */
function safe_file(string $base, string $name, string $pattern = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$/'): string {
    if (!preg_match($pattern, $name) || strpos($name, '..') !== false) return '';
    return rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $name;
}
/** Writes a file atomically (temp file in the same folder, then rename) with owner-only permissions. */
function atomic_write(string $path, string $bytes, int $mode = 0600): bool {
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $bytes, LOCK_EX) === false) { @unlink($tmp); return false; }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}
