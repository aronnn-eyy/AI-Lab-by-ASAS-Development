<?php
/* Model choice per AI and the key/model state sent to the browser. */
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
