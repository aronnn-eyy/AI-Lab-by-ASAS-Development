<?php
/* Web layer: security headers + Content-Security-Policy, host and origin checks, CSRF, rate limiting, audit log. */

function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); }   // never trust X-Forwarded-For here
function is_https(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443'); }

/** Appends one JSON line to the security log (no secrets, no message text). The file is rotated at 1 MB. */
function audit(string $event, array $ctx = []): void {
    try {
        $f = data_path('logs') . DIRECTORY_SEPARATOR . 'security.log';
        if (is_file($f) && filesize($f) > 1048576) @rename($f, $f . '.1');
        $line = json_encode(['t' => date('c'), 'ip' => client_ip(), 'event' => $event] + $ctx, JSON_UNESCAPED_SLASHES);
        @file_put_contents($f, $line . "\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {}
}

function csp_nonce(): string { static $n = null; return $n ??= rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='); }

/** Headers for the page and for JSON replies. */
function security_headers(bool $page): void {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Permitted-Cross-Domain-Policies: none');
    header_remove('X-Powered-By');
    if (is_https()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    if ($page) {
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" . csp_nonce() . "'; style-src 'self' 'unsafe-inline'; "
             . "img-src 'self' data: blob:; media-src 'self' blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; "
             . "object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");
        header('Cache-Control: no-store');
    }
}
/** CSP for the generated-site preview: runs in a sandbox with no network, so a generated page cannot read this app or phone home. */
function preview_headers(): void {
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: sandbox allow-scripts allow-forms allow-modals; default-src 'none'; script-src 'unsafe-inline'; "
         . "style-src 'unsafe-inline'; img-src data: blob:; font-src data:; media-src data: blob:; connect-src 'none'; frame-src 'none'; form-action 'none'; base-uri 'none'");
    header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer');
}

/** Fail with a JSON error and stop. */
function fail(int $code, string $msg, array $extra = []): void {
    if (!headers_sent()) { http_response_code($code); header('Content-Type: application/json'); }
    exit(json_encode(['error' => $msg] + $extra));
}

/** DNS-rebinding guard: only localhost, IP addresses, *.local and hosts listed in SECURITY_ALLOWED_HOSTS may reach the app. */
function host_allowed(): bool {
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $h = preg_replace('/:\d+$/', '', $h); $h = trim($h, '[]');
    if ($h === '') return false;
    if ($h === 'localhost' || filter_var($h, FILTER_VALIDATE_IP) || substr($h, -6) === '.local') return true;
    $extra = defined('SECURITY_ALLOWED_HOSTS') ? SECURITY_ALLOWED_HOSTS : [];
    $env = (string)(getenv('AI_LAB_ALLOWED_HOSTS') ?: ''); if ($env !== '') $extra = array_merge($extra, array_map('trim', explode(',', $env)));
    foreach ($extra as $x) { $x = strtolower(trim((string)$x)); if ($x === '*' || $x === $h) return true; }
    return false;
}
/** State-changing requests must come from this site (Origin / Sec-Fetch-Site), on top of the CSRF token. */
function origin_ok(): bool {
    $sf = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    if ($sf !== '' && !in_array($sf, ['same-origin', 'none'], true)) return false;
    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($o === '') return true;                       // some tools send no Origin; the CSRF token still applies
    $p = parse_url($o); if (!$p || empty($p['host'])) return false;
    $oPort = $p['port'] ?? (($p['scheme'] ?? '') === 'https' ? 443 : 80);
    $hh = (string)($_SERVER['HTTP_HOST'] ?? '');
    $host = trim((string)preg_replace('/:\d+$/', '', $hh), '[]'); $hPort = preg_match('/:(\d+)$/', $hh, $m) ? (int)$m[1] : (is_https() ? 443 : 80);
    return strtolower(trim($p['host'], '[]')) === strtolower($host) && (int)$oPort === $hPort;
}
function csrf_ok(): bool {
    $t = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
    return $t !== '' && !empty($_SESSION['csrf']) && hash_equals((string)$_SESSION['csrf'], $t);
}

/** Sliding-window limiter per client address: true = allowed. Counters live in the private data folder. */
function rate_hit(string $bucket, int $limit, int $window): bool {
    $dir = data_path('tmp' . DIRECTORY_SEPARATOR . 'rate');
    $f = $dir . DIRECTORY_SEPARATOR . hash_hmac('sha256', $bucket . '|' . client_ip(), crypto_subkey('ratelimit') ?: 'ai-lab');
    $h = @fopen($f, 'c+'); if (!$h) return true;           // never block on a storage problem
    flock($h, LOCK_EX);
    $now = time(); $keep = [];
    foreach (explode("\n", (string)stream_get_contents($h)) as $t) if ($t !== '' && $now - (int)$t < $window) $keep[] = (int)$t;
    $allowed = count($keep) < $limit;
    if ($allowed) $keep[] = $now;
    ftruncate($h, 0); rewind($h); fwrite($h, implode("\n", $keep)); flock($h, LOCK_UN); fclose($h);
    if (random_int(1, 200) === 1) foreach (glob($dir . '/*') ?: [] as $x) if (@filemtime($x) < $now - 3600) @unlink($x);
    if (!$allowed) audit('rate_limited', ['bucket' => $bucket]);
    return $allowed;
}
