<?php
/* Pipeline stages and the security checklist.
   Both lists live in config/pipeline.json and config/security-checklist.json, so the settings page, the agents and the scanner read the
   same data. Anything missing or not on a list is ignored, so a bad value from the browser can never reach a prompt. */

function pipe_cfg(): array {
    static $c = null;
    if ($c === null) {
        $c = json_decode((string)@file_get_contents(CONFIG_DIR . '/pipeline.json'), true);
        if (!is_array($c) || !isset($c['stages']) || !is_array($c['stages'])) $c = ['order' => [], 'stages' => [], 'presets' => []];
    }
    return $c;
}
function pipe_stage_ids(): array {
    $c = pipe_cfg();
    return array_values(array_filter((array)($c['order'] ?? []), fn($k) => is_string($k) && isset($c['stages'][$k])));
}
function sec_cfg(): array {
    static $c = null;
    if ($c === null) {
        $c = json_decode((string)@file_get_contents(CONFIG_DIR . '/security-checklist.json'), true);
        if (!is_array($c) || !isset($c['items']) || !is_array($c['items'])) $c = ['cats' => [], 'presets' => [], 'items' => []];
    }
    return $c;
}
/** id => item */
function sec_items(): array {
    static $m = null;
    if ($m === null) { $m = []; foreach (sec_cfg()['items'] as $it) if (isset($it['id'])) $m[$it['id']] = $it; }
    return $m;
}
/** The checklist items switched on for this request. $raw is the list of ids the browser sent; no list at all means the recommended set. */
function sec_pick($raw): array {
    $all = sec_items();
    if (!is_array($raw)) return array_values(array_filter($all, fn($it) => ($it['sev'] ?? '') !== 'low'));
    $out = [];
    foreach ($all as $id => $it) if (in_array($id, $raw, true)) $out[] = $it;
    return $out;
}
/** What the browser needs to draw the Pipeline settings and the pipeline panel. */
function pipe_public(): array {
    $c = pipe_cfg(); $s = sec_cfg();
    return ['order' => pipe_stage_ids(), 'stages' => $c['stages'], 'presets' => $c['presets'] ?? [],
            'sec' => ['cats' => $s['cats'] ?? [], 'items' => $s['items'], 'presets' => $s['presets'] ?? []]];
}

/* ---- Agent prompts for the new stages ---- */
function ux_spec(string $stack, string $prompt, string $server, string $lang): array {
    $sys = 'You are the UI/UX Agent, the first step of a build pipeline. Design the interface BEFORE any code is written: the Frontend and Backend agents will follow your spec. '
         . 'Target stack: ' . stack_label($stack) . '.' . target_note($server, $lang) . css_note() . adv_note()
         . ' Reply with a compact Markdown spec and NO code, no HTML and no images. Use exactly these sections, each starting with a level-2 heading: '
         . '## Goal and audience (two sentences) '
         . '## User flows (numbered steps for each main task) '
         . '## Screens and layout (for each screen: regions, components, and how the layout changes at 360, 768 and 1280 px) '
         . '## Design tokens (palette as hex values with the role of each color, text and background pairs at WCAG AA contrast of 4.5:1 or better, font stack and type scale, spacing scale, radius, shadow) '
         . '## Components and states (for each component: default, hover, focus, active, disabled, loading, empty and error) '
         . '## Accessibility (WCAG 2.2 AA: keyboard order, visible focus, labels, aria roles, reduced motion, touch targets of at least 44 px) '
         . '## Content and microcopy (button labels, empty states, error messages) '
         . '## Data the UI needs (every field with type, required or optional, limits and validation message, plus the actions the backend must offer). '
         . 'Be specific and decisive, and keep it under 700 words.';
    return [$sys, $prompt];
}
function qa_spec(string $stack, string $prompt, string $fe, string $be, string $server): array {
    $lang = (string)(stacks()[$stack]['lang'] ?? 'php');
    $file = [
        'php'        => 'a plain PHP script that calls the endpoints with curl and prints PASS or FAIL for each case (a PHPUnit feature test for Laravel)',
        'javascript' => 'a Node test that uses the built-in node:test runner and fetch',
        'python'     => 'a pytest file that uses requests',
        'static'     => 'a small Node script that loads the HTML and checks its structure, headings, labels and links',
    ][$lang] ?? 'a small script that calls the endpoints and prints PASS or FAIL for each case';
    $sys = 'You are the QA Agent, the last step of a build pipeline. You receive the Frontend and Backend output. Find what will break and write the tests. Target stack: ' . stack_label($stack) . '.' . target_note($server)
         . ' Reply in Markdown with these level-2 headings: '
         . '## Acceptance tests (up to 10, written as Given / When / Then) '
         . '## Edge cases and negative tests (empty input, very long input, unicode, double submit, wrong role, expired session, offline) '
         . '## API tests (a table with method, path, input, expected status and expected body) '
         . '## Accessibility and responsive checks '
         . '## Bugs spotted (file or area, what is wrong, the fix; write None found if there are none). '
         . 'Then add ONE runnable test file in its own fenced code block whose first line is a comment naming its path, for example `// file: tests/api-smoke.php` (use `# file:` for Python): ' . $file
         . '. Keep everything under 900 words plus the test file.';
    return [$sys, "Feature: $prompt\n\nFrontend:\n" . substr($fe, 0, 5000) . "\n\nBackend:\n" . substr($be, 0, 5000)];
}
/** The checklist as prompt text, one line per item. */
function sec_note(array $items, string $server): string {
    $online = (targets()['servers'][$server]['mode'] ?? 'local') === 'online';
    $l = [];
    foreach ($items as $it) {
        $l[] = $it['id'] . ' | ' . $it['sev'] . ' | ' . $it['title'] . ': ' . $it['check']
             . (!empty($it['online']) && !$online ? ' [online sites only: answer na for localhost]' : '');
    }
    return implode("\n", $l);
}
function security_spec(string $stack, string $server, string $fe, string $be): array {
    $items = $GLOBALS['ailab_sec'] ?? sec_pick(null);
    $user = "Frontend:\n" . substr($fe, 0, 5000) . "\n\nBackend:\n" . substr($be, 0, 5000);
    $base = 'You are the Security Agent for ' . stack_label($stack) . '.' . target_note($server);
    if (!$items) return [$base . ' Review against OWASP Top 10: auth/session, injection, XSS, CSRF, validation. List findings with severity and concrete fixes.', $user];
    $sys = $base . ' Review the supplied Frontend and Backend against the CHECKLIST below (based on OWASP Top 10 and ASVS). For EVERY checklist item decide: pass (clearly handled in the code), fail (missing or wrong), partial (some cases handled), or na (does not apply to this build). Be specific and name the file or area. '
         . 'Reply in EXACTLY this order. (1) ONE ```json block shaped like {"results":[{"id":"INJ-01","status":"pass","finding":"at most 160 characters","fix":"at most 160 characters, empty for pass or na"}],"summary":"one sentence"} that lists every checklist item exactly once and has no other keys. '
         . '(2) A heading "## Top fixes" with a numbered list, most severe first, each with the concrete code change.'
         . "\n\nCHECKLIST (id | severity | what to verify):\n" . sec_note($items, $server);
    return [$sys, $user];
}

/* ---- Reading the Security Agent's answer ---- */
/** Parses the JSON block into one row per enabled checklist item. $items = the enabled items, or null to use whatever the answer lists (history). */
function sec_parse(string $out, ?array $items = null): array {
    $json = null;
    if (preg_match('/```json\s*(.*?)```/si', $out, $m)) $json = $m[1];
    elseif (preg_match('/\{.*"results"\s*:\s*\[.*\}/s', $out, $m)) $json = $m[0];
    $d = $json === null ? null : json_decode(trim($json), true);
    if (!is_array($d) && $json !== null) $d = json_decode((string)preg_replace('/,\s*([\]}])/', '$1', trim($json)), true);   // trailing commas
    $known = sec_items(); $res = [];
    $rs = (is_array($d) && is_array($d['results'] ?? null)) ? $d['results'] : [];
    foreach ($rs as $r) {
        if (!is_array($r)) continue;
        $id = strtoupper(trim((string)($r['id'] ?? '')));
        $st = strtolower(trim((string)($r['status'] ?? '')));
        if (!isset($known[$id]) || isset($res[$id]) || !in_array($st, ['pass', 'fail', 'partial', 'na'], true)) continue;
        $res[$id] = ['status' => $st, 'finding' => mb_substr(trim((string)($r['finding'] ?? '')), 0, 240), 'fix' => mb_substr(trim((string)($r['fix'] ?? '')), 0, 240)];
    }
    $list = $items ?? array_values(array_intersect_key($known, $res));
    $rows = [];
    foreach ($list as $it) {
        $r = $res[$it['id']] ?? ['status' => 'unchecked', 'finding' => '', 'fix' => ''];
        $rows[] = ['id' => $it['id'], 'cat' => $it['cat'], 'sev' => $it['sev'], 'title' => $it['title'], 'status' => $r['status'], 'finding' => $r['finding'], 'fix' => $r['fix'], 'scan' => false];
    }
    return ['ok' => count($res) > 0, 'summary' => is_array($d) ? mb_substr(trim((string)($d['summary'] ?? '')), 0, 300) : '', 'items' => $rows];
}
/** Counts and a weighted score (critical 5, high 3, medium 2, low 1; pass 1, partial 0.5, fail 0; na and unchecked do not count). */
function sec_score(array $rows): array {
    $w = ['critical' => 5, 'high' => 3, 'medium' => 2, 'low' => 1];
    $n = ['pass' => 0, 'fail' => 0, 'partial' => 0, 'na' => 0, 'unchecked' => 0]; $got = 0.0; $max = 0.0; $fs = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0];
    foreach ($rows as $r) {
        $s = $r['status']; $n[$s] = ($n[$s] ?? 0) + 1;
        if ($s === 'fail' || $s === 'partial') $fs[$r['sev']] = ($fs[$r['sev']] ?? 0) + 1;
        if (!in_array($s, ['pass', 'partial', 'fail'], true)) continue;
        $x = $w[$r['sev']] ?? 1; $max += $x; $got += $s === 'pass' ? $x : ($s === 'partial' ? $x / 2 : 0);
    }
    return ['counts' => $n, 'open_by_severity' => $fs, 'score' => $max > 0 ? (int)round(100 * $got / $max) : null];
}
/** A finding from the code scan overrides a "pass" (or "na" or "unchecked") for the same checklist item. */
function sec_merge(array $rows, array $findings): array {
    foreach ($findings as $f) {
        foreach ($rows as &$r) {
            if ($r['id'] !== $f['id']) continue;
            if (in_array($r['status'], ['pass', 'na', 'unchecked'], true)) { $r['status'] = 'fail'; if ($r['finding'] === '') $r['finding'] = 'Code scan: ' . $f['rule'] . ' (' . $f['where'] . ' line ' . $f['line'] . ')'; }
            $r['scan'] = true;
        }
        unset($r);
    }
    return $rows;
}

/* ---- Code scan: fixed rules, no AI. It reads the generated code and reports patterns that are almost always a problem. ---- */
function sec_rules(): array {
    static $r = null;
    if ($r !== null) return $r;
    $ph = '~your|example|change|xxx|placeholder|sample|test|dummy|\*{3}|enter_|here~i';
    return $r = [
        ['id' => 'INJ-01', 'sev' => 'critical', 'rule' => 'SQL built from request data',          're' => '~\b(?:SELECT|INSERT\s+INTO|UPDATE|DELETE\s+FROM)\b[^;\n]{0,200}["\']\s*\.\s*\$_(?:GET|POST|REQUEST|COOKIE)\b~i'],
        ['id' => 'INJ-01', 'sev' => 'critical', 'rule' => 'Variable placed inside a SQL string',   're' => '~->(?:query|exec)\s*\(\s*"[^"\n]*\$[a-z_]\w*~i'],
        ['id' => 'INJ-01', 'sev' => 'critical', 'rule' => 'SQL string joined with a value (JS)',   're' => '~\b(?:query|execute)\s*\(\s*(?:`[^`]*\$\{|"[^"\n]*"\s*\+|\'[^\'\n]*\'\s*\+)~i'],
        ['id' => 'INJ-03', 'sev' => 'critical', 'rule' => 'Code or command run with a variable',   're' => '~(?<![>:\w$])(?:eval|assert|system|exec|shell_exec|passthru|popen|proc_open)\s*\([^)\n]*\$~i'],
        ['id' => 'INJ-03', 'sev' => 'critical', 'rule' => 'eval or new Function in JavaScript',    're' => '~(?<![\w.$])(?:eval|new\s+Function)\s*\(~'],
        ['id' => 'INJ-03', 'sev' => 'critical', 'rule' => 'include or require from request data',  're' => '~\b(?:include|require)(?:_once)?\s*\(?[^;\n]*\$_(?:GET|POST|REQUEST|COOKIE)\b~i'],
        ['id' => 'INJ-03', 'sev' => 'critical', 'rule' => 'unserialize on request data',           're' => '~\bunserialize\s*\(\s*\$_(?:GET|POST|REQUEST|COOKIE)\b~i'],
        ['id' => 'INJ-04', 'sev' => 'high',     'rule' => 'Upload saved under the visitor\'s file name', 're' => '~move_uploaded_file\s*\([^;]*\$_FILES\s*\[[^\]]+\]\s*\[\s*["\']name["\']\s*\]~i'],
        ['id' => 'AUTH-01', 'sev' => 'high',    'rule' => 'Password hashed with MD5 or SHA-1',      're' => '~\b(?:md5|sha1)\s*\([^)\n]*pass(?:word|wd)?~i'],
        ['id' => 'WEB-01', 'sev' => 'high',     'rule' => 'innerHTML built from a value',           're' => '~\.innerHTML\s*\+?=[^;\n]*(?:\+|\$\{)~'],
        ['id' => 'WEB-01', 'sev' => 'high',     'rule' => 'document.write used',                    're' => '~\bdocument\.write\s*\(~'],
        ['id' => 'WEB-01', 'sev' => 'high',     'rule' => 'Request data echoed without escaping',   're' => '~\b(?:echo|print)\b[^;\n]*\$_(?:GET|POST|REQUEST|COOKIE)\b~i', 'skip' => '~htmlspecialchars|htmlentities|intval|\(int\)|json_encode|filter_var|esc_~i'],
        ['id' => 'WEB-03', 'sev' => 'low',      'rule' => 'target=_blank link without rel=noopener', 're' => '~<a\b[^>]*\btarget\s*=\s*["\']_blank["\'][^>]*>~i', 'skip' => '~noopener~i'],
        ['id' => 'WEB-04', 'sev' => 'critical', 'rule' => 'Secret written into the code',           're' => '~\b(?:api[_-]?key|secret|token|passwd|password|pwd)\b["\']?\s*(?:=>|[:=])\s*["\'][A-Za-z0-9_\-/+=]{16,}["\']~i', 'skip' => $ph],
        ['id' => 'WEB-04', 'sev' => 'critical', 'rule' => 'Key in a well-known provider format',    're' => '~\b(?:sk-[A-Za-z0-9_\-]{20,}|AIza[0-9A-Za-z_\-]{30,}|gh[pousr]_[A-Za-z0-9]{30,}|AKIA[0-9A-Z]{16})\b~', 'skip' => $ph],
        ['id' => 'WEB-05', 'sev' => 'medium',   'rule' => 'CORS open to every origin',              're' => '~Access-Control-Allow-Origin["\']?\s*[:,]\s*["\']?\*|\bcors\s*\(\s*\)|allowed_origins["\']?\s*(?:=>|:|=)\s*\[?\s*["\']\*["\']~i'],
        ['id' => 'DATA-02', 'sev' => 'medium',  'rule' => 'Token or password kept in localStorage', 're' => '~localStorage\.setItem\s*\(\s*["\'][^"\']*(?:token|jwt|password|secret)~i'],
        ['id' => 'DATA-03', 'sev' => 'medium',  'rule' => 'Database login is root',                 're' => '~(?:["\']user(?:name)?["\']\s*=>\s*["\']root["\']|\bDB_USER(?:NAME)?\s*=\s*root\b|new\s+PDO\s*\([^)]*,\s*["\']root["\'])~i'],
        ['id' => 'DATA-04', 'sev' => 'medium',  'rule' => 'Error details shown to the visitor',     're' => '~display_errors["\']?\s*[,=:]\s*["\']?(?:1|on|true)\b|\becho\b[^;\n]*->getMessage\s*\(\)|\bprint_r\s*\(\s*\$e\b~i'],
        ['id' => 'NET-01', 'sev' => 'medium',   'rule' => 'Script or stylesheet loaded over http', 're' => '~<(?:script|link)\b[^>]*\b(?:src|href)\s*=\s*["\']http://~i', 'skip' => '~http://(?:localhost|127\.0\.0\.1)~i'],
    ];
}
/** "Missing" rules: something that should be present is not anywhere in the code. [check id, severity, text, when it applies, what must be there] */
function sec_absent(): array {
    return [
        ['AUTH-02', 'medium', 'Sessions are started with no cookie flags set',            '~\bsession_start\s*\(~i',                                              '~httponly|cookie_httponly|session_set_cookie_params|session\.cookie~i'],
        ['WEB-02',  'high',   'Forms or POST handlers with no CSRF protection visible',   '~\$_POST\b|<form\b[^>]*\bmethod\s*=\s*["\']?post~i',                    '~csrf|_token|xsrf|nonce|samesite|X-CSRF~i'],
        ['AUTH-01', 'high',   'A password is read but no hashing function is visible',    '~\$_POST\s*\[\s*["\']password["\']\s*\]|req\.body\.password~i',         '~password_hash|bcrypt|argon|PASSWORD_DEFAULT|Hash::make|make_password|generate_password_hash~i'],
    ];
}
/** Pulls the code out of a model answer: each fenced block, named by its "file:" comment when it has one. */
function sec_blocks(string $text, string $label): array {
    $o = [];
    if (preg_match_all('/```[\w-]*\R(.*?)```/s', $text, $m)) {
        foreach ($m[1] as $i => $code) {
            $nm = preg_match('~^\s*(?:<\?php\s*)?(?://|\#|/\*|<!--)\s*file:\s*([\w./-]+)~m', $code, $f) ? $f[1] : $label . ' block ' . ($i + 1);
            $o[] = ['label' => $nm, 'code' => $code];
        }
    }
    if (!$o && trim($text) !== '') $o[] = ['label' => $label, 'code' => $text];
    return $o;
}
/** $parts = [['label' => 'frontend', 'text' => model answer], ...]. Returns the rules that fired, at most 5 per rule and 40 in all. */
function sec_scan(array $parts): array {
    $blocks = []; foreach ($parts as $p) foreach (sec_blocks((string)$p['text'], (string)$p['label']) as $b) $blocks[] = $b;
    $found = []; $per = []; $all = '';
    foreach ($blocks as $b) {
        $code = substr($b['code'], 0, 60000); $all .= $code . "\n";
        foreach (sec_rules() as $ri => $r) {
            if (count($found) >= 40 || ($per[$ri] ?? 0) >= 5) continue;
            if (!@preg_match_all($r['re'], $code, $m, PREG_OFFSET_CAPTURE)) continue;
            foreach ($m[0] as [$hit, $off]) {
                if (!empty($r['skip']) && preg_match($r['skip'], $hit)) continue;
                if (count($found) >= 40 || ($per[$ri] ?? 0) >= 5) break;
                $ls = strrpos(substr($code, 0, $off), "\n"); $ls = $ls === false ? 0 : $ls + 1;
                $le = strpos($code, "\n", $off); if ($le === false) $le = strlen($code);
                $snip = mb_substr((string)preg_replace('/\s+/', ' ', trim(substr($code, $ls, min($le - $ls, 400)))), 0, 110);
                $found[] = ['id' => $r['id'], 'sev' => $r['sev'], 'rule' => $r['rule'], 'where' => $b['label'], 'line' => substr_count(substr($code, 0, $off), "\n") + 1, 'snippet' => $snip];
                $per[$ri] = ($per[$ri] ?? 0) + 1;
            }
        }
    }
    foreach (sec_absent() as [$id, $sev, $rule, $when, $need]) {
        if (count($found) < 40 && preg_match($when, $all) && !preg_match($need, $all)) $found[] = ['id' => $id, 'sev' => $sev, 'rule' => $rule, 'where' => 'whole build', 'line' => 0, 'snippet' => ''];
    }
    return ['rules' => count(sec_rules()) + count(sec_absent()), 'blocks' => count($blocks), 'findings' => $found];
}
/** Adds the structured checklist result and the code scan to a finished Security step. */
function sec_attach(array $st, string $fe, string $be, bool $scan = true): array {
    $items = $GLOBALS['ailab_sec'] ?? null;
    $p = sec_parse((string)($st['output'] ?? ''), $items);
    $sc = $scan ? sec_scan([['label' => 'frontend', 'text' => $fe], ['label' => 'backend', 'text' => $be]]) : null;
    $rows = $sc ? sec_merge($p['items'], $sc['findings']) : $p['items'];
    $st['checks'] = ['reviewed' => $p['ok'], 'summary' => $p['summary'], 'items' => $rows] + sec_score($rows);
    if ($sc) $st['scan'] = $sc;
    return $st;
}
