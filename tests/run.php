<?php
/* Self-tests for the security layer. Run:  php tests/run.php     (uses a temporary private folder; touches no real data) */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('APP_ROOT', dirname(__DIR__));
$tmp = sys_get_temp_dir() . '/ailab-test-' . bin2hex(random_bytes(4)); putenv("AI_LAB_DATA=$tmp"); putenv('AI_LAB_MASTER_KEY=');
require APP_ROOT . '/app/bootstrap_cli.php';

$pass = 0; $fail = 0;
function t(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "  FAIL  $m\n"; } }
function section(string $s): void { echo "$s\n"; }

section('Strings');
t(crypto_ready(), 'encryption is ready');
$s = seal("héllo 你好 \0 binary", 'chat_messages.content');
t(crypto_sealed($s) && strpos($s, 'llo') === false, 'sealed text hides the plain text');
t(unseal($s, 'chat_messages.content') === "héllo 你好 \0 binary", 'round trip, unicode and NUL bytes');
t(unseal($s, 'chat_messages.error') === null, 'value will not open under another column name');
$bad = $s; $bad[strlen($bad) - 4] = $bad[strlen($bad) - 4] === 'A' ? 'B' : 'A';
t(unseal($bad, 'chat_messages.content') === null, 'tampered value is rejected');
t(unseal('plain text from before encryption', 'x') === 'plain text from before encryption', 'old plain text still readable');
t(seal('a', 'c') !== seal('a', 'c'), 'every value gets a fresh random IV');
t(unseal($s, 'chat_messages.content', random_bytes(32)) === null, 'wrong key is rejected');
t(db_open(db_seal_piece('one ', 'c') . db_seal_piece('two', 'c'), 'c') === 'one two', 'streamed pieces join back together');
t(db_seal(null, 'c') === null && db_open(null, 'c') === null, 'NULL stays NULL');

section('Key file');
$kf = crypto_key_file();
t(is_file($kf) && (fileperms($kf) & 0777) === 0600, 'key file exists with mode 0600');
t(strlen(crypto_master_key()) === 32, 'master key is 32 bytes');
t(!data_dir_exposed(), 'private folder is outside the project');

section('Encrypted files');
foreach ([0, 1, 4096, FS_CHUNK - 1, FS_CHUNK, FS_CHUNK + 1, FS_CHUNK * 2 + 17] as $n) {
    $plain = $n ? random_bytes($n) : ''; $p = data_path('media') . "/t$n.enc"; fs_put($p, $plain);
    t(fs_is_encrypted($p) && fs_plain_size($p) === $n, "size $n");
    t(fs_read($p) === $plain, "read all $n");
    if ($n > 100) { $a = intdiv($n, 3); $b = min($n - 1, $a + FS_CHUNK + 9); t(fs_read($p, $a, $b) === substr($plain, $a, $b - $a + 1), "range $n"); }
    if ($n >= 64) t(strpos((string)file_get_contents($p), substr($plain, 0, 32)) === false, "no plain text on disk $n");
}
$p = data_path('media') . '/t' . (FS_CHUNK * 2 + 17) . '.enc'; $b = file_get_contents($p);
file_put_contents($p, substr($b, 0, -2000)); t(fs_read($p) === null, 'cut-off file is detected');
$p = data_path('media') . '/t4096.enc'; $b = file_get_contents($p); $b[FS_HEADER + 5] = chr(ord($b[FS_HEADER + 5]) ^ 1); file_put_contents($p, $b);
t(fs_read($p) === null, 'a flipped byte is detected');

section('Web checks');
$_SERVER['HTTP_HOST'] = 'localhost:8000'; t(host_allowed(), 'localhost allowed');
$_SERVER['HTTP_HOST'] = '192.168.1.20'; t(host_allowed(), 'IP address allowed');
$_SERVER['HTTP_HOST'] = 'evil.example'; t(!host_allowed(), 'unknown host name refused');
$_SERVER['HTTP_HOST'] = 'localhost:8000'; unset($_SERVER['HTTP_SEC_FETCH_SITE']);
$_SERVER['HTTP_ORIGIN'] = 'http://localhost:8000'; t(origin_ok(), 'same origin accepted');
$_SERVER['HTTP_ORIGIN'] = 'http://localhost:9999'; t(!origin_ok(), 'other port refused');
$_SERVER['HTTP_ORIGIN'] = 'http://evil.example'; t(!origin_ok(), 'other site refused');
$_SERVER['HTTP_ORIGIN'] = ''; $_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site'; t(!origin_ok(), 'cross-site fetch refused');
t(safe_file('/x', '../etc/passwd') === '' && safe_file('/x', 'a/b') === '' && safe_file('/x', 'ok-file_1.txt') !== '', 'file names are validated');
t(!media_name_ok('../../x.jpg') && media_name_ok('20260101-101010-aabbccdd.jpg'), 'media names are validated');
try { media_check('<script>alert(1)</script>', 'jpg'); t(false, 'fake image refused'); } catch (RuntimeException $e) { t(true, 'fake image refused'); }

section('Algorithm choices');
$h = access_hash_new('correct horse battery');
t(strpos($h, '$argon2id$') === 0 && password_verify('correct horse battery', $h) && !password_verify('wrong', $h), 'access password hashes with Argon2id');
$legacy = []; $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/app', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) if ($f->isFile() && substr($f->getFilename(), -4) === '.php') {
    $src = (string)file_get_contents($f->getPathname());
    if (preg_match('/\b(md5|sha1|crc32|mt_rand|mcrypt_\w+)\s*\(|aes-\d+-(ecb|cbc)|\bdes-|[\'"]md5[\'"]|[\'"]sha1[\'"]/i', $src)) $legacy[] = $f->getFilename();
}
t(!$legacy, 'no MD5 / SHA-1 / DES / AES-ECB/CBC / mt_rand in app code' . ($legacy ? ': ' . implode(', ', $legacy) : ''));
t(in_array('aes-256-gcm', openssl_get_cipher_methods(), true), 'AES-256-GCM available');

echo "\n" . ($fail ? "FAILED: $fail failed, $pass passed" : "OK: all $pass checks passed") . "\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
