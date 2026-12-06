<?php
/*
 * Encryption at rest (AES-256-GCM, authenticated).
 *   master key  ->  HKDF-SHA256  ->  one sub-key per purpose ('db', 'file', 'session')
 * Text stored in MySQL is sealed as   enc1:<base64( 0x01 | key-id(4) | iv(12) | tag(16) | ciphertext )>
 * The "context" string (for example chat_messages.content) is authenticated too, so a value copied into another column fails to open.
 * Where the master key comes from (first match):
 *   1. environment variable AI_LAB_MASTER_KEY   (base64 or 64 hex characters = 32 bytes)
 *   2. the file  <data folder>/keys/master.key   (created on first use, mode 0600)
 * It is never stored in the project folder, the database, or a backup of either.
 */
const ENC_PREFIX = 'enc1:';
const ENC_KEYFILE_TAG = 'ailab-master-key-v1:';

function crypto_available(): bool {
    static $ok = null;
    return $ok ??= function_exists('openssl_encrypt') && function_exists('hash_hkdf') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
}
function crypto_enabled(): bool { return !defined('SECURITY_ENCRYPT') || SECURITY_ENCRYPT; }
function crypto_key_file(): string { return data_path('keys') . DIRECTORY_SEPARATOR . 'master.key'; }
function crypto_parse_key(string $s): string {
    $s = trim($s);
    if (strpos($s, ENC_KEYFILE_TAG) === 0) $s = substr($s, strlen(ENC_KEYFILE_TAG));
    if (preg_match('/^[0-9a-fA-F]{64}$/', $s)) return hex2bin($s);
    $b = base64_decode($s, true);
    return ($b !== false && strlen($b) === 32) ? $b : '';
}
/** 32 raw bytes, or '' when no key exists and none could be created. */
function crypto_master_key(bool $create = true): string {
    static $k = null;
    if ($k !== null && $k !== '') return $k;
    $env = (string)(getenv('AI_LAB_MASTER_KEY') ?: '');
    if ($env !== '') return $k = crypto_parse_key($env);
    $f = crypto_key_file();
    if (is_file($f)) return $k = crypto_parse_key((string)@file_get_contents($f));
    if (!$create || !crypto_available()) return '';
    $new = random_bytes(32);
    $h = @fopen($f, 'xb');                       // 'x' = fail if another request created it a moment ago
    if ($h === false) return $k = crypto_parse_key((string)@file_get_contents($f));
    fwrite($h, ENC_KEYFILE_TAG . base64_encode($new) . "\n"); fclose($h); @chmod($f, 0600);
    return $k = $new;
}
function crypto_key_id(string $master): string { return substr(hash('sha256', 'kid' . $master, true), 0, 4); }
function crypto_subkey(string $purpose, ?string $master = null, string $salt = ''): string {
    $m = $master ?? crypto_master_key();
    return $m === '' ? '' : hash_hkdf('sha256', $m, 32, 'ai-lab/' . $purpose, $salt);
}
/** Is encryption usable right now? (cipher present, key present or creatable) */
function crypto_ready(): bool { return crypto_available() && crypto_master_key() !== ''; }
/** Throws a readable error when a document or picture would have to be stored without encryption. */
function crypto_require(): void {
    if (!crypto_enabled()) return;
    if (!crypto_available()) throw new RuntimeException('Encryption needs the PHP openssl extension. Enable extension=openssl in php.ini and restart.');
    if (crypto_master_key() === '') throw new RuntimeException('The encryption key could not be created. Make the folder ' . data_dir() . ' writable, or set AI_LAB_MASTER_KEY.');
}
function crypto_sealed(string $s): bool { return strncmp($s, ENC_PREFIX, strlen(ENC_PREFIX)) === 0; }

/** Encrypts a string. $ctx names what it is (table.column) and is authenticated. */
function seal(string $plain, string $ctx, ?string $master = null): string {
    if (!crypto_enabled()) return $plain;
    crypto_require();
    $m = $master ?? crypto_master_key();
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', crypto_subkey('db', $m), OPENSSL_RAW_DATA, $iv, $tag, $ctx, 16);
    if ($ct === false) throw new RuntimeException('Encryption failed.');
    return ENC_PREFIX . base64_encode("\x01" . crypto_key_id($m) . $iv . $tag . $ct);
}
/** Decrypts one sealed value. Returns null when it is sealed but cannot be opened (wrong key, tampered, wrong column). Plain text passes through (data saved before encryption was added). */
function unseal(string $s, string $ctx, ?string $master = null): ?string {
    if (!crypto_sealed($s)) return $s;
    $raw = base64_decode(substr($s, strlen(ENC_PREFIX)), true);
    if ($raw === false || strlen($raw) < 33 || $raw[0] !== "\x01") return null;
    $m = $master ?? crypto_master_key(false);
    if ($m === '') return null;
    $pt = openssl_decrypt(substr($raw, 33), 'aes-256-gcm', crypto_subkey('db', $m), OPENSSL_RAW_DATA, substr($raw, 5, 12), substr($raw, 17, 16), $ctx);
    return $pt === false ? null : $pt;
}

/* ---- database columns -------------------------------------------------------------------------------------------- */
/** Value to store in a text column (NULL stays NULL). */
function db_seal(?string $v, string $ctx): ?string { return $v === null ? null : seal($v, $ctx); }
/** Value read back from a text column. A column that holds several sealed pieces (streamed chat text) is "enc1:a;enc1:b;". */
function db_open(?string $v, string $ctx): ?string {
    if ($v === null || $v === '' || !crypto_sealed($v)) return $v;
    $out = '';
    foreach (explode(';', $v) as $piece) {
        if ($piece === '') continue;
        $p = unseal($piece, $ctx);
        if ($p === null) return '[This text is encrypted and cannot be opened with the current key.]';
        $out .= $p;
    }
    return $out;
}
/** One more piece for a column that is appended to while a reply streams in (used with SQL CONCAT). */
function db_seal_piece(string $plain, string $ctx): string { return seal($plain, $ctx) . ';'; }

function crypto_status(): array {
    $m = crypto_master_key(false);
    $env = (string)(getenv('AI_LAB_MASTER_KEY') ?: '') !== '';
    return ['enabled' => crypto_enabled(), 'cipher' => 'AES-256-GCM', 'available' => crypto_available(), 'key_present' => $m !== '',
            'key_source' => $env ? 'environment (AI_LAB_MASTER_KEY)' : (is_file(crypto_key_file()) ? 'key file in the private data folder' : 'none yet'),
            'key_id' => $m !== '' ? bin2hex(crypto_key_id($m)) : '', 'data_dir' => data_dir(), 'data_dir_exposed' => data_dir_exposed()];
}

/** Every MySQL text column that holds a document. The CLI (bin/ailab.php) uses this list to encrypt old rows or change the key. */
const DB_SEALED = ['pipeline_runs' => ['prompt'], 'agent_trace_logs' => ['error_message', 'output'], 'chat_messages' => ['content', 'meta', 'error'], 'saved_profiles' => ['api_keys']];
