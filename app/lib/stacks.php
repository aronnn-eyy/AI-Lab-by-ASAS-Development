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
    return 'You are the Backend Agent. ' . stack_spec($stack) . target_note($server, $lang) . css_note() . ' Output: REST endpoints or routes, request validation rules, SQL schema in a ```sql block (skip it if the stack has no SQL), server workflow, and the code files.';
}
function front_hint(string $stack): string {
    return ' Target stack: ' . stack_label($stack) . '. This single HTML file is the visual prototype, so structure its sections so they map cleanly onto that stack\'s templates or components.' . css_note();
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
