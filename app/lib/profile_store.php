<?php
/*
 * Saved profiles: every profile and its API keys live in MySQL (table saved_profiles).
 *   - The API keys of a profile are one JSON document sealed with AES-256-GCM (enc1:...) before they reach the database,
 *     bound to the column name, with the master key kept outside the project (see app/security/crypto.php).
 *   - Nothing deletes a saved profile on its own: not a session timeout, not closing the browser, not a request that
 *     happens to carry no profiles. A row is removed only when you press Delete (prof_forget) or "Delete all profiles".
 *   - If MySQL or OpenSSL is not available the app falls back to the PHP session for that visit and says so (canstore = false).
 */
const PROF_CTX = 'saved_profiles.api_keys';   // authenticated with every sealed value; also used by bin/ailab.php (migrate, rotate-key)

function prof_dir(): string { return data_dir(); }
/** Can profiles be saved right now? Keys are only ever stored encrypted, so encryption must be on and usable. */
function prof_can_store(): bool { return prof_table() !== null; }
function prof_table(): ?PDO {
    static $pdo = false;
    if ($pdo !== false) return $pdo;
    $pdo = null;
    if (!crypto_enabled() || !crypto_ready()) return null;
    $d = db(); if (!$d) return null;
    try {
        try { $d->query('SELECT 1 FROM saved_profiles LIMIT 1')->fetchAll(); }   // already there: no CREATE right needed
        catch (Throwable $e) {
            $d->exec("CREATE TABLE IF NOT EXISTS saved_profiles (
                id INT AUTO_INCREMENT PRIMARY KEY,
                pid CHAR(9) NOT NULL,
                name VARCHAR(40) NOT NULL,
                color VARCHAR(9) NOT NULL DEFAULT '',
                icon VARCHAR(24) NOT NULL DEFAULT 'person',
                note VARCHAR(120) NOT NULL DEFAULT '',
                api_keys MEDIUMTEXT NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 0,
                created_at INT NOT NULL,
                updated_at INT NOT NULL,
                UNIQUE KEY uq_pid (pid)
            ) CHARACTER SET utf8mb4");
        }
        $pdo = $d;
    } catch (Throwable $e) { audit('profiles_table_failed'); }
    return $pdo;
}
function prof_sig(array $a): string { return hash('sha256', json_encode([$a['name'] ?? '', $a['color'] ?? '', $a['icon'] ?? '', $a['note'] ?? '', $a['keys'] ?? [], $a['created'] ?? 0])); }
/** Insert or update one profile row (keys sealed). */
function prof_db_put(PDO $pdo, string $id, array $a): void {
    $now = time();
    $keys = []; foreach ((array)($a['keys'] ?? []) as $p => $k) if (isset(API_KEYS[$p]) && is_string($k) && $k !== '') $keys[$p] = substr($k, 0, 600);
    $st = $pdo->prepare('INSERT INTO saved_profiles (pid,name,color,icon,note,api_keys,is_active,created_at,updated_at) VALUES (?,?,?,?,?,?,0,?,?)
        ON DUPLICATE KEY UPDATE name=VALUES(name),color=VALUES(color),icon=VALUES(icon),note=VALUES(note),api_keys=VALUES(api_keys),updated_at=VALUES(updated_at)');
    $st->execute([$id, (string)($a['name'] ?? 'Profile'), (string)($a['color'] ?? ''), (string)($a['icon'] ?? 'person'), (string)($a['note'] ?? ''),
                  seal(json_encode((object)$keys), PROF_CTX), (int)($a['created'] ?? 0) ?: $now, $now]);
}
/** Call when the person deletes a profile on purpose: the only thing that removes a row. */
function prof_forget(string $id): void { $GLOBALS['PROF_GONE'][$id] = true; }

/** Runs at the end of a request that changed profiles. Only adds and updates, except for profiles named in prof_forget(). */
function prof_save(): void {
    if (empty($_SESSION['prof_loaded'])) return;   // never write before the first read
    $pdo = prof_table(); if (!$pdo) return;
    try {
        $pdo->beginTransaction();
        foreach (array_keys($GLOBALS['PROF_GONE'] ?? []) as $id) $pdo->prepare('DELETE FROM saved_profiles WHERE pid=?')->execute([(string)$id]);
        foreach (($_SESSION['accts'] ?? []) as $id => $a) {
            if (!is_string($id) || !preg_match('/^a[0-9a-f]{8}$/', $id) || !is_array($a)) continue;
            $sig = prof_sig($a);
            if (($_SESSION['prof_sig'][$id] ?? '') === $sig) continue;   // unchanged since it was loaded or last saved
            prof_db_put($pdo, $id, $a);
            $_SESSION['prof_sig'][$id] = $sig;
        }
        $uni = (string)($_SESSION['uni'] ?? '');
        $pdo->prepare('UPDATE saved_profiles SET is_active = (pid = ?)')->execute([$uni]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); audit('profiles_save_failed'); }
}

/** Once per session: bring the saved profiles back from the database. */
function prof_load(): void {
    $pdo = prof_table(); if (!$pdo) return;   // flag stays unset, so the next request tries again
    $_SESSION['prof_loaded'] = true;
    prof_legacy_import($pdo);
    try { $rows = $pdo->query('SELECT pid,name,color,icon,note,api_keys,is_active,created_at FROM saved_profiles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { audit('profiles_load_failed'); return; }
    foreach ($rows as $r) {
        $id = (string)$r['pid'];
        if (!preg_match('/^a[0-9a-f]{8}$/', $id) || isset($_SESSION['accts'][$id])) continue;
        $js = unseal((string)$r['api_keys'], PROF_CTX);
        $kj = $js === null ? null : json_decode($js, true);
        if (!is_array($kj)) { audit('profile_unreadable', ['id' => $id]); continue; }   // wrong key: leave the row alone, never overwrite it
        $keys = []; foreach ($kj as $p => $k) if (isset(API_KEYS[$p]) && is_string($k) && $k !== '') $keys[$p] = substr($k, 0, 600);
        $nm = acct_clean((string)$r['name']);
        $a = ['name' => $nm !== '' ? $nm : 'Profile', 'keys' => $keys, 'created' => (int)$r['created_at'], 'remember' => true] + prof_clean_meta(['color' => $r['color'], 'icon' => $r['icon'], 'note' => $r['note'], 'remember' => true]);
        $_SESSION['accts'][$id] = $a;
        $_SESSION['prof_sig'][$id] = prof_sig($a);
        if (!empty($r['is_active']) && empty($_SESSION['uni'])) $_SESSION['uni'] = $id;
    }
}

/** One-time import of profiles an older version kept in <data folder>/profiles.enc. The old file is left in place (never deleted). */
function prof_legacy_import(PDO $pdo): void {
    $f = prof_dir() . DIRECTORY_SEPARATOR . 'profiles.enc'; $done = prof_dir() . DIRECTORY_SEPARATOR . 'profiles.imported';
    if (!is_file($f) || is_file($done)) return;
    $kf = prof_dir() . DIRECTORY_SEPARATOR . 'profiles.key'; $key = is_file($kf) ? (string)@file_get_contents($kf) : '';
    $raw = base64_decode((string)@file_get_contents($f), true);
    if (strlen($key) !== 32 || $raw === false || strlen($raw) < 29) return;
    $pl = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    $j = $pl === false ? null : json_decode($pl, true);
    if (!is_array($j) || !is_array($j['accts'] ?? null)) return;
    try {
        foreach ($j['accts'] as $id => $a) {
            if (!is_string($id) || !preg_match('/^a[0-9a-f]{8}$/', $id) || !is_array($a)) continue;
            $nm = acct_clean((string)($a['name'] ?? ''));
            $keys = []; foreach ((array)($a['keys'] ?? []) as $p => $k) if (isset(API_KEYS[$p]) && is_string($k) && $k !== '') $keys[$p] = substr($k, 0, 600);
            $exists = $pdo->prepare('SELECT 1 FROM saved_profiles WHERE pid=?'); $exists->execute([$id]);
            if ($exists->fetchColumn()) continue;
            prof_db_put($pdo, $id, ['name' => $nm !== '' ? $nm : 'Profile', 'keys' => $keys, 'created' => (int)($a['created'] ?? 0)] + prof_clean_meta($a));
        }
        $u = (string)($j['uni'] ?? '');
        if ($u !== '' && (int)$pdo->query('SELECT COUNT(*) FROM saved_profiles WHERE is_active=1')->fetchColumn() === 0) $pdo->prepare('UPDATE saved_profiles SET is_active = (pid = ?)')->execute([$u]);
        @file_put_contents($done, date('c'));
    } catch (Throwable $e) { audit('profiles_import_failed'); }
}
