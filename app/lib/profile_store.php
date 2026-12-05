<?php
/* Remembered profiles: AES-256-GCM encrypted file in the private data folder. */
// Remembered profiles are stored AES-256-GCM encrypted in ~/.ai-lab (or AI_LAB_DATA), outside the web folder, with the key in a separate file.
function prof_dir(): string { return data_dir(); }
function prof_can_store(): bool { return function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true); }
function prof_key(bool $make): string {
    $f = prof_dir() . DIRECTORY_SEPARATOR . 'profiles.key';
    $k = is_file($f) ? (string)@file_get_contents($f) : '';
    if (strlen($k) === 32) return $k;
    if (!$make) return '';
    if (!is_dir(prof_dir()) && !@mkdir(prof_dir(), 0700, true)) return '';
    $k = random_bytes(32);
    if (@file_put_contents($f, $k, LOCK_EX) === false) return '';
    @chmod($f, 0600);
    return $k;
}
function prof_save(): void {   // runs at the end of a request that changed profiles
    if (!prof_can_store() || empty($_SESSION['prof_loaded'])) return;   // never overwrite the file before it was read
    $out = [];
    foreach (($_SESSION['accts'] ?? []) as $id => $a) if (!empty($a['remember'])) $out[$id] = $a;
    $f = prof_dir() . DIRECTORY_SEPARATOR . 'profiles.enc';
    if (!$out) { if (is_file($f)) @unlink($f); return; }
    $key = prof_key(true); if ($key === '') return;
    $iv = random_bytes(12); $tag = '';
    $uni = (string)($_SESSION['uni'] ?? '');
    $pl = json_encode(['v' => 1, 'uni' => isset($out[$uni]) ? $uni : '', 'accts' => $out]);
    $ct = openssl_encrypt($pl, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) return;
    @file_put_contents($f, base64_encode($iv . $tag . $ct), LOCK_EX);
}
function prof_load(): void {   // once per session: bring remembered profiles back
    $_SESSION['prof_loaded'] = true;
    $f = prof_dir() . DIRECTORY_SEPARATOR . 'profiles.enc';
    if (!prof_can_store() || !is_file($f)) return;
    $key = prof_key(false); if ($key === '') return;
    $raw = base64_decode((string)@file_get_contents($f), true);
    if ($raw === false || strlen($raw) < 29) return;
    $pl = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    $j = $pl === false ? null : json_decode($pl, true);
    if (!is_array($j) || !is_array($j['accts'] ?? null)) return;
    foreach ($j['accts'] as $id => $a) {
        if (!is_string($id) || !preg_match('/^a[0-9a-f]{8}$/', $id) || isset($_SESSION['accts'][$id]) || !is_array($a)) continue;
        $keys = [];
        foreach ((array)($a['keys'] ?? []) as $p => $k) if (isset(API_KEYS[$p]) && is_string($k) && $k !== '') $keys[$p] = substr($k, 0, 600);
        $nm = acct_clean((string)($a['name'] ?? ''));
        $_SESSION['accts'][$id] = ['name' => $nm !== '' ? $nm : 'Profile', 'keys' => $keys, 'created' => (int)($a['created'] ?? 0), 'remember' => true] + prof_clean_meta($a);
    }
    $u = (string)($j['uni'] ?? '');
    if (empty($_SESSION['uni']) && $u !== '' && isset($_SESSION['accts'][$u])) $_SESSION['uni'] = $u;
}
