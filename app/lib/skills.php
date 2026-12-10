<?php
/* Unified skill catalog.
 *
 * One catalog for every skill: skills/<id>.md. The front matter holds the skill's settings, the body is its behavioral instruction prompt.
 *   id, name, description   what the user sees in the Skills panel
 *   stages                  where it applies: all, or a comma list of analyst, ux, director, vector, writer, frontend, backend, security, qa, chat
 *   actions                 optional allowed actions the AI may trigger: update_preview, add_file
 *   default                 on or off: the starting state in the Skills panel
 *   core                    true = AI Lab applies it by itself (always on, not listed as a switch)
 *   hidden                  true = not shown in the panel
 *   triggers                comma list of words or phrases. With Smart skills on, a skill whose triggers appear in the request is switched on for that
 *                           request by itself (a leading ! makes a phrase block the skill). Needs auto: true.
 *   auto                    true = the skill may be picked by its triggers (it still never appears switched on in the panel)
 *   priority                1 to 9 (default 5): higher goes first in the merged prompt and survives the size budget
 *   requires / conflicts    comma lists of skill ids: required skills come along, a conflicting pair never runs together (the switched-on one wins)
 *   references              comma list of .md files in skills/<id>/references/, loaded only when the skill is active (folder skills only)
 *   group / icon            the section and the Bootstrap icon name the panel uses
 *   version                 free text shown in the panel
 *
 * A skill is either skills/<id>.md or a folder skills/<id>/SKILL.md (with references/ beside it).
 *
 * The browser sends only the ids of the switched-on skills. The server merges their instructions into ONE system block (skills_system),
 * turns the allowed actions into each provider's own tool format (tools_native), and turns every reply back into one standard shape
 * (ai_parse + skill_merge_result): clean text, plus a list of actions the browser can apply without any provider-specific logic.
 */
const SKILL_STAGES = ['analyst', 'ux', 'director', 'vector', 'writer', 'frontend', 'backend', 'security', 'qa', 'chat'];
const SKILL_MAX_ACTIVE = 8;          // switched-on skills used per request
const SKILL_MAX_AUTO   = 3;          // extra skills Smart skills may add to one request
const SKILL_MAX_REF    = 3000;       // reference text kept per skill
const SKILL_MAX_CHARS_EACH = 6000;   // instruction text kept per skill
const SKILL_MAX_CHARS_TOTAL = 16000; // the merged block never grows past this

/** The actions a skill may allow. One definition, written once, translated per provider in tools_native(). */
function skill_actions(): array {
    return [
        'update_preview' => ['stages' => ['frontend'],
            'description' => 'Replace the live preview with a complete, self-contained HTML page (inline CSS and JavaScript, no external files).',
            'parameters' => ['type' => 'object', 'properties' => ['html' => ['type' => 'string', 'description' => 'The full HTML document, from <!DOCTYPE html> to </html>.']], 'required' => ['html']]],
        'add_file' => ['stages' => ['frontend', 'backend'],
            'description' => 'Add one file to the downloadable project package.',
            'parameters' => ['type' => 'object', 'properties' => [
                'path' => ['type' => 'string', 'description' => 'Relative path such as api/orders.php (no leading slash, no ..).'],
                'content' => ['type' => 'string', 'description' => 'The complete file content.']], 'required' => ['path', 'content']]],
    ];
}

/** Skill files: skills/<id>.md, or skills/<id>/SKILL.md for a skill with reference files. */
function skill_files(): array {
    $o = [];
    foreach (glob(APP_ROOT . '/skills/*.md') ?: [] as $f) $o[basename($f, '.md')] = $f;
    foreach (glob(APP_ROOT . '/skills/*/SKILL.md') ?: [] as $f) $o[basename(dirname($f))] = $f;
    ksort($o);
    return $o;
}
function skill_ids_list(string $v): array {
    $o = [];
    foreach (explode(',', strtolower($v)) as $x) { $x = trim($x); if (preg_match('/^[a-z0-9-]{1,40}$/', $x)) $o[] = $x; }
    return array_values(array_unique($o));
}
function skill_catalog(): array {
    static $cat = null; if ($cat !== null) return $cat;
    $cat = []; $acts = array_keys(skill_actions());
    foreach (skill_files() as $id => $f) {
        if (!preg_match('/^[a-z0-9-]{1,40}$/', $id)) continue;
        if (!preg_match('/\A---\R(.*?)\R---\R(.*)\z/s', (string)file_get_contents($f), $m)) continue;
        $fm = [];
        foreach (preg_split('/\R/', $m[1]) as $l) if (preg_match('/^([a-z-]+):\s*(.*)$/', trim($l), $k)) $fm[$k[1]] = trim($k[2]);
        $list = fn(string $key, array $ok) => array_values(array_intersect(array_map('trim', explode(',', strtolower($fm[$key] ?? ''))), $ok));
        $stages = $list('stages', array_merge(SKILL_STAGES, ['all']));
        $yes = fn(string $key) => in_array(strtolower($fm[$key] ?? ''), ['true', 'yes', 'on', '1'], true);
        $trig = []; $neg = [];
        foreach (explode(',', mb_strtolower($fm['triggers'] ?? '')) as $t) {
            $t = trim($t); if ($t === '') continue;
            if ($t[0] === '!') { $t = trim(substr($t, 1)); if ($t !== '') $neg[] = mb_substr($t, 0, 40); } else $trig[] = mb_substr($t, 0, 40);
        }
        $refs = [];
        if (basename($f) === 'SKILL.md') foreach (explode(',', $fm['references'] ?? '') as $r) { $r = trim($r); if (preg_match('/^[A-Za-z0-9._-]{1,60}\.md$/', $r) && is_file(dirname($f) . '/references/' . $r)) $refs[] = $r; }
        $cat[$id] = ['id' => $id, 'name' => mb_substr($fm['name'] ?? $id, 0, 60), 'description' => mb_substr($fm['description'] ?? '', 0, 200),
                     'prompt' => trim($m[2]), 'stages' => $stages ?: ['all'], 'actions' => $list('actions', $acts),
                     'default' => $yes('default'), 'core' => $yes('core'), 'hidden' => $yes('hidden'),
                     'auto' => $yes('auto') && $trig, 'triggers' => array_slice($trig, 0, 40), 'blocks' => array_slice($neg, 0, 20),
                     'priority' => max(1, min(9, (int)($fm['priority'] ?? 5) ?: 5)), 'requires' => skill_ids_list($fm['requires'] ?? ''), 'conflicts' => skill_ids_list($fm['conflicts'] ?? ''),
                     'group' => mb_substr($fm['group'] ?? 'Other', 0, 30), 'icon' => preg_match('/^[a-z0-9-]{1,40}$/', $fm['icon'] ?? '') ? $fm['icon'] : 'stars',
                     'version' => mb_substr($fm['version'] ?? '', 0, 12), 'refs' => $refs, 'dir' => basename($f) === 'SKILL.md' ? dirname($f) : ''];
    }
    return $cat;
}
/** How well a request matches a skill's triggers: 0 = no match. A phrase of several words counts double; a blocking phrase cancels the skill. */
function skill_score(array $s, string $text): int {
    $t = mb_strtolower($text); $score = 0;
    $has = fn(string $w) => preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $t) === 1;
    foreach ($s['blocks'] as $b) if ($has($b)) return 0;
    foreach ($s['triggers'] as $w) if ($has($w)) $score += strpos($w, ' ') !== false ? 2 : 1;
    return $score;
}
/** What the Skills panel needs (never the instruction text). */
function skill_public(): array {
    $o = [];
    foreach (skill_catalog() as $s) if (!$s['hidden']) $o[] = ['id' => $s['id'], 'name' => $s['name'], 'description' => $s['description'], 'stages' => $s['stages'], 'actions' => $s['actions'], 'default' => $s['default'], 'core' => $s['core'], 'auto' => $s['auto'], 'triggers' => array_slice($s['triggers'], 0, 12), 'group' => $s['group'], 'icon' => $s['icon'], 'priority' => $s['priority'], 'requires' => $s['requires'], 'conflicts' => $s['conflicts'], 'version' => $s['version'], 'refs' => count($s['refs'])];
    return $o;
}
/** Step 2 of the flow: the ids sent by the browser, checked against the catalog. Unknown, hidden and core ids are dropped. */
/** A plain list of well-formed skill ids (used for the "switched off" list). */
function skills_ids_clean($ids): array {
    $o = [];
    foreach (is_array($ids) ? $ids : [] as $id) if (is_string($id) && preg_match('/^[a-z0-9-]{1,40}$/', $id)) $o[] = $id;
    return array_slice(array_values(array_unique($o)), 0, 60);
}
function skills_active($ids): array {
    $cat = skill_catalog(); $o = [];
    foreach (is_array($ids) ? $ids : [] as $id) {
        if (!is_string($id) || !isset($cat[$id]) || $cat[$id]['hidden'] || $cat[$id]['core'] || in_array($id, $o, true)) continue;
        $o[] = $id; if (count($o) >= SKILL_MAX_ACTIVE) break;
    }
    return $o;
}
function skills_for_stage(array $ids, string $stage): array {
    $cat = skill_catalog(); $o = [];
    foreach ($ids as $id) if (isset($cat[$id]) && (in_array('all', $cat[$id]['stages'], true) || in_array($stage, $cat[$id]['stages'], true))) $o[] = $cat[$id];
    return $o;
}
/** Step 2b: the final list of skills for one request.
 *  switched on by the user (always kept) + picked by their triggers (Smart skills, at most SKILL_MAX_AUTO) + skills they require,
 *  minus anything that conflicts with a skill already kept, highest priority first.
 *  $off = ids the user switched off on purpose: Smart skills never adds them.
 *  Returns ['ids' => final ids, 'auto' => the ids added by Smart skills, 'used' => [['id','name','auto'], ...] for this stage]. */
function skills_plan(array $ids, string $stage, string $prompt = '', bool $auto = false, array $off = []): array {
    $cat = skill_catalog(); $keep = []; $autoIds = [];
    $clash = function (string $id) use (&$keep, $cat): bool { foreach ($keep as $k) if (in_array($id, $cat[$k]['conflicts'], true) || in_array($k, $cat[$id]['conflicts'], true)) return true; return false; };
    foreach ($ids as $id) if (isset($cat[$id]) && !$clash($id)) $keep[] = $id;
    if ($auto && trim($prompt) !== '') {
        $c = [];
        foreach ($cat as $id => $s) {
            if (!$s['auto'] || $s['hidden'] || $s['core'] || in_array($id, $keep, true) || in_array($id, $off, true)) continue;   // a skill the user switched off by hand is never picked
            if (!in_array('all', $s['stages'], true) && !in_array($stage, $s['stages'], true)) continue;
            $sc = skill_score($s, $prompt); if ($sc > 0) $c[] = [$sc, $s['priority'], $id];
        }
        usort($c, fn($a, $b) => [$b[0], $b[1], $a[2]] <=> [$a[0], $a[1], $b[2]]);
        foreach ($c as [, , $id]) { if (count($autoIds) >= SKILL_MAX_AUTO || count($keep) >= SKILL_MAX_ACTIVE + SKILL_MAX_AUTO) break; if ($clash($id)) continue; $keep[] = $id; $autoIds[] = $id; }
    }
    foreach ($keep as $id) foreach ($cat[$id]['requires'] as $r) if (isset($cat[$r]) && !in_array($r, $keep, true) && !$clash($r)) { $keep[] = $r; if (in_array($id, $autoIds, true)) $autoIds[] = $r; }
    $pos = array_flip($keep);   // equal priority keeps the order the user switched them on in
    usort($keep, fn($a, $b) => [$cat[$b]['priority'], $pos[$a]] <=> [$cat[$a]['priority'], $pos[$b]]);
    $used = array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name'], 'auto' => in_array($s['id'], $autoIds, true)], skills_for_stage($keep, $stage));
    return ['ids' => $keep, 'auto' => $autoIds, 'used' => $used];
}
/** Reference files of a folder skill, read only when the skill is active (progressive disclosure: the panel and the index never load them). */
function skill_refs_text(array $s): string {
    if (!$s['refs'] || $s['dir'] === '') return '';
    $o = '';
    foreach ($s['refs'] as $r) { $t = trim((string)file_get_contents($s['dir'] . '/references/' . $r)); if ($t !== '') $o .= "[reference: $r]\n" . $t . "\n"; if (strlen($o) >= SKILL_MAX_REF) break; }
    return mb_substr($o, 0, SKILL_MAX_REF);
}
/** Step 3: merge the instructions of the active skills into one system block, placed in front of the agent's own system prompt.
 *  With $auto and a $prompt, Smart skills adds the skills whose triggers match the request (see skills_plan). */
function skills_system(string $system, array $ids, string $stage, string $prompt = '', bool $auto = false, array $off = []): string {
    $use = skills_for_stage(skills_plan($ids, $stage, $prompt, $auto, $off)['ids'], $stage); if (!$use) return $system;
    $b = "ACTIVE SKILLS (these were switched on for this request: apply them together, the first ones matter most. The output format and the intent rules further below always win where they conflict. A skill that sets the reply language, tone or length overrides the default language and length rules below.)\n"; $left = SKILL_MAX_CHARS_TOTAL;
    foreach ($use as $s) {
        $body = $s['prompt']; $ref = skill_refs_text($s);
        $p = mb_substr($body, 0, min(SKILL_MAX_CHARS_EACH, max(0, $left))); if ($p === '') break;
        $left -= mb_strlen($p);
        if ($ref !== '' && $left > 400) { $ref = mb_substr($ref, 0, min(SKILL_MAX_REF, $left)); $left -= mb_strlen($ref); $p .= "\n" . $ref; }
        $b .= "<<<SKILL {$s['name']}\n$p\nSKILL>>>\n";
    }
    return $b . "\n" . $system;
}
/** The action names the AI may call at this stage: the union of the active skills' actions, limited to what each action supports. */
function skills_tools(array $ids, string $stage): array {
    $A = skill_actions(); $o = [];
    foreach (skills_for_stage($ids, $stage) as $s) foreach ($s['actions'] as $a) if (isset($A[$a]) && in_array($stage, $A[$a]['stages'], true)) $o[$a] = true;
    return array_keys($o);
}
/** Steps 4 and 5: the allowed actions in the provider's own tool format. Returns [] when there is nothing to offer. */
function tools_native(string $kind, array $names): array {
    $A = skill_actions(); $d = [];
    foreach ($names as $n) if (isset($A[$n])) $d[] = ['name' => $n, 'description' => $A[$n]['description'], 'parameters' => $A[$n]['parameters']];
    if (!$d) return [];
    switch ($kind) {
        case 'chat':      return array_map(fn($x) => ['type' => 'function', 'function' => $x], $d);                 // ChatGPT, Grok, Groq, Mistral, Ollama and other OpenAI-compatible APIs
        case 'responses': return array_map(fn($x) => ['type' => 'function'] + $x, $d);                              // OpenAI Responses API (Codex)
        case 'gemini':    return [['function_declarations' => $d]];                                                 // Gemini
        case 'anthropic': return array_map(fn($x) => ['name' => $x['name'], 'description' => $x['description'], 'input_schema' => $x['parameters']], $d);   // Claude
    }
    return [];
}
/** Step 6, part 1: any provider's JSON reply as ['text' => string, 'calls' => [['name' => ..., 'args' => [...]], ...]]. */
function ai_parse(string $kind, array $j): array {
    $text = ''; $calls = [];
    $args = function ($v): array { if (is_string($v)) $v = json_decode($v, true); return is_array($v) ? $v : []; };
    switch ($kind) {
        case 'chat':
            $msg = $j['choices'][0]['message'] ?? [];
            $text = is_string($msg['content'] ?? null) ? $msg['content'] : '';
            foreach ($msg['tool_calls'] ?? [] as $c) if (is_array($c) && isset($c['function']['name'])) $calls[] = ['name' => (string)$c['function']['name'], 'args' => $args($c['function']['arguments'] ?? [])];
            break;
        case 'responses':
            foreach ($j['output'] ?? [] as $it) {
                if (($it['type'] ?? '') === 'function_call' && isset($it['name'])) $calls[] = ['name' => (string)$it['name'], 'args' => $args($it['arguments'] ?? [])];
                foreach ($it['content'] ?? [] as $part) if (($part['type'] ?? '') === 'output_text') $text .= $part['text'] ?? '';
            }
            break;
        case 'gemini':
            foreach ($j['candidates'][0]['content']['parts'] ?? [] as $pt) {
                if (isset($pt['functionCall']['name'])) $calls[] = ['name' => (string)$pt['functionCall']['name'], 'args' => $args($pt['functionCall']['args'] ?? [])];
                elseif (empty($pt['thought']) && isset($pt['text'])) $text .= $pt['text'];   // skip thought parts, join the rest
            }
            break;
        case 'anthropic':
            foreach ($j['content'] ?? [] as $b) {
                if (($b['type'] ?? '') === 'tool_use' && isset($b['name'])) $calls[] = ['name' => (string)$b['name'], 'args' => $args($b['input'] ?? [])];
                elseif (($b['type'] ?? '') === 'text') $text .= $b['text'] ?? '';
            }
            break;
    }
    return ['text' => $text, 'calls' => $calls];
}
/** Step 6, part 2: keep only allowed, well-formed actions and give every provider's answer the same shape.
 *  Returns [text, actions (small summaries for the browser), files (add_file contents), html (from update_preview or '')]. */
function skill_merge_result(string $text, array $calls, array $allowed): array {
    $html = ''; $files = []; $acts = [];
    foreach (array_slice($calls, 0, 12) as $c) {
        $n = (string)($c['name'] ?? ''); $a = is_array($c['args'] ?? null) ? $c['args'] : [];
        if (!in_array($n, $allowed, true)) continue;
        if ($n === 'update_preview' && is_string($a['html'] ?? null) && trim($a['html']) !== '') {
            $html = substr($a['html'], 0, 400000); $acts[] = ['action' => 'update_preview', 'bytes' => strlen($html)];
        } elseif ($n === 'add_file' && is_string($a['path'] ?? null) && is_string($a['content'] ?? null)) {
            $p = str_replace('\\', '/', trim($a['path'])); $p = preg_replace('#^\./+#', '', $p);
            if ($p === '' || $p[0] === '/' || strpos($p, '..') !== false || !preg_match('#^[\w./-]{1,160}$#', $p) || count($files) >= 12) continue;   // same path rules as the package export
            $files[] = ['path' => $p, 'content' => substr($a['content'], 0, 200000)]; $acts[] = ['action' => 'add_file', 'path' => $p, 'bytes' => strlen($a['content'])];
        }
    }
    if (trim($text) === '' && $html !== '') $text = $html;   // an AI that only called the tool: later steps still get the page as plain text
    elseif (trim($text) === '' && $files) $text = 'Added files: ' . implode(', ', array_column($files, 'path'));
    return [$text, $acts, $files, $html];
}
/** The same, straight from a call_provider_ex() reply. */
function skill_merge_reply(array $r, array $allowed): array { return skill_merge_result((string)($r['text'] ?? ''), (array)($r['calls'] ?? []), $allowed); }
function api_skills(array $in): void {
    session_write_close();
    echo json_encode(['skills' => skill_public(), 'actions' => array_map(fn($a) => ['stages' => $a['stages'], 'description' => $a['description']], skill_actions())]); return;
}
/** Which skills would run for this request? (Skills panel "Try it", and a quick way to debug Smart skills.) */
function api_skills_match(array $in): void {
    session_write_close();
    $stage = in_array($in['stage'] ?? '', SKILL_STAGES, true) ? $in['stage'] : 'frontend';
    $p = skills_plan(skills_active($in['skills'] ?? []), $stage, substr((string)($in['prompt'] ?? ''), 0, 2000), true, skills_ids_clean($in['skills_off'] ?? []));
    echo json_encode(['stage' => $stage, 'skills' => $p['used']]); return;
}
