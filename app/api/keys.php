<?php
/* API: API keys, accounts, profiles and model choice. Every function receives the decoded JSON body and writes its own JSON reply. */
function api_config(array $in): void {
    // save keys into an account (the universal one unless "acct" is given) or remove one key from it
    $tid = (string)($in['acct'] ?? ($_SESSION['uni'] ?? ''));
    $kin = array_filter(is_array($in['keys'] ?? null) ? $in['keys'] : [], fn($v, $p) => is_string($v) && trim($v) !== '' && isset(API_KEYS[$p]), ARRAY_FILTER_USE_BOTH);
    if ($kin) {
        if (!isset($_SESSION['accts'][$tid])) { $tid = acct_create('Default'); $_SESSION['uni'] = $tid; }   // first key saved before any account exists
        foreach ($kin as $p => $v) {
            $_SESSION['accts'][$tid]['keys'][$p] = substr(trim($v), 0, 600);
            if ($tid === ($_SESSION['uni'] ?? '')) unset($_SESSION['pick'][$p]); else $_SESSION['pick'][$p] = $tid;   // the AI now uses the key just saved
        }
    }
    foreach ((array)($in['clear'] ?? []) as $p) if (is_string($p) && isset(API_KEYS[$p]) && isset($_SESSION['accts'][$tid])) {   // remove one saved key
        unset($_SESSION['accts'][$tid]['keys'][$p]);
        if (($_SESSION['pick'][$p] ?? '') === $tid) unset($_SESSION['pick'][$p]);
    }
    echo json_encode(key_state()); return;
}
function api_account(array $in): void {
    // add / rename / delete a username, choose the universal account, or switch one AI to another account
    $op = (string)($in['op'] ?? ''); $id = (string)($in['id'] ?? ''); $nm = acct_clean((string)($in['name'] ?? ''));
    $bad = function (string $m) { http_response_code(422); exit(json_encode(['error' => $m])); };
    if ($op === 'add' || $op === 'rename') {
        if ($nm === '') $bad('Type a profile name');
        if (acct_dup($nm, $op === 'rename' ? $id : '')) $bad('That profile name already exists');
    }
    if ($op === 'add') {
        if (count($_SESSION['accts']) >= 20) $bad('Up to 20 profiles');
        $_SESSION['uni'] = acct_create($nm); $_SESSION['pick'] = [];   // a new account becomes the universal one
    } elseif ($op === 'rename' && isset($_SESSION['accts'][$id])) {
        $_SESSION['accts'][$id]['name'] = $nm;
    } elseif ($op === 'delete' && isset($_SESSION['accts'][$id])) {
        unset($_SESSION['accts'][$id]);
        if (($_SESSION['uni'] ?? '') === $id) $_SESSION['uni'] = '';
        foreach ($_SESSION['pick'] as $p => $pid) if ($pid === $id) unset($_SESSION['pick'][$p]);
    } elseif ($op === 'use' && ($id === '' || isset($_SESSION['accts'][$id]))) {
        $_SESSION['uni'] = $id; $_SESSION['pick'] = [];   // choosing the universal account puts every AI on it
    } elseif ($op === 'pick') {
        $p = (string)($in['provider'] ?? '');
        if (!isset(PROVIDERS[$p])) $bad('unknown provider');
        if ($id === '') unset($_SESSION['pick'][$p]);
        elseif (!empty($_SESSION['accts'][$id]['keys'][$p])) { if ($id === ($_SESSION['uni'] ?? '')) unset($_SESSION['pick'][$p]); else $_SESSION['pick'][$p] = $id; }
        else $bad('That account has no key for this AI');
    } else $bad('Bad request');
    echo json_encode(key_state()); return;
}
function api_profile(array $in): void {
    // create or edit a profile (name, colour, icon, note, remember) and optionally save keys into it
    $bad = function (string $m) { http_response_code(422); exit(json_encode(['error' => $m])); };
    $id = (string)($in['id'] ?? ''); $nm = acct_clean((string)($in['name'] ?? ''));
    $isNew = !isset($_SESSION['accts'][$id]);
    if ($nm === '') $bad('Give the profile a name');
    if (acct_dup($nm, $isNew ? '' : $id)) $bad('A profile with that name already exists');
    if ($isNew && count($_SESSION['accts']) >= 20) $bad('Up to 20 profiles');
    if (!empty($in['remember']) && !prof_can_store()) $bad('Remembering a profile needs the PHP openssl extension (extension=openssl in php.ini).');
    if ($isNew) $id = acct_create($nm, $in);
    else $_SESSION['accts'][$id] = ['name' => $nm] + prof_clean_meta($in, $_SESSION['accts'][$id]) + $_SESSION['accts'][$id];
    foreach ((is_array($in['keys'] ?? null) ? $in['keys'] : []) as $p => $v)
        if (is_string($p) && isset(API_KEYS[$p]) && is_string($v) && trim($v) !== '') $_SESSION['accts'][$id]['keys'][$p] = substr(trim($v), 0, 600);
    if (!empty($in['use'])) { $_SESSION['uni'] = $id; $_SESSION['pick'] = []; }
    echo json_encode(key_state() + ['id' => $id]); return;
}
function api_model(array $in): void {
    // choose the model one AI uses (empty = back to the config.php default)
    $p = (string)($in['provider'] ?? ''); $m = trim((string)($in['model'] ?? ''));
    if (!isset(PROVIDERS[$p])) { http_response_code(422); exit(json_encode(['error' => 'unknown provider'])); }
    if ($m === '') unset($_SESSION['models'][$p]);
    else {
        $c = model_clean($m);
        if ($c === '') { http_response_code(422); exit(json_encode(['error' => 'Model id: use letters, digits and . _ - : / only'])); }
        $_SESSION['models'][$p] = $c;
    }
    echo json_encode(key_state()); return;
}
function api_reveal(array $in): void {
    // full key of one saved account key, only when the person presses the eye (POST + CSRF, never cached)
    $p = (string)($in['provider'] ?? ''); $aid = (string)($in['acct'] ?? (($_SESSION['pick'][$p] ?? '') ?: ($_SESSION['uni'] ?? '')));
    $k = $_SESSION['accts'][$aid]['keys'][$p] ?? '';
    if (!isset(PROVIDERS[$p]) || !is_string($k) || $k === '') { http_response_code(404); exit(json_encode(['error' => 'No saved key to show'])); }
    audit('key_revealed', ['provider' => $p]); header('Cache-Control: no-store'); echo json_encode(['key' => $k]); return;
}
