<?php
/* API: build pipeline (agents, runs, history). Every function receives the decoded JSON body and writes its own JSON reply. */
function ropts(array $in): array {
    $GLOBALS['ailab_css'] = pick_css($in['css'] ?? '');
    $GLOBALS['ailab_adv'] = adv_pick($in['adv'] ?? null);
    $GLOBALS['ailab_sec'] = sec_pick($in['checks'] ?? null);   // the security checklist items switched on in Settings > Pipeline
    $stg = array_values(array_filter((array)($in['stages'] ?? []), 'is_string'));   // stages switched on in Settings > Pipeline (used by the one-shot run)
    $fe = $in['frontend'] ?? '';
    $fb = $in['fallback'] ?? 'groq';
    return [($fe === 'both' || pick_provider($fe, '') !== '') ? $fe : 'both',
            pick_stack($in['stack'] ?? ''),
            pick_provider($in['outage'] ?? '', 'none'),
            ['backend' => pick_provider($in['backend'] ?? '', 'claude'),
             'security' => pick_provider($in['security'] ?? '', 'claude'),
             'lang' => pick_lang($in['lang'] ?? ''),
             'server' => pick_server($in['server'] ?? ''),
             'css' => $GLOBALS['ailab_css'],
             'adv' => $GLOBALS['ailab_adv'],
             'skills' => skills_active($in['skills'] ?? []),
             'skillsoff' => skills_ids_clean($in['skills_off'] ?? []),
             'autoskills' => !array_key_exists('autoskills', $in) || filter_var($in['autoskills'], FILTER_VALIDATE_BOOLEAN),   // Smart skills: pick extra skills from the request's words
             'retries' => max(0, min(2, (int)($in['retries'] ?? 1))),
             'fallback' => $fb === 'none' ? 'none' : pick_provider($fb, 'groq'),
             'ux' => in_array('ux', $stg, true), 'uxp' => pick_provider($in['ux'] ?? '', 'gemini'),
             'qa' => in_array('qa', $stg, true), 'qap' => pick_provider($in['qa'] ?? '', 'groq'),
             'scan' => !array_key_exists('scan', $in) || filter_var($in['scan'], FILTER_VALIDATE_BOOLEAN),
             'failover' => !array_key_exists('failover', $in) || filter_var($in['failover'], FILTER_VALIDATE_BOOLEAN),
             'chain' => !array_key_exists('chain', $in) || filter_var($in['chain'], FILTER_VALIDATE_BOOLEAN)]];
}
function api_run(array $in): void {
    $prompt = trim(substr($in['prompt'] ?? '', 0, 2000));
    if ($prompt === '') { http_response_code(422); exit('{"error":"Prompt is required"}'); }
    [$mode, $stack, $out, $opt] = ropts($in);
    $now = time(); $_SESSION['runs'] = array_values(array_filter($_SESSION['runs'] ?? [], fn($x) => $now - $x < 60));
    if (count($_SESSION['runs']) >= 6) { http_response_code(429); exit('{"error":"Rate limit: max 6 runs per minute"}'); }
    $_SESSION['runs'][] = $now;
    session_write_close();
    set_time_limit(400);
    echo json_encode(run_pipeline($prompt, $mode, $stack, $out, $opt)); return;
}
function api_test(array $in): void {
    $tp = $in['provider'] ?? '';
    if (!isset(API_KEYS[$tp])) { http_response_code(422); exit('{"error":"unknown provider"}'); }
    echo json_encode(test_provider($tp, isset($in['model']) && is_string($in['model']) ? $in['model'] : null)); return;
}
function api_begin(array $in): void {
    [$mode, $stack, $out, $opt] = ropts($in);
    $prompt = trim(substr($in['prompt'] ?? '', 0, 2000));
    if ($prompt === '') { http_response_code(422); exit('{"error":"Prompt is required"}'); }
    $now = time(); $_SESSION['runs'] = array_values(array_filter($_SESSION['runs'] ?? [], fn($x) => $now - $x < 60));
    if (count($_SESSION['runs']) >= 6) { http_response_code(429); exit('{"error":"Rate limit: max 6 runs per minute"}'); }
    $_SESSION['runs'][] = $now;
    echo json_encode(['run_id' => pipeline_begin($prompt, $mode, $stack, $out)]); return;
}
function api_step(array $in): void {
    [$mode, $stack, $out, $opt] = ropts($in);
    $ag = $in['agent'] ?? ''; $pvd = $in['provider'] ?? '';
    if (!in_array($ag, ['analyst', 'ux', 'frontend', 'backend', 'security', 'qa', 'director', 'vector', 'writer'], true) || !isset(PROVIDERS[$pvd])) { http_response_code(422); exit('{"error":"bad agent or provider"}'); }
    $dis = array_values(array_filter((array)($in['disabled'] ?? []), 'is_string'));   // AIs switched off in Routing > AI models
    if (in_array($pvd, $dis, true)) { http_response_code(422); exit('{"error":"This AI is turned off in Settings > Routing > AI models"}'); }
    if (in_array($opt['fallback'], $dis, true)) $opt['fallback'] = 'none';
    $var = in_array($in['variant'] ?? '', ['draft', 'improve', 'refine'], true) ? $in['variant'] : 'draft';
    $ptxt = trim(substr($in['prompt'] ?? '', 0, 4000)); $data = substr((string)($in['data'] ?? ''), 0, 400000);
    if ($data !== '' && in_array($ag, ['ux', 'frontend', 'backend', 'writer'], true)) $ptxt .= "\n\nAttached data (reference files the user provided):\n" . $data;
    $imgs = in_array($ag, ['analyst', 'ux', 'frontend', 'writer', 'director', 'vector'], true) ? clean_images($in['images'] ?? []) : [];
    if ($imgs) $ptxt .= "\n\n(The user attached " . count($imgs) . " image(s) to this message. Look at them and use them as visual reference.)";
    [$sys, $pr] = agent_spec($ag, $stack, $ptxt, substr((string)($in['ctx'] ?? ''), 0, 30000), substr((string)($in['ctx2'] ?? ''), 0, 30000), $var, $opt['server'], $opt['lang'], (string)preg_replace('/[^a-z]/', '', (string)($in['kind'] ?? '')));
    $plan = skills_plan($opt['skills'], $ag, $ptxt, $opt['autoskills'], $opt['skillsoff']);   // switched-on skills + Smart skills picks, conflicts resolved (see skills.php)
    $sys = skills_system($sys, $plan['ids'], $ag);   // merged into one system block
    session_write_close();   // release the session lock: Stop and queued messages never wait on a running call
    set_time_limit(200);
    $st = run_agent(max(1, (int)($in['n'] ?? 1)), $ag, $pvd, $sys, $pr, ['retries' => $opt['retries'], 'fallback' => $opt['fallback'], 'outage' => $out, 'images' => $imgs, 'disabled' => $dis, 'failover' => $opt['failover'], 'chain' => $opt['chain'], 'tools' => skills_tools($plan['ids'], $ag)]);
    if ($plan['used']) $st['skills'] = $plan['used'];   // which skills shaped this answer (the browser shows them)
    adv_clean($st, $opt);   // Icons only: drop any emoji the AI still typed
    if ($ag === 'frontend' && empty($st['html'])) $st['html'] = extract_html($st['output']);   // the page came as an update_preview action, or as text with an html block
    if ($ag === 'security') $st = sec_attach($st, substr((string)($in['ctx'] ?? ''), 0, 30000), substr((string)($in['ctx2'] ?? ''), 0, 30000), $opt['scan']);   // checklist rows, score and code scan
    if ($ag === 'vector') $st['svg'] = extract_svg($st['output']);
    pipeline_trace(isset($in['run_id']) ? (int)$in['run_id'] : null, $st);
    echo json_encode($st); return;
}
function api_finish(array $in): void {
    pipeline_finish(isset($in['run_id']) ? (int)$in['run_id'] : null, (string)($in['status'] ?? 'ok'), !empty($in['failover_used']));
    echo '{"ok":true}'; return;
}
function api_load(array $in): void {
    $lr = pipeline_load((int)($_GET['id'] ?? 0));
    if (!$lr) { http_response_code(404); exit('{"error":"Run not found (history needs MySQL)"}'); }
    echo json_encode($lr); return;
}
function api_history(array $in): void {
    echo json_encode(history()); return;
}
function api_pipeline_config(array $in): void {
    echo json_encode(pipe_public()); return;
}
