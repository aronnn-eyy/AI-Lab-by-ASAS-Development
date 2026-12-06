<?php
/*
 * AI Lab command-line tool.        php bin/ailab.php <command>
 *
 *   status                       encryption, key and data-folder health; how much stored data is encrypted
 *   check                        setup doctor: PHP extensions, permissions, database
 *   migrate [--from=DIR]         encrypt documents saved before encryption existed; import pictures from an older copy of AI Lab (DIR = its folder)
 *   rotate-key                   make a new master key and re-encrypt everything with it (safe to re-run if it was interrupted)
 *   export-key                   print the master key so you can keep a copy (without it encrypted data cannot be opened)
 *   hash-password                make the Argon2id hash for the optional unlock page (config/security.php)
 *   integrity [--write]          SHA-256 fingerprint of every program file: --write saves a trusted baseline, without it files are compared to it
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/bootstrap_cli.php';

function say(string $s = ''): void { fwrite(STDOUT, $s . "\n"); }
function die_cli(string $s): void { fwrite(STDERR, "ERROR: $s\n"); exit(1); }
$cmd = $argv[1] ?? 'help';
$opts = []; foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opts[$m[1]] = $m[2] ?? '1';

/** [table => [id column, columns]] with a primary key to walk. */
function cli_tables(): array { return ['pipeline_runs' => 'id', 'agent_trace_logs' => 'id', 'chat_messages' => 'id', 'saved_profiles' => 'id']; }
function cli_walk(PDO $pdo, callable $fn): void {
    foreach (DB_SEALED as $t => $cols) {
        try { $q = $pdo->query('SELECT `id`,`' . implode('`,`', $cols) . "` FROM `$t`"); } catch (Throwable $e) { continue; }   // table not created yet
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $fn($t, (int)$r['id'], $r);
    }
}
/** key id (hex) that sealed a piece, or '' */
function cli_kid(string $piece): string {
    if (!crypto_sealed($piece)) return '';
    $raw = base64_decode(substr($piece, strlen(ENC_PREFIX)), true);
    return ($raw !== false && strlen($raw) > 5) ? bin2hex(substr($raw, 1, 4)) : '';
}
function cli_media_files(): array { return glob(media_dir() . '/*.enc') ?: []; }

switch ($cmd) {
case 'status':
    $s = crypto_status();
    say('Encryption        : ' . ($s['enabled'] ? 'ON (' . $s['cipher'] . ')' : 'OFF (SECURITY_ENCRYPT=false)'));
    say('Key              : ' . ($s['key_present'] ? 'present, id ' . $s['key_id'] . ', ' . $s['key_source'] : 'not created yet (it is made on first use)'));
    say('Private folder   : ' . $s['data_dir'] . ($s['data_dir_exposed'] ? '   <-- WARNING: inside the web folder, move it (AI_LAB_DATA)' : ''));
    $pdo = db();
    if (!$pdo) say('Database         : not reachable');
    else {
        $enc = $plain = 0;
        cli_walk($pdo, function ($t, $id, $r) use (&$enc, &$plain) { foreach ($r as $k => $v) { if ($k === 'id' || $v === null || $v === '') continue; crypto_sealed((string)$v) ? $enc++ : $plain++; } });
        say("Database values  : $enc encrypted, $plain plain text" . ($plain ? '   -> run: php bin/ailab.php migrate' : ''));
    }
    $files = cli_media_files(); $e = 0; foreach ($files as $f) if (fs_is_encrypted($f)) $e++;
    say('Media files      : ' . count($files) . " stored, $e encrypted");
    break;

case 'check':
    $ok = true; $row = function (string $n, bool $good, string $hint = '') use (&$ok) { if (!$good) $ok = false; say(($good ? '  ok   ' : '  FAIL ') . $n . ($good ? '' : '   ' . $hint)); };
    say('PHP ' . PHP_VERSION);
    $row('PHP 8.0 or newer', PHP_VERSION_ID >= 80000, 'upgrade PHP');
    foreach (['openssl' => 'needed for encryption', 'pdo_mysql' => 'needed for run history and chat', 'curl' => 'needed to call the AI providers', 'mbstring' => 'text handling', 'zip' => 'needed for ZIP exports'] as $x => $why) $row("extension $x", extension_loaded($x), "enable extension=$x in php.ini ($why)");
    $row('extension gd (optional: strips camera data from photos)', extension_loaded('gd'), 'enable extension=gd');
    $row('AES-256-GCM available', crypto_available(), 'your OpenSSL build lacks it');
    $row('data folder writable', is_writable(data_path('')), 'make ' . data_dir() . ' writable');
    $row('data folder outside the web folder', !data_dir_exposed(), 'set AI_LAB_DATA to a folder outside the project');
    $row('encryption key available', crypto_ready(), 'check the data folder');
    $row('database reachable', db() !== null, 'start MySQL and import database/schema.sql');
    if (access_required()) $row('access password uses Argon2id', strpos(access_hash(), '$argon2id$') === 0, 'make a new hash with: php bin/ailab.php hash-password');
    say($ok ? "\nAll good." : "\nFix the FAIL lines above."); exit($ok ? 0 : 1);

case 'migrate':
    crypto_require();
    $pdo = db();
    if ($pdo) {
        foreach (['ALTER TABLE pipeline_runs MODIFY prompt MEDIUMTEXT NOT NULL', 'ALTER TABLE agent_trace_logs MODIFY error_message MEDIUMTEXT NULL', 'ALTER TABLE chat_messages MODIFY meta MEDIUMTEXT NULL, MODIFY error MEDIUMTEXT NULL'] as $q) { try { $pdo->exec($q); } catch (Throwable $e) {} }
        $n = 0;
        cli_walk($pdo, function ($t, $id, $r) use ($pdo, &$n) {
            $set = []; $args = [];
            foreach ($r as $k => $v) { if ($k === 'id' || $v === null || $v === '' || crypto_sealed((string)$v)) continue; $set[] = "`$k`=?"; $args[] = seal((string)$v, "$t.$k"); }
            if ($set) { $args[] = $id; $pdo->prepare("UPDATE `$t` SET " . implode(',', $set) . ' WHERE id=?')->execute($args); $n++; }
        });
        say("Encrypted $n database row(s).");
    } else say('Database not reachable: skipped.');
    $from = rtrim((string)($opts['from'] ?? ''), '/\\');
    if ($from !== '') {
        $c = 0; $bad = 0;
        foreach (glob($from . '/media/*') ?: [] as $f) {
            $name = basename($f);
            if (!media_name_ok($name)) { $bad++; continue; }
            $dst = media_path($name); if (is_file($dst)) continue;
            fs_put($dst, (string)file_get_contents($f)); @touch($dst, (int)filemtime($f)); $c++;
        }
        say("Imported $c picture(s) from $from/media (encrypted)" . ($bad ? ", skipped $bad file(s) with unexpected names" : '') . '.');
        if (is_file($from . '/usage/usage.json') && !is_file(usage_dir() . '/usage.json')) { copy($from . '/usage/usage.json', usage_dir() . '/usage.json'); say('Imported the usage log.'); }
        say("You can now delete $from/media (the originals are still readable by anyone with access to that folder).");
    }
    break;

case 'rotate-key':
    if ((string)getenv('AI_LAB_MASTER_KEY') !== '') die_cli('The key comes from AI_LAB_MASTER_KEY. Set the new value there yourself, then run this command with AI_LAB_NEW_MASTER_KEY set to it.');
    crypto_require();
    $old = crypto_master_key(); $kf = crypto_key_file(); $next = $kf . '.next';
    $new = is_file($next) ? crypto_parse_key((string)file_get_contents($next)) : '';   // resume an interrupted rotation
    if ($new === '') { $new = random_bytes(32); file_put_contents($next, ENC_KEYFILE_TAG . base64_encode($new) . "\n", LOCK_EX); @chmod($next, 0600); }
    $oldId = bin2hex(crypto_key_id($old)); $newId = bin2hex(crypto_key_id($new));
    say("Rotating key $oldId -> $newId ...");
    $pdo = db(); $rows = 0;
    $rewrap = function (string $v, string $ctx) use ($old, $new, $newId): string {      // value may hold several pieces (a;b;)
        $out = [];
        foreach (explode(';', $v) as $piece) {
            if ($piece === '') continue;
            if (cli_kid($piece) === $newId) { $out[] = $piece; continue; }
            $p = unseal($piece, $ctx, $old); if ($p === null) die_cli("A stored value could not be opened with the current key ($ctx). Nothing was changed for it.");
            $out[] = seal($p, $ctx, $new);
        }
        return implode(';', $out) . (substr($v, -1) === ';' ? ';' : '');
    };
    if ($pdo) {
        $pdo->beginTransaction();
        cli_walk($pdo, function ($t, $id, $r) use ($pdo, $rewrap, &$rows) {
            $set = []; $args = [];
            foreach ($r as $k => $v) { if ($k === 'id' || $v === null || !crypto_sealed((string)$v)) continue; $set[] = "`$k`=?"; $args[] = $rewrap((string)$v, "$t.$k"); }
            if ($set) { $args[] = $id; $pdo->prepare("UPDATE `$t` SET " . implode(',', $set) . ' WHERE id=?')->execute($args); $rows++; }
        });
        $pdo->commit();
    }
    $files = 0;
    foreach (array_merge(cli_media_files(), glob(data_path('tmp') . '/preview/*.enc') ?: []) as $f) {
        $h = fs_header($f); if (!$h) continue; if (bin2hex($h['kid']) === $newId) continue;
        $plain = fs_read($f, 0, null, $old); if ($plain === null) die_cli('A file could not be opened with the current key: ' . basename($f));
        fs_put($f, $plain, $new); $files++;
    }
    rename($kf, $kf . '.old-' . date('Ymd-His')); rename($next, $kf);
    say("Done: $rows database row(s) and $files file(s) now use key $newId.");
    say('The previous key was kept as ' . basename($kf) . '.old-* until you are sure everything opens. Delete it afterwards.');
    break;

case 'integrity':
    $base = data_path('integrity') . DIRECTORY_SEPARATOR . 'baseline.sha256';
    $now = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(APP_ROOT) + 1));
        if ($f->isFile() && !preg_match('#^(\.git/|assets/vendor/)#', $rel)) $now[$rel] = hash_file('sha256', $f->getPathname());
    }
    ksort($now);
    if (isset($opts['write'])) {
        $out = ''; foreach ($now as $p => $h) $out .= "$h  $p\n";
        file_put_contents($base, $out, LOCK_EX); @chmod($base, 0600);
        say('Saved a SHA-256 baseline of ' . count($now) . " files to $base"); say('Run "php bin/ailab.php integrity" any time to see if a program file was changed.'); break;
    }
    if (!is_file($base)) die_cli('No baseline yet. Run: php bin/ailab.php integrity --write   (do this when you know the code is good)');
    $was = [];
    foreach (explode("\n", trim((string)file_get_contents($base))) as $l) if (preg_match('/^([a-f0-9]{64})  (.+)$/', $l, $m)) $was[$m[2]] = $m[1];
    $changed = array_keys(array_filter($now, fn($h, $p) => isset($was[$p]) && $was[$p] !== $h, ARRAY_FILTER_USE_BOTH));
    $added = array_diff(array_keys($now), array_keys($was)); $gone = array_diff(array_keys($was), array_keys($now));
    foreach (['Changed' => $changed, 'New' => $added, 'Missing' => $gone] as $label => $list) foreach (array_slice($list, 0, 25) as $p) say(str_pad($label, 8) . $p);
    if (!$changed && !$added && !$gone) { say('All ' . count($now) . ' program files match the baseline.'); break; }
    say("\n" . count($changed) . ' changed, ' . count($added) . ' new, ' . count($gone) . ' missing. If you edited the code yourself, run --write again.'); exit(1);

case 'export-key':
    $k = crypto_master_key(false); if ($k === '') die_cli('There is no key yet.');
    say('Keep this somewhere safe and private (password manager). Anyone with it AND your data can read your data; without it your data is gone.');
    say(); say(ENC_KEYFILE_TAG . base64_encode($k));
    say(); say('To use it on another computer: save that line as <data folder>/keys/master.key, or set AI_LAB_MASTER_KEY to the part after the colon.');
    break;

case 'hash-password':
    fwrite(STDOUT, 'New access password: '); @system('stty -echo 2>/dev/null'); $pw = trim((string)fgets(STDIN)); @system('stty echo 2>/dev/null'); say();
    if (strlen($pw) < 8) die_cli('Use at least 8 characters.');
    say('Put this in config/security.php as SECURITY_ACCESS_PASSWORD_HASH (or in the AI_LAB_ACCESS_HASH environment variable):'); say(); say(access_hash_new($pw)); say();
    break;

default:
    say(trim(substr((string)file_get_contents(__FILE__), 7, strpos((string)file_get_contents(__FILE__), '*/') - 7)));
}
