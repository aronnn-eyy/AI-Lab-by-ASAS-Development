<?php
require_once __DIR__ . '/config.php';

// ---- Accounts: several named key sets (username -> provider keys), one "universal" account, optional per-AI switch ----
// $_SESSION['accts'][id] = ['name' => username, 'keys' => [provider => key]]; $_SESSION['uni'] = universal account id;
// $_SESSION['pick'][provider] = account id used for that AI only. Everything lives in the PHP session.
function accts_init(): void {   // call once with the session open (index.php does)
    if (!isset($_SESSION['accts']) || !is_array($_SESSION['accts'])) $_SESSION['accts'] = [];
    if (!isset($_SESSION['pick']) || !is_array($_SESSION['pick'])) $_SESSION['pick'] = [];
    if (!empty($_SESSION['keys']) && is_array($_SESSION['keys'])) {   // keys saved by an older version become the "Default" account
        $id = 'a' . bin2hex(random_bytes(4));
        $_SESSION['accts'][$id] = ['name' => 'Default', 'keys' => array_filter($_SESSION['keys'], 'is_string')];
        if (empty($_SESSION['uni'])) $_SESSION['uni'] = $id;
    }
    unset($_SESSION['keys']);
    if (empty($_SESSION['prof_loaded'])) prof_load();
    if (!empty($_SESSION['uni']) && !isset($_SESSION['accts'][$_SESSION['uni']])) $_SESSION['uni'] = '';
}
function acct_clean(string $s): string {
    $s = preg_replace('/[\x00-\x1F\x7F<>]+/u', '', $s) ?? '';
    $s = trim($s);
    return preg_match('/^.{0,40}/us', $s, $m) ? trim($m[0]) : '';
}
function acct_dup(string $name, string $exceptId = ''): bool {
    foreach (($_SESSION['accts'] ?? []) as $id => $a) if ($id !== $exceptId && strcasecmp($a['name'] ?? '', $name) === 0) return true;
    return false;
}
// ---- Profiles: an account plus a colour, an icon, a note and an optional "remember on this computer" switch ----
const PROFILE_COLORS = ['#4f8ef7', '#7fb77e', '#d9a441', '#e5655c', '#b07be8', '#2fb6b0', '#e57fb0', '#8a8f98'];
const PROFILE_ICONS  = ['person', 'briefcase', 'building', 'house', 'rocket-takeoff', 'code-slash', 'mortarboard', 'shop', 'controller', 'star', 'heart', 'lightning-charge'];
function acct_note(string $s): string {
    $s = preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', $s) ?? '';
    return preg_match('/^.{0,120}/us', trim($s), $m) ? trim($m[0]) : '';
}
function prof_clean_meta(array $in, array $base = []): array {   // only known colours and icons are accepted
    $c = (string)($in['color'] ?? ($base['color'] ?? ''));
    if (!in_array($c, PROFILE_COLORS, true)) $c = in_array($base['color'] ?? '', PROFILE_COLORS, true) ? $base['color'] : PROFILE_COLORS[count($_SESSION['accts'] ?? []) % count(PROFILE_COLORS)];
    $i = (string)($in['icon'] ?? ($base['icon'] ?? ''));
    if (!in_array($i, PROFILE_ICONS, true)) $i = in_array($base['icon'] ?? '', PROFILE_ICONS, true) ? $base['icon'] : 'person';
    $n = array_key_exists('note', $in) ? acct_note((string)$in['note']) : (string)($base['note'] ?? '');
    $r = array_key_exists('remember', $in) ? (bool)$in['remember'] : (bool)($base['remember'] ?? false);
    return ['color' => $c, 'icon' => $i, 'note' => $n, 'remember' => $r];
}
function acct_create(string $name, array $meta = []): string {
    $base = $name; $n = 2; while (acct_dup($name)) $name = $base . ' ' . $n++;
    $id = 'a' . bin2hex(random_bytes(4));
    $_SESSION['accts'][$id] = ['name' => $name, 'keys' => [], 'created' => time()] + prof_clean_meta($meta);
    return $id;
}
// Remembered profiles are stored AES-256-GCM encrypted in ~/.ai-lab (or AI_LAB_DATA), outside the web folder, with the key in a separate file.
function prof_dir(): string {
    $d = getenv('AI_LAB_DATA') ?: '';
    if ($d === '') { $h = getenv('HOME') ?: (getenv('USERPROFILE') ?: ''); $d = $h !== '' ? rtrim($h, '/\\') . DIRECTORY_SEPARATOR . '.ai-lab' : dirname(__DIR__) . DIRECTORY_SEPARATOR . '.ai-lab-data'; }
    return $d;
}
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
// Which account supplies provider $p right now: this AI's own pick first, then the universal account (only if it holds a key for $p).
function acct_of(string $p): string {
    foreach ([$_SESSION['pick'][$p] ?? '', $_SESSION['uni'] ?? ''] as $id)   // this AI's own pick first, then the universal username
        if ($id !== '' && (($_SESSION['accts'][$id]['keys'][$p] ?? '') !== '')) return $id;
    return '';
}
function api_key(string $p): string {
    $c = PROVIDERS[$p] ?? null;
    if (!$c) return '';
    if (!empty($c['nokey'])) return 'local';
    $a = acct_of($p);                                                  // 1. selected account (universal or per-AI switch)
    if ($a !== '') return $_SESSION['accts'][$a]['keys'][$p];
    if (!empty($c['alias'])) { $ax = acct_of($c['alias']); if ($ax !== '') return $_SESSION['accts'][$ax]['keys'][$c['alias']]; }   // e.g. Codex reuses that account's OpenAI key
    $k = API_KEYS[$p] ?: (($c['env'] ?? '') !== '' ? (getenv($c['env']) ?: '') : '');   // 2. config.php, 3. environment
    if ($k === '' && !empty($c['alias'])) return api_key($c['alias']);
    return $k;
}
function key_status(): array {
    $r = []; foreach (array_keys(PROVIDERS) as $p) $r[$p] = api_key($p) !== ''; return $r;
}
// Where each key comes from: 'acct' (a saved account, can be removed there), 'config' (config.php), 'env' (environment), 'alias' or '' (none).
function key_sources(): array {
    $r = [];
    foreach (PROVIDERS as $p => $c) {
        if (!empty($c['nokey'])) { $r[$p] = ''; continue; }
        if (acct_of($p) !== '') $r[$p] = 'acct';
        elseif (!empty($c['alias']) && acct_of($c['alias']) !== '') $r[$p] = 'alias';
        elseif (API_KEYS[$p] ?? '') $r[$p] = 'config';
        elseif (($c['env'] ?? '') !== '' && getenv($c['env'])) $r[$p] = 'env';
        else $r[$p] = (!empty($c['alias']) && api_key($p) !== '') ? 'alias' : '';
    }
    return $r;
}
// Masked hint only (last 4 characters). The full key is never sent back to the browser.
function key_mask(string $k): string {   // auto-display preview: first 4 + dots + last 4 (short keys stay fully hidden)
    if ($k === '') return '';
    $n = strlen($k);
    return $n >= 12 ? substr($k, 0, 4) . str_repeat('•', min(12, $n - 8)) . substr($k, -4) : '••••••••';
}
function key_hints(): array {
    $r = [];
    foreach (PROVIDERS as $p => $c) $r[$p] = key_mask(!empty($c['nokey']) ? '' : api_key($p));
    return $r;
}
function key_accounts(): array {
    $r = [];
    foreach (($_SESSION['accts'] ?? []) as $id => $a) {
        $has = []; $hint = [];
        foreach (($a['keys'] ?? []) as $p => $k) if (isset(PROVIDERS[$p]) && is_string($k) && $k !== '') { $has[$p] = true; $hint[$p] = key_mask($k); }
        $r[] = ['id' => $id, 'name' => (string)($a['name'] ?? ''), 'n' => count($has), 'has' => (object)$has, 'hint' => (object)$hint,
                'color' => in_array($a['color'] ?? '', PROFILE_COLORS, true) ? $a['color'] : PROFILE_COLORS[0], 'icon' => in_array($a['icon'] ?? '', PROFILE_ICONS, true) ? $a['icon'] : 'person',
                'note' => (string)($a['note'] ?? ''), 'remember' => !empty($a['remember']), 'created' => (int)($a['created'] ?? 0)];
    }
    return $r;
}
// ---- Model choice: each AI can use a model picked in Settings (kept in the PHP session) instead of the MODELS default ----
function model_clean($m): string {   // letters, digits and . _ - : / only (OpenRouter ids contain / and :)
    $m = is_string($m) ? trim($m) : '';
    return preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/\-]{0,99}$#', $m) ? $m : '';
}
function model_of(string $p): string {
    $c = model_clean($_SESSION['models'][$p] ?? '');
    return $c !== '' ? $c : (string)(MODELS[$p] ?? '');
}
function model_state(): array {
    $r = []; foreach (array_keys(PROVIDERS) as $p) $r[$p] = model_of($p); return $r;
}
function key_state(): array {
    $use = []; foreach (array_keys(PROVIDERS) as $p) $use[$p] = acct_of($p);
    return ['has' => key_status(), 'src' => key_sources(), 'hint' => key_hints(),
            'accts' => key_accounts(), 'canstore' => prof_can_store(), 'uni' => $_SESSION['uni'] ?? '', 'pick' => (object)($_SESSION['pick'] ?? []), 'use' => $use,
            'models' => model_state(), 'custom' => (object)array_map(fn($m) => $m, array_filter($_SESSION['models'] ?? [], fn($m, $p) => isset(PROVIDERS[$p]) && model_clean($m) !== '', ARRAY_FILTER_USE_BOTH))];
}
function stacks(): array {
    static $s = null;
    if ($s === null) $s = json_decode((string)@file_get_contents(__DIR__ . '/stacks.json'), true) ?: [];
    return $s;
}
function pick_stack($v): string { return is_string($v) && ($v === 'auto' || isset(stacks()[$v])) ? $v : 'php-mysql'; }
function stack_label(string $id): string { return $id === 'auto' ? 'the best-fit stack (you choose)' : (stacks()[$id]['label'] ?? $id); }
function stack_spec(string $id): string {
    if ($id === 'auto') return 'Choose the best-fit technology stack for this request (prefer native PHP 8 + MySQL on XAMPP unless the request clearly needs something else), say which one on the first line, and then follow its normal folder structure. Put each code file in its own fenced block whose first line is a comment naming its path, for example `// file: api/save.php`.';
    return 'Target stack: ' . stack_label($id) . '. ' . (stacks()[$id]['spec'] ?? '');
}
function backend_sys(string $stack, string $server = 'xampp', string $lang = 'auto'): string {
    return 'You are the Backend Agent. ' . stack_spec($stack) . target_note($server, $lang) . ' Output: REST endpoints or routes, request validation rules, SQL schema in a ```sql block (skip it if the stack has no SQL), server workflow, and the code files.';
}
function front_hint(string $stack): string {
    return ' Target stack: ' . stack_label($stack) . '. This single HTML file is the visual prototype, so structure its sections so they map cleanly onto that stack\'s templates or components.';
}
function targets(): array {
    static $t = null;
    if ($t === null) $t = json_decode((string)@file_get_contents(__DIR__ . '/targets.json'), true) ?: ['languages' => [], 'servers' => []];
    return $t;
}
function pick_lang($v): string { return is_string($v) && isset(targets()['languages'][$v]) ? $v : 'auto'; }
function pick_server($v): string { return is_string($v) && isset(targets()['servers'][$v]) ? $v : 'xampp'; }
/** Extra instructions for the agents: which language to use and which server the site will run on (localhost or online). */
function target_note(string $server, string $lang = 'auto'): string {
    $n = '';
    if ($lang !== 'auto' && isset(targets()['languages'][$lang])) $n .= ' Language to use: ' . targets()['languages'][$lang]['label'] . '. Keep the backend in this language.';
    $s = targets()['servers'][$server] ?? null;
    if ($s) $n .= ' Run target: ' . $s['label'] . ' (' . ($s['mode'] === 'online' ? 'online, production' : 'localhost, development') . '). ' . ($s['spec'] ?? '');
    return $n;
}
function pick_provider($v, string $default): string { return is_string($v) && isset(PROVIDERS[$v]) ? $v : $default; }
function db(): ?PDO {
    static $pdo = false;
    if ($pdo === false) {
        try { $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { $pdo = null; }   // the app still runs without a database
    }
    return $pdo;
}
/** Folder for the usage log (created on first use, blocked from the web). */
function usage_dir(): string {
    $d = USAGE_DIR;
    if (!is_dir($d)) @mkdir($d, 0775, true);
    if (is_dir($d) && !is_file("$d/.htaccess"))
        @file_put_contents("$d/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    return $d;
}
function usage_blank(): array { return ['since' => time(), 'p' => [], 'log' => []]; }
/** Read-modify-write the usage file under an exclusive lock, so parallel steps never lose each other's counts. */
function usage_mutate(callable $fn): void {
    $h = @fopen(usage_dir() . '/usage.json', 'c+');
    if (!$h) return;
    if (flock($h, LOCK_EX)) {
        $d = json_decode((string)stream_get_contents($h), true);
        if (!is_array($d) || !isset($d['p'])) $d = usage_blank();
        $fn($d);
        ftruncate($h, 0); rewind($h); fwrite($h, json_encode($d)); fflush($h); flock($h, LOCK_UN);
    }
    fclose($h);
}
function usage_read(): array {
    $f = usage_dir() . '/usage.json';
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($d) && isset($d['p']) ? $d : usage_blank();
}
/** Input and output tokens from any provider reply: OpenAI-style, Responses/Anthropic-style or Gemini. */
function usage_tokens($j): array {
    if (!is_array($j)) return [0, 0];
    if (isset($j['usage']) && is_array($j['usage'])) {
        $u = $j['usage'];
        return [(int)($u['prompt_tokens'] ?? $u['input_tokens'] ?? 0) + (int)($u['cache_creation_input_tokens'] ?? 0) + (int)($u['cache_read_input_tokens'] ?? 0),
                (int)($u['completion_tokens'] ?? $u['output_tokens'] ?? 0)];
    }
    if (isset($j['usageMetadata']) && is_array($j['usageMetadata'])) {
        $m = $j['usageMetadata'];
        return [(int)($m['promptTokenCount'] ?? 0), (int)($m['candidatesTokenCount'] ?? 0) + (int)($m['thoughtsTokenCount'] ?? 0)];
    }
    return [0, 0];
}
/** Rate-limit windows from response headers, e.g. requests / tokens with limit, remaining and reset. Covers x-ratelimit-limit-<k>, ratelimit-*, and anthropic-ratelimit-<k>-limit. */
function usage_windows(array $hdr): array {
    $w = [];
    foreach ($hdr as $name => $val) {
        if (preg_match('/^(?:x-)?ratelimit-(limit|remaining|reset)-(.+)$/', $name, $m)) $w[$m[2]][$m[1]] = $val;
        elseif (preg_match('/^anthropic-ratelimit-(.+)-(limit|remaining|reset)$/', $name, $m)) $w[$m[1]][$m[2]] = $val;
    }
    return $w;
}
function usage_record(string $p, $j, array $hdr, int $code, bool $ok, int $ms, string $model, string $err = ''): void {
    if ($p === '' || !isset(PROVIDERS[$p])) return;
    [$in, $out] = usage_tokens($j);
    $win = usage_windows($hdr); $ra = $hdr['retry-after'] ?? null; $day = date('Y-m-d'); $now = time();
    $aid = acct_of($p);   // the profile whose key made this call
    usage_mutate(function (&$d) use ($p, $in, $out, $win, $ra, $day, $now, $ok, $ms, $model, $err, $code, $aid) {
        $r = &$d['p'][$p];
        $r = ($r ?? []) + ['calls' => 0, 'ok' => 0, 'err' => 0, 'in' => 0, 'out' => 0, 'ms' => 0, 'days' => []];
        $r['calls']++; $ok ? $r['ok']++ : $r['err']++;
        $r['in'] += $in; $r['out'] += $out; $r['ms'] += $ms; $r['last_at'] = $now; $r['last_model'] = $model;
        $r['last_err'] = $ok ? '' : substr($err, 0, 160);
        $x = &$r['days'][$day]; $x = ($x ?? []) + ['c' => 0, 'in' => 0, 'out' => 0, 'e' => 0];
        $x['c']++; $x['in'] += $in; $x['out'] += $out; if (!$ok) $x['e']++;
        $hk = date('Y-m-d H', $now); $hh = &$r['hrs'][$hk]; $hh = ($hh ?? []) + ['in' => 0, 'out' => 0, 'c' => 0];   // hourly buckets feed the 24 h chart
        $hh['in'] += $in; $hh['out'] += $out; $hh['c']++;
        $hkeep = date('Y-m-d H', $now - 72 * 3600);
        foreach (array_keys($r['hrs']) as $k) if ($k < $hkeep) unset($r['hrs'][$k]);
        $keep = date('Y-m-d', $now - USAGE_KEEP_DAYS * 86400);
        foreach (array_keys($r['days']) as $k) if ($k < $keep) unset($r['days'][$k]);
        if ($win) $r['rl'] = ['at' => $now, 'w' => $win, 'retry' => $ra];
        elseif ($ra !== null) $r['rl'] = ['at' => $now, 'w' => $r['rl']['w'] ?? [], 'retry' => $ra];
        if ($aid !== '') {   // tokens per profile and day, for the "By profile" view
            $d['acct'][$aid][$day] = (int)($d['acct'][$aid][$day] ?? 0) + $in + $out;
            foreach (array_keys($d['acct'][$aid]) as $k) if ($k < $keep) unset($d['acct'][$aid][$k]);
        }
        $d['log'][] = ['t' => $now, 'p' => $p, 'm' => $model, 'in' => $in, 'out' => $out, 'ms' => $ms, 'ok' => $ok, 'code' => $code, 'a' => $aid];
        $d['log'] = array_slice($d['log'], -40);
    });
}
function usage_cost(string $p, int $in, int $out): float {
    $pr = PRICES[$p] ?? [0, 0];
    return ($in * $pr[0] + $out * $pr[1]) / 1e6;
}
/** Everything the Usage monitor shows. Day buckets use the server's date. */
function usage_snapshot(): array {
    $d = usage_read(); $today = date('Y-m-d'); $now = time(); $out = []; $tot = ['in' => 0, 'out' => 0, 'calls' => 0, 'err' => 0, 'cost' => 0.0, 'tin' => 0, 'tout' => 0, 'tcalls' => 0, 'tcost' => 0.0, 'week' => 0];
    foreach (array_keys(PROVIDERS) as $p) {
        $r = $d['p'][$p] ?? null;
        $t = $r['days'][$today] ?? ['c' => 0, 'in' => 0, 'out' => 0, 'e' => 0];
        $days = []; $wk = 0;
        for ($i = 6; $i >= 0; $i--) { $k = date('Y-m-d', $now - $i * 86400); $v = $r['days'][$k] ?? null; $n = $v ? $v['in'] + $v['out'] : 0; $days[] = [$k, $n]; $wk += $n; }
        $d30 = []; for ($i = 29; $i >= 0; $i--) { $k = date('Y-m-d', $now - $i * 86400); $v = $r['days'][$k] ?? null; $d30[] = [$k, (int)($v['in'] ?? 0), (int)($v['out'] ?? 0)]; }
        $h24 = []; $hs = $now - (int)date('i', $now) * 60 - (int)date('s', $now);   // start of the current local hour
        for ($i = 23; $i >= 0; $i--) { $ts = $hs - $i * 3600; $v = $r['hrs'][date('Y-m-d H', $ts)] ?? null; $h24[] = [$ts, (int)($v['in'] ?? 0), (int)($v['out'] ?? 0), (int)($v['c'] ?? 0)]; }
        $out[$p] = ['d30' => $d30, 'h24' => $h24, 'calls' => $r['calls'] ?? 0, 'err' => $r['err'] ?? 0, 'in' => $r['in'] ?? 0, 'out' => $r['out'] ?? 0, 'ms' => $r['ms'] ?? 0,
            'last_at' => $r['last_at'] ?? null, 'last_model' => $r['last_model'] ?? '', 'last_err' => $r['last_err'] ?? '',
            'today' => $t, 'week' => $wk, 'days' => $days, 'rl' => $r['rl'] ?? null, 'extra' => $r['extra'] ?? null,
            'cost_today' => usage_cost($p, $t['in'], $t['out']), 'cost_total' => usage_cost($p, $r['in'] ?? 0, $r['out'] ?? 0), 'price' => PRICES[$p] ?? [0, 0]];
        $tot['in'] += $t['in']; $tot['out'] += $t['out']; $tot['calls'] += $t['c']; $tot['err'] += $t['e']; $tot['cost'] += $out[$p]['cost_today']; $tot['week'] += $wk;
        $tot['tin'] += $r['in'] ?? 0; $tot['tout'] += $r['out'] ?? 0; $tot['tcalls'] += $r['calls'] ?? 0; $tot['tcost'] += $out[$p]['cost_total'];
    }
    $ac = [];
    foreach (($d['acct'] ?? []) as $aid => $days) {
        if (!is_array($days)) continue;
        $wk = 0; for ($i = 6; $i >= 0; $i--) $wk += (int)($days[date('Y-m-d', $now - $i * 86400)] ?? 0);
        $ac[$aid] = ['today' => (int)($days[$today] ?? 0), 'week' => $wk];
    }
    return ['now' => $now, 'today' => $today, 'since' => $d['since'], 'p' => $out, 'tot' => $tot, 'acct' => (object)$ac, 'log' => array_reverse(array_slice($d['log'], -15))];
}
function usage_reset(?string $p): void {
    usage_mutate(function (&$d) use ($p) {
        if ($p === null) { $d = usage_blank(); return; }
        unset($d['p'][$p]); $d['log'] = array_values(array_filter($d['log'], fn($x) => $x['p'] !== $p));
    });
}
/** POST JSON. $prov (the provider id) turns on usage tracking: tokens, rate-limit headers, timing, errors. */
function post_json(string $url, array $headers, array $body, string $prov = ''): array {
    $ch = curl_init($url); $hdr = []; $t0 = microtime(true);
    $model = (string)($body['model'] ?? (preg_match('#/models/([^:/]+)#', $url, $mm) ? $mm[1] : ''));
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => TRIAGENT_TIMEOUT, CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers), CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$hdr) {
            $p = strpos($line, ':'); if ($p > 0) $hdr[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            return strlen($line);
        }]);
    $res = curl_exec($ch); $err = curl_error($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $ms = (int)((microtime(true) - $t0) * 1000);
    if ($res === false) {
        usage_record($prov, null, [], 0, false, $ms, $model, "cURL error: $err");
        throw new RuntimeException("cURL error: $err" . (stripos($err, 'SSL') !== false ? ' (XAMPP: set curl.cainfo to cacert.pem in php.ini, see the setup guide)' : ''));
    }
    $j = json_decode($res, true);
    // Some OpenAI-compatible gateways answer 200 with the bare reply text instead of JSON (e.g. just "OK"). That is a working
    // connection, so accept it as the reply instead of reporting "HTTP 200" as a failure. HTML (proxy or login page) is still an error.
    $t = trim((string)$res);
    if ($code >= 200 && $code < 300 && !is_array($j) && $t !== '' && !in_array($t[0], ['<', '{', '['], true) && ($prov === '' || (PROVIDERS[$prov]['kind'] ?? '') === 'chat')) {
        $j = ['choices' => [['message' => ['content' => $t]]]];
    }
    if ($code >= 400 || !is_array($j)) {
        $why = $code >= 400 ? "HTTP $code: " : "HTTP $code but the reply was not JSON: ";
        $body = trim(preg_replace('/\s+/', ' ', strip_tags((string)$res)));
        usage_record($prov, null, $hdr, $code, false, $ms, $model, $why . substr($body, 0, 120));
        throw new RuntimeException($why . substr($body, 0, 200));
    }
    usage_record($prov, $j, $hdr, $code, true, $ms, $model);
    return $j;
}
/** Pasted or dropped images arrive as data: URLs. Returns [mime, base64] pairs (max 4, each under about 1.5 MB). */
function clean_images($v): array {
    $o = [];
    foreach (array_slice(is_array($v) ? $v : [], 0, 4) as $u) {
        if (!is_string($u) || strlen($u) > 2000000 || !preg_match('#^data:(image/(?:png|jpeg|webp|gif));base64,#', $u, $m)) continue;
        $b = substr($u, strlen($m[0]));
        if ($b === '' || base64_decode($b, true) === false) continue;
        $o[] = [$m[1], $b];
    }
    return $o;
}
/** Try with the images; if the model rejects them (text-only model), run again with the text alone. */
function call_with_images(string $p, string $sys, string $prompt, array $imgs, bool &$skipped): string {
    if (!$imgs) return call_provider($p, $sys, $prompt);
    try { return call_provider($p, $sys, $prompt, $imgs); }
    catch (Throwable $e) {
        if (!preg_match('/HTTP (400|404|413|415|422)\b/', $e->getMessage())) throw $e;
        $skipped = true; return call_provider($p, $sys, $prompt);
    }
}
function call_provider(string $p, string $system, string $prompt, array $imgs = [], ?string $model = null): string {
    $key = api_key($p);
    if ($key === '') throw new RuntimeException("No API key set for $p");
    $m = ($model !== null && model_clean($model) !== '') ? model_clean($model) : model_of($p); $c = PROVIDERS[$p];
    switch ($c['kind']) {
        case 'chat':
            $h = $c['headers'] ?? []; if (empty($c['nokey'])) $h[] = "Authorization: Bearer $key";
            $j = post_json($c['url'], $h, ['model' => $m, 'messages' => [
                ['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $imgs ? array_merge([['type' => 'text', 'text' => $prompt]], array_map(fn($i) => ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $i[0] . ';base64,' . $i[1]]], $imgs)) : $prompt]]], $p);
            return $j['choices'][0]['message']['content'] ?? '';
        case 'responses':   // OpenAI Codex models are served by the Responses API only
            $j = post_json($c['url'], ["Authorization: Bearer $key"], ['model' => $m, 'instructions' => $system, 'input' => $imgs ? [['role' => 'user', 'content' => array_merge([['type' => 'input_text', 'text' => $prompt]], array_map(fn($i) => ['type' => 'input_image', 'image_url' => 'data:' . $i[0] . ';base64,' . $i[1]], $imgs))]] : $prompt], $p);
            $t = '';
            foreach ($j['output'] ?? [] as $it) foreach ($it['content'] ?? [] as $part) if (($part['type'] ?? '') === 'output_text') $t .= $part['text'] ?? '';
            return $t;
        case 'gemini':
            $j = post_json("https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($m) . ":generateContent", ["x-goog-api-key: $key"], [
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => array_merge([['text' => $prompt]], array_map(fn($i) => ['inline_data' => ['mime_type' => $i[0], 'data' => $i[1]]], $imgs))]]], $p);
            $t = ''; foreach ($j['candidates'][0]['content']['parts'] ?? [] as $pt) if (empty($pt['thought']) && isset($pt['text'])) $t .= $pt['text']; return $t;   // skip thought parts, join the rest
        case 'anthropic':
            $j = post_json('https://api.anthropic.com/v1/messages', ["x-api-key: $key", 'anthropic-version: 2023-06-01'], [
                'model' => $m, 'max_tokens' => 4096, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $imgs ? array_merge(array_map(fn($i) => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $i[0], 'data' => $i[1]]], $imgs), [['type' => 'text', 'text' => $prompt]]) : $prompt]]], $p);
            return $j['content'][0]['text'] ?? '';
    }
    throw new RuntimeException("Unknown provider $p");
}
/** Run one agent step: retry with backoff, then (optionally) fail over to the chosen backup provider. $o = retries, fallback, outage */
/** Other AIs that can take over when the chosen one fails: switched on (not in $dis), have a key. Free ones first, local Ollama last. */
function failover_chain(string $skip, string $fbp, array $dis): array {
    $r = [];
    foreach (['groq', 'gemini', 'github', 'openrouter', 'cerebras', 'mistral', 'openai', 'claude', 'grok', 'codex', 'ollama'] as $p)
        if ($p !== $skip && $p !== $fbp && isset(PROVIDERS[$p]) && !in_array($p, $dis, true) && api_key($p) !== '') $r[] = $p;
    return $r;
}
/** Run one agent step: retry with backoff, then fail over to the chosen backup AI, then to any other active AI that has a key. $o = retries, fallback, outage, disabled */
function run_agent(int $n, string $agent, string $provider, string $system, string $prompt, array $o): array {
    $skipped = false; $t = microtime(true); $used = $provider; $failover = false; $error = null; $out = '';
    for ($i = 0; $i <= $o['retries']; $i++) {
        try {
            if ($o['outage'] === $provider) throw new RuntimeException("Simulated outage on $provider");
            $out = call_with_images($provider, $system, $prompt, $o['images'] ?? [], $skipped); $error = null; break;
        } catch (Throwable $e) { $error = $e->getMessage(); if (preg_match('/No API key|HTTP (400|401|402|403|404)\b/', $error)) break; if ($i < $o['retries']) usleep(400000 * (2 ** $i)); }   // retrying a missing key or a 4xx can never work
    }
    if ($out === '' && !$error) $error = "Empty reply from $provider";
    $dis = $o['disabled'] ?? []; $fbp = $o['fallback'] ?? 'none'; $tries = 0;
    $cands = [];
    if ($fbp !== 'none' && $fbp !== $provider && isset(PROVIDERS[$fbp]) && !in_array($fbp, $dis, true) && api_key($fbp) !== '') $cands[] = $fbp;
    $cands = array_merge($cands, failover_chain($provider, $fbp, $dis));
    foreach ($cands as $alt) {   // the backup first, then other active AIs (at most 4 tries, stop after 120 s)
        if ($out !== '' || $tries >= 4 || microtime(true) - $t > 120) break;
        $tries++;
        try { $out = call_with_images($alt, $system, $prompt, $o['images'] ?? [], $skipped); if ($out === '') throw new RuntimeException('empty reply'); $failover = true; $used = $alt; $error .= " | retried on $alt"; }
        catch (Throwable $e2) { $out = ''; $error .= " | $alt failed: " . $e2->getMessage(); }
    }
    return ['images_skipped' => $skipped, 'step' => $n, 'agent' => $agent, 'requested' => $provider, 'used' => $used, 'model' => model_of($used), 'failover_used' => $failover,
            'status' => $out === '' ? 'error' : 'ok', 'ms' => (int)((microtime(true) - $t) * 1000), 'error' => $error, 'output' => $out];
}
function test_provider(string $p, ?string $model = null): array {
    $t = microtime(true); $m = ($model !== null && model_clean($model) !== '') ? model_clean($model) : model_of($p); $base = ['model' => $m];
    try { $r = call_provider($p, 'Reply with the single word OK.', 'ping', [], $m); return $base + ['ok' => true, 'ms' => (int)((microtime(true) - $t) * 1000), 'reply' => substr(trim($r), 0, 40)]; }
    catch (Throwable $e) { return $base + ['ok' => false, 'ms' => (int)((microtime(true) - $t) * 1000), 'error' => $e->getMessage()]; }
}
function extract_html(string $s): string {
    return preg_match('/```html\s*(.*?)```/s', $s, $m) ? trim($m[1]) : (stripos($s, '<html') !== false ? $s : '');
}
function run_pipeline(string $prompt, string $mode, string $stack, string $outage, array $opt = []): array {
    $o = ['retries' => $opt['retries'] ?? 1, 'fallback' => $opt['fallback'] ?? 'groq', 'outage' => $outage];
    $bp = $opt['backend'] ?? 'claude'; $sp = $opt['security'] ?? 'claude';
    $steps = []; $pdo = db(); $rid = null;
    if ($pdo) { $pdo->prepare('INSERT INTO pipeline_runs (prompt,frontend_mode,stack,outage_sim) VALUES (?,?,?,?)')->execute([$prompt, $mode, $stack, $outage]); $rid = (int)$pdo->lastInsertId(); }
    $fsys = 'You are the Frontend Agent. Return ONE self-contained HTML file (inline CSS and JS, no external resources) in a single ```html block, then 3 short bullet notes.' . front_hint($stack);
    if ($mode !== 'both') { $steps[] = run_agent(1, 'frontend', $mode, $fsys, $prompt, $o); }
    else {
        $steps[] = run_agent(1, 'frontend', 'openai', $fsys, $prompt, $o);
        $steps[] = run_agent(2, 'frontend', 'gemini', $fsys . ' Improve the supplied draft: interactivity and accessibility.', "Feature: $prompt\n\nDraft:\n" . end($steps)['output'], $o);
    }
    $fe = end($steps)['output'];
    $n = count($steps);
    $steps[] = run_agent($n + 1, 'backend', $bp, backend_sys($stack, $opt['server'] ?? 'xampp', $opt['lang'] ?? 'auto'), "Feature: $prompt\n\nFrontend context:\n" . substr($fe, 0, 6000), $o);
    $be = end($steps)['output'];
    $steps[] = run_agent($n + 2, 'security', $sp, 'You are the Security Agent for ' . stack_label($stack) . '.' . target_note($opt['server'] ?? 'xampp') . ' Review against OWASP Top 10: auth/session, injection, XSS, CSRF, validation. List findings with severity and concrete fixes.', "Frontend:\n" . substr($fe, 0, 5000) . "\n\nBackend:\n" . substr($be, 0, 5000), $o);
    $failover = (int)(bool)array_filter($steps, fn($s) => $s['failover_used']);
    $status = array_filter($steps, fn($s) => $s['status'] === 'error') ? 'error' : 'ok';
    if ($pdo && $rid) {
        $q = $pdo->prepare('INSERT INTO agent_trace_logs (run_id,step_no,agent,provider_requested,provider_used,failover_used,status,duration_ms,error_message,output) VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($steps as $s) $q->execute([$rid, $s['step'], $s['agent'], $s['requested'], $s['used'], (int)$s['failover_used'], $s['status'], $s['ms'], $s['error'], $s['output']]);
        $pdo->prepare('UPDATE pipeline_runs SET status=?, failover_used=? WHERE id=?')->execute([$status, $failover, $rid]);
    }
    foreach ($steps as &$s) { if ($s['agent'] === 'frontend') $s['html'] = extract_html($s['output']); } unset($s);
    return ['run_id' => $rid, 'status' => $status, 'failover_used' => (bool)$failover, 'db_logged' => (bool)$rid, 'steps' => $steps];
}
function history(): array {
    $pdo = db();
    return $pdo ? $pdo->query('SELECT id,prompt,status,failover_used,created_at FROM pipeline_runs ORDER BY id DESC LIMIT 10')->fetchAll(PDO::FETCH_ASSOC) : [];
}

/* ---- Chat mode: one agent per request so the UI can show live progress ---- */
function agent_spec(string $agent, string $stack, string $prompt, string $ctx, string $ctx2, string $variant, string $server = 'xampp', string $lang = 'auto', string $kind = ''): array {
    $cr = creative_spec($agent, $kind, $prompt, $ctx);
    if ($cr) return $cr;
    if ($agent === 'analyst') return ['You are the Request Analyst for a web building studio called AI Lab. Work out what the user wants. Reply with ONLY one JSON object, no markdown: {"intent":"build|refine|question|image|logo|banner|video|other","summary":"one sentence restating the request","brief":"for build or refine: a complete, specific brief for the builders (features, fields, behaviour, style, and how to use any attached data); empty for a question","reply":"for a question: a helpful, direct answer using the attached files if relevant; otherwise a one-line note on what will be built","tasks":[{"intent":"same values as intent","summary":"one sentence","brief":"complete brief for this one deliverable only"}]}. MULTIPLE REQUESTS: when the message asks for more than one deliverable (for example a logo and a banner, a website and a logo, an image and a caption), put EACH deliverable in tasks, in the order asked (maximum 4), every task with its own intent, summary and complete brief that covers only that deliverable, and set the top-level intent, summary and brief to the first task. When there is only one deliverable, set tasks to an empty array.

INTENT RULES (follow strictly):
- question: the user is chatting, asking for information, reading or summarizing an attached file, asking how something works, or asking to change AI Lab itself (API keys, models, routing, Grok/Gemini/Claude settings, failover, config.php, providers). Answer in reply. Do NOT build or refine a website for these.
- refine: ONLY when a page already exists in the live preview AND the user clearly asks to change that generated page (layout, colours, text, sections, features of the preview site). Not for AI Lab configuration.
- build: the user wants a NEW website/page/app created from scratch.
- image / logo / banner / video / other: media or written content requests as named.
When unsure between question and refine, prefer question. Mentions of "model", "Grok", "API key", "settings", "routing", "README", "config", or "use X as the model" are almost always question, not refine or build. If the context says the user chose the category website, only use build, refine or question. When attached files are present and the user asks for review or analysis, put concrete findings in reply (quote relevant lines when possible).', "Context:\n" . substr($ctx, 0, 48000) . "\n\nUser message:\n" . $prompt];
    $fsys = 'You are the Frontend Agent. Return ONE self-contained HTML file (inline CSS and JS, no external resources) in a single ```html block, then 3 short bullet notes.' . front_hint($stack);
    if ($agent === 'frontend') {
        if ($variant === 'refine')  return [$fsys . ' Apply the requested change to the supplied page and return the FULL updated file.', "Change request: $prompt\n\nCurrent page:\n" . substr($ctx, 0, 12000)];
        if ($variant === 'improve') return [$fsys . ' Improve the supplied draft: interactivity and accessibility.', "Feature: $prompt\n\nDraft:\n" . substr($ctx, 0, 12000)];
        return [$fsys, $prompt];
    }
    if ($agent === 'backend') return [backend_sys($stack, $server, $lang), "Feature: $prompt\n\nFrontend context:\n" . substr($ctx, 0, 6000)];
    return ['You are the Security Agent for ' . stack_label($stack) . '.' . target_note($server) . ' Review against OWASP Top 10: auth/session, injection, XSS, CSRF, validation. List findings with severity and concrete fixes.', "Frontend:\n" . substr($ctx, 0, 5000) . "\n\nBackend:\n" . substr($ctx2, 0, 5000)];
}
function pipeline_begin(string $prompt, string $mode, string $stack, string $outage): ?int {
    $pdo = db(); if (!$pdo) return null;
    $pdo->prepare('INSERT INTO pipeline_runs (prompt,frontend_mode,stack,outage_sim) VALUES (?,?,?,?)')->execute([$prompt, $mode, $stack, $outage]);
    return (int)$pdo->lastInsertId();
}
function pipeline_trace(?int $rid, array $s): void {
    $pdo = db(); if (!$pdo || !$rid) return;
    $pdo->prepare('INSERT INTO agent_trace_logs (run_id,step_no,agent,provider_requested,provider_used,failover_used,status,duration_ms,error_message,output) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$rid, $s['step'], $s['agent'], $s['requested'], $s['used'], (int)$s['failover_used'], $s['status'], $s['ms'], $s['error'], $s['output']]);
}
function pipeline_finish(?int $rid, string $status, bool $failover): void {
    $pdo = db(); if (!$pdo || !$rid) return;
    $pdo->prepare('UPDATE pipeline_runs SET status=?, failover_used=? WHERE id=?')->execute([$status === 'error' ? 'error' : 'ok', (int)$failover, $rid]);
}
function pipeline_load(int $id): ?array {
    $pdo = db(); if (!$pdo) return null;
    $q = $pdo->prepare('SELECT id,prompt,stack,status,failover_used FROM pipeline_runs WHERE id=?'); $q->execute([$id]);
    $run = $q->fetch(PDO::FETCH_ASSOC); if (!$run) return null;
    $t = $pdo->prepare('SELECT step_no,agent,provider_requested,provider_used,failover_used,status,duration_ms,error_message,output FROM agent_trace_logs WHERE run_id=? ORDER BY step_no'); $t->execute([$id]);
    $steps = [];
    foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $s = ['step' => (int)$x['step_no'], 'agent' => $x['agent'], 'requested' => $x['provider_requested'], 'used' => $x['provider_used'],
              'failover_used' => (bool)$x['failover_used'], 'status' => $x['status'], 'ms' => (int)$x['duration_ms'], 'error' => $x['error_message'], 'output' => (string)$x['output']];
        if ($s['agent'] === 'frontend') $s['html'] = extract_html($s['output']);
        $steps[] = $s;
    }
    return ['run_id' => (int)$run['id'], 'prompt' => $run['prompt'], 'stack' => $run['stack'], 'status' => $run['status'],
            'failover_used' => (bool)$run['failover_used'], 'db_logged' => true, 'steps' => $steps];
}

/* ---- Creative studio: director, vector designer, writer, image and video generators ---- */
// ---- Skills: reusable instruction files in skills/*.md (front matter + body) ----
function skill_load(string $id): string {
    if (!preg_match('/^[a-z0-9-]{1,40}$/', $id)) return '';
    $f = __DIR__ . '/skills/' . $id . '.md';
    if (!is_file($f)) return '';
    $t = (string)file_get_contents($f);
    return trim(preg_replace('/\A---\R.*?\R---\R/s', '', $t, 1));   // drop the front matter
}
function assistant_persona(): string {   // skills/ai-lab-assistant.md: AI Lab's own voice for chat replies
    $p = skill_load('ai-lab-assistant');
    if ($p === '') return '';
    return "PERSONA AND SKILLS (they shape the wording and quality of everything you write for the user, including the reply field). The output format and the intent rules further below always win where they conflict with this persona.\n<<<PERSONA\n" . $p . "\nPERSONA>>>\n\n";
}
function creative_spec(string $agent, string $kind, string $prompt, string $ctx): ?array {
    if ($agent === 'director') {
        $hints = ['logo' => 'A logo: simple flat mark, few shapes, centered, plain background, no photo realism. Describe the symbol only, with no letters or words in the prompt. Aspect must be 1:1.',
                  'banner' => 'A banner: wide composition with clear space for text, strong focal point. Prefer aspect 21:9 or 16:9. The prompt describes ONLY the background artwork (scene, shapes, colors, lighting, mood) and must NOT ask for any text, letters, words, logo or watermark, because image models misspell text; the text is added afterwards.',
                  'video' => 'A short video (about 8 seconds): describe scene, subject, camera movement, lighting and mood in one flowing paragraph. Aspect must be 16:9 or 9:16.',
                  'image' => 'An image: subject, style, composition, lighting, colors and mood.'];
        $hint = $hints[$kind] ?? 'An image.';
        return ['You are the Creative Director. Turn the request into one detailed generation prompt. ' . $hint . ' Reply with ONLY one JSON object, no markdown: {"title":"2-4 word file title","text":"the exact words that must appear on the design (brand name, tagline), copied letter for letter from the request, or empty if none","prompt":"the full generation prompt in English, under 1200 characters","aspect":"one of 1:1, 16:9, 9:16, 4:3, 3:4, 3:2, 2:3, 21:9","notes":"one short sentence on the creative choices"}.',
                "Request:\n" . $prompt];
    }
    if ($agent === 'vector') {
        $vb = $kind === 'banner' ? 'viewBox="0 0 1500 500"' : 'viewBox="0 0 400 400"';
        $bg = $ctx === 'overlay'
            ? ' This SVG is placed on top of a separate background image, so do NOT draw a full-size background rectangle: leave the background transparent and draw only the text, logo mark and a few accent shapes. Make the text bold and high-contrast, with a soft dark shadow or a semi-transparent panel behind it so it stays readable on any background.'
            : ' Include a complete background.';
        return ['You are the Vector Designer. Return ONE standalone SVG (' . $vb . ', xmlns set) in a single ```svg block, then 2 short bullet notes. Use only basic shapes, paths, gradients and text with font-family system-ui,sans-serif. No scripts, no external resources, no embedded raster images. Keep it clean, scalable and under 6000 characters. Any text the request names MUST appear exactly as written, spelled letter for letter, large with generous margins.' . $bg,
                'Create a ' . ($kind === 'banner' ? 'banner' : 'logo') . ":\n" . $prompt];
    }
    if ($agent === 'writer') {
        if ($kind === 'chat') {   // Chat category: one quick, conversational reply (no analyzer)
            return [assistant_persona() . 'QUICK CHAT MODE: reply directly and briefly, like a fast messaging assistant. Lead with the answer, keep it short unless the user asks for depth, and use the user\'s language (English, Filipino or Taglish). Use the user\'s name only when it is given in the context and it feels natural, not in every message. Do not offer to build a website unless the user asks for one. If the message is only a greeting, greet back warmly in the same language, use the user\'s name if the context gives one, and ask in one short sentence what they need.',
                "Context (first line is the user name, then the recent conversation):\n" . substr($ctx, 0, 8000) . "\n\nUser: " . $prompt];
        }
        if ($kind === 'supportintake') {
            return ['You are the intake checker for the "Website Support Assistant" skill. The user must give business details so the skill can be filled in. Read ALL the user messages (the context lists every message so far, oldest first) and reply with ONLY one JSON object, no markdown: {"intent":"help|details|unclear","ready":true|false,"fields":{"name":"","offer":"","persona":"","contact":"","live":""},"missing":["name","offer","persona","contact","live"],"reply":""}. Field meanings: name = website or business name, offer = what it sells or does, persona = tone or character of the assistant, contact = support email or contact page link, live = live-agent button or link. RULES: copy a field only if the user actually wrote it, never invent or guess one, and combine details spread over several messages. intent: help = the user asks how this works or how to fill it in; details = the message contains at least one business detail; unclear = random words, a general question, or nothing usable. ready = true ONLY when name AND offer are both present and believable (not placeholders like "my business" or "something"); persona, contact and live are optional. missing = the keys not yet given (for ready=true still list the optional ones that are empty). reply = empty when ready is true. When ready is false, write reply in the user\'s language (English, Filipino or Taglish, mirror them), maximum 900 characters, plain text, no markdown symbols: (1) one friendly sentence saying what you understood so far, or that you need details, or for intent help a two-sentence explanation of what this does (it fills a ready-made website support-assistant prompt with your business details); (2) a short numbered list of ONLY the details still needed, each with a tiny example; (3) one copy-ready example message on a line starting with "Example:". Never repeat details back that the user did not give.', "All user messages so far:\n" . substr($ctx, 0, 6000) . "\n\nLatest message:\n" . $prompt];
        }
        if ($kind === 'support') {
            $sk = skill_load('support-assistant');
            if ($sk === '') return ['You are a clear, practical writer.', $prompt . "\n\n(The skill file skills/support-assistant.md is missing, so say so and stop.)"];
            return ['You are applying the "Website Support Assistant" skill. The text between the SKILL markers is a system-prompt template for a website chat assistant. Using the business details in the user message, return the COMPLETE, final system prompt in a single ```text block: replace [Website Name], [describe your business/platform...], [Insert specific persona...], [Support Email / Contact Page Link] and [Live Agent Button/Link] with the user\'s details, keep every section (0 to 7) and its rules unchanged, and keep the {{current_date}}, {{current_page_url}}, {{logged_in_status_or_tier}} and {{retrieved_documents}} runtime variables exactly as written. Never invent details: for anything the user did not give, keep the bracket placeholder as is. After the block add a short "Still needed" list (maximum 5 bullets) naming the placeholders left open. Translate nothing: the template language stays as written.' . "\n\n<<<SKILL\n" . $sk . "\nSKILL>>>", $prompt];
        }
        if ($kind === 'storyboard') return ['You are a video storyboard writer. Write a numbered shot list (3 to 6 shots with seconds and camera moves) and finish with a line starting "Prompt:" holding one ready-to-paste text-to-video prompt.', $prompt];
        return [assistant_persona() . 'You are a clear, practical writer. Produce exactly what the user asks for (copy, captions, slogans, scripts, names, plans or documents). Be concise, use the attached data when relevant, and do not add commentary about being an AI.', $prompt];
    }
    return null;
}
function extract_svg(string $s): string {
    if (preg_match('/```svg\s*(.*?)```/s', $s, $m)) $s = $m[1];
    if (!preg_match('/<svg\b.*<\/svg>/is', $s, $m)) return '';
    $svg = trim($m[0]);
    $svg = preg_replace('#<(script|foreignObject|iframe|object|embed)\b.*?</\1>#is', '', $svg);
    $svg = preg_replace('#<(script|foreignObject|iframe|object|embed)\b[^>]*/?>#is', '', $svg);
    $svg = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $svg);
    $svg = preg_replace('/\s(?:xlink:)?href\s*=\s*("\s*(?:https?:|javascript:)[^"]*"|\'\s*(?:https?:|javascript:)[^\']*\')/i', '', $svg);
    if (stripos($svg, 'xmlns=') === false) $svg = preg_replace('/<svg\b/i', '<svg xmlns="http://www.w3.org/2000/svg"', $svg, 1);
    return $svg;
}
function media_dir(): string {
    $d = MEDIA_DIR;
    if (!is_dir($d)) @mkdir($d, 0775, true);
    if (is_dir($d) && !is_file("$d/.htaccess"))
        @file_put_contents("$d/.htaccess", "<IfModule mod_authz_core.c>\n<FilesMatch \"\\.(php|phtml|phar|pl|cgi)$\">\nRequire all denied\n</FilesMatch>\n</IfModule>\n");
    return $d;
}
function media_cleanup(): void {
    $lim = time() - MEDIA_DAYS * 86400;
    foreach (glob(media_dir() . '/*.*') ?: [] as $f) if (is_file($f) && filemtime($f) < $lim) @unlink($f);
}
function media_save(string $bytes, string $ext): string {
    $ext = preg_replace('/[^a-z0-9]/', '', strtolower($ext));
    if (!in_array($ext, ['png', 'jpg', 'webp', 'gif', 'mp4'], true)) $ext = 'png';
    $name = date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dir = media_dir();
    if (@file_put_contents("$dir/$name", $bytes) === false) throw new RuntimeException('Cannot write to the media folder. Check that it exists and is writable.');
    media_cleanup();
    return 'media/' . $name;
}
/** Universal format: re-encode PNG/WebP/GIF as JPEG (white background, quality 92). Needs PHP GD; without it the original file is kept. */
function to_jpeg(string $bytes, string $ext): array {
    if ($ext === 'jpg' || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return [$bytes, $ext];
    $src = @imagecreatefromstring($bytes); if (!$src) return [$bytes, $ext];
    $w = imagesx($src); $h = imagesy($src); $dst = imagecreatetruecolor($w, $h);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
    ob_start(); $ok = imagejpeg($dst, null, 92); $out = (string)ob_get_clean();
    return ($ok && $out !== '') ? [$out, 'jpg'] : [$bytes, $ext];
}
/** Saves a JPEG sent by the browser as a data: URL (used for SVG logos and banners rendered to JPEG). */
function media_save_jpeg_dataurl(string $u): string {
    if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $u, $m) || strlen($u) > 12000000) throw new RuntimeException('Not a valid JPEG');
    $b = base64_decode($m[1], true);
    if ($b === false || strncmp($b, "\xFF\xD8", 2) !== 0) throw new RuntimeException('Not a valid JPEG');
    return media_save($b, 'jpg');
}
function http_get(string $url, array $headers = [], int $timeout = 120): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4, CURLOPT_TIMEOUT => $timeout, CURLOPT_HTTPHEADER => $headers]);
    $res = curl_exec($ch); $err = curl_error($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); curl_close($ch);
    if ($res === false) throw new RuntimeException("cURL error: $err" . (stripos($err, 'SSL') !== false ? ' (XAMPP: set curl.cainfo to cacert.pem in php.ini, see the setup guide)' : ''));
    return [$code, $res, $ct];
}
function aspect_dims(string $a): array {
    $m = ['1:1' => [1024, 1024], '16:9' => [1280, 720], '9:16' => [720, 1280], '4:3' => [1024, 768], '3:4' => [768, 1024], '3:2' => [1152, 768], '2:3' => [768, 1152], '21:9' => [1344, 576]];
    return $m[$a] ?? [1024, 1024];
}
function ext_from_mime(string $mime): string {
    if (stripos($mime, 'jpeg') !== false || stripos($mime, 'jpg') !== false) return 'jpg';
    if (stripos($mime, 'webp') !== false) return 'webp';
    if (stripos($mime, 'gif') !== false) return 'gif';
    return 'png';
}
/** Returns [bytes, ext]. Throws on failure. */
function image_bytes(string $provider, string $prompt, string $aspect): array {
    [$w, $h] = aspect_dims($aspect);
    if ($provider === 'pollinations') {
        $url = 'https://image.pollinations.ai/prompt/' . rawurlencode(substr($prompt, 0, 900)) . "?width=$w&height=$h&model=" . rawurlencode(MEDIA_MODELS['pollinations']) . '&nologo=true&seed=' . random_int(1, 999999);
        for ($try = 0; $try < 3; $try++) {   // the free service answers 429 or 5xx when busy: wait a little and retry
            [$code, $body, $ct] = http_get($url, [], 150);
            if (($code === 429 || $code >= 500) && $try < 2) { sleep(3 * ($try + 1)); continue; }
            break;
        }
        if ($code >= 400 || stripos($ct, 'image/') !== 0) throw new RuntimeException("Pollinations HTTP $code: " . substr(trim(strip_tags($body)), 0, 160));
        return [$body, ext_from_mime($ct)];
    }
    if ($provider === 'gemini') {
        $key = api_key('gemini'); if ($key === '') throw new RuntimeException('No API key set for gemini');
        $j = post_json('https://generativelanguage.googleapis.com/v1beta/models/' . MEDIA_MODELS['gemini'] . ':generateContent', ["x-goog-api-key: $key"], [
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE'], 'imageConfig' => ['aspectRatio' => $aspect]]], 'gemini');
        foreach ($j['candidates'][0]['content']['parts'] ?? [] as $p) {
            $d = $p['inlineData'] ?? $p['inline_data'] ?? null;
            if ($d && !empty($d['data'])) return [base64_decode($d['data']), ext_from_mime($d['mimeType'] ?? $d['mime_type'] ?? 'image/png')];
        }
        throw new RuntimeException('Gemini returned no image (the prompt may have been blocked)');
    }
    if ($provider === 'openai') {
        $key = api_key('openai'); if ($key === '') throw new RuntimeException('No API key set for openai');
        $m = MEDIA_MODELS['openai']; $wide = $w > $h; $tall = $h > $w;
        $size = $m === 'dall-e-3' ? ($wide ? '1792x1024' : ($tall ? '1024x1792' : '1024x1024')) : ($wide ? '1536x1024' : ($tall ? '1024x1536' : '1024x1024'));
        $body = ['model' => $m, 'prompt' => $prompt, 'size' => $size, 'n' => 1];
        if ($m === 'dall-e-3' || $m === 'dall-e-2') $body['response_format'] = 'b64_json';
        $j = post_json('https://api.openai.com/v1/images/generations', ["Authorization: Bearer $key"], $body, 'openai');
        $d = $j['data'][0] ?? [];
        if (!empty($d['b64_json'])) return [base64_decode($d['b64_json']), 'png'];
        if (!empty($d['url'])) { [$code, $b, $ct] = http_get($d['url']); if ($code < 400 && $b !== '') return [$b, ext_from_mime($ct)]; }
        throw new RuntimeException('OpenAI returned no image');
    }
    throw new RuntimeException("Unknown image model $provider");
}
function gen_image(string $provider, string $prompt, string $aspect, bool $fallback): array {
    $t = microtime(true); $err = null; $img = null; $failover = false;
    if (!in_array($provider, ['pollinations', 'gemini', 'openai'], true)) $provider = 'pollinations';
    $used = $provider;
    $prompt = trim(substr($prompt, 0, 1800));
    try { $img = image_bytes($provider, $prompt, $aspect); } catch (Throwable $e) { $err = $e->getMessage(); }
    if ($img === null && $fallback && $provider !== 'pollinations') {
        $failover = true; $used = 'pollinations'; $err .= ' | retried on pollinations';
        try { $img = image_bytes('pollinations', $prompt, $aspect); } catch (Throwable $e2) { $err .= ' | pollinations failed: ' . $e2->getMessage(); }
    }
    $r = ['step' => 0, 'agent' => 'image', 'requested' => $provider, 'used' => $used, 'failover_used' => $failover, 'ms' => (int)((microtime(true) - $t) * 1000), 'model' => MEDIA_MODELS[$used] ?? $used];
    if ($img === null || $img[0] === '') return $r + ['status' => 'error', 'error' => $err ?: 'No image returned', 'url' => ''];
    try { $img = to_jpeg($img[0], $img[1]); $url = media_save($img[0], $img[1]); } catch (Throwable $e3) { return $r + ['status' => 'error', 'error' => $e3->getMessage(), 'url' => '']; }
    return $r + ['status' => 'ok', 'error' => $err, 'url' => $url];
}
function veo_start(string $prompt, string $aspect): string {
    $key = api_key('gemini'); if ($key === '') throw new RuntimeException('No API key set for gemini (Veo uses your Gemini key)');
    $j = post_json('https://generativelanguage.googleapis.com/v1beta/models/' . MEDIA_MODELS['veo'] . ':predictLongRunning', ["x-goog-api-key: $key"], [
        'instances' => [['prompt' => substr(trim($prompt), 0, 1500)]],
        'parameters' => ['aspectRatio' => $aspect === '9:16' ? '9:16' : '16:9']], 'gemini');
    if (empty($j['name'])) throw new RuntimeException('Veo did not return an operation id');
    return (string)$j['name'];
}
function veo_poll(string $op): array {
    if (!preg_match('#^models/[\w.\-]+/operations/[\w.\-]+$#', $op)) return ['status' => 'error', 'error' => 'Bad operation id'];
    $key = api_key('gemini'); if ($key === '') return ['status' => 'error', 'error' => 'No API key set for gemini'];
    try {
        [$code, $body] = http_get("https://generativelanguage.googleapis.com/v1beta/$op", ["x-goog-api-key: $key"], 60);
        $j = json_decode($body, true);
        if ($code >= 400 || !is_array($j)) return ['status' => 'error', 'error' => "HTTP $code: " . substr($body, 0, 200)];
        if (!empty($j['error'])) return ['status' => 'error', 'error' => (string)($j['error']['message'] ?? 'Video failed')];
        if (empty($j['done'])) return ['status' => 'running'];
        $resp = $j['response']['generateVideoResponse'] ?? [];
        $uri = $resp['generatedSamples'][0]['video']['uri'] ?? '';
        if ($uri === '') return ['status' => 'error', 'error' => 'No video returned' . (!empty($resp['raiMediaFilteredReasons'][0]) ? ': ' . $resp['raiMediaFilteredReasons'][0] : ' (the prompt may have been blocked)')];
        [$c2, $mp4] = http_get($uri, ["x-goog-api-key: $key"], 240);
        if ($c2 >= 400 || $mp4 === '') return ['status' => 'error', 'error' => "Could not download the video (HTTP $c2)"];
        return ['status' => 'done', 'url' => media_save($mp4, 'mp4')];
    } catch (Throwable $e) { return ['status' => 'error', 'error' => $e->getMessage()]; }
}
