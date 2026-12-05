<?php
/* Accounts and profiles: several named key sets, one universal account, per-AI switch; key lookup and masking. */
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
