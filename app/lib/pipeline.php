<?php
/* Pipeline runs and their MySQL trace (prompts and outputs are stored encrypted). */
function run_pipeline(string $prompt, string $mode, string $stack, string $outage, array $opt = []): array {
    $o = ['retries' => $opt['retries'] ?? 1, 'fallback' => $opt['fallback'] ?? 'groq', 'outage' => $outage, 'failover' => $opt['failover'] ?? true, 'chain' => $opt['chain'] ?? true];
    $bp = $opt['backend'] ?? 'claude'; $sp = $opt['security'] ?? 'claude'; $sk = $opt['skills'] ?? [];
    if (!empty($opt['autoskills'])) $sk = skills_plan($sk, 'frontend', $prompt, true, $opt['skillsoff'] ?? [])['ids'];   // Smart skills decide once from the request, every stage then filters the list by its own stage
    $of = $o + ['tools' => skills_tools($sk, 'frontend')]; $ob = $o + ['tools' => skills_tools($sk, 'backend')];
    $steps = []; $pdo = db_secure(); $rid = null;
    if ($pdo) { $pdo->prepare('INSERT INTO pipeline_runs (prompt,frontend_mode,stack,outage_sim) VALUES (?,?,?,?)')->execute([db_seal($prompt, 'pipeline_runs.prompt'), $mode, $stack, $outage]); $rid = (int)$pdo->lastInsertId(); }
    $ui = '';   // optional UI/UX stage first: its spec is handed to the frontend and the backend
    if (!empty($opt['ux'])) { [$us, $up] = ux_spec($stack, $prompt, $opt['server'] ?? 'xampp', $opt['lang'] ?? 'auto'); $steps[] = run_agent(1, 'ux', $opt['uxp'] ?? 'gemini', $us, $up, $o); $ui = (string)end($steps)['output']; }
    $uxn = $ui !== '' ? "\n\nUI/UX spec from the UI/UX Agent (follow its layout, design tokens, component states and accessibility rules):\n" . substr($ui, 0, 9000) : '';
    $fsys = 'You are the Frontend Agent. Return ONE self-contained HTML file (inline CSS and JS, no external resources) in a single ```html block, then 3 short bullet notes.' . front_hint($stack);
    $fsys = skills_system($fsys, $sk, 'frontend');
    if ($mode !== 'both') { $steps[] = run_agent(count($steps) + 1, 'frontend', $mode, $fsys, $prompt . $uxn, $of); }
    else {
        $steps[] = run_agent(count($steps) + 1, 'frontend', 'openai', $fsys, $prompt . $uxn, $of);
        $steps[] = run_agent(count($steps) + 1, 'frontend', 'gemini', $fsys . ' Improve the supplied draft: interactivity and accessibility.', "Feature: $prompt\n\nDraft:\n" . end($steps)['output'] . $uxn, $of);
    }
    $fe = end($steps)['output'];
    $n = count($steps);
    $steps[] = run_agent($n + 1, 'backend', $bp, skills_system(backend_sys($stack, $opt['server'] ?? 'xampp', $opt['lang'] ?? 'auto'), $sk, 'backend'), "Feature: $prompt\n\nFrontend context:\n" . substr($fe, 0, 6000) . ($ui !== '' ? "\n\nUI/UX spec (the fields, validation messages, states and actions the backend must support):\n" . substr($ui, 0, 3000) : ''), $ob);
    $be = end($steps)['output'];
    [$ss, $su] = security_spec($stack, $opt['server'] ?? 'xampp', $fe, $be);   // checklist review, then the fixed-rule code scan
    $steps[] = run_agent($n + 2, 'security', $sp, skills_system($ss, $sk, 'security'), $su, $o);
    $si = count($steps) - 1; $steps[$si] = sec_attach($steps[$si], $fe, $be, $opt['scan'] ?? true);
    if (!empty($opt['qa'])) { [$qs, $qp] = qa_spec($stack, $prompt, $fe, $be, $opt['server'] ?? 'xampp'); $steps[] = run_agent(count($steps) + 1, 'qa', $opt['qap'] ?? 'groq', $qs, $qp, $o); }
    foreach ($steps as &$cs) adv_clean($cs, $opt); unset($cs);
    $failover = (int)(bool)array_filter($steps, fn($s) => $s['failover_used']);
    $status = array_filter($steps, fn($s) => $s['status'] === 'error') ? 'error' : 'ok';
    if ($pdo && $rid) {
        $q = $pdo->prepare('INSERT INTO agent_trace_logs (run_id,step_no,agent,provider_requested,provider_used,failover_used,status,duration_ms,error_message,output) VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($steps as $s) $q->execute([$rid, $s['step'], $s['agent'], $s['requested'], $s['used'], (int)$s['failover_used'], $s['status'], $s['ms'], db_seal($s['error'], 'agent_trace_logs.error_message'), db_seal($s['output'], 'agent_trace_logs.output')]);
        $pdo->prepare('UPDATE pipeline_runs SET status=?, failover_used=? WHERE id=?')->execute([$status, $failover, $rid]);
    }
    foreach ($steps as &$s) { if ($s['agent'] === 'frontend') $s['html'] = extract_html($s['output']); } unset($s);
    return ['run_id' => $rid, 'status' => $status, 'failover_used' => (bool)$failover, 'db_logged' => (bool)$rid, 'steps' => $steps];
}
function history(): array {
    $pdo = db_secure(); if (!$pdo) return [];
    $rows = $pdo->query('SELECT id,prompt,status,failover_used,created_at FROM pipeline_runs ORDER BY id DESC LIMIT 10')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) $r['prompt'] = db_open($r['prompt'], 'pipeline_runs.prompt'); unset($r);
    return $rows;
}

/* ---- Chat mode: one agent per request so the UI can show live progress ---- */
function pipeline_begin(string $prompt, string $mode, string $stack, string $outage): ?int {
    $pdo = db_secure(); if (!$pdo) return null;
    $pdo->prepare('INSERT INTO pipeline_runs (prompt,frontend_mode,stack,outage_sim) VALUES (?,?,?,?)')->execute([db_seal($prompt, 'pipeline_runs.prompt'), $mode, $stack, $outage]);
    return (int)$pdo->lastInsertId();
}
function pipeline_trace(?int $rid, array $s): void {
    $pdo = db_secure(); if (!$pdo || !$rid) return;
    $pdo->prepare('INSERT INTO agent_trace_logs (run_id,step_no,agent,provider_requested,provider_used,failover_used,status,duration_ms,error_message,output) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$rid, $s['step'], $s['agent'], $s['requested'], $s['used'], (int)$s['failover_used'], $s['status'], $s['ms'], db_seal($s['error'], 'agent_trace_logs.error_message'), db_seal($s['output'], 'agent_trace_logs.output')]);
}
function pipeline_finish(?int $rid, string $status, bool $failover): void {
    $pdo = db_secure(); if (!$pdo || !$rid) return;
    $pdo->prepare('UPDATE pipeline_runs SET status=?, failover_used=? WHERE id=?')->execute([$status === 'error' ? 'error' : 'ok', (int)$failover, $rid]);
}
function pipeline_load(int $id): ?array {
    $pdo = db_secure(); if (!$pdo) return null;
    $q = $pdo->prepare('SELECT id,prompt,stack,status,failover_used FROM pipeline_runs WHERE id=?'); $q->execute([$id]);
    $run = $q->fetch(PDO::FETCH_ASSOC); if (!$run) return null;
    $t = $pdo->prepare('SELECT step_no,agent,provider_requested,provider_used,failover_used,status,duration_ms,error_message,output FROM agent_trace_logs WHERE run_id=? ORDER BY step_no'); $t->execute([$id]);
    $steps = [];
    foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $s = ['step' => (int)$x['step_no'], 'agent' => $x['agent'], 'requested' => $x['provider_requested'], 'used' => $x['provider_used'],
              'failover_used' => (bool)$x['failover_used'], 'status' => $x['status'], 'ms' => (int)$x['duration_ms'], 'error' => db_open($x['error_message'], 'agent_trace_logs.error_message'), 'output' => (string)db_open($x['output'], 'agent_trace_logs.output')];
        if ($s['agent'] === 'frontend') $s['html'] = extract_html($s['output']);
        $steps[] = $s;
    }
    $fe = ''; $be = '';
    foreach ($steps as $s) { if ($s['agent'] === 'frontend') $fe = $s['output']; elseif ($s['agent'] === 'backend') $be = $s['output']; }
    $GLOBALS['ailab_sec'] = null;   // the saved run does not record which items were on: show every item the answer lists
    foreach ($steps as &$s) { if ($s['agent'] === 'security') $s = sec_attach($s, $fe, $be); } unset($s);
    return ['run_id' => (int)$run['id'], 'prompt' => db_open($run['prompt'], 'pipeline_runs.prompt'), 'stack' => $run['stack'], 'status' => $run['status'],
            'failover_used' => (bool)$run['failover_used'], 'db_logged' => true, 'steps' => $steps];
}

/* ---- Creative studio: director, vector designer, writer, image and video generators ---- */
