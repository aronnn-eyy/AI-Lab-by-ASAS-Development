<?php
/* Stacks, language and server targets, provider picking. */
function stacks(): array {
    static $s = null;
    if ($s === null) $s = json_decode((string)@file_get_contents(CONFIG_DIR . '/stacks.json'), true) ?: [];
    return $s;
}
function pick_stack($v): string { return is_string($v) && ($v === 'auto' || isset(stacks()[$v])) ? $v : 'php-mysql'; }
function stack_label(string $id): string { return $id === 'auto' ? 'the best-fit stack (you choose)' : (stacks()[$id]['label'] ?? $id); }
function stack_spec(string $id): string {
    if ($id === 'auto') return 'Choose the best-fit technology stack for this request (prefer native PHP 8 + MySQL on XAMPP unless the request clearly needs something else), say which one on the first line, and then follow its normal folder structure. Put each code file in its own fenced block whose first line is a comment naming its path, for example `// file: api/save.php`.';
    return 'Target stack: ' . stack_label($id) . '. ' . (stacks()[$id]['spec'] ?? '');
}
function backend_sys(string $stack, string $server = 'xampp', string $lang = 'auto'): string {
    return 'You are the Backend Agent. ' . stack_spec($stack) . target_note($server, $lang) . css_note() . adv_note() . ' Output: REST endpoints or routes, request validation rules, SQL schema in a ```sql block (skip it if the stack has no SQL), server workflow, and the code files.';
}
function front_hint(string $stack): string {
    return ' Target stack: ' . stack_label($stack) . '. This single HTML file is the visual prototype, so structure its sections so they map cleanly onto that stack\'s templates or components.' . css_note() . adv_note(true);
}
function targets(): array {
    static $t = null;
    if ($t === null) $t = json_decode((string)@file_get_contents(CONFIG_DIR . '/targets.json'), true) ?: ['languages' => [], 'servers' => []];
    return $t;
}
function pick_lang($v): string { return is_string($v) && isset(targets()['languages'][$v]) ? $v : 'auto'; }
function pick_css($v): string { return is_string($v) && isset(targets()['styles'][$v]) ? $v : 'native'; }
function pick_server($v): string { return is_string($v) && isset(targets()['servers'][$v]) ? $v : 'xampp'; }
/** Extra instructions for the agents: which language to use and which server the site will run on (localhost or online). */
function target_note(string $server, string $lang = 'auto'): string {
    $n = '';
    if ($lang !== 'auto' && isset(targets()['languages'][$lang])) $n .= ' Language to use: ' . targets()['languages'][$lang]['label'] . '. Keep the backend in this language.';
    $s = targets()['servers'][$server] ?? null;
    if ($s) $n .= ' Run target: ' . $s['label'] . ' (' . ($s['mode'] === 'online' ? 'online, production' : 'localhost, development') . '). ' . ($s['spec'] ?? '');
    return $n;
}
/** Styling instruction (native CSS, Tailwind, Bootstrap) for the frontend and backend agents. The choice comes from the request (ropts sets it). */
function css_note(): string {
    $t = targets()['styles'][$GLOBALS['ailab_css'] ?? 'native']['spec'] ?? '';
    return $t === '' ? '' : ' ' . $t . ' The Styling choice overrides any CSS framework named in the stack description.';
}
function pick_provider($v, string $default): string { return is_string($v) && isset(PROVIDERS[$v]) ? $v : $default; }

/* ---- Advanced build settings (icons instead of emoji, design, quality, backend, extras) ----
   The fields, their choices and the sentence each choice adds to the prompt all live in config/targets.json ("advanced"), so the
   dialog and the server read the same list. Anything missing or not on the list falls back to its default, so a bad value can never reach a prompt. */
function adv_fields(): array {
    static $f = null;
    if ($f === null) { $f = []; foreach ((targets()['advanced']['groups'] ?? []) as $g) foreach ($g['fields'] as $x) $f[$x['k']] = $x; }
    return $f;
}
function adv_pick($raw): array {
    $raw = is_array($raw) ? $raw : []; $out = [];
    foreach (adv_fields() as $k => $f) {
        $v = $raw[$k] ?? null; $d = $f['d'];
        switch ($f['t']) {
            case 'toggle': $out[$k] = $v === null ? (bool)$d : filter_var($v, FILTER_VALIDATE_BOOLEAN); break;
            case 'sel':    $ok = array_column($f['o'], 0); $out[$k] = is_string($v) && in_array($v, $ok, true) ? $v : $d; break;
            case 'multi':  $ok = array_column($f['o'], 0); $out[$k] = is_array($v) ? array_values(array_unique(array_filter($v, fn($x) => is_string($x) && in_array($x, $ok, true)))) : []; break;
            case 'color':  $out[$k] = is_string($v) && preg_match('/^[#a-z0-9 (),.%-]{1,40}$/i', trim($v)) ? trim($v) : ''; break;
            default:       $t = is_string($v) ? preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v) : ''; $out[$k] = preg_match('/^.{0,' . (int)($f['max'] ?? 120) . '}/su', (string)$t, $m) ? trim($m[0]) : '';
        }
    }
    return $out;
}
/** The advanced choices as extra instructions for the agents. $preview is true for the single-file HTML preview, which cannot load icon fonts. */
function adv_note(bool $preview = false): string {
    $a = $GLOBALS['ailab_adv'] ?? null; if ($a === null) $a = $GLOBALS['ailab_adv'] = adv_pick([]);
    $p = [];
    foreach (adv_fields() as $k => $f) {
        $v = $a[$k] ?? null;
        switch ($f['t']) {
            case 'toggle': if ($v && !empty($f['on'])) $p[] = $f['on']; break;
            case 'sel':    foreach ($f['o'] as $o) if ($o[0] === $v && ($o[2] ?? '') !== '') $p[] = $o[2]; break;
            case 'multi':  $w = []; foreach ($f['o'] as $o) if (in_array($o[0], (array)$v, true)) $w[] = $o[2]; if ($w) $p[] = 'Also include: ' . implode('; ', $w) . '.'; break;
            default:       if ($v !== '' && !empty($f['tpl'])) $p[] = str_replace('{v}', $v, $f['tpl']);
        }
    }
    if (!$p) return '';
    $lib = $a['iconlib'] ?? 'auto';
    if ($preview && $lib !== 'auto') $p[] = 'The preview cannot load icon fonts or scripts, so draw every icon in this preview as inline SVG in the same style as that library (never as an emoji or a text symbol); the stack templates use the library markup.';
    return ' ADVANCED BUILD SETTINGS (they override the defaults above): ' . implode(' ', $p);
}
/** Safety net: removes emoji from generated code and text when "Icons only" is on, even if the AI slipped. Plain symbols such as the check mark are left alone. */
function adv_strip_emoji(string $s): string {
    $e = '[\x{1F000}-\x{1FAFF}\x{2600}-\x{26FF}\x{2700}-\x{2712}\x{2728}\x{274C}\x{274E}\x{2753}-\x{2755}\x{2757}\x{2763}\x{2764}\x{2795}-\x{2797}\x{27A1}\x{27B0}\x{27BF}\x{2B05}-\x{2B07}\x{2B1B}\x{2B1C}\x{2B50}\x{2B55}\x{231A}\x{231B}\x{23E9}-\x{23F3}]';
    $r = preg_replace('/' . $e . '[\x{FE0F}\x{20E3}]*(?:\x{200D}' . $e . '[\x{FE0F}]*)*/u', '', $s);
    return $r === null ? $s : $r;
}
function adv_clean(array &$st, array $opt): void {
    if (!empty($opt['adv']['noemoji']) && in_array($st['agent'] ?? '', ['frontend', 'backend'], true)) {
        $st['output'] = adv_strip_emoji((string)$st['output']);
        if (!empty($st['html'])) $st['html'] = adv_strip_emoji((string)$st['html']);   // a page delivered by the update_preview skill action
        if (!empty($st['files'])) foreach ($st['files'] as &$fl) $fl['content'] = adv_strip_emoji((string)$fl['content']); unset($fl);   // files delivered by add_file
    }
}
