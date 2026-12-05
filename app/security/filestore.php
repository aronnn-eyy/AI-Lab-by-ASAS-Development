<?php
/*
 * Encrypted files (pictures, video, previews).  AES-256-GCM in 1 MiB chunks, so a large video is never held in memory twice
 * and the player can seek (HTTP Range) without decrypting the whole file.
 *
 *   header  : "AILE1" | key-id(4) | salt(16) | chunk size(4) | plain length(8)            = 37 bytes
 *   chunks  : for every chunk i:  ciphertext | tag(16)
 *   per-file key = HKDF(master, salt);  nonce = chunk number;  AAD = header | chunk number
 * Chunk numbers and the plain length are authenticated, so chunks cannot be reordered, dropped or cut off.
 */
const FS_MAGIC = 'AILE1';
const FS_HEADER = 37;
const FS_CHUNK = 1048576;

function fs_key(string $salt, ?string $master = null): string { return crypto_subkey('file', $master, $salt); }
function fs_nonce(int $i): string { return pack('N', 0) . pack('J', $i); }

/** Encrypts $plain into $path (atomic, mode 0600). */
function fs_put(string $path, string $plain, ?string $master = null): void {
    if (!crypto_enabled()) { if (!atomic_write($path, $plain)) throw new RuntimeException('Cannot write the file.'); return; }
    crypto_require();
    $m = $master ?? crypto_master_key();
    $salt = random_bytes(16); $len = strlen($plain);
    $hdr = FS_MAGIC . crypto_key_id($m) . $salt . pack('N', FS_CHUNK) . pack('J', $len);
    $key = fs_key($salt, $m);
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    $h = @fopen($tmp, 'wb');
    if (!$h) throw new RuntimeException('Cannot write to the private data folder. Check that it exists and is writable: ' . dirname($path));
    try {
        fwrite($h, $hdr);
        for ($i = 0, $o = 0; $o < $len; $i++, $o += FS_CHUNK) {
            $tag = '';
            $ct = openssl_encrypt(substr($plain, $o, FS_CHUNK), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, fs_nonce($i), $tag, $hdr . pack('J', $i), 16);
            if ($ct === false) throw new RuntimeException('Encryption failed.');
            fwrite($h, $ct . $tag);
        }
    } catch (Throwable $e) { fclose($h); @unlink($tmp); throw $e; }
    fclose($h); @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('Cannot finish writing the file.'); }
}
function fs_is_encrypted(string $path): bool {
    $h = @fopen($path, 'rb'); if (!$h) return false;
    $m = fread($h, 5); fclose($h);
    return $m === FS_MAGIC;
}
/** Header of an encrypted file or null. */
function fs_header(string $path): ?array {
    $h = @fopen($path, 'rb'); if (!$h) return null;
    $b = fread($h, FS_HEADER); fclose($h);
    if (strlen($b) !== FS_HEADER || substr($b, 0, 5) !== FS_MAGIC) return null;
    return ['hdr' => $b, 'kid' => substr($b, 5, 4), 'salt' => substr($b, 9, 16), 'chunk' => unpack('N', substr($b, 25, 4))[1], 'len' => unpack('J', substr($b, 29, 8))[1]];
}
/** Plain size of a file (works for encrypted and legacy plain files). */
function fs_plain_size(string $path): int { $h = fs_header($path); return $h ? $h['len'] : (int)@filesize($path); }
/** Reads plain bytes $start..$end (inclusive). Returns null if the file cannot be opened with the current key. */
function fs_read(string $path, int $start = 0, ?int $end = null, ?string $master = null): ?string {
    $hd = fs_header($path);
    if (!$hd) {                                   // legacy plain file
        $all = @file_get_contents($path); if ($all === false) return null;
        return $end === null ? substr($all, $start) : substr($all, $start, $end - $start + 1);
    }
    $m = $master ?? crypto_master_key(false);
    if ($m === '' || !hash_equals($hd['kid'], crypto_key_id($m))) return null;
    $len = $hd['len']; $cs = $hd['chunk'];
    if ($cs < 1024 || $cs > 16777216) return null;
    $end = $end === null ? $len - 1 : min($end, $len - 1);
    if ($len === 0 || $start > $end) return '';
    $key = fs_key($hd['salt'], $m);
    $f = @fopen($path, 'rb'); if (!$f) return null;
    $out = '';
    for ($i = intdiv($start, $cs); $i <= intdiv($end, $cs); $i++) {
        $plainLen = min($cs, $len - $i * $cs);
        fseek($f, FS_HEADER + $i * ($cs + 16));
        $blk = fread($f, $plainLen + 16);
        if (strlen($blk) !== $plainLen + 16) { fclose($f); return null; }
        $pt = openssl_decrypt(substr($blk, 0, $plainLen), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, fs_nonce($i), substr($blk, $plainLen), $hd['hdr'] . pack('J', $i));
        if ($pt === false) { fclose($f); return null; }
        $from = max(0, $start - $i * $cs); $to = min($plainLen - 1, $end - $i * $cs);
        $out .= substr($pt, $from, $to - $from + 1);
    }
    fclose($f);
    return $out;
}
