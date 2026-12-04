<?php
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax']);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
require_once __DIR__ . '/orchestrator.php';
require_once __DIR__ . '/chatstream.php';
require_once __DIR__ . '/access_backup.php';
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
accts_init();
if (isset($_GET['api']) && in_array($_GET['api'], ['config', 'account', 'profile'], true)) register_shutdown_function('prof_save');   // keep remembered profiles in step

function ropts(array $in): array {
    $fe = $in['frontend'] ?? '';
    $fb = $in['fallback'] ?? 'groq';
    return [($fe === 'both' || pick_provider($fe, '') !== '') ? $fe : 'both',
            pick_stack($in['stack'] ?? ''),
            pick_provider($in['outage'] ?? '', 'none'),
            ['backend' => pick_provider($in['backend'] ?? '', 'claude'),
             'security' => pick_provider($in['security'] ?? '', 'claude'),
             'lang' => pick_lang($in['lang'] ?? ''),
             'server' => pick_server($in['server'] ?? ''),
             'retries' => max(0, min(2, (int)($in['retries'] ?? 1))),
             'fallback' => $fb === 'none' ? 'none' : pick_provider($fb, 'groq')]];
}
function plugin_http(string $url): ?array {   // GET a public JSON API over HTTPS only
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_ENCODING => '',
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'AI-Lab-by-ASAS-Development', CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    $b = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($b === false || $code !== 200) return null;
    $j = json_decode($b, true);
    return is_array($j) ? $j : null;
}
function plugin_clean($s, int $n): string {   // package text comes from the internet: one short plain line only
    $s = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$s);
    return mb_substr(trim(preg_replace('/\s+/', ' ', $s)), 0, $n);
}
function plugin_search(string $q): array {   // Packagist (PHP/Composer) + npm (JavaScript) results, interleaved
    $pk = plugin_http('https://packagist.org/search.json?per_page=6&q=' . rawurlencode($q));
    $nm = plugin_http('https://registry.npmjs.org/-/v1/search?size=6&text=' . rawurlencode($q));
    if ($pk === null && $nm === null) return ['results' => [], 'error' => 'Could not reach Packagist or npm. Check your internet connection.'];
    $ok = fn($n) => is_string($n) && preg_match('/^[@A-Za-z0-9_.\/-]{1,100}$/', $n);
    $a = []; $b = [];
    foreach (($pk['results'] ?? []) as $r) if ($ok($r['name'] ?? null))
        $a[] = ['src' => 'Packagist', 'name' => $r['name'], 'desc' => plugin_clean($r['description'] ?? '', 140), 'url' => 'https://packagist.org/packages/' . $r['name']];
    foreach (($nm['objects'] ?? []) as $o) { $r = $o['package'] ?? []; if ($ok($r['name'] ?? null))
        $b[] = ['src' => 'npm', 'name' => $r['name'], 'desc' => plugin_clean($r['description'] ?? '', 140), 'url' => 'https://www.npmjs.com/package/' . $r['name']]; }
    $out = [];
    for ($i = 0; $i < max(count($a), count($b)); $i++) { if (isset($a[$i])) $out[] = $a[$i]; if (isset($b[$i])) $out[] = $b[$i]; }
    return ['results' => $out];
}
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF'] ?? '')) { http_response_code(403); exit('{"error":"bad csrf"}'); }
    switch ($_GET['api']) {
        case 'config':   // save keys into an account (the universal one unless "acct" is given) or remove one key from it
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
            echo json_encode(key_state()); break;
        case 'account':   // add / rename / delete a username, choose the universal account, or switch one AI to another account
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
            echo json_encode(key_state()); break;
        case 'profile':   // create or edit a profile (name, colour, icon, note, remember) and optionally save keys into it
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
            echo json_encode(key_state() + ['id' => $id]); break;
        case 'model':   // choose the model one AI uses (empty = back to the config.php default)
            $p = (string)($in['provider'] ?? ''); $m = trim((string)($in['model'] ?? ''));
            if (!isset(PROVIDERS[$p])) { http_response_code(422); exit(json_encode(['error' => 'unknown provider'])); }
            if ($m === '') unset($_SESSION['models'][$p]);
            else {
                $c = model_clean($m);
                if ($c === '') { http_response_code(422); exit(json_encode(['error' => 'Model id: use letters, digits and . _ - : / only'])); }
                $_SESSION['models'][$p] = $c;
            }
            echo json_encode(key_state()); break;
        case 'reveal':   // full key of one saved account key, only when the person presses the eye (POST + CSRF, never cached)
            $p = (string)($in['provider'] ?? ''); $aid = (string)($in['acct'] ?? (($_SESSION['pick'][$p] ?? '') ?: ($_SESSION['uni'] ?? '')));
            $k = $_SESSION['accts'][$aid]['keys'][$p] ?? '';
            if (!isset(PROVIDERS[$p]) || !is_string($k) || $k === '') { http_response_code(404); exit(json_encode(['error' => 'No saved key to show'])); }
            header('Cache-Control: no-store'); echo json_encode(['key' => $k]); break;
        case 'plugin_search':   // find packages online that can be added as a plugin
            session_write_close();
            $pq = substr(trim((string)($in['q'] ?? '')), 0, 60);
            echo json_encode(strlen($pq) < 2 ? ['results' => []] : plugin_search($pq)); break;
        case 'usage':
            session_write_close();   // read-only and polled often: never hold the session lock
            echo json_encode(usage_snapshot()); break;
        case 'usage_reset':
            $rp = $in['provider'] ?? null; session_write_close();
            usage_reset(is_string($rp) && isset(PROVIDERS[$rp]) ? $rp : null);
            echo json_encode(usage_snapshot()); break;
        case 'usage_probe':   // refresh one provider's limits. OpenRouter has a free credit endpoint; the others send a tiny ping (a few tokens)
            $pp = $in['provider'] ?? '';
            if (!isset(PROVIDERS[$pp])) { http_response_code(422); exit('{"error":"unknown provider"}'); }
            $ok = true; $msg = '';
            if ($pp === 'openrouter') {
                $k = api_key('openrouter');
                if ($k === '') { $ok = false; $msg = 'No API key set for openrouter'; }
                else try {
                    [$code, $body] = http_get('https://openrouter.ai/api/v1/key', ["Authorization: Bearer $k"], 30);
                    $dj = json_decode($body, true)['data'] ?? null;
                    if ($code >= 400 || !is_array($dj)) throw new RuntimeException("HTTP $code");
                    $ex = ['at' => time(), 'label' => $dj['label'] ?? '', 'used' => $dj['usage'] ?? null, 'limit' => $dj['limit'] ?? null, 'left' => $dj['limit_remaining'] ?? null,
                           'free' => $dj['is_free_tier'] ?? null, 'daily' => $dj['usage_daily'] ?? null, 'weekly' => $dj['usage_weekly'] ?? null, 'monthly' => $dj['usage_monthly'] ?? null];
                    try { [$c2, $b2] = http_get('https://openrouter.ai/api/v1/credits', ["Authorization: Bearer $k"], 30); $cj = json_decode($b2, true)['data'] ?? null;
                          if ($c2 < 400 && is_array($cj)) { $ex['credits'] = $cj['total_credits'] ?? null; $ex['spent'] = $cj['total_usage'] ?? null; } } catch (Throwable $e) {}
                    usage_mutate(function (&$d) use ($ex) { $d['p']['openrouter'] = ($d['p']['openrouter'] ?? ['calls' => 0, 'ok' => 0, 'err' => 0, 'in' => 0, 'out' => 0, 'ms' => 0, 'days' => []]); $d['p']['openrouter']['extra'] = $ex; });
                } catch (Throwable $e) { $ok = false; $msg = $e->getMessage(); }
            } else { $r = test_provider($pp); $ok = $r['ok']; $msg = $r['error'] ?? ''; }
            echo json_encode(['ok' => $ok, 'error' => $msg, 'snap' => usage_snapshot()]); break;
        case 'run':
            $prompt = trim(substr($in['prompt'] ?? '', 0, 2000));
            if ($prompt === '') { http_response_code(422); exit('{"error":"Prompt is required"}'); }
            [$mode, $stack, $out, $opt] = ropts($in);
            $now = time(); $_SESSION['runs'] = array_values(array_filter($_SESSION['runs'] ?? [], fn($x) => $now - $x < 60));
            if (count($_SESSION['runs']) >= 6) { http_response_code(429); exit('{"error":"Rate limit: max 6 runs per minute"}'); }
            $_SESSION['runs'][] = $now;
            session_write_close();
            set_time_limit(400);
            echo json_encode(run_pipeline($prompt, $mode, $stack, $out, $opt)); break;
        case 'test':
            $tp = $in['provider'] ?? '';
            if (!isset(API_KEYS[$tp])) { http_response_code(422); exit('{"error":"unknown provider"}'); }
            echo json_encode(test_provider($tp, isset($in['model']) && is_string($in['model']) ? $in['model'] : null)); break;
        case 'package':
            $name = trim(preg_replace('/[^a-z0-9_-]+/i', '-', (string)($in['name'] ?? '')), '-') ?: 'ai-lab-site';
            $files = []; $total = 0;
            foreach (array_slice($in['files'] ?? [], 0, 60) as $f) {
                $path = str_replace('\\', '/', (string)($f['path'] ?? '')); $body = (string)($f['content'] ?? '');
                if ($path === '' || $path[0] === '/' || strpos($path, '..') !== false || !preg_match('#^[\w./-]+$#', $path)) continue;   // blocks zip-slip
                $total += strlen($body); if ($total > 2000000) break;
                $files[$path] = $body;
            }
            if (!$files) { http_response_code(422); exit('{"error":"No valid files to package"}'); }
            if (($in['output'] ?? 'zip') === 'folder') {
                $dir = __DIR__ . '/exports/' . $name;
                if (!is_dir(__DIR__ . '/exports')) mkdir(__DIR__ . '/exports', 0775, true);
                $ht = __DIR__ . '/exports/.htaccess';   // generated PHP must never run from inside the AI Lab folder
                if (!is_file($ht)) file_put_contents($ht, "<IfModule mod_authz_core.c>\n<FilesMatch \"\\.(php|phtml|phar|pl|cgi)\$\">\nRequire all denied\n</FilesMatch>\n</IfModule>\n");
                foreach ($files as $pth => $b) { $t = "$dir/$pth"; if (!is_dir(dirname($t))) mkdir(dirname($t), 0775, true); file_put_contents($t, $b); }
                echo json_encode(['saved' => "exports/$name/", 'count' => count($files)]); break;
            }
            if (!class_exists('ZipArchive')) { http_response_code(500); exit('{"error":"Enable extension=zip in php.ini and restart Apache"}'); }
            $tmp = tempnam(sys_get_temp_dir(), 'tri'); $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
            foreach ($files as $pth => $b) $z->addFromString("$name/$pth", $b);
            $z->close();
            header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="' . $name . '.zip"'); header('Content-Length: ' . filesize($tmp));
            readfile($tmp); unlink($tmp); exit;
        case 'begin':
            [$mode, $stack, $out, $opt] = ropts($in);
            $prompt = trim(substr($in['prompt'] ?? '', 0, 2000));
            if ($prompt === '') { http_response_code(422); exit('{"error":"Prompt is required"}'); }
            $now = time(); $_SESSION['runs'] = array_values(array_filter($_SESSION['runs'] ?? [], fn($x) => $now - $x < 60));
            if (count($_SESSION['runs']) >= 6) { http_response_code(429); exit('{"error":"Rate limit: max 6 runs per minute"}'); }
            $_SESSION['runs'][] = $now;
            echo json_encode(['run_id' => pipeline_begin($prompt, $mode, $stack, $out)]); break;
        case 'step':
            [$mode, $stack, $out, $opt] = ropts($in);
            $ag = $in['agent'] ?? ''; $pvd = $in['provider'] ?? '';
            if (!in_array($ag, ['analyst', 'frontend', 'backend', 'security', 'director', 'vector', 'writer'], true) || !isset(PROVIDERS[$pvd])) { http_response_code(422); exit('{"error":"bad agent or provider"}'); }
            $dis = array_values(array_filter((array)($in['disabled'] ?? []), 'is_string'));   // AIs switched off in Routing > AI models
            if (in_array($pvd, $dis, true)) { http_response_code(422); exit('{"error":"This AI is turned off in Settings > Routing > AI models"}'); }
            if (in_array($opt['fallback'], $dis, true)) $opt['fallback'] = 'none';
            $var = in_array($in['variant'] ?? '', ['draft', 'improve', 'refine'], true) ? $in['variant'] : 'draft';
            $ptxt = trim(substr($in['prompt'] ?? '', 0, 4000)); $data = substr((string)($in['data'] ?? ''), 0, 400000);
            if ($data !== '' && in_array($ag, ['frontend', 'backend', 'writer'], true)) $ptxt .= "\n\nAttached data (reference files the user provided):\n" . $data;
            $imgs = in_array($ag, ['analyst', 'frontend', 'writer', 'director', 'vector'], true) ? clean_images($in['images'] ?? []) : [];
            if ($imgs) $ptxt .= "\n\n(The user attached " . count($imgs) . " image(s) to this message. Look at them and use them as visual reference.)";
            [$sys, $pr] = agent_spec($ag, $stack, $ptxt, substr((string)($in['ctx'] ?? ''), 0, 30000), substr((string)($in['ctx2'] ?? ''), 0, 30000), $var, $opt['server'], $opt['lang'], (string)preg_replace('/[^a-z]/', '', (string)($in['kind'] ?? '')));
            session_write_close();   // release the session lock: Stop and queued messages never wait on a running call
            set_time_limit(200);
            $st = run_agent(max(1, (int)($in['n'] ?? 1)), $ag, $pvd, $sys, $pr, ['retries' => $opt['retries'], 'fallback' => $opt['fallback'], 'outage' => $out, 'images' => $imgs, 'disabled' => $dis]);
            if ($ag === 'frontend') $st['html'] = extract_html($st['output']);
            if ($ag === 'vector') $st['svg'] = extract_svg($st['output']);
            pipeline_trace(isset($in['run_id']) ? (int)$in['run_id'] : null, $st);
            echo json_encode($st); break;
        case 'image':
        case 'video_start':
        case 'video_poll':
            $now = time(); $_SESSION['media_calls'] = array_values(array_filter($_SESSION['media_calls'] ?? [], fn($x) => $now - $x < 60));
            if ($_GET['api'] !== 'video_poll') {
                if (count($_SESSION['media_calls']) >= 12) { http_response_code(429); exit('{"error":"Rate limit: max 12 image or video requests per minute"}'); }
                $_SESSION['media_calls'][] = $now;
            }
            $asp = in_array($in['aspect'] ?? '', ['1:1', '16:9', '9:16', '4:3', '3:4', '3:2', '2:3', '21:9'], true) ? $in['aspect'] : '1:1';
            if ($_GET['api'] === 'image') {
                $p = trim(substr((string)($in['prompt'] ?? ''), 0, 1800));
                if ($p === '') { http_response_code(422); exit('{"error":"Prompt is required"}'); }
                session_write_close();
                set_time_limit(200);
                echo json_encode(gen_image((string)($in['provider'] ?? 'pollinations'), $p, $asp, !empty($in['fallback']))); break;
            }
            if ($_GET['api'] === 'video_start') {
                $p = trim(substr((string)($in['prompt'] ?? ''), 0, 1500));
                if ($p === '') { http_response_code(422); exit('{"error":"Prompt is required"}'); }
                session_write_close();
                try { echo json_encode(['op' => veo_start($p, $asp)]); }
                catch (Throwable $e) { http_response_code(502); echo json_encode(['error' => $e->getMessage()]); }
                break;
            }
            session_write_close();
            set_time_limit(300);
            echo json_encode(veo_poll((string)($in['op'] ?? ''))); break;
        case 'media_jpeg':
            session_write_close();
            try { echo json_encode(['url' => media_save_jpeg_dataurl((string)($in['data'] ?? ''))]); }
            catch (Throwable $e) { http_response_code(422); echo json_encode(['error' => $e->getMessage()]); }
            break;
        case 'chat':   // resumable chat reply: saves both messages, answers at once, keeps generating on the server even if this browser goes away
            $conv = $in['conv'] ?? ''; $prompt = trim(substr((string)($in['prompt'] ?? ''), 0, 4000)); $pvd = (string)($in['provider'] ?? '');
            if (!chat_id_ok($conv) || $prompt === '' || !isset(PROVIDERS[$pvd])) { http_response_code(422); exit('{"error":"bad conversation, prompt or provider"}'); }
            [$mode, $stack, $out, $opt] = ropts($in);
            $dis = array_values(array_filter((array)($in['disabled'] ?? []), 'is_string'));
            if (in_array($pvd, $dis, true)) { http_response_code(422); exit('{"error":"This AI is turned off in Settings > Routing > AI models"}'); }
            if (in_array($opt['fallback'], $dis, true)) $opt['fallback'] = 'none';
            $now = time(); $_SESSION['chats'] = array_values(array_filter($_SESSION['chats'] ?? [], fn($x) => $now - $x < 60));
            if (count($_SESSION['chats']) >= 20) { http_response_code(429); exit('{"error":"Rate limit: max 20 chat messages per minute"}'); }
            $_SESSION['chats'][] = $now;
            $ptxt = $prompt; $data = substr((string)($in['data'] ?? ''), 0, 400000);
            if ($data !== '') $ptxt .= "\n\nAttached data (reference files the user provided):\n" . $data;
            $imgs = clean_images($in['images'] ?? []);
            if ($imgs) $ptxt .= "\n\n(The user attached " . count($imgs) . " image(s) to this message. Look at them and use them as visual reference.)";
            [$sys, $pr] = agent_spec('writer', $stack, $ptxt, substr((string)($in['ctx'] ?? ''), 0, 30000), '', 'draft', $opt['server'], $opt['lang'], 'chat');
            session_write_close();   // the worker below can run for minutes: never hold the session lock (the key and model choices stay readable in $_SESSION)
            chat_begin($conv, $prompt, $pvd, $sys, $pr, $imgs, ['retries' => $opt['retries'], 'fallback' => $opt['fallback'], 'outage' => $out, 'disabled' => $dis]);
            break;
        case 'chat_stop':   // the ONLY way a generation is cancelled: POST /api/chat/:stream_id/stop
            $sid = (string)($_GET['id'] ?? '');
            if (!chat_sid_ok($sid)) { http_response_code(422); exit('{"error":"bad stream id"}'); }
            session_write_close(); set_time_limit(30);
            $r = chat_stop($sid);
            if (!$r) { http_response_code(404); exit('{"error":"Stream not found"}'); }
            echo json_encode(chat_public($r)); break;
        case 'chat_stream':   // GET /api/chat/:stream_id/stream  (read-only live stream, Server-Sent Events)
            $sid = (string)($_GET['id'] ?? '');
            if (!chat_sid_ok($sid)) { http_response_code(422); exit('{"error":"bad stream id"}'); }
            session_write_close();
            chat_sse($sid); exit;
        case 'chat_status':   // GET /api/chat/:stream_id  (the same data as one JSON object, for polling)
            $sid = (string)($_GET['id'] ?? '');
            if (!chat_sid_ok($sid)) { http_response_code(422); exit('{"error":"bad stream id"}'); }
            session_write_close();
            $r = chat_get($sid);
            if (!$r) { http_response_code(404); exit('{"error":"Stream not found"}'); }
            echo json_encode(chat_public($r)); break;
        case 'chat_history':   // the saved conversation, used on page load to find a reply that is still generating
            $cv = (string)($_GET['conv'] ?? '');
            if (!chat_id_ok($cv)) { http_response_code(422); exit('{"error":"bad conversation id"}'); }
            session_write_close();
            $h = chat_history($cv);
            if ($h === null) { http_response_code(503); exit('{"error":"Chat history needs MySQL","nodb":true}'); }
            echo json_encode(['messages' => $h]); break;
        case 'finish':
            pipeline_finish(isset($in['run_id']) ? (int)$in['run_id'] : null, (string)($in['status'] ?? 'ok'), !empty($in['failover_used']));
            echo '{"ok":true}'; break;
        case 'load':
            $lr = pipeline_load((int)($_GET['id'] ?? 0));
            if (!$lr) { http_response_code(404); exit('{"error":"Run not found (history needs MySQL)"}'); }
            echo json_encode($lr); break;
        case 'history': echo json_encode(history()); break;
        case 'access_status': session_write_close(); echo json_encode(ab_status()); break;
        case 'access_backup': session_write_close(); ab_download((string)($in['mode'] ?? 'kit')); break;
        default: http_response_code(404); echo '{}';
    }
    exit;
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=0.9, minimum-scale=0.9, maximum-scale=0.9, user-scalable=no, viewport-fit=cover, interactive-widget=resizes-content">
<title>AI Lab by ASAS Development</title>
<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)"><meta name="theme-color" content="#272727" media="(prefers-color-scheme: dark)">
<link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css">

<style>
:root{--bg:#272727;--card:#333;--bar:#202020;--ink:#f5f5f5;--mut:#a8a8a8;--line:#464646;--blue:#f5f5f5;--onblue:#1a1a1a;--soft:#3d3d3d;--ok:#7fb77e;--warn:#d9a441;--err:#e5655c;--code:#202020;--codeink:#eee;--cbbg:#202020;--cbfg:#eee;--cbbd:#464646;--fe:#a8a8a8;--be:#f5f5f5;--se:#d0d0d0;--sb:#f5f5f5;--mono:system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;--cmono:ui-monospace,"SF Mono","JetBrains Mono",Menlo,Consolas,monospace;--serif:ui-serif,"Iowan Old Style","Palatino Linotype",Palatino,Georgia,"Times New Roman",serif;--e:cubic-bezier(.2,.7,.2,1);color-scheme:dark;box-sizing:border-box;padding-top:env(safe-area-inset-top,0px)}
@media(prefers-color-scheme:light){:root[data-theme=auto]{--bg:#fff;--card:#fff;--bar:#f5f5f5;--ink:#000;--mut:#6b6b6b;--line:#e2e2e2;--blue:#000;--onblue:#fff;--soft:#f0f0f0;--ok:#2f7d4e;--warn:#a8741a;--err:#c0392b;--code:#f5f5f5;--codeink:#000;--cbbg:#f5f5f5;--cbfg:#000;--cbbd:#e2e2e2;--fe:#6b6b6b;--be:#000;--se:#444;color-scheme:light}}
:root[data-theme=light]{--bg:#fff;--card:#fff;--bar:#f5f5f5;--ink:#000;--mut:#6b6b6b;--line:#e2e2e2;--blue:#000;--onblue:#fff;--soft:#f0f0f0;--ok:#2f7d4e;--warn:#a8741a;--err:#c0392b;--code:#f5f5f5;--codeink:#000;--cbbg:#f5f5f5;--cbfg:#000;--cbbd:#e2e2e2;--fe:#6b6b6b;--be:#000;--se:#444;color-scheme:light}
*{box-sizing:border-box}html{scroll-padding-top:calc(env(safe-area-inset-top,0px) + 56px)}
body{margin:0;padding-bottom:40px;background:var(--bg);color:var(--ink);font:14px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
body::before{content:"";position:fixed;inset:0 0 auto;height:env(safe-area-inset-top,0px);z-index:10;background:var(--bar)}
header{position:sticky;top:env(safe-area-inset-top,0px);z-index:9;display:flex;align-items:center;gap:12px;padding:9px 16px;background:var(--bar);border-bottom:1px solid var(--line)}
.logo{width:30px;height:30px;background:transparent;border:0;display:grid;place-items:center;flex:none}.logo img{width:100%;height:100%;object-fit:contain;background:transparent;display:block}:root:not([data-theme=light]) .logo img{filter:drop-shadow(0 0 .6px rgba(255,255,255,.9)) drop-shadow(0 0 1px rgba(255,255,255,.45))}@media(prefers-color-scheme:light){:root[data-theme=auto] .logo img{filter:none}}
.crumb{font:13px var(--mono);color:var(--mut)}.crumb b{color:var(--ink);font-weight:600}.crumb span{margin:0 4px}
.tag{margin-left:auto;display:inline-flex;align-items:center;gap:7px;font:12px var(--mono);padding:3px 10px;border:1px solid var(--line);border-radius:99px;color:var(--mut);white-space:nowrap}.tag::before{content:"";width:7px;height:7px;border-radius:50%;background:var(--ok)}
.iconbtn{width:30px;height:30px;border-radius:7px;border:1px solid var(--line);background:var(--card);color:var(--ink);font-size:14px;cursor:pointer}.iconbtn:hover{border-color:var(--blue)}
.card{background:var(--card);border:1px solid var(--line);border-radius:8px;padding:14px;margin-bottom:14px;overflow:hidden}
.card>h2:first-child,.card>.hd:first-child{margin:-14px -14px 14px;padding:9px 14px;border-bottom:1px solid var(--line);background:var(--bar)}
.hd{display:flex;align-items:center;justify-content:space-between;gap:8px}.hd h2{margin:0}
h2{margin:0;font:600 11px var(--mono);letter-spacing:.1em;text-transform:uppercase;color:var(--mut)}
label{display:block;font:600 12px var(--mono);color:var(--mut);margin:12px 0 5px}
textarea,select,input[type=password],input[type=text]{width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:6px;background:var(--bar);color:var(--ink);font:13px var(--mono);text-overflow:ellipsis;transition:border-color .15s,box-shadow .15s}
textarea:focus,select:focus,input:focus{outline:0;border-color:var(--blue);box-shadow:0 0 0 3px color-mix(in srgb,var(--blue) 25%,transparent)}
textarea{min-height:92px;resize:vertical;font-family:inherit;font-size:14px}button{font:inherit;cursor:pointer}
.seg{display:grid;grid-template-columns:repeat(3,1fr);margin-bottom:14px;border-bottom:1px solid var(--line)}
.seg button{border:0;border-bottom:2px solid transparent;background:none;padding:9px 6px;font:600 12.5px var(--mono);color:var(--mut);margin-bottom:-1px}.seg .on{color:var(--ink);border-bottom-color:var(--blue)}
.pane{display:none}.pane.on{display:block;animation:in .25s var(--e)}@keyframes in{from{opacity:0;transform:translateY(6px)}}
.chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}.chip{padding:3px 9px;border:1px solid var(--line);border-radius:6px;background:var(--bar);color:var(--mut);font:12px var(--mono)}.chip:hover{border-color:var(--blue);color:var(--blue)}
.btn{width:100%;margin-top:14px;padding:9px 12px;border:1px solid transparent;border-radius:6px;background:var(--blue);color:var(--onblue);font-weight:700;transition:filter .15s}
.btn:hover:not(:disabled){filter:brightness(1.1)}.btn:disabled{opacity:.55;cursor:progress}.ghost{background:var(--bar);color:var(--ink);border-color:var(--line)}
.row{display:flex;gap:8px}.row>*{flex:1;min-width:0}.hint{text-align:center;margin:10px 0 0}
kbd{font:11px var(--mono);padding:1px 6px;border:1px solid var(--line);border-bottom-width:2px;border-radius:5px;background:var(--bar);color:var(--ink)}
.keys{display:grid;gap:8px;margin-bottom:4px}.keys .kr{display:flex;gap:6px;align-items:center}.keys .kr>span{width:86px;flex:none;font:12px var(--mono);color:var(--mut);line-height:1.25}.keys .kr small{display:block;width:max-content;margin:3px 0 0}.keys .kr input{flex:1;min-width:0}.kb{width:34px;height:34px;flex:none;display:grid;place-items:center;border:1px solid var(--line);border-radius:8px;background:var(--bar);color:var(--mut);font-size:15px}.kb:hover:not(:disabled){color:var(--blue);border-color:var(--blue)}.kb:disabled{opacity:.5}.kb.ok{color:var(--ok);border-color:var(--ok)}.kb.dirty{color:var(--blue);border-color:var(--blue)}.kb.del:hover:not(:disabled){color:#f85149;border-color:#f85149}.kb[hidden]{display:none}.keys .kr input.kshown::placeholder{opacity:.9;letter-spacing:.5px}
.keys .kr{flex-wrap:wrap}.keys .kst{flex:1 0 100%;padding-left:92px;font:11px var(--mono);color:var(--mut);min-height:0}.keys .kst:empty{display:none}.keys .kst.ok{color:var(--ok)}.keys .kst.dirty{color:var(--warn)}
.acct{margin-bottom:12px;padding:10px;border:1px solid var(--line);border-radius:8px;background:var(--bar)}.acct .ah{display:flex;gap:6px;align-items:center;flex-wrap:wrap}.acct .ah label{flex:1 0 100%;font:600 12px var(--mono);color:var(--ink)}.acct .ah label i{color:var(--blue)}.acct .ah select{flex:1;min-width:0;width:auto}
.acct .anew{display:flex;gap:6px;margin-top:8px}.acct .anew[hidden]{display:none}.acct .anew input{flex:1;min-width:0}.acct .note{margin:8px 0 0;font-size:11.5px}
.keys .ksw{flex:1 0 100%;display:flex;gap:6px;align-items:center;padding-left:92px;min-width:0}.keys .ksw[hidden]{display:none}.keys .ksw>i{color:var(--mut);font-size:13px}.keys .ksw select{flex:1;min-width:0;width:auto;max-width:100%;padding:5px 30px 5px 32px;font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
@media(max-width:560px){.keys .ksw{padding-left:0}}
/* API keys panel polish */
.keys{gap:10px}
.keys .kr{padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--card);transition:border-color .15s,background .15s;min-width:0;overflow:hidden}
.keys .kr:hover{border-color:color-mix(in srgb,var(--blue) 45%,var(--line))}
.keys .kr.has{border-left:3px solid var(--ok)}
.keys .kr>span.kl{display:flex;flex-direction:column;align-items:flex-start;gap:3px;width:104px;font:600 12px var(--mono);color:var(--ink)}
.keys .kl .pi{display:inline-grid;place-items:center;width:22px;height:22px;border-radius:6px;background:var(--soft);color:var(--blue);font-size:13px;margin-bottom:1px}
.kin,.sel{position:relative;flex:1;min-width:0;display:flex;align-items:center;overflow:hidden}
.kin>i,.sel>i.lead{position:absolute;left:10px;color:var(--mut);font-size:14px;pointer-events:none;transition:color .15s;z-index:1}
.kin>input,.sel>select{width:100%;min-width:0;padding-left:32px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.kr.has .kin>i{color:var(--ok)}.kr.dirty .kin>i{color:var(--warn)}.kin:focus-within>i,.sel:focus-within>i.lead{color:var(--blue)}
.keys .kr input.kshown::placeholder{color:var(--ink);opacity:.85;letter-spacing:.6px}
.sel>select{appearance:none;-webkit-appearance:none;padding-right:30px;cursor:pointer}
.sel>i.chev{position:absolute;right:10px;color:var(--mut);font-size:12px;pointer-events:none;z-index:1}
.keys .kst{display:flex;align-items:center;gap:6px;padding-left:112px;font:11.5px var(--mono);min-width:0;overflow:hidden}
.keys .kst i{font-size:12px;flex:none}
.keys .kst span{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.keys .ksw{padding-left:112px}
.keys .ksw .sel{flex:1;min-width:0}
.keys .kmw{flex:1 0 100%;display:flex;gap:6px;align-items:center;padding-left:112px;min-width:0}.keys .kmw[hidden]{display:none}.keys .kmw .swl{font:600 11px var(--mono);color:var(--mut);white-space:nowrap;flex:none}.keys .kmw .sel{flex:1;min-width:0}.keys .kmw select{flex:1;min-width:0;width:auto;max-width:100%;padding:5px 30px 5px 32px;font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.keys .kmw .kmc{flex:1;min-width:0;height:34px;font-size:12px}.keys .kmw .kmc[hidden]{display:none}.aih .mpick{font:600 11px var(--mono)}
@media(max-width:560px){.keys .kmw{padding-left:0;flex-wrap:wrap}}
.keys .ksw .swl{font:600 11px var(--mono);color:var(--mut);white-space:nowrap;flex:none}
.acct .ah .sel{flex:1;min-width:0;overflow:hidden}
.acct .ah .sel>select{font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.acct{border-radius:10px;min-width:0;overflow:hidden}
.acct .ah label{display:flex;align-items:center;gap:6px}
.note b{color:var(--ink);word-break:break-all}
@media(max-width:560px){.keys .kst,.keys .ksw{padding-left:0}.keys .ksw{flex-wrap:wrap}.keys .kr>span.kl{flex-direction:row;align-items:center;gap:8px}}

.dbar{position:sticky;top:-14px;z-index:6;display:flex;align-items:center;gap:8px;margin:-14px -14px 12px;padding:10px 12px;background:var(--bg);border-bottom:1px solid var(--line)}
.dtabs{display:flex;gap:6px;flex:1;min-width:0;overflow-x:auto;scrollbar-width:none}.dtabs::-webkit-scrollbar{display:none}
.dtabs{position:relative}
.dt{position:relative;z-index:1;flex:0 0 auto;display:inline-flex;align-items:center;gap:6px;padding:8px 12px;border:1px solid var(--line);border-radius:99px;background:none;color:var(--mut);font:600 12.5px var(--mono);white-space:nowrap;transition:color .25s var(--e),border-color .25s var(--e)}.dt:hover{color:var(--ink)}.dt[aria-selected=true]{color:var(--blue);border-color:transparent}
.thumb{position:absolute;left:0;top:0;bottom:0;width:0;border-radius:99px;background:var(--soft);box-shadow:inset 0 0 0 1px var(--blue);transition:transform .32s var(--e),width .32s var(--e);pointer-events:none;will-change:transform,width}.thumb.nt{transition:none!important}
#dclose{flex:0 0 auto;width:36px;height:36px;padding:0;display:inline-flex;align-items:center;justify-content:center}
#dlg [data-tab][hidden]{display:none!important}
.usflt{position:relative;display:inline-flex;padding:3px;margin-bottom:10px;border:1px solid var(--line);border-radius:99px;background:var(--bar)}.usflt button{position:relative;z-index:1;padding:5px 13px;border:0;border-radius:99px;background:none;color:var(--mut);font:600 11.5px var(--mono);transition:color .25s var(--e)}.usflt button.on{color:var(--blue)}.usflt .thumb{top:3px;bottom:3px}
.uslist{transition:opacity .14s ease,transform .14s ease}.uslist.out{opacity:0;transform:translateY(-4px)}
.uslist.anim>*{animation:usin .4s var(--e) both;animation-delay:calc(var(--i,0)*55ms)}@keyframes usin{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}
#dlg [data-tab].tin-r{animation:tinr .34s var(--e)}#dlg [data-tab].tin-l{animation:tinl .34s var(--e)}@keyframes tinr{from{opacity:0;transform:translateX(18px)}to{opacity:1;transform:none}}@keyframes tinl{from{opacity:0;transform:translateX(-18px)}to{opacity:1;transform:none}}
@media(prefers-reduced-motion:reduce){.thumb{transition:none!important}.uslist,.uslist.out{transition:none!important;transform:none}.uslist.anim>*,#dlg [data-tab].tin-r,#dlg [data-tab].tin-l{animation:none!important}.dt,.usflt button{transition:none}}
.uschart{margin-bottom:12px;padding:10px;border:1px solid var(--line);border-radius:10px;background:var(--bar)}
.ucc-hd{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:8px}.ucc-hd b{font:600 13px var(--mono)}.ucc-hd .usflt{margin:0}
.ucc-stats{display:grid;grid-template-columns:repeat(2,1fr);gap:6px;margin-bottom:8px}.ucs{padding:6px 8px;border:1px solid var(--line);border-radius:8px;background:var(--card)}.ucs small{display:block;font:10.5px var(--mono);color:var(--mut)}.ucs b{display:block;font:700 15px var(--mono);line-height:1.3}.ucs span{font:10.5px var(--mono);color:var(--mut);display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ucc-leg{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:6px}.ulg{display:inline-flex;align-items:center;gap:6px;padding:4px 9px;border:1px solid var(--line);border-radius:99px;background:var(--card);color:var(--ink);font:600 11px var(--mono);transition:opacity .2s,border-color .2s}.ulg i{width:10px;height:10px;border-radius:3px;background:var(--c)}.ulg small{color:var(--mut);font-size:10.5px}.ulg.off{opacity:.4}.ulg.off i{background:transparent;box-shadow:inset 0 0 0 1.5px var(--c)}.ulg:hover{border-color:var(--c)}
.ucc-plot{position:relative;touch-action:pan-y;min-height:210px}.ucc-plot svg{display:block;width:100%;height:210px;overflow:visible}.ucc-plot .gl{stroke:var(--line);stroke-width:1}.ucc-plot .ax{fill:var(--mut);font:10px var(--mono)}.ucc-plot .ln{fill:none;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}.ucc-plot .ln.tot{stroke:var(--ink);stroke-width:2.4}.ucc-plot .bud{stroke-width:1.2;stroke-dasharray:4 4;opacity:.75}
.ucc-plot svg.draw .ln{stroke-dasharray:1;stroke-dashoffset:1;animation:lndraw .9s var(--e) forwards}@keyframes lndraw{to{stroke-dashoffset:0}}
.ucc-plot svg.draw .ar{animation:arin .9s var(--e) both}@keyframes arin{from{opacity:0}to{opacity:1}}
.ucc-plot .cx{stroke:var(--mut);stroke-width:1;stroke-dasharray:3 3}.ucc-plot .cd{stroke:var(--bg);stroke-width:2}
.ucc-empty{display:grid;place-content:center;height:210px;font:12px var(--mono);color:var(--mut);text-align:center}
.ustip{position:absolute;top:6px;z-index:3;min-width:130px;max-width:230px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--card);box-shadow:0 8px 24px #0006;font:11.5px var(--mono);pointer-events:none;opacity:0;transform:translateY(3px);transition:opacity .12s}.ustip.on{opacity:1;transform:none}.ustip b{display:block;margin-bottom:4px}.ustip div{display:flex;align-items:center;gap:6px;white-space:nowrap}.ustip i{width:8px;height:8px;border-radius:2px;flex:none}.ustip em{font-style:normal;margin-left:auto;padding-left:10px}.ustip .t{margin-top:3px;padding-top:3px;border-top:1px solid var(--line);font-weight:700}
.ucc-note{margin:6px 0 0;font:10.5px var(--mono);color:var(--mut)}
.usalrt{display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin:0 0 10px;font:11.5px var(--mono);color:var(--mut)}.usalrt select{width:auto;padding:3px 8px;font:12px var(--mono)}
.us.flash{animation:usfl 1.4s var(--e)}@keyframes usfl{0%,60%{box-shadow:0 0 0 2px var(--blue)}100%{box-shadow:0 0 0 0 transparent}}
.usalerts[popover]{position:fixed;inset:auto;left:0;right:0;top:calc(env(safe-area-inset-top,0px) + 72px);margin:0;padding:0 12px;border:0;background:none;overflow:visible;width:auto;height:auto;max-height:none;color:inherit;display:none;flex-direction:column;align-items:center;gap:8px;pointer-events:none}.usalerts[popover]:popover-open{display:flex}
.usal{pointer-events:auto;position:relative;width:min(440px,100%);display:grid;grid-template-columns:auto 1fr auto;gap:2px 11px;align-items:start;padding:12px 12px 12px 14px;border:1px solid var(--warn);border-left-width:4px;border-radius:14px;background:var(--card);color:var(--ink);box-shadow:0 14px 36px #000a;font:12px var(--mono);animation:alin .42s var(--e)}
.usal.crit{border-color:#f85149}.usal>.bi{font-size:20px;color:var(--warn);margin-top:1px}.usal.crit>.bi{color:#f85149}
.usal b{display:block;font:700 13px var(--mono)}.usal .d{display:block;margin-top:2px;color:var(--mut);line-height:1.45}.usal .ubar{margin-top:8px}
.usal .x{width:28px;height:28px;border:0;border-radius:8px;background:none;color:var(--mut);font-size:16px}.usal .x:hover{background:var(--bar);color:var(--ink)}
.usal .go{grid-column:2/4;justify-self:start;margin-top:8px}
.usal.out{animation:alout .26s var(--e) forwards}@keyframes alin{from{opacity:0;transform:translateY(-16px) scale(.97)}to{opacity:1;transform:none}}@keyframes alout{to{opacity:0;transform:translateY(-12px) scale(.97)}}
@media(min-width:560px){.ucc-stats{grid-template-columns:repeat(4,1fr)}}
@media(prefers-reduced-motion:reduce){.usal,.usal.out,.ucc-plot svg.draw .ln,.ucc-plot svg.draw .ar,.us.flash{animation:none!important}.ustip{transition:none}}
.tokchip{display:inline-flex;align-items:center;gap:5px;height:34px;padding:0 10px;border:1px solid var(--line);border-radius:8px;background:var(--bar);color:var(--mut);font:600 11.5px var(--mono);white-space:nowrap}.tokchip:hover{color:var(--blue);border-color:var(--blue)}.tokchip.warn{color:var(--warn);border-color:var(--warn)}.tokchip.bad{color:#f85149;border-color:#f85149}
.live{font:11px var(--mono);color:var(--mut);display:inline-flex;align-items:center;gap:6px}.live::before{content:"";width:7px;height:7px;border-radius:50%;background:var(--line)}.live.on::before{background:var(--ok);animation:p 1.4s infinite}
.ustiles{display:grid;grid-template-columns:repeat(2,1fr);gap:8px;margin-bottom:10px}.ustile{padding:9px 10px;border:1px solid var(--line);border-radius:8px;background:var(--bar)}.ustile small{display:block;font:11px var(--mono);color:var(--mut)}.ustile b{display:block;font:700 18px var(--mono);margin:2px 0}.ustile span{font:11px var(--mono);color:var(--mut)}
.usbar{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px}.uslist{display:grid;gap:8px;margin-bottom:10px}.uslist .none{font:12px var(--mono);color:var(--mut);padding:10px;border:1px dashed var(--line);border-radius:8px}
.us{padding:10px;border:1px solid var(--line);border-left-width:3px;border-radius:8px;background:var(--bar)}.us.s1{border-left-color:var(--warn)}.us.s2{border-left-color:#f85149}.us.s0{border-left-color:var(--ok)}
.ush{display:flex;align-items:center;gap:6px}.ush b{font:600 13px var(--mono)}.ush .usn{margin-left:auto;font:700 13px var(--mono)}.ush .kb{width:30px;height:30px}.ush .kb.spin i{animation:spin .8s linear infinite}
.ust{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:6px;font:12px var(--mono)}.ust b{padding:1px 8px;border-radius:999px;border:1px solid currentColor;font-weight:600}.ust span{color:var(--mut)}.ust.ok{color:var(--ok)}.ust.warn{color:var(--warn)}.ust.bad{color:#f85149}.ust.idle{color:var(--mut)}.ust .bal{color:var(--ink)}
.usm,.usf{font:11.5px var(--mono);color:var(--mut);margin-top:4px;line-height:1.5}.usm .e,.usf .e,.ul .e{color:#f85149}
.usb{display:flex;align-items:center;gap:8px;margin-top:8px;font:11.5px var(--mono);color:var(--mut)}.usb span{white-space:nowrap}.usb label{display:flex;align-items:center;gap:6px;margin:0;white-space:nowrap}.ubud{width:120px;padding:4px 8px;font:12px var(--mono);background:var(--bg);color:var(--ink);border:1px solid var(--line);border-radius:6px}
.uw{display:grid;grid-template-columns:96px 1fr auto;gap:2px 8px;align-items:center;margin-top:6px;font:11.5px var(--mono)}.uw span{color:var(--mut);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.uw em{font-style:normal}.uw em.e,.uw .e{color:#f85149;font-weight:600}.uw small{grid-column:2/4;color:var(--mut);font-size:10.5px}
.ubar{height:7px;border-radius:99px;background:var(--line);overflow:hidden;flex:1;min-width:60px}.ubar i{display:block;height:100%;border-radius:99px;background:var(--ok);transition:width .4s var(--e)}.ubar i.w{background:var(--warn)}.ubar i.b{background:#f85149}
.usd{display:flex;align-items:flex-end;gap:3px;height:26px;margin-top:8px}.usd i{flex:1;min-height:2px;background:var(--blue);opacity:.55;border-radius:2px}.usd i:last-child{opacity:1}
.ul{display:flex;gap:8px;align-items:baseline;padding:4px 0;border-bottom:1px solid var(--line);font:11.5px var(--mono)}.ul b{font-weight:600}.ul em{font-style:normal;margin-left:auto}.ul small{color:var(--mut)}
@media(min-width:560px){.ustiles{grid-template-columns:repeat(4,1fr)}}
@media(max-width:700px){.tokchip{padding:0 8px}}
@media(max-width:560px){.keys .kr>span.kl{flex:1 0 100%;width:auto}.keys .kst{padding-left:0}.keys .kr input{flex:1 1 0}}
.dot{width:8px;height:8px;border-radius:50%;background:var(--line);flex:none}.dot.on{background:var(--ok)}
.pipe{display:grid;gap:6px}
.step{display:grid;grid-template-columns:auto 1fr auto;gap:12px;align-items:center;padding:9px 12px;border:1px solid var(--line);border-radius:8px;background:var(--bar);text-align:left;color:var(--ink);width:100%;transition:border-color .15s,background-color .15s}
.step:hover{border-color:var(--mut)}.step.sel{border-color:var(--blue);background:var(--soft)}.step b{font-weight:600}
.num{display:inline-block;font:700 11px var(--mono);padding:3px 7px;border-radius:5px;border:1px solid currentColor;color:var(--mut)}
.a-frontend .num{color:var(--fe)}.a-backend .num{color:var(--be)}.a-security .num{color:var(--se)}
.step.run .num{animation:p 1s infinite}@keyframes p{50%{opacity:.3}}.step small{display:block;color:var(--mut);font:12px var(--mono)}
.badge{display:inline-flex;align-items:center;font:600 11px var(--mono);padding:2px 8px;border:1px solid var(--line);border-radius:99px;color:var(--mut);white-space:nowrap}
.badge::before{content:"";width:6px;height:6px;border-radius:50%;background:currentColor;margin-right:6px}.badge.ok{color:var(--ok)}.badge.fo{color:var(--warn)}.badge.err{color:var(--err)}
.flow{display:flex;align-items:stretch;gap:8px;flex-wrap:wrap}.flow>span{align-self:center;color:var(--mut);font-family:var(--mono)}.flow .n{flex:1;min-width:120px;padding:9px 12px;border:1px solid var(--line);border-radius:8px;background:var(--bar)}.flow small{display:block;margin-top:3px;color:var(--mut);font:12px var(--mono)}
.fo{margin:10px 0 0;padding:8px 12px;border:1px dashed var(--warn);border-radius:8px;color:var(--warn);font:12.5px var(--mono)}.fo b{text-transform:uppercase;letter-spacing:.08em;margin-right:6px}
.tabs{display:flex;flex-wrap:wrap;gap:0;margin:-4px 0 12px;border-bottom:1px solid var(--line)}.tabs button{padding:7px 12px;border:0;border-bottom:2px solid transparent;margin-bottom:-1px;background:none;color:var(--mut);font:12.5px var(--mono)}.tabs .on{color:var(--ink);border-bottom-color:var(--blue)}.tabs #copy{margin-left:auto;color:var(--blue)}
pre{margin:0;padding:12px;border:1px solid var(--line);border-radius:6px;background:var(--code);color:var(--codeink);font:12.5px/1.6 var(--mono);overflow:auto;max-height:340px;white-space:pre-wrap;word-break:break-word}
.pv{position:relative;width:100%;align-self:stretch;margin:0 auto;border:1px solid var(--line);border-radius:8px;overflow:hidden;background:var(--bar)}
.pv .bar{display:flex;align-items:center;gap:6px;padding:8px 10px;border-bottom:1px solid var(--line);font:12px var(--mono);color:var(--mut)}.pv .bar i{width:9px;height:9px;border-radius:50%;background:var(--line)}.pv .bar span{margin-left:8px}
.pvs{position:relative;overflow:hidden;height:360px;background:var(--bar) radial-gradient(var(--line) 1px,transparent 1px) 0 0/16px 16px}
.pvf{position:absolute;top:0;left:0;transform-origin:0 0;box-sizing:border-box;overflow:hidden;background:#fff;width:1280px;height:800px}
.pv[data-mode=mobile] .pvf,.pv[data-mode=tablet] .pvf{border:9px solid #1b1d22;border-radius:38px;box-shadow:0 12px 32px #0007}.pv[data-mode=tablet] .pvf{border-radius:26px}
.pv[data-mode=mobile][data-rot="0"] .pvf::after,.pv[data-mode=mobile]:not([data-rot]) .pvf::after{content:"";position:absolute;top:0;left:50%;width:84px;height:15px;margin-left:-42px;background:#1b1d22;border-radius:0 0 12px 12px;z-index:2;pointer-events:none}
.pv .bar span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pv iframe{display:block;width:100%;height:100%;border:0;background:#fff}
.pv .empty{position:absolute;inset:34px 0 0;display:grid;place-content:center;text-align:center;color:var(--mut);font:12.5px var(--mono);background:var(--bar) radial-gradient(var(--line) 1px,transparent 1px) 0 0/16px 16px}.pv.has .empty{display:none}
.dev{display:flex;gap:4px}.dev button{padding:3px 9px;border:1px solid var(--line);border-radius:6px;background:none;color:var(--mut);font:12px var(--mono)}.dev .on{color:var(--ink);border-color:var(--blue)}.dev button.ic{padding:3px 8px}.dev button.ic:hover{color:var(--ink);border-color:var(--blue)}
body.pvlock{overflow:hidden}
.card.pvfs{position:fixed;inset:0;z-index:90;margin:0;padding:0;border:0;border-radius:0;display:flex;flex-direction:column;background:var(--bg)}
.card.pvfs>.hd:first-child{margin:0;padding:8px 14px;flex:none}
.card.pvfs .pv{flex:1;min-height:0;display:flex;flex-direction:column;border:0;border-radius:0;margin:0}
.card.pvfs .pvs{flex:1;min-height:0;height:auto!important}
.card.pvfs .pv .empty{inset:34px 0 0}
.hist{display:grid;gap:6px;font-size:13px}.hist div{display:flex;gap:8px;justify-content:space-between;padding:7px 10px;border:1px solid var(--line);border-radius:6px;background:var(--bar);color:var(--mut);font-family:var(--mono)}.hist b{color:var(--ink);font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.note{font-size:12.5px;color:var(--mut)}
.adv{margin-top:12px}.adv summary{cursor:pointer;font:600 12.5px var(--mono);color:var(--blue)}
.tl{display:flex;gap:3px;height:6px;margin-top:12px}.tl i{background:var(--blue);border-radius:2px;min-width:6px}.tl i.fo{background:var(--warn)}
.g{border:1px solid var(--line);border-radius:8px;margin-bottom:8px;background:var(--bar)}.g summary{cursor:pointer;padding:10px 12px;font-weight:600;display:flex;gap:8px;align-items:center}
.g .b{padding:0 12px 12px;font-size:13.5px}.g ol{margin:6px 0 10px;padding-left:20px}.g li{margin-bottom:4px}.g code{background:var(--soft);padding:1px 5px;border-radius:4px;font:12px var(--mono)}
.g a{color:var(--blue)}.tst{padding:6px 11px;border:1px solid var(--line);border-radius:6px;background:var(--card);color:var(--blue);font:600 12px var(--mono)}.res{margin-left:8px;font:12px var(--mono)}
.opts{display:flex;flex-wrap:wrap;gap:6px;margin:12px 0}.opts label{display:flex;align-items:center;gap:6px;margin:0;padding:5px 10px;border:1px solid var(--line);border-radius:6px;font:12px var(--mono);color:var(--ink);background:var(--bar);cursor:pointer}.opts input{width:auto;accent-color:var(--blue)}
.ft{display:grid;gap:4px;margin-bottom:10px}.ff{display:flex;justify-content:space-between;gap:8px;padding:6px 10px;border:1px solid var(--line);border-radius:6px;background:var(--bar);color:var(--ink);text-align:left;font:12.5px var(--mono)}.ff.on{border-color:var(--blue);background:var(--soft)}.ff small{color:var(--mut)}
.sb{position:fixed;left:0;right:0;bottom:0;z-index:8;box-sizing:border-box;height:calc(28px + env(safe-area-inset-bottom,0px));display:flex;align-items:center;gap:14px;padding:0 14px env(safe-area-inset-bottom,0px);background:color-mix(in srgb,var(--bar) 92%,transparent);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);border-top:1px solid var(--line);color:var(--mut);font:11.5px var(--mono);white-space:nowrap;overflow:hidden}
.sb::before{content:"";position:absolute;left:0;right:0;top:-1px;height:1px;background:linear-gradient(90deg,transparent,var(--blue),#8b5cf6,transparent);opacity:.6}
.sb .r{margin-left:auto;opacity:.8}.sg{display:inline-flex;align-items:center;gap:6px;transition:color .25s var(--e)}.sg .bi{font-size:12px;opacity:.9}.sg .v{color:var(--ink)}
.sg.mode{padding:2px 9px 2px 8px;border:1px solid var(--line);border-radius:99px;background:var(--card);text-transform:uppercase;letter-spacing:.07em;font-size:10.5px;color:var(--ink)}.sg.mode b{font-weight:700}
.sg.mode .dot{width:7px;height:7px;border-radius:50%;background:var(--warn)}.sg.mode.live .dot{background:var(--ok);animation:sbp 1.8s infinite}@keyframes sbp{0%{box-shadow:0 0 0 0 color-mix(in srgb,var(--ok) 60%,transparent)}70%,100%{box-shadow:0 0 0 6px transparent}}
.sg.warn,.sg.warn .v{color:var(--warn)}
.hint2{display:flex;justify-content:center;flex-wrap:nowrap;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;gap:0 6px;margin:8px 0 0;font:11px var(--mono);color:var(--mut);text-align:center}.hint2 .hk::after{content:"·";margin-left:6px}
@media(hover:none){.hint2 .hk{display:none}}
.cats{-webkit-mask-image:linear-gradient(90deg,transparent 0,#000 var(--fl,0px),#000 calc(100% - var(--fr,0px)),transparent 100%);mask-image:linear-gradient(90deg,transparent 0,#000 var(--fl,0px),#000 calc(100% - var(--fr,0px)),transparent 100%)}
.toast{position:fixed;left:50%;bottom:calc(46px + env(safe-area-inset-bottom,0px));transform:translate(-50%,16px);opacity:0;background:var(--ink);color:var(--bg);padding:8px 14px;border-radius:6px;font:12.5px var(--mono);transition:all .25s var(--e);pointer-events:none;z-index:20}.toast.on{opacity:1;transform:translate(-50%,0)}
[hidden]{display:none!important}:focus-visible{outline:2px solid var(--blue);outline-offset:2px}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
body{padding-bottom:0;overflow:hidden}
.app{display:grid;grid-template-columns:264px minmax(340px,1fr) minmax(380px,1.05fr);height:calc(100dvh - 78px - env(safe-area-inset-top,0px) - env(safe-area-inset-bottom,0px))}
.side{display:flex;flex-direction:column;gap:8px;padding:10px;border-right:1px solid var(--line);background:var(--bar);min-height:0;min-width:0;overflow:hidden}
.newc{padding:9px 12px;border:1px solid var(--line);border-radius:8px;background:var(--card);color:var(--ink);font-weight:600;text-align:left}.newc:hover{border-color:var(--blue)}
.cl{flex:1;min-height:0;min-width:0;overflow-x:hidden;overflow-y:auto;display:grid;grid-template-columns:minmax(0,1fr);gap:2px;align-content:start}.cl .note{overflow-wrap:anywhere}
.ci{display:flex;align-items:center;gap:6px;min-width:0;padding:8px 10px;border-radius:7px;cursor:pointer;color:var(--mut);font-size:13px}.ci span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ci:hover{background:var(--card);color:var(--ink)}.ci.on{background:var(--soft);color:var(--ink)}
.ci i{font:normal 11px var(--mono);opacity:0;padding:2px 5px;border-radius:5px}.ci:hover i,.ci:focus-within i,.ci i.arm{opacity:1}.ci i:hover,.ci i.arm{color:var(--err)}
.setb{padding:8px 10px;border:1px solid var(--line);border-radius:8px;background:none;color:var(--mut);text-align:left;font:12.5px var(--mono)}.setb:hover{color:var(--ink);border-color:var(--blue)}
#menu{display:inline-flex;align-items:center;justify-content:center}
@media(min-width:901px){.app{transition:grid-template-columns .25s var(--e)}
body.sidecol .app{grid-template-columns:58px minmax(340px,1fr) minmax(380px,1.05fr)}
body.sidecol .side{padding:10px 8px;align-items:center}
body.sidecol .side .lbl,body.sidecol #q,body.sidecol .cl .note,body.sidecol .ci i{display:none}
body.sidecol .newc,body.sidecol .setb{width:40px;height:40px;padding:0;display:grid;place-items:center;text-align:center;flex:none}
body.sidecol .cl{width:100%;justify-items:center;gap:6px}
body.sidecol .ci{width:38px;height:38px;padding:0;justify-content:center;border-radius:50%;border:1px solid var(--line)}
body.sidecol .ci span{display:none}
body.sidecol .ci::before{content:"C" attr(data-n);font:700 12px var(--mono);letter-spacing:-.2px;color:inherit}
body.sidecol .ci.more::before{content:"C+";}}
.cpop{position:fixed;z-index:60;max-width:260px;padding:8px 11px;border-radius:8px;background:var(--card);color:var(--ink);border:1px solid var(--line);box-shadow:0 8px 24px rgba(0,0,0,.28);font:12.5px/1.35 var(--mono);pointer-events:none;opacity:0;transform:translateX(-4px);transition:opacity .15s var(--e),transform .15s var(--e);overflow-wrap:anywhere}
.cpop.show{opacity:1;transform:none}
.chatcol{display:flex;flex-direction:column;min-height:0;min-width:0}
.msgs{flex:1;min-height:0;overflow-y:auto;display:flex;flex-direction:column;gap:16px;padding:18px max(14px,calc((100% - 760px)/2));scroll-behavior:smooth}
.hero{margin:auto;text-align:center;color:var(--mut);max-width:440px}.hero h1{color:var(--ink);font-size:24px;margin:0 0 8px}.hero p{margin:0;font-size:13.5px}
.m{word-break:break-word;animation:in .25s var(--e);font-size:14px;line-height:1.55}
.m.u{align-self:flex-end;max-width:85%;padding:9px 13px;border-radius:14px;border-bottom-right-radius:4px;background:var(--blue);color:var(--onblue);white-space:pre-wrap}
.ft{position:relative;display:inline-flex}.ft img{width:56px;height:56px;object-fit:cover;border-radius:10px;border:1px solid var(--line);cursor:zoom-in;display:block}.ft button{position:absolute;top:-6px;right:-6px;width:20px;height:20px;border-radius:50%;border:1px solid var(--line);background:var(--card);color:var(--mut);padding:0;display:grid;place-items:center;font-size:10px}.ft button:hover{color:var(--err)}.ui{display:flex;flex-wrap:wrap;gap:6px;margin:6px 0}.ui img{max-width:200px;max-height:150px;border-radius:10px;cursor:zoom-in;display:block}.dz{outline:2px dashed var(--fe);outline-offset:-4px;border-radius:12px}.lb{position:fixed;inset:0;z-index:99;background:#000c;display:grid;place-items:center;cursor:zoom-out}.lb img{max-width:94vw;max-height:92vh;border-radius:10px}
.alog{margin:0}.alh{display:flex;align-items:center;gap:8px;width:100%;padding:6px 0;background:none;border:0;color:var(--ink);font:12.5px var(--mono);cursor:pointer;text-align:left}.alh .alc{transition:transform .18s;transform:rotate(-90deg);color:var(--mut)}.alog.open>.alh .alc{transform:none}.alt{color:var(--mut)}
.alb{display:none;border-top:1px solid var(--line);margin-top:2px;padding-top:2px}.alog.open>.alb{display:block}
.ar .arh{display:flex;align-items:center;gap:8px;width:100%;padding:6px 0;background:none;border:0;color:var(--ink);font:12.5px var(--mono);cursor:pointer;text-align:left}.ar .dot{width:8px;height:8px;border-radius:50%;background:var(--line);flex:none}.ar .arh b{color:var(--mut);font-weight:600}.ar .at{min-width:0}.ar .arh small{margin-left:auto;color:var(--mut);white-space:nowrap;padding-left:8px}.ar .arc{color:var(--mut);transition:transform .18s;flex:none}.ar.open .arc{transform:rotate(90deg)}
.ar.s-run .dot{background:var(--blue);animation:p 1s infinite}.ar.s-ok .dot{background:var(--ok)}.ar.s-fo .dot{background:var(--warn)}.ar.s-err .dot{background:var(--err)}
.ard{display:none;margin:0 0 8px 16px;padding:8px 10px;border-radius:8px;background:var(--bg);border:1px solid var(--line);font:11.5px/1.5 var(--mono);color:var(--mut);word-break:break-word}.ar.open .ard{display:block}.ard div{display:flex;gap:10px}.ard span{flex:none;width:68px;color:var(--ink)}
.sre{font:11px var(--mono);color:var(--err);padding:0 0 6px 24px;word-break:break-word}
.uf{display:flex;flex-wrap:wrap;gap:4px;margin-top:6px}.uf span{font:11px var(--mono);padding:2px 8px;border-radius:99px;background:#0003}
.m.a{align-self:stretch}.tx{margin-top:8px;line-height:1.68;font-size:14.5px;color:var(--ink)}
.tx p{margin:0 0 .85em}.tx p:last-child{margin-bottom:0}
.tx ul,.tx ol{margin:.55em 0 .85em;padding-left:1.35em}.tx li{margin:.28em 0;padding-left:.15em}
.tx strong{font-weight:600}
.tx code.ic{font:12.5px var(--mono);padding:1px 6px;border-radius:5px;background:color-mix(in srgb,var(--ink) 8%,var(--bar));border:1px solid var(--line)}
.tx .cb{position:relative;margin:12px 0;border-radius:10px;border:1px solid var(--line);overflow:hidden;background:#0d1117;color:#e6edf3}
.tx .cb pre{margin:0;padding:12px 14px;overflow:auto;font:12.5px/1.55 var(--mono);white-space:pre;tab-size:2;color:inherit;background:transparent;border:0;max-height:360px}
.tx .cb .cbtn{position:absolute;top:8px;right:8px;z-index:1;display:inline-flex;align-items:center;gap:4px;padding:4px 8px;border-radius:6px;border:1px solid #30363d;background:#21262d;color:#e6edf3;font:600 11px var(--mono);cursor:pointer;opacity:.85}
.tx .cb .cbtn:hover{opacity:1;border-color:#8b949e}
:root[data-theme=light] .tx .cb{background:#0d1117;color:#e6edf3}
:root[data-theme=light] .tx .cb .cbtn{background:#21262d;color:#e6edf3;border-color:#30363d}
@media(prefers-color-scheme:light){:root[data-theme=auto] .tx .cb{background:#0d1117;color:#e6edf3}:root[data-theme=auto] .tx .cb .cbtn{background:#21262d;color:#e6edf3;border-color:#30363d}}
:root[data-theme=dark] .tx .cb{background:#f6f8fa;color:#1f2328;border-color:#d0d7de}
:root[data-theme=dark] .tx .cb .cbtn{background:#fff;color:#1f2328;border-color:#d0d7de}
@media(prefers-color-scheme:dark){:root[data-theme=auto] .tx .cb{background:#f6f8fa;color:#1f2328;border-color:#d0d7de}:root[data-theme=auto] .tx .cb .cbtn{background:#fff;color:#1f2328;border-color:#d0d7de}}
.tcur{display:inline-block;width:2px;height:1.05em;margin-left:2px;vertical-align:text-bottom;background:var(--blue);border-radius:1px;animation:tblink 1s steps(2,start) infinite}@keyframes tblink{to{visibility:hidden}}
.rmeta{margin-top:8px;color:var(--mut);font:11.5px var(--mono);text-align:right}
.ab{display:flex;align-items:center;gap:2px;margin:6px -6px 0}.ab button{width:36px;height:36px;display:grid;place-items:center;border:0;border-radius:9px;background:none;color:var(--mut);font-size:17px;transition:background .15s,color .15s,transform .1s}.ab button:hover{background:var(--soft);color:var(--ink)}.ab button:active{transform:scale(.92)}.ab button.on{color:var(--ink)}.ab button:disabled{opacity:.4}
.abn{margin-top:6px;color:var(--mut);font:11.5px var(--mono)}
.an{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.an small{margin-left:auto;color:var(--mut);font:11.5px var(--mono)}
.k{font:700 11px var(--mono);padding:2px 8px;border-radius:99px;border:1px solid currentColor}.k-build{color:var(--fe)}.k-refine{color:var(--be)}.k-question{color:var(--se)}.k-direct{color:var(--warn)}
.sp{width:12px;height:12px;border:2px solid var(--line);border-top-color:var(--blue);border-radius:50%;animation:spin .8s linear infinite}@keyframes spin{to{transform:rotate(360deg)}}
.st{margin-top:8px;padding:4px 12px;border:1px solid var(--line);border-radius:10px;background:var(--card)}.st:empty{display:none}
.sr{display:flex;align-items:center;gap:8px;padding:5px 0;font:12.5px var(--mono)}.sr i{width:8px;height:8px;border-radius:50%;background:var(--line);flex:none}.sr b{color:var(--mut)}.sr small{margin-left:auto;color:var(--mut)}
.sr.s-run i{background:var(--blue);animation:p 1s infinite}.sr.s-ok i{background:var(--ok)}.sr.s-fo i{background:var(--warn)}.sr.s-err i{background:var(--err)}
.rp{margin-top:10px}.rp p{margin:6px 0;white-space:pre-line}.act{display:flex;gap:6px;margin-top:8px}
.rcard{margin-top:10px;border:1px solid var(--line);border-radius:14px;background:var(--card);overflow:hidden}.rcard .rch{padding:14px 16px;display:grid;gap:8px;border-bottom:1px solid var(--line)}
.rbadge{justify-self:start;font:700 11px var(--mono);letter-spacing:.08em;text-transform:uppercase;padding:4px 10px;border-radius:99px;border:1px solid var(--line);color:var(--mut)}.rbadge.ok{color:var(--ok);border-color:currentColor}.rbadge.warn{color:var(--warn);border-color:currentColor}.rbadge.err{color:var(--err);border-color:currentColor}.rbadge.sm{font-size:10px;padding:2px 8px}
.rlede{font-size:14.5px;line-height:1.5;color:var(--ink)}.rst{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));border-bottom:1px solid var(--line)}.rs{padding:12px 14px;border-right:1px solid var(--line);min-width:0}.rs:last-child{border-right:0}
.rs b{display:block;font:700 18px var(--mono);color:var(--ink);overflow-wrap:anywhere;line-height:1.2}.rs span{display:block;margin-top:3px;font:600 10px var(--mono);letter-spacing:.08em;text-transform:uppercase;color:var(--mut)}.rs small{display:block;margin-top:2px;font:600 11px var(--mono);color:var(--warn)}
@media(max-width:560px){.rst{grid-template-columns:1fr 1fr}.rs:nth-child(2){border-right:0}.rs:nth-child(-n+2){border-bottom:1px solid var(--line)}}
.rsec{padding:14px 16px;border-bottom:1px solid var(--line)}.rsh{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px}.rsh h4{margin:0;font:700 11.5px var(--mono);letter-spacing:.1em;text-transform:uppercase;color:var(--mut)}
.rp0{margin:0 0 10px;font-size:14.5px;line-height:1.55;font-weight:400;white-space:normal}.rhd{font:700 12px var(--mono);color:var(--mut);margin:14px 0 4px}
.rit{padding:6px 0 6px 14px;margin:8px 0;border-left:3px solid var(--line);transition:border-color .15s}.rit:hover{border-left-color:var(--ok)}.rit.er{border-left-color:var(--err)}
.rit .rlead{font-weight:700;font-size:14.5px;color:var(--ink);line-height:1.35}.rit .rb{font-size:14px;line-height:1.55;font-weight:400;color:var(--mut);margin-top:2px}.rit .rlead:only-child{font-weight:600}
mark.rm{background:color-mix(in srgb,var(--warn) 30%,transparent);color:inherit;border-radius:4px;padding:0 3px}code.rk{font:12.5px var(--mono);background:var(--soft);border:1px solid var(--line);border-radius:5px;padding:1px 5px;color:var(--ink)}
.rsv{display:inline-block;font:700 10px var(--mono);letter-spacing:.06em;text-transform:uppercase;border-radius:4px;padding:2px 6px;margin-left:8px;vertical-align:1px}.rsv.critical,.rsv.high{background:color-mix(in srgb,var(--err) 22%,transparent);color:var(--err)}.rsv.medium{background:color-mix(in srgb,var(--warn) 24%,transparent);color:var(--warn)}.rsv.low{background:color-mix(in srgb,var(--ok) 22%,transparent);color:var(--ok)}
.rcard details>summary{list-style:none;cursor:pointer;display:inline-block;font:700 12px var(--mono);color:var(--blue);border-bottom:1px solid var(--line);padding:2px 0;margin-top:4px}.rcard details>summary::-webkit-details-marker{display:none}.rcard details>summary .c{display:none}.rcard details[open]>summary .o{display:none}.rcard details[open]>summary .c{display:inline}
.rfb{margin-top:10px;padding:12px 14px;background:var(--bar);border-radius:10px;font-size:13.5px;line-height:1.55}.rfb h5{margin:12px 0 4px;font:700 11px var(--mono);letter-spacing:.08em;text-transform:uppercase;color:var(--mut)}.rfb h5:first-child{margin-top:0}.rcard .act{padding:12px 16px;margin:0}

.composer{padding:8px max(14px,calc((100% - 760px)/2)) 10px}
.fchips{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px}.fchips:empty{display:none}
.fc{display:inline-flex;align-items:center;gap:6px;padding:4px 6px 4px 10px;border:1px solid var(--line);border-radius:99px;background:var(--card);font:12px var(--mono);max-width:100%}.fc small{color:var(--mut)}.fc button{border:0;background:none;color:var(--mut);padding:0 4px}.fc button:hover{color:var(--err)}
.box{display:flex;align-items:flex-end;gap:6px;padding:8px;border:1px solid var(--line);border-radius:14px;background:var(--card);transition:border-color .15s,box-shadow .15s}.box:focus-within{border-color:var(--blue);box-shadow:0 0 0 3px color-mix(in srgb,var(--blue) 22%,transparent)}
.box textarea{flex:1;min-height:36px;max-height:160px;resize:none;border:0;background:none;padding:8px 6px}.box textarea:focus{box-shadow:none}
.att,.send{width:36px;height:36px;flex:none;border:0;border-radius:9px;font-size:16px}.att{background:none;color:var(--mut)}.att:hover{background:var(--bar);color:var(--ink)}
.send{background:var(--blue);color:var(--onblue)}.send:disabled{opacity:.45;cursor:progress}.send.stop{background:var(--err);color:#fff}
.pzb{width:36px;height:36px;flex:none;border:1px solid var(--line);border-radius:9px;font-size:16px;background:var(--bar);color:var(--ink)}.pzb:hover{border-color:var(--blue)}.pzb.on{background:var(--warn);border-color:var(--warn);color:#000}.pzb[hidden]{display:none}
.qlist{display:flex;flex-direction:column;gap:6px;margin-bottom:8px}.qlist:empty{display:none}.qi{display:flex;align-items:center;gap:8px;padding:5px 6px 5px 10px;border:1px dashed var(--line);border-radius:10px;background:var(--card);font-size:12.5px}.qi .q{color:var(--warn)}.qi span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.qi small{color:var(--mut);font:600 10.5px var(--mono)}.qi button{background:none;border:0;color:var(--mut);padding:4px 6px;border-radius:6px}.qi button:hover{color:var(--ink);background:var(--bar)}
.m.u .ed{display:block;margin:4px 0 0 auto;background:none;border:0;padding:0;color:var(--onblue);opacity:.7;font-size:11.5px}.m.u .ed:hover{opacity:1}.m.u.editing{align-self:stretch;max-width:100%;white-space:normal}.eta{width:100%;min-height:64px;background:var(--bg);color:var(--ink);border:1px solid var(--line);border-radius:8px;padding:8px;font:inherit;resize:vertical}.eb{display:flex;gap:6px;justify-content:flex-end;margin-top:6px}
.out{overflow-y:auto;min-height:0;padding:14px;border-left:1px solid var(--line)}
dialog{width:min(680px,94vw);max-height:88vh;padding:14px;border:1px solid var(--line);border-radius:12px;background:var(--bg);color:var(--ink)}dialog::backdrop{background:#0008}
.mob{display:none}
@media(max-width:900px){.app{grid-template-columns:1fr}
.side{position:fixed;z-index:30;top:49px;bottom:28px;left:0;width:min(300px,86vw);transform:translateX(-102%);transition:transform .25s var(--e);box-shadow:0 0 40px #0006}body.showside .side{transform:none}
.out{position:fixed;z-index:25;top:49px;bottom:28px;left:0;right:0;background:var(--bg);display:none;border:0}body.showout .out{display:block}
.mob{display:inline-block}.tag{display:none}#vtog{margin-left:auto}.sb .opt{display:none}}
.aimod{display:grid;gap:8px;margin-top:8px}.aim{border:1px solid var(--line);border-radius:10px;padding:8px 10px;background:var(--card)}.aim.off{opacity:.6}.aih{display:flex;align-items:center;gap:8px}.aih .form-check{flex:1;min-width:0;margin:0}.aih .ks{font:11px var(--mono);color:var(--mut)}.air{display:flex;flex-wrap:wrap;gap:5px;margin-top:7px}.rc{padding:3px 10px;border:1px solid var(--line);border-radius:99px;background:none;color:var(--mut);font:600 11px var(--mono)}.rc.on{background:var(--soft);border-color:var(--blue);color:var(--blue)}.rc:disabled{opacity:.45}.aibar{display:flex;gap:6px;flex-wrap:wrap;margin-top:8px}.note.warn{color:var(--warn)}
.free,.keys small{font:700 9px var(--mono);color:var(--ok);border:1px solid currentColor;border-radius:99px;padding:1px 6px;margin-left:6px;vertical-align:middle}
dialog.sheet{padding:0;overflow:hidden}.sheet-in{display:flex;flex-direction:column;max-height:min(92dvh,760px)}
.sh-grab{display:none;width:40px;height:4px;border-radius:4px;background:var(--line);margin:8px auto 0}
.sh-hd{display:flex;align-items:center;justify-content:space-between;padding:12px 16px;border-bottom:1px solid var(--line)}.sh-hd h2{margin:0;font:700 14px var(--mono);display:flex;gap:8px;align-items:center}
.sh-bd{padding:14px 16px;overflow:auto;-webkit-overflow-scrolling:touch;flex:1}.sh-ft{padding:10px 16px calc(10px + env(safe-area-inset-bottom,0px));border-top:1px solid var(--line)}
.tchips{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:14px}.tchips .badge{font:600 11px var(--mono);white-space:normal;text-align:left}
.target{display:grid;grid-template-columns:1fr 1fr;gap:12px}.target .full{grid-column:1/-1}
.target label,.target .tgl{display:flex;align-items:center;gap:6px;font:600 11px var(--mono);color:var(--mut);margin:0 0 6px}
.target .form-select{min-height:46px;background-color:var(--card);color:var(--ink);border-color:var(--line);font:13px var(--mono)}
.seg2{display:grid!important;grid-template-columns:1fr 1fr;width:100%}.seg2 .btn{display:flex;align-items:center;justify-content:center;gap:8px;min-height:46px;margin:0;font:600 13px var(--mono)}
.tinfo{margin-top:14px}.tinfo .tdesc{margin:0 0 10px}.tinfo .list-group-item{background:var(--card);color:var(--ink);border-color:var(--line);font:12px/1.5 var(--mono)}.bi{pointer-events:none}
@keyframes sheetup{from{transform:translateY(40px);opacity:.6}to{transform:none;opacity:1}}
.tchips .badge{color:var(--blue);background:var(--soft)}.tchips .badge::before{display:none}.tchips .badge.ok{color:var(--ok)}.tchips .badge i{margin-right:5px}
.sheet .btn-primary{--bs-btn-bg:var(--blue);--bs-btn-border-color:var(--blue);--bs-btn-color:var(--onblue);--bs-btn-hover-bg:var(--blue);--bs-btn-hover-border-color:var(--blue);--bs-btn-hover-color:var(--onblue);--bs-btn-active-bg:var(--blue);--bs-btn-active-color:var(--onblue);min-height:46px;font:700 14px var(--mono)}
.sheet .btn-outline-primary{--bs-btn-color:var(--mut);--bs-btn-border-color:var(--line);--bs-btn-hover-bg:var(--soft);--bs-btn-hover-color:var(--blue);--bs-btn-hover-border-color:var(--line);--bs-btn-active-bg:var(--blue);--bs-btn-active-color:var(--onblue);--bs-btn-active-border-color:var(--blue)}
.att.tpill{width:36px;padding:0;display:grid;place-items:center;border:0;border-radius:9px;font-size:16px}.tpill span{display:none}
@media(max-width:700px){.box{flex-wrap:wrap}.box textarea{order:-1;flex:1 1 100%;min-height:44px}.box .send{margin-left:auto}.box .pzb{margin-left:auto}.box .pzb:not([hidden])+.send{margin-left:0}}
@media(max-width:700px){dialog{width:100%;max-width:100%;margin:auto 0 0;max-height:92dvh;border-radius:18px 18px 0 0;border-bottom:0}dialog.sheet .sh-grab{display:block}.target{grid-template-columns:1fr}}

.cats{display:flex;gap:6px;margin:0 0 8px;padding:2px 0;overflow-x:auto;scrollbar-width:none;-webkit-overflow-scrolling:touch;scroll-snap-type:x proximity}.cats::-webkit-scrollbar{display:none}
.cat{flex:none;display:inline-flex;align-items:center;gap:6px;min-height:36px;padding:6px 13px;border:1px solid var(--line);border-radius:99px;background:var(--card);color:var(--mut);font:600 12px var(--mono);white-space:nowrap;scroll-snap-align:start}.cat:hover{border-color:var(--blue);color:var(--ink)}.cat.on{background:var(--blue);border-color:var(--blue);color:var(--onblue)}
.k-image{color:#f0883e}.k-logo{color:#db61a2}.k-banner{color:#39c5cf}.k-video{color:#f85149}.k-other{color:#a5d6ff}
.mini{padding:4px 9px;border:1px solid var(--line);border-radius:6px;background:var(--card);color:var(--blue);font:600 11.5px var(--mono)}.mini:hover{border-color:var(--blue)}
.gal{display:grid;gap:8px;margin-top:10px}.gal:empty{display:none}
.fl{display:flex;align-items:center;gap:12px;width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:12px;background:var(--card);color:var(--ink);text-align:left;min-width:0;transition:border-color .15s,background-color .15s}
.fl:hover,.fl:focus-visible{border-color:var(--blue);background:var(--soft);outline:0}
.fl .th{flex:none;width:46px;height:46px;border-radius:9px;overflow:hidden;display:grid;place-items:center;border:1px solid var(--line);background:repeating-conic-gradient(#8883 0 25%,transparent 0 50%) 0 0/10px 10px;color:var(--mut);font-size:20px}
.fl .th img,.fl .th video{display:block;width:100%;height:100%;object-fit:cover}.fl .th.sv img{object-fit:contain}
.fl .th.ic{background:var(--bar)}.fl .th.k-video{color:#f85149}.fl .th.k-text{color:#a5d6ff}
.fl .nm{flex:1;min-width:0}.fl .nm b{display:block;font:600 13px var(--mono);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.fl .nm small{display:block;color:var(--mut);font:11.5px var(--mono)}
.fl .go{flex:none;color:var(--mut);font-size:15px}
#pvdlg{width:min(760px,96vw);padding:0;overflow:hidden}.pvd{display:flex;flex-direction:column;max-height:92dvh}
.pvd .hd{padding:10px 14px;border-bottom:1px solid var(--line);background:var(--bar)}.pvd .hd b{font:600 13px var(--mono);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
.pvd .stage{flex:1;min-height:0;overflow:auto;display:grid;place-items:center;padding:12px;background:repeating-conic-gradient(#8883 0 25%,transparent 0 50%) 0 0/16px 16px}
.pvd .stage img,.pvd .stage video{display:block;max-width:100%;max-height:68dvh;width:auto;height:auto;object-fit:contain;border-radius:6px}
.pvd .stage.txt{display:block;background:var(--card)}.pvd .stage .tx{margin:0;max-height:none;font-size:13.5px;white-space:pre-wrap;word-break:break-word}
.spr{margin:10px 0 0;padding:12px 14px;border:1px solid var(--line);border-radius:10px;background:var(--bar);font:12.5px/1.6 var(--mono);white-space:pre-wrap;word-break:break-word;max-height:420px;overflow:auto}
.pvd .stage .ph{display:grid;place-content:center;gap:6px;min-height:150px;padding:16px;text-align:center;color:var(--mut);font:12.5px var(--mono)}
.pvd .acts{display:flex;flex-wrap:wrap;gap:6px;padding:10px 14px;border-top:1px solid var(--line);background:var(--bar)}.pvd .acts .mini{display:inline-flex;align-items:center;gap:5px;min-height:34px;text-decoration:none}
@media(max-width:700px){#pvdlg{width:100%;max-width:100%}.pvd .acts .mini{flex:1;justify-content:center}.cats{margin-left:-2px;margin-right:-2px}}

/* ---- Motion: smooth transitions for buttons, dialogs, sidebar, panels and page changes ---- */
html{scroll-behavior:smooth}.scrim{display:none}
@keyframes fadein{from{opacity:0}}@keyframes swapin{from{opacity:0;transform:translateY(8px)}}
.msgs.swap{animation:swapin .28s var(--e)}.msgs.swap .m{animation:none}
.pv iframe.fin{animation:fadein .4s var(--e)}
.g[open]>.b{animation:in .25s var(--e)}
@media(prefers-reduced-motion:no-preference){
body{animation:fadein .4s var(--e)}.hero{animation:in .4s var(--e)}
button,.btn,.mini,.cat,.ci,.step,.fl,.newc,.setb,.iconbtn,.att,.send,.pzb,.rc,a.mini,.g summary,.aim,.ci i{transition:background-color .18s var(--e),border-color .18s var(--e),color .18s var(--e),transform .14s var(--e),box-shadow .18s var(--e),opacity .2s var(--e),filter .18s var(--e)}
.send:not(:disabled):hover,.pzb:hover{transform:translateY(-1px)}.iconbtn:hover{transform:translateY(-1px)}
button:not(:disabled):active,.btn:not(:disabled):active,a.mini:active{transform:scale(.96)}.step:active,.fl:active,.ci:active,.setb:active,.newc:active{transform:scale(.985)}
.g summary:hover{background:var(--card)}
dialog{opacity:0;transform:translateY(14px) scale(.98);transition:opacity .22s var(--e),transform .22s var(--e),overlay .22s allow-discrete,display .22s allow-discrete}
dialog[open]{opacity:1;transform:none}
@starting-style{dialog[open]{opacity:0;transform:translateY(14px) scale(.98)}}
dialog::backdrop{opacity:0;transition:opacity .22s var(--e),overlay .22s allow-discrete,display .22s allow-discrete}
dialog[open]::backdrop{opacity:1}
@starting-style{dialog[open]::backdrop{opacity:0}}
html.tchg *,html.tchg *::before,html.tchg *::after{transition:background-color .15s,color .15s,border-color .15s,fill .15s!important}}
@media(max-width:700px) and (prefers-reduced-motion:no-preference){dialog{transform:translateY(44px)}@starting-style{dialog[open]{transform:translateY(44px)}}}
/* settings: right-hand side panel, half the screen wide, instead of a centred pop-up */
#dlg{position:fixed;inset:0 0 0 auto;margin:0;width:50vw;min-width:min(520px,100vw);max-width:100vw;height:100dvh;max-height:100dvh;border-radius:0;border-width:0 0 0 1px;box-shadow:-12px 0 40px #0003;opacity:1;transform:translateX(100%)}
#dlg[open]{transform:none}
@starting-style{#dlg[open]{opacity:1;transform:translateX(100%)}}
@media(max-width:700px){#dlg{width:100vw;min-width:0;margin:0;border-width:0;transform:translateX(100%)}#dlg[open]{transform:none}}
@media(max-width:700px) and (prefers-reduced-motion:no-preference){@starting-style{#dlg[open]{transform:translateX(100%)}}}
@media(max-width:900px){
.out{display:block;visibility:hidden;opacity:0;transform:translateY(18px);transition:opacity .26s var(--e),transform .26s var(--e),visibility 0s linear .26s}
body.showout .out{visibility:visible;opacity:1;transform:none;transition-delay:0s}
.scrim{display:block;position:fixed;z-index:28;inset:49px 0 28px 0;background:#0007;opacity:0;visibility:hidden;transition:opacity .25s var(--e),visibility 0s linear .25s}
body.showside .scrim{opacity:1;visibility:visible;transition-delay:0s}}

/* API keys: icon is display-only on the left, AI name sits above the key field */
.keys .kr{flex-wrap:nowrap;align-items:flex-start;gap:12px}
.keys .kr>span.kpi,.gi{display:inline-grid;place-items:center;flex:none;width:38px;height:38px;border-radius:10px;font-size:19px;color:var(--pc,var(--blue));background:color-mix(in srgb,var(--pc,var(--blue)) 14%,var(--soft));border:1px solid color-mix(in srgb,var(--pc,var(--blue)) 30%,var(--line));pointer-events:none;user-select:none;margin-top:2px}
.keys .kbody{flex:1;min-width:0;display:flex;flex-direction:column;gap:6px}
.keys .kt{display:flex;align-items:center;gap:6px;font:700 13px var(--mono);color:var(--ink);min-height:18px}
.keys .kt .knm{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.keys .kt small{margin:0}
.keys .kline{display:flex;align-items:center;gap:6px;min-width:0}
.keys .kbody .kst,.keys .kbody .ksw,.keys .kbody .kmw{flex:none;width:100%;padding-left:0}
.keys .kbody .kst:empty{display:none}
@media(max-width:560px){.keys .kr{gap:10px}.keys .kr>span.kpi{width:32px;height:32px;font-size:16px}.keys .kbody .ksw,.keys .kbody .kmw{flex-wrap:wrap}}
.g summary .gi{width:28px;height:28px;border-radius:8px;font-size:15px;margin-top:0}
.g summary .gn{flex:0 1 auto;min-width:0}

/* ---- Sidebar: ChatGPT-style, same on phone (drawer) and desktop (column) ---- */
.side{gap:0;padding:16px 12px 0;overflow-y:auto;overflow-x:hidden;overscroll-behavior:contain;background:var(--bar)}
.shead{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:0 4px 14px 8px}
.sbrand{display:flex;align-items:center;gap:10px;min-width:0}
.sbrand img{width:28px;height:28px;object-fit:contain;flex:none}
.sbrand span{font-family:inherit;font-weight:700;font-size:24px;line-height:1;letter-spacing:-.4px;color:var(--ink);white-space:nowrap}
.sqb{display:grid;place-items:center;flex:none;width:42px;height:42px;border:0;border-radius:50%;background:var(--card);color:var(--ink);font-size:18px;box-shadow:0 1px 6px #0002;cursor:pointer}
.sqb:hover{filter:brightness(1.1)}
.snav{display:grid;gap:2px}
.sn{display:flex;align-items:center;gap:16px;width:100%;padding:8px 10px;border:0;border-radius:14px;background:none;color:var(--ink);font-size:16px;line-height:1.2;font-family:inherit;text-align:left;cursor:pointer}
.sn i{font-size:21px;width:26px;text-align:center;flex:none}.sn span{flex:1;min-width:0}
.sn:hover,.sn:active{background:var(--soft)}
.ssep{margin:14px 10px 10px;border:0;border-top:1px solid var(--line);opacity:1}
#q{display:none;margin:0 0 6px;padding:10px 14px;border-radius:14px}
.side.qopen #q{display:block}
.cl{flex:none;overflow:visible;gap:0}
.ci{position:relative;padding:8px 12px;border-radius:12px;font-size:15.5px;color:var(--ink)}
.ci span{padding-right:26px}
.ci:hover{background:var(--card)}.ci.on,.ci.on:hover{background:var(--soft)}
.ci>i[data-del]{position:absolute;right:6px;top:50%;transform:translateY(-50%);min-width:32px;height:32px;padding:0 8px;display:inline-grid;place-items:center;border-radius:16px;font-size:12px}
.ci.on i{opacity:.6}
.ci>i.arm{background:var(--err);color:#fff!important;opacity:1}
.cl .note{padding:8px 12px}
.sall{display:block;width:100%;padding:12px;border:0;background:none;color:var(--mut);font-size:15.5px;text-align:left;cursor:pointer}
.sall[hidden]{display:none!important}
.sfoot{display:flex;align-items:center;justify-content:space-between;position:sticky;bottom:0;margin-top:auto;padding:14px 2px 14px;background:linear-gradient(to bottom,transparent,var(--bar) 30%)}
.newc{display:inline-flex;align-items:center;justify-content:center;gap:10px;height:50px;padding:0 22px;border:0;border-radius:99px;background:var(--blue);color:var(--onblue);font-size:17px;font-weight:600;box-shadow:0 3px 12px #0004}
.newc:hover{border:0;filter:brightness(1.08)}.newc i{font-size:20px}
.setb{display:grid;place-items:center;width:52px;height:52px;padding:0;border-radius:50%;border:0;background:var(--card);box-shadow:0 1px 8px #0003}
.setb .av{display:grid;place-items:center;width:38px;height:38px;border-radius:50%;background:var(--ok);color:#fff}.setb .av i{font-size:18px}
/* collapsed desktop column: icons only, chats stay as C1, C2 ... */
@media(min-width:901px){body.sidecol .side{padding:14px 8px 0;align-items:center}
body.sidecol .shead{padding:0 0 12px;justify-content:center}
body.sidecol .sbrand span,body.sidecol .sqb,body.sidecol .sall,body.sidecol .sn span,body.sidecol .nb{display:none}
body.sidecol .snav{justify-items:center}
body.sidecol .sn{width:42px;height:42px;padding:0;justify-content:center}
body.sidecol .ssep{width:30px;margin:8px 0}
body.sidecol .ci>i[data-del]{display:none}
body.sidecol .sfoot{flex-direction:column-reverse;gap:10px;padding:12px 0}
body.sidecol .newc{width:46px;height:46px;padding:0}body.sidecol .newc .lbl{display:none}
body.sidecol .setb{width:44px;height:44px}body.sidecol .setb .av{width:32px;height:32px}}
@media(max-width:900px){
.scrim{inset:0;z-index:58;background:#0006;-webkit-backdrop-filter:blur(2px);backdrop-filter:blur(2px)}
.side{z-index:60;top:0;bottom:0;width:min(80vw,340px);padding:calc(env(safe-area-inset-top,0px) + 18px) 14px 0;border:0;border-radius:0;box-shadow:none}
body.showside .side{box-shadow:0 0 50px #0007}
.sbrand span{font-size:27px}.sbrand img{width:30px;height:30px}
.sqb{width:48px;height:48px;font-size:20px}
.sn{font-size:16px;gap:16px;padding:8px 10px}
.ci{padding:8px 12px;font-size:16px}
.sall{font-size:17px;padding:14px 12px}
.sfoot{padding:14px 2px calc(14px + env(safe-area-inset-bottom,0px))}
.newc{height:56px;padding:0 26px;font-size:18px}.setb{width:58px;height:58px}.setb .av{width:42px;height:42px}
}
/* ---- Plugins / Extensions / Templates sheet ---- */
.xl{display:grid;gap:8px;margin-top:10px}
.xi{display:flex;align-items:center;gap:14px;width:100%;padding:12px;border:1px solid var(--line);border-radius:14px;background:var(--card);color:var(--ink);text-align:left;cursor:pointer}
.xi>i{font-size:21px;width:26px;text-align:center;flex:none;color:var(--blue)}
.xi>span{flex:1;min-width:0;display:grid;gap:2px}.xi b{font-size:15px;font-weight:600}.xi small{color:var(--mut);font-size:12.5px;line-height:1.35}
.box .fchips{order:-2;flex:1 1 100%;display:flex;flex-wrap:nowrap;gap:12px;margin:0;padding:8px 8px 4px 2px;overflow-x:auto;scrollbar-width:none}
.box .fchips::-webkit-scrollbar{display:none}.box .fchips:empty{display:none}
.box .ft{flex:none}.box .ft img{width:84px;height:84px;border-radius:16px}
.box .ft button{top:-8px;right:-8px;width:26px;height:26px;font-size:12px;background:var(--ink);color:var(--bg);border:2px solid var(--card)}
.box .ft button:hover{color:var(--bg);filter:brightness(1.25)}
.fc .fn{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:46vw}.fc small{white-space:nowrap}.fc>i{flex:none}
.box .fc{flex:none;border-radius:14px;padding:8px 8px 8px 12px;max-width:80%}
body.kbo .box .ft img{width:60px;height:60px;border-radius:12px}
.xs{display:flex;gap:8px;margin-top:10px}.xs[hidden]{display:none}.xs input{flex:1;min-width:0;padding:10px 12px;border:1px solid var(--line);border-radius:12px;background:var(--card);color:var(--ink);font-size:14px}.xs button{flex:none;padding:0 14px;border:0;border-radius:12px;background:var(--blue);color:var(--onblue);font-weight:600;font-size:14px;cursor:pointer}
.xl:empty{display:none}.xr{cursor:default}.xr b{overflow-wrap:anywhere}.xr .bd{font-size:10.5px;padding:1px 7px;border-radius:99px;background:var(--soft);color:var(--mut);margin-left:6px;font-weight:500}.xr a{color:var(--mut);font-size:12px}.xadd{flex:none;padding:6px 14px;border:1px solid var(--blue);border-radius:99px;background:transparent;color:var(--blue);font-size:13px;font-weight:600;cursor:pointer}.xadd[disabled]{opacity:.5;cursor:default}.xdel{flex:none;padding:6px;color:var(--mut);cursor:pointer}
.xall{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;padding:10px;border:1px dashed var(--blue);border-radius:14px;background:transparent;color:var(--blue);font-weight:600;font-size:14px;cursor:pointer}
.xi.on{border-color:var(--blue)}.xi>.ck{font-size:18px;color:var(--blue);width:auto}
.sw{position:relative;flex:none;width:42px;height:25px;border-radius:99px;background:var(--line);transition:background .2s var(--e)}
.sw::after{content:"";position:absolute;top:3px;left:3px;width:19px;height:19px;border-radius:50%;background:#fff;box-shadow:0 1px 3px #0004;transition:transform .2s var(--e)}
.xi.on .sw{background:var(--blue)}.xi.on .sw::after{transform:translateX(17px)}
.nb{margin-left:auto;font:600 12px var(--mono);font-style:normal;color:var(--blue);background:var(--soft);border-radius:99px;padding:2px 9px}

/* ---- "+" menu: Camera, Photos, Files, Project, Plugins ---- */
.amenu{position:fixed;z-index:70;width:min(270px,80vw);padding:8px;border:1px solid var(--line);border-radius:26px;background:var(--card);box-shadow:0 12px 44px #0006;transform-origin:bottom left;animation:amin .16s var(--e)}
.amenu[hidden]{display:none}
@keyframes amin{from{opacity:0;transform:translateY(8px) scale(.96)}}
.ami{display:flex;align-items:center;gap:16px;width:100%;padding:14px 16px;border:0;border-radius:18px;background:none;color:var(--ink);font-size:17px;text-align:left;cursor:pointer}
.ami i{font-size:21px;width:24px;text-align:center;flex:none}.ami:active,.ami:hover{background:var(--soft)}
.amenu hr{margin:6px 16px;border:0;border-top:1px solid var(--line);opacity:1}
#attach i{font-size:20px}

/* ---- Chat box: Grok-style (phone and desktop) ---- */
.cats{display:none!important}
.hero{max-width:none}.hlogo{display:block;width:min(34vw,150px);height:auto;opacity:.14;filter:grayscale(1)}
.sugg{display:none;flex-direction:column;align-items:flex-start;gap:8px;margin:0 0 12px}
.chatcol:has(.hero) .sugg{display:flex}
.sugg .sg{display:inline-flex;align-items:center;gap:12px;padding:12px 18px;border:0;border-radius:99px;background:color-mix(in srgb,var(--ink) 8%,var(--bg));color:var(--mut);font-size:16px;line-height:1.2;cursor:pointer}
.sugg .sg i{font-size:18px}.sugg .sg:hover,.sugg .sg:active{color:var(--ink);background:color-mix(in srgb,var(--ink) 13%,var(--bg))}
.box{flex-wrap:wrap;align-items:center;gap:8px;padding:14px 14px 12px;border-radius:28px;box-shadow:0 2px 14px #0000001a}
.box textarea{order:-1;flex:1 1 100%;min-height:48px;padding:2px 6px 8px;font-size:16.5px}
.box .att{order:1;width:40px;height:40px;border-radius:50%;font-size:20px;color:var(--ink);background:color-mix(in srgb,var(--ink) 8%,var(--card))}
.box .att:hover{background:color-mix(in srgb,var(--ink) 14%,var(--card))}
.box .att.tpill{order:3;width:40px;height:40px;border-radius:50%;font-size:17px}
.mpill{order:2;display:inline-flex;align-items:center;gap:8px;height:40px;padding:0 14px;border:0;border-radius:99px;background:color-mix(in srgb,var(--ink) 8%,var(--card));color:var(--ink);font-size:15.5px;cursor:pointer;white-space:nowrap}
.mpill:hover{background:color-mix(in srgb,var(--ink) 14%,var(--card))}.mpill i{font-size:17px}.mpill .bi-chevron-down{font-size:12px;opacity:.7}
.box .pzb{order:4;width:40px;height:40px;border-radius:50%;margin-left:auto}
.box .send{order:5;display:inline-flex;align-items:center;justify-content:center;gap:9px;width:auto;height:40px;padding:0 20px;border-radius:99px;margin-left:auto;background:var(--ink);color:var(--bg);font-size:15.5px;font-weight:600}
.box .pzb:not([hidden])+.send{margin-left:0}
.box .send.stop{background:var(--err);color:#fff}.box .send i{font-size:16px}
.amenu .ami .ck{margin-left:auto;color:var(--blue);font-size:18px}

/* ---- Black and white theme: Claude layout, monochrome palette, serif headings, soft pill buttons ---- */
body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;-webkit-font-smoothing:antialiased}
pre,.tx .cb pre,.tx code.ic,.g code,kbd,.ard,.sre,.ucc-plot .ax{font-family:var(--cmono)}
h2{letter-spacing:.06em}
.sbrand span,.hero h1,.hgreet,.sh-hd h2,.crumb b{font-family:var(--serif);font-weight:500;letter-spacing:-.01em}
.sbrand span{font-size:26px}
.crumb b{font-size:16px}
header{border-bottom-color:var(--line)}
.tag::before{background:var(--blue)}
/* hero greeting */
.hero{display:flex;flex-direction:column;align-items:center;gap:14px}
.hlogo{width:56px;opacity:1;filter:none}
.hgreet{margin:0;font-size:clamp(28px,5vw,38px);line-height:1.15;color:var(--ink)}
/* sidebar */
.sn:hover,.sn:active,.ci:hover{background:color-mix(in srgb,var(--ink) 6%,transparent)}
.ci.on,.ci.on:hover{background:color-mix(in srgb,var(--ink) 9%,transparent)}
.sqb,.setb{box-shadow:none;border:1px solid var(--line)}
.newc{background:var(--ink);color:var(--bg);box-shadow:none;font-weight:500}
.setb .av{background:var(--blue);color:var(--onblue)}
.sfoot{background:linear-gradient(to bottom,transparent,var(--bar) 35%)}
/* messages */
.m.u{background:color-mix(in srgb,var(--ink) 7%,var(--bg));color:var(--ink);border-radius:18px;border-bottom-right-radius:18px}
.m.u .ed{color:var(--mut)}
.tx{font-size:15px;line-height:1.7}
.tx code.ic{background:color-mix(in srgb,var(--ink) 6%,var(--bg))}
:root[data-theme] .tx .cb,.tx .cb{background:var(--cbbg);color:var(--cbfg);border-color:var(--cbbd)}
:root[data-theme] .tx .cb .cbtn,.tx .cb .cbtn{background:var(--card);color:var(--cbfg);border-color:var(--cbbd)}
.tx .cb .cbtn:hover{border-color:var(--mut)}
.tcur{background:var(--blue)}
/* markdown in chat replies */
.tx h2,.tx h3,.tx h4,.tx h5,.tx h6{font-family:var(--serif);font-weight:600;line-height:1.3;margin:1.15em 0 .45em;letter-spacing:-.005em}
.tx h2{font-size:1.35em}.tx h3{font-size:1.18em}.tx h4{font-size:1.05em}.tx h5,.tx h6{font:600 .8em var(--mono);text-transform:uppercase;letter-spacing:.06em;color:var(--mut)}
.tx>:first-child{margin-top:0}
.tx hr{border:0;border-top:1px solid var(--line);margin:1.2em 0}
.tx blockquote{margin:.8em 0;padding:.1em 0 .1em 14px;border-left:3px solid var(--line);color:var(--mut)}
.tx blockquote p{margin:.4em 0}
.tx a{color:var(--ink);text-decoration:underline;text-underline-offset:2px;word-break:break-word}
.tx li>ul,.tx li>ol{margin:.25em 0}
.tx .tbl{overflow-x:auto;margin:.8em 0;border:1px solid var(--line);border-radius:10px}
.tx table{border-collapse:collapse;width:100%;font-size:.93em}
.tx th,.tx td{padding:8px 12px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}
.tx th{background:color-mix(in srgb,var(--ink) 5%,var(--bg));font-weight:600;white-space:nowrap}
.tx tr:last-child td{border-bottom:0}
.tx td code.ic{white-space:nowrap}
.tx .cb pre{padding:36px 14px 12px}
.tx .cbl{position:absolute;top:10px;left:14px;font:600 11px var(--mono);text-transform:lowercase;letter-spacing:.04em;color:var(--mut)}
.tx .cbtn{top:6px;right:6px;padding:5px 10px;font:600 12px var(--mono)}
/* composer */
.box{background:var(--card);border-color:var(--line);border-radius:26px;box-shadow:0 1px 3px rgba(20,20,19,.06),0 6px 20px rgba(20,20,19,.05)}
.box:focus-within{border-color:color-mix(in srgb,var(--blue) 55%,var(--line));box-shadow:0 0 0 3px color-mix(in srgb,var(--blue) 16%,transparent)}
.box .send{background:var(--blue);color:var(--onblue);font-weight:500}
.box .send:not(:disabled):hover{filter:brightness(1.06)}
.box .send.stop{background:var(--ink);color:var(--bg)}
.sugg .sg{background:color-mix(in srgb,var(--ink) 5%,var(--bg));border:1px solid var(--line)}
/* buttons and fields */
.btn{border-radius:10px;font-weight:600}
.ghost{background:var(--card)}
.mini,.tst{border-radius:99px;background:var(--card);color:var(--ink)}
.mini:hover{color:var(--blue)}
textarea,select,input[type=password],input[type=text]{background:var(--card);border-radius:10px}
.card{border-radius:14px;box-shadow:none}
.card>h2:first-child,.card>.hd:first-child{background:transparent}
dialog{background:var(--bg);border-radius:18px}
#dlg{border-radius:0}
dialog::backdrop{background:rgba(20,20,19,.45)}
.amenu{border-radius:22px;box-shadow:0 10px 36px rgba(20,20,19,.18)}
.sw{background:color-mix(in srgb,var(--ink) 20%,var(--bg))}
.xi.on .sw{background:var(--blue)}.xi.on .sw::after{background:var(--onblue)}
.dt[aria-selected=true]{color:var(--ink)}
.thumb{background:color-mix(in srgb,var(--blue) 14%,var(--bg));box-shadow:inset 0 0 0 1px color-mix(in srgb,var(--blue) 55%,transparent)}
.sb::before{background:linear-gradient(90deg,transparent,var(--blue),transparent);opacity:.5}
/* footer: icons only, no text and no LIVE label */
.sb #sbm,.sb .sg .v,.sb .r{display:none!important}
.sb{gap:20px;justify-content:flex-start}
.sb .sg .bi{font-size:14px}
.sb .sg.warn .bi{color:var(--warn);opacity:1}
.pvf{background:#fff}
/* header buttons match the composer buttons (40px, soft fill); footer removed */
header{padding:5px 16px}
header .iconbtn,header .tokchip{height:40px;border:0;background:color-mix(in srgb,var(--ink) 8%,var(--card));color:var(--ink);font-size:20px}
header .iconbtn{width:40px;border-radius:50%;display:inline-grid;place-items:center;padding:0}
header .iconbtn:hover,header .tokchip:hover{background:color-mix(in srgb,var(--ink) 14%,var(--card));color:var(--ink)}
header .tokchip{gap:8px;padding:0 14px;border-radius:99px;font-size:15.5px;font-weight:500}
header .tokchip i{font-size:17px}
header .tokchip.warn{color:var(--warn)}header .tokchip.bad{color:var(--err)}
html{scroll-padding-top:calc(env(safe-area-inset-top,0px) + 60px)}
.sb{display:none!important}
.app{height:calc(100dvh - 51px - env(safe-area-inset-top,0px))}
#dbg{position:fixed;left:4px;bottom:4px;z-index:99999;background:#000c;color:#0f0;font:11px/1.3 monospace;padding:4px 6px;border-radius:6px;pointer-events:none;white-space:pre}
body.kbo .hlogo,body.kbo .hint2{display:none}
body.kbo .hgreet{font-size:22px}
body.kbo .hero{margin:auto;gap:0}
body.kbo .sugg{flex-direction:row;flex-wrap:wrap;align-items:center;gap:6px;margin:0 0 8px}
body.kbo .sugg .sg{flex:none;padding:8px 14px;font-size:14px;gap:8px}
body.kbo .composer{padding-bottom:8px}
.composer{padding-bottom:calc(10px + env(safe-area-inset-bottom,0px))}
.toast{bottom:calc(24px + env(safe-area-inset-bottom,0px))}
@media(max-width:900px){.out{top:calc(61px + env(safe-area-inset-top,0px));bottom:0}}

/* ---- Fix: app shell is pinned to the visible area (no gap above the keyboard, no sticky/transform header) ---- */
html{height:100%;overflow:hidden}
body{position:fixed;left:0;top:var(--vvt,0px);width:var(--vvw,100%);height:var(--vvh,100dvh);display:flex;flex-direction:column;padding-top:env(safe-area-inset-top,0px);overflow:hidden}
header{position:relative;top:auto;flex:none;transform:none}
.app,body.kbo .app{flex:1 1 auto;height:auto;min-height:0;grid-template-rows:minmax(0,1fr)}
body.kbo{width:var(--vvw,100%)}
/* ---- Fix: composer buttons always on one line; Send is an icon ---- */
.box{display:grid;grid-template-columns:auto auto auto minmax(0,1fr) auto auto;align-items:center;column-gap:8px;row-gap:8px;container-type:inline-size}
.box .fchips{grid-row:1;grid-column:1/-1;order:0}
.box textarea{grid-row:2;grid-column:1/-1;order:0;width:100%;min-width:0}
.box #attach{grid-row:3;grid-column:1;order:0}
.box #catbtn{grid-row:3;grid-column:2;order:0;min-width:0}
.box #tbtn{grid-row:3;grid-column:3;order:0}
.box #pause{grid-row:3;grid-column:5;order:0;margin:0}
.box #run,.box .pzb:not([hidden])+.send{grid-row:3;grid-column:6;order:0;width:40px;height:40px;padding:0;margin:0;gap:0;border-radius:50%;font-size:17px}
.box .send span{display:none}
@container (max-width:262px){.box #catbtn{width:40px;padding:0;justify-content:center}.box #catbtn span,.box #catbtn .bi-chevron-down{display:none}}
@container (max-width:312px){.box:has(#pause:not([hidden])) #catbtn{width:40px;padding:0;justify-content:center}.box:has(#pause:not([hidden])) #catbtn span,.box:has(#pause:not([hidden])) #catbtn .bi-chevron-down{display:none}}
.hint2{flex-wrap:wrap;white-space:normal;row-gap:2px}
/* no pinch or double-tap zoom (scrolling still works) */
*{touch-action:pan-x pan-y}
/* phone/tablet: theme toggle moves from the navbar into the sidebar menu */
#theme{display:none}.snt{display:flex}
@media(min-width:901px){#theme{display:inline-grid}.snt{display:none}}
/* phone/tablet: slightly taller navbar */
@media(max-width:900px){header{padding:8px 16px}header .iconbtn,header .tokchip{flex:none}header .iconbtn{width:44px;height:44px;font-size:22px}header .tokchip{height:44px;font-size:16.5px}header .tokchip i{font-size:19px}.logo{width:34px;height:34px}.crumb{font-size:14px}.crumb b{font-size:17px}}
/* phone: Send keeps its label; desktop: icon only */
@media(max-width:700px){.box #run,.box .pzb:not([hidden])+.send{width:auto;padding:0 20px;gap:9px;border-radius:99px;font-size:15.5px}.box .send span{display:inline}}

/* ---- Sidebar bottom bar (phone) ---- */
@media(max-width:900px){
.sfoot{padding:12px 0 calc(12px + env(safe-area-inset-bottom,0px));justify-content:space-between}
.side .sfoot .setb:not(.pfb){display:none}
.side .sfoot .pfb,.side .sfoot .newc{flex:none;width:56px;height:56px;padding:0;border:0;border-radius:50%;background:var(--card);color:var(--ink);box-shadow:none;display:grid;place-items:center}
.side .sfoot .pfb .av{width:42px;height:42px}.side .sfoot .pfb .av i{font-size:21px}
.side .sfoot .newc .lbl{display:none}.side .sfoot .newc i{font-size:22px}
}
/* ---- Avatar editing ---- */
.pfavb{position:relative;display:grid;place-items:center;flex:none;padding:0;border:0;background:none;cursor:pointer;border-radius:50%}
.pfedit,.shedit{position:absolute;right:-3px;bottom:-3px;display:grid;place-items:center;width:22px;height:22px;border-radius:50%;background:var(--ink);color:var(--bg);font-size:10px;border:2px solid var(--card)}
.pfqa{margin:8px 0 12px;padding:12px;border:1px solid var(--line);border-radius:14px;background:var(--card)}.pfqa[hidden]{display:none}
.pfavw{position:relative;display:grid;flex:none}
/* ---- Settings home (phone) ---- */
.dback,.dtitle,.shome{display:none}
@media(max-width:700px){
#dlg{background:var(--bar);padding:0 16px 28px}
#dlg .dbar{top:0;margin:0 -16px 6px;padding:calc(env(safe-area-inset-top,0px) + 16px) 16px 12px;background:var(--bar);border:0;gap:14px}
#dlg .dtabs{display:none}
#dlg .dtitle{display:block;flex:1;font-size:20px;font-weight:500;color:var(--ink)}
#dlg #dclose,#dlg .dback{display:grid;place-items:center;width:40px;height:40px;padding:0;border:0;background:none;color:var(--ink);font-size:22px;order:-2;cursor:pointer}
#dlg .dtitle{order:-1}
#dlg[data-view=home] .dback,#dlg[data-view=page] #dclose{display:none}
#dlg[data-view=home] [data-tab]{display:none!important}
#dlg[data-view=page] .shome{display:none}
#dlg[data-view=home] .shome{display:grid;gap:4px}
.shprof{display:flex;align-items:center;gap:18px;width:100%;padding:22px 24px;margin-bottom:12px;border:0;border-radius:28px;background:var(--card);color:var(--ink);font:inherit;text-align:left;cursor:pointer}
.shprof .pfhm{min-width:0}.shprof .pfhm b{font-size:19px}
.shg{padding:16px 12px 6px;color:var(--mut);font-size:15px}
.shr{display:flex;align-items:center;gap:20px;width:100%;padding:16px 20px;border:0;border-radius:22px;background:var(--card);color:var(--ink);font:inherit;font-size:17px;text-align:left;cursor:pointer}
.shr i{font-size:22px;width:26px;text-align:center;flex:none}
}
</style><style id="pf-css">
.pfav{--pc:#4f8ef7;display:grid;place-items:center;flex:none;width:38px;height:38px;border-radius:50%;background:var(--pc);color:#fff;font-size:17px}.pfav.lg{width:54px;height:54px;font-size:25px}
.pfhero{margin-bottom:12px}.pfh{display:flex;gap:12px;align-items:center;padding:12px;border:1px solid var(--line);border-radius:12px;background:var(--soft)}
.pfhm{min-width:0;flex:1;display:grid;gap:3px}.pfhm b{font:700 14px var(--mono);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.pfhm small{color:var(--mut);font:11.5px var(--mono)}
.pfbar{height:6px;border-radius:9px;background:var(--line);overflow:hidden}.pfbar i{display:block;height:100%;min-width:2px;background:var(--ok);border-radius:9px;transition:width .3s}
.pflist{display:grid;gap:8px}.pflist .none{padding:12px;border:1px dashed var(--line);border-radius:10px;color:var(--mut);font:12px var(--mono)}
.pfcard{display:flex;gap:10px;align-items:center;padding:10px;border:1px solid var(--line);border-radius:12px;background:var(--card);min-width:0}.pfcard.on{border-color:var(--ok)}
.pfm{flex:1;min-width:0;display:grid;gap:4px}.pft{display:flex;gap:6px;align-items:center;flex-wrap:wrap}.pft b{font:700 13px var(--mono);overflow:hidden;text-overflow:ellipsis;max-width:100%}.pfm>small{color:var(--mut);font:11.5px var(--mono);overflow-wrap:anywhere}
.pfbadge{display:inline-flex;gap:4px;align-items:center;padding:1px 8px;border:1px solid var(--line);border-radius:99px;font:600 10.5px var(--mono);color:var(--mut)}.pfbadge.on{color:var(--ok);border-color:var(--ok)}
.pfchips{display:flex;flex-wrap:wrap;gap:4px;align-items:center}.pfchip{display:grid;place-items:center;width:22px;height:22px;border-radius:50%;background:var(--pc);color:#fff;font-size:11px}.pfnok{color:var(--mut);font:11px var(--mono)}
.pfact{display:flex;gap:4px;flex:none}
.pfed{margin:0 0 12px;padding:12px;border:1px solid var(--blue);border-radius:12px;background:var(--card)}.pfed[hidden],.pftest[hidden],.pfus[hidden]{display:none}.pfed h3{margin:0 0 4px;font:700 14px var(--mono)}.pfed label small{font-weight:400}
.pfsw{display:flex;gap:10px;flex-wrap:wrap;padding:3px}.pfsw button{width:30px;height:30px;border-radius:50%;border:0;background:var(--pc)}.pfsw button.on{box-shadow:0 0 0 2px var(--card),0 0 0 4px var(--pc)}
.pfic{display:flex;gap:6px;flex-wrap:wrap}.pfic button{width:36px;height:36px;border-radius:10px;border:1px solid var(--line);background:var(--card);color:var(--ink);font-size:16px}.pfic button.on{background:var(--blue);color:var(--onblue);border-color:var(--blue)}
.pfrow{display:flex;gap:6px;align-items:center;margin-bottom:8px;flex-wrap:wrap}.pfrow .sel{flex:1 0 100%}.pfrow .kin{flex:1 1 120px}
.pfsaved{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px}.pfsk{display:inline-flex;gap:6px;align-items:center;padding:3px 4px 3px 10px;border:1px solid var(--line);border-radius:99px;font:600 11.5px var(--mono)}.pfsk code{color:var(--mut)}.pfsk button{width:22px;height:22px;border:0;border-radius:50%;background:var(--soft);color:var(--mut)}.pfsk button:hover{color:var(--err)}
.pfck{display:flex;gap:10px;align-items:flex-start;margin:12px 0 0;font:600 12px var(--mono);color:var(--ink)}.pfck input{margin-top:2px;flex:none}.pfck small{display:block;margin-top:2px;font:400 11.5px var(--mono);color:var(--mut)}
.pfstrip{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px;padding:10px;border:1px solid var(--line);border-radius:12px;background:var(--bar)}.pfstrip .pfhm{min-width:120px}
.pftest{display:grid;gap:4px;margin:-4px 0 12px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;font:12px var(--mono)}.pft1{display:flex;gap:8px;align-items:center}.pft1 b{flex:none;min-width:90px}.pft1 span{color:var(--mut);overflow-wrap:anywhere}.pft1.ok span{color:var(--ok)}.pft1.warn span{color:var(--warn)}.pft1.bad span{color:var(--err)}
.prs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:6px}.prs .mini{display:inline-flex;gap:5px;align-items:center;padding:7px 11px;border-radius:99px}
.pfseg{display:flex;gap:4px;padding:3px;border:1px solid var(--line);border-radius:99px;background:var(--bar);width:max-content;max-width:100%;overflow-x:auto}.pfseg button{padding:6px 12px;border:0;border-radius:99px;background:none;color:var(--mut);font:600 12px var(--mono);white-space:nowrap}.pfseg button.on{background:var(--blue);color:var(--onblue)}
.pfus{margin-bottom:12px;padding:10px;border:1px solid var(--line);border-radius:12px;background:var(--card)}.pfus .ucc-hd{display:flex;align-items:baseline;justify-content:space-between;gap:8px;margin-bottom:8px}.pfus .ucc-hd small{font:11px var(--mono);color:var(--mut)}.pfur{display:flex;gap:10px;align-items:center;margin-top:8px}.pfur .pfav{width:30px;height:30px;font-size:14px}.pfun{flex:none;font:600 11.5px var(--mono);color:var(--mut)}
body.dense .card{padding:10px;margin-bottom:10px}body.dense .keys .kr{padding:5px 8px}body.dense .pfcard,body.dense .pfh{padding:7px}body.dense .snav .sn,body.dense .ci{padding-top:5px;padding-bottom:5px}

/* ---- Settings sub-pages: native phone layout (<=700px only; desktop untouched) ---- */
@media(max-width:700px){
#dlg[data-view=page] .card{background:var(--card);border:0;border-radius:22px;padding:18px 16px;margin:0 0 14px;overflow:visible;box-shadow:none}
#dlg[data-view=page] .card>h2:first-child,#dlg[data-view=page] .card>.hd:first-child:has(>h2:only-child){display:none}
#dlg[data-view=page] .card>.hd:first-child{margin:0 0 12px;padding:0;border:0;background:none}
#dlg[data-view=page] .card>.hd:first-child h2{display:none}
#dlg[data-view=page] .card .note{font-size:13.5px;line-height:1.45;margin:0 0 14px}
#dlg[data-view=page] .card label:not(.pfck):not(.usalrt):not(.form-check-label){display:block;margin:16px 0 6px;font-size:14px;color:var(--mut)}
/* one control per row, full width, thumb-sized */
#dlg[data-view=page] .row{flex-direction:column;gap:0}
#dlg[data-view=page] .row>*{flex:none;width:100%}
#dlg[data-view=page] .card select,#dlg[data-view=page] .card input[type=text],#dlg[data-view=page] .card input[type=password]{width:100%;min-height:48px;font-size:16px;border-radius:14px}
#dlg[data-view=page] .btn,#dlg[data-view=page] .row>.btn{width:100%;min-height:50px;border-radius:14px;font-size:16px;justify-content:center;margin:0 0 8px}
/* preset chips: scroll sideways instead of wrapping tiny */
#dlg[data-view=page] .prs{display:flex;flex-wrap:nowrap;gap:8px;overflow-x:auto;margin:0 -16px 10px;padding:2px 16px 6px;scrollbar-width:none}
#dlg[data-view=page] .prs::-webkit-scrollbar{display:none}
#dlg[data-view=page] .prs .mini,#dlg[data-view=page] .aibar .mini{flex:none;min-height:40px;padding:0 16px;font-size:14px;border-radius:99px}
/* preferences */
#dlg[data-view=page] .pfseg{width:100%;max-width:100%}
#dlg[data-view=page] .pfseg button{flex:1;padding:11px 8px;font-size:14px}
#dlg[data-view=page] .pfck{display:flex;align-items:flex-start;gap:12px;margin:18px 0 4px;font-size:15px}
#dlg[data-view=page] .pfck input{width:22px;height:22px;flex:none;margin-top:2px}
#dlg[data-view=page] .pfck small{display:block;margin-top:3px;font-size:12.5px;color:var(--mut)}
/* AI models: roomy rows, full-width model picker, tappable role chips */
#dlg[data-view=page] .aimod{gap:10px;margin-top:12px}
#dlg[data-view=page] .aim{padding:14px;border-radius:16px}
#dlg[data-view=page] .aih{flex-wrap:wrap;row-gap:10px}
#dlg[data-view=page] .aih .form-check{flex:1 1 55%}
#dlg[data-view=page] .aih .ks{margin-left:auto}
#dlg[data-view=page] .aih .mpick{order:5;flex:1 0 100%;width:100%!important;max-width:100%!important;min-height:44px;font-size:15px}
#dlg[data-view=page] .air{gap:8px;margin-top:12px}
#dlg[data-view=page] .rc{padding:8px 14px;font-size:13px}
/* API keys / usage extras */
#dlg[data-view=page] .acct .ah{gap:8px}
#dlg[data-view=page] .usbar{display:flex;flex-wrap:wrap;gap:8px}
#dlg[data-view=page] .usbar .mini{flex:1 1 calc(50% - 8px);min-height:44px;justify-content:center}
#dlg[data-view=page] .usalrt{display:flex;flex-wrap:wrap;align-items:center;gap:8px;font-size:14px}
#dlg[data-view=page] [data-tab=guide] #guide{display:grid;gap:10px}
}

/* ---- Profiles page + editor (phone) ---- */
@media(max-width:700px){
#dlg[data-view=page] [data-tab=profiles]>.hd:first-child{display:flex;justify-content:flex-end;margin:0 0 12px}
#dlg[data-view=page] #pfnew{min-height:44px;padding:0 18px;border-radius:99px;font-size:15px}
#dlg[data-view=page] .pfh{padding:14px;border:0;border-radius:18px}
#dlg[data-view=page] .pfed{padding:18px 16px;border:0;border-radius:20px;background:var(--bar);box-sizing:border-box}
#dlg[data-view=page] .pfed h3{font:600 19px var(--sans,inherit);margin:0 0 2px}
#dlg[data-view=page] .pfed input[type=text]{background:var(--card)}
#dlg[data-view=page] .pfsw{gap:14px;padding:6px 4px}
#dlg[data-view=page] .pfsw button{width:40px;height:40px}
#dlg[data-view=page] .pfic{gap:8px}
#dlg[data-view=page] .pfic button{width:46px;height:46px;border-radius:14px;font-size:19px}
#dlg[data-view=page] .pfsaved{gap:8px}
#dlg[data-view=page] .pfsk{min-height:40px;padding:4px 6px 4px 14px;font-size:13px;max-width:100%}
#dlg[data-view=page] .pfsk button{width:30px;height:30px}
#dlg[data-view=page] #pf_addrow{width:100%;min-height:48px;justify-content:center;border-radius:14px;font-size:15px;margin-top:4px}
#dlg[data-view=page] .pfrow{gap:8px}
#dlg[data-view=page] .pfck{margin:20px 0 0}
#dlg[data-view=page] .pfed .row{display:flex;flex-direction:column-reverse;gap:10px;margin-top:22px}
#dlg[data-view=page] .pfed .row>.btn{width:100%;max-width:100%;box-sizing:border-box;margin:0}
#dlg[data-view=page] .pfcard{padding:14px;border-radius:18px;gap:12px;align-items:flex-start}
#dlg[data-view=page] .pfact{gap:8px}
#dlg[data-view=page] .pfact .kb{width:44px;height:44px;border-radius:12px}
}

/* ---- Drawer on phones/tablets: same layout as the desktop sidebar ---- */
@media(max-width:900px){
body .side{width:min(86vw,320px);padding:calc(env(safe-area-inset-top,0px) + 14px) 14px 0}
body .side .sbrand span{font-size:24px}body .side .sbrand img{width:28px;height:28px}
body .side .sqb{width:42px;height:42px;font-size:18px;box-shadow:0 1px 6px #0002}
body .side .sn{font-size:16px;gap:16px;padding:9px 10px}
body .side .ci{font-size:15.5px;padding:9px 12px}
}
/* ---- Settings home (phone): search, quick toggles, live status rows ---- */
@media(max-width:700px){
#dlg .shsr{position:relative;display:block;margin:0 0 12px}
#dlg .shsr>i{position:absolute;left:16px;top:50%;transform:translateY(-50%);color:var(--mut);font-size:17px;pointer-events:none}
#dlg .shsr input{width:100%;min-height:50px;padding:0 16px 0 46px;border:0;border-radius:99px;background:var(--card);color:var(--ink);font-size:16px;box-sizing:border-box}
#dlg .shsr input:focus{outline:2px solid var(--blue)}
#dlg .shq{display:grid;gap:12px;margin:0 0 6px;padding:14px 16px;border-radius:22px;background:var(--card)}
#dlg .shqt{display:flex;align-items:center;justify-content:space-between;gap:12px}
#dlg .shqt>span{font-size:15px;color:var(--mut);flex:none}
#dlg .shqt .pfseg{width:auto;flex:1;max-width:none;justify-content:flex-end}
#dlg .shqt .pfseg button{flex:1;padding:8px 10px;font-size:13px}
#dlg .shr{gap:16px;padding:14px 16px}
#dlg .shr+.shr{margin-top:2px}
#dlg .shr>span{flex:1;min-width:0;display:grid;gap:2px}
#dlg .shr .shs{display:block;color:var(--mut);font-size:13px;line-height:1.3;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#dlg .shr .shs:empty{display:none}
#dlg .shr .shi{display:grid;place-items:center;width:42px;height:42px;border-radius:13px;font-size:20px;color:var(--t,var(--blue));background:color-mix(in srgb,var(--t,var(--blue)) 14%,var(--soft))}
#dlg .shr .shc{width:auto;font-size:15px;color:var(--mut);opacity:.7}
#dlg .shr[data-tone=blue]{--t:#3b82f6}#dlg .shr[data-tone=amber]{--t:#d99a2b}#dlg .shr[data-tone=violet]{--t:#8b5cf6}#dlg .shr[data-tone=teal]{--t:#14a89a}#dlg .shr[data-tone=rose]{--t:#e0527a}#dlg .shr[data-tone=slate]{--t:#6b7280}
#dlg .shr.warn .shs{color:var(--warn)}
#dlg .shr[hidden],#dlg .shg[hidden],#dlg .shq[hidden],#dlg .shprof[hidden]{display:none!important}
#dlg .shnone{margin:24px 12px;text-align:center;color:var(--mut);font-size:15px}
#dlg .shome.searching .shq,#dlg .shome.searching .shprof{display:none}
}

/* ---- Phone: API keys, Usage, Models as flat grouped lists (no card inside a card) ---- */
@media(max-width:700px){
#dlg[data-view=page] .card[data-tab=keys],#dlg[data-view=page] .card[data-tab=usage],#dlg[data-view=page] .card[data-tab=models],#dlg[data-view=page] .card[data-tab=guide]{background:none;padding:0;border-radius:0;margin-bottom:8px}
#dlg[data-view=page] [data-tab=keys] .note,#dlg[data-view=page] [data-tab=models]>.note,#dlg[data-view=page] [data-tab=usage]>.note{padding:0 6px;font-size:12.5px;color:var(--mut)}
/* ---- API keys ---- */
#dlg[data-view=page] .pfstrip{gap:12px;padding:16px;border:0;border-radius:20px;background:var(--card);margin-bottom:10px}
#dlg[data-view=page] .pfstrip .pfhm{flex:1 1 0;min-width:0}
#dlg[data-view=page] .pfstrip .mini{flex:1 1 calc(50% - 6px);min-height:44px;justify-content:center;border-radius:14px;font-size:15px}
#dlg[data-view=page] .acct{padding:16px;border:0;border-radius:20px;background:var(--card);margin-bottom:10px}
#dlg[data-view=page] .acct .ah{gap:10px}
#dlg[data-view=page] .acct .ah label{font-weight:600;font-size:15px;font-family:inherit;margin:0 0 2px}
#dlg[data-view=page] .acct .ah .sel{flex:1 0 100%}
#dlg[data-view=page] .acct .ah .kb{flex:1;width:auto;height:46px;border-radius:14px;font-size:17px}
#dlg[data-view=page] .acct .note{margin:12px 0 0;padding:0;font-size:12.5px;line-height:1.5}
#dlg[data-view=page] .keys{gap:10px;margin:0 0 12px}
#dlg[data-view=page] .keys .kr{position:relative;padding:16px;border:0;border-radius:20px;background:var(--card);gap:14px;overflow:visible}
#dlg[data-view=page] .keys .kr>span.kpi{width:42px;height:42px;border-radius:13px;font-size:20px;margin-top:0}
#dlg[data-view=page] .keys .kt{font-size:16px;min-height:42px;padding-right:22px}
#dlg[data-view=page] .keys .kline{flex-wrap:wrap;gap:8px}
#dlg[data-view=page] .keys .kline .kin{flex:1 0 100%}
#dlg[data-view=page] .keys .kline .kb{flex:1;width:auto;height:46px;border-radius:14px;font-size:18px}
#dlg[data-view=page] .keys .kr .dot{position:absolute;top:30px;right:18px;width:10px;height:10px}
#dlg[data-view=page] .keys .kbody .kmw{gap:8px}
#dlg[data-view=page] .keys .kbody .kmw .kb{flex:none;width:46px;height:46px}
#dlg[data-view=page] .keys .kbody .kmw .swl{flex:1 0 100%}
#dlg[data-view=page] .keys .kbody .kmw .sel{flex:1 1 0}
#dlg[data-view=page] .keys .kbody .ksw .swl{flex:1 0 100%}
#dlg[data-view=page] #save{position:sticky;bottom:calc(10px + env(safe-area-inset-bottom,0px));z-index:5;background:var(--blue);color:var(--onblue);border:0;box-shadow:0 6px 20px #0004}
/* ---- Usage ---- */
#dlg[data-view=page] .live{padding:0 6px;margin:0 0 10px;font-size:13px}
#dlg[data-view=page] [data-tab=usage]>.hd:first-child{display:flex;margin:0 0 4px}
#dlg[data-view=page] .ustiles{gap:10px;margin-bottom:12px}
#dlg[data-view=page] .ustile{padding:14px;border:0;border-radius:18px;background:var(--card)}
#dlg[data-view=page] .ustile small{font-size:13px;font-family:inherit;color:var(--mut)}
#dlg[data-view=page] .ustile b{font-weight:700;font-size:26px;font-family:inherit;margin:4px 0 2px}
#dlg[data-view=page] .ustile span{font:12.5px inherit;color:var(--mut)}
#dlg[data-view=page] .uschart{padding:16px;border:0;border-radius:20px;background:var(--card);margin-bottom:12px}
#dlg[data-view=page] .ucc-hd{flex-direction:column;align-items:stretch;gap:10px;margin-bottom:12px}
#dlg[data-view=page] .ucc-hd b{font-weight:600;font-size:17px;font-family:inherit}
#dlg[data-view=page] .usflt{width:100%;max-width:100%;box-sizing:border-box}
#dlg[data-view=page] .usflt button{flex:1;min-height:38px;font-size:14px}
#dlg[data-view=page] .ucc-stats{gap:8px;margin-bottom:12px}
#dlg[data-view=page] .ucs{padding:10px 12px;border:0;border-radius:14px;background:var(--bar)}
#dlg[data-view=page] .ucs small{font-size:12px;font-family:inherit}
#dlg[data-view=page] .ucs b{font-weight:700;font-size:19px;font-family:inherit}
#dlg[data-view=page] .ucs span{font-size:12px;font-family:inherit}
#dlg[data-view=page] .ucc-leg{flex-wrap:nowrap;overflow-x:auto;margin:0 -16px 8px;padding:2px 16px;scrollbar-width:none}
#dlg[data-view=page] .ucc-leg::-webkit-scrollbar{display:none}
#dlg[data-view=page] .ulg{flex:none;padding:7px 12px;font-size:13px;border-color:transparent;background:var(--bar)}
#dlg[data-view=page] .ucc-plot{min-height:180px}#dlg[data-view=page] .ucc-plot svg,#dlg[data-view=page] .ucc-empty{height:180px}
#dlg[data-view=page] .usalrt{padding:14px 16px;margin:0 0 12px;border-radius:18px;background:var(--card);font-size:14px;font-family:inherit;color:var(--ink);gap:8px 10px}
#dlg[data-view=page] .usalrt input{width:22px;height:22px;flex:none}
#dlg[data-view=page] .usalrt select{width:auto!important;min-height:40px;padding:0 30px 0 12px;font-size:15px;border-radius:12px}
#dlg[data-view=page] .usalrt span:last-child{flex:1 0 100%;color:var(--mut);font-size:13px}
#dlg[data-view=page] .usbar{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px}
#dlg[data-view=page] .usbar .mini{min-height:48px;border-radius:16px;background:var(--card);border:0;font-size:15px;justify-content:center}
#dlg[data-view=page] [data-tab=usage]>.usflt{margin-bottom:12px;background:var(--card);border:0}
#dlg[data-view=page] .uslist{gap:10px}
#dlg[data-view=page] .us{padding:16px;border:0;border-left:4px solid var(--line);border-radius:18px;background:var(--card)}
#dlg[data-view=page] .us.s0{border-left-color:var(--ok)}#dlg[data-view=page] .us.s1{border-left-color:var(--warn)}#dlg[data-view=page] .us.s2{border-left-color:#f85149}
#dlg[data-view=page] .ush b{font-weight:600;font-size:16px;font-family:inherit}#dlg[data-view=page] .ush .usn{font-weight:700;font-size:15px;font-family:inherit}
#dlg[data-view=page] .ust,#dlg[data-view=page] .usm,#dlg[data-view=page] .usf,#dlg[data-view=page] .usb,#dlg[data-view=page] .uw{font-family:inherit;font-size:13px}
#dlg[data-view=page] .ubud{width:100%;min-height:44px;font-size:16px;border-radius:12px}
#dlg[data-view=page] .usb{flex-wrap:wrap}
#dlg[data-view=page] .usb label{flex:1 0 100%}
#dlg[data-view=page] [data-tab=usage] details.g{padding:14px 16px;border-radius:18px;background:var(--card);border:0;margin:0 0 12px}
/* ---- Models ---- */
#dlg[data-view=page] [data-tab=models] .aibar{display:flex;flex-wrap:nowrap;overflow-x:auto;margin:10px -16px 12px;padding:2px 16px;scrollbar-width:none}
#dlg[data-view=page] [data-tab=models] .aibar::-webkit-scrollbar{display:none}
#dlg[data-view=page] .aim{padding:16px;border:0;border-radius:20px;background:var(--card)}
#dlg[data-view=page] .aim.off{opacity:.55}
}

/* ---- Monochrome icons (follow light/dark theme) + budget field fix ---- */
.keys .kr>span.kpi,.gi,.g summary .gi{color:var(--ink)!important;background:var(--soft)!important;border-color:var(--line)!important}
.pfchip{background:var(--ink)!important;color:var(--bg)!important}
@media(max-width:700px){
#dlg .shr .shi{color:var(--ink)!important;background:var(--soft)!important}
#dlg[data-view=page] .usb{display:grid;grid-template-columns:minmax(0,1fr);gap:8px}
#dlg[data-view=page] .usb label{display:grid!important;grid-template-columns:minmax(0,1fr);gap:6px;margin:0!important;font-size:13px;color:var(--mut);white-space:normal;min-width:0}
#dlg[data-view=page] .usb .ubud{width:100%;max-width:100%;min-width:0;box-sizing:border-box}
#dlg[data-view=page] .usb .ubar{min-width:0;width:100%}
#dlg[data-view=page] .us{min-width:0;overflow:hidden}
}

/* ---- Black accents in Settings (follow theme: black on light, white on dark) ---- */
#dlg .pfav{background:var(--ink)!important;color:var(--bg)!important;border-color:var(--ink)!important}
#dlg .pfav i{color:var(--bg)!important}
#dlg .pfedit,#dlg .shedit{background:var(--ink);color:var(--bg);border-color:var(--card)}
#dlg .pfbar i{background:var(--ink)}
#dlg .pfbadge.on{background:var(--ink);color:var(--bg);border-color:var(--ink)}
#dlg .pfcard.on{border-color:var(--ink)}
@media(max-width:700px){
#dlg .shr .shi{background:var(--ink)!important;color:var(--bg)!important}
#dlg .shprof{box-shadow:inset 0 0 0 1.5px var(--ink)}
#dlg .shprof .pfhm b{color:var(--ink)}
#dlg .shr:active{background:var(--soft)}
#dlg .shr.warn .shi{box-shadow:0 0 0 2px var(--card),0 0 0 4px var(--warn)}
}

/* ---- Soft-black accent for ALL Settings sections (blends with the surface, not pure black) ---- */
#dlg{--hl:var(--blue);--hlfg:var(--onblue);accent-color:var(--blue)}
#dlg .pfav,#dlg .shr .shi,#dlg .keys .kr>span.kpi,#dlg .gi,#dlg .g summary .gi{background:var(--hl)!important;color:var(--hlfg)!important;border-color:var(--hl)!important}
#dlg .pfav i,#dlg .keys .kr>span.kpi i,#dlg .gi i{color:var(--hlfg)!important}
#dlg .pfchip{background:var(--hl)!important;color:var(--hlfg)!important}
#dlg .pfedit,#dlg .shedit{background:var(--hl);color:var(--hlfg)}
#dlg .pfbar i,#dlg .pfbadge.on{background:var(--blue);color:var(--onblue);border-color:var(--blue)}
#dlg .pfcard.on{border-color:var(--blue)}
#dlg .shprof{box-shadow:inset 0 0 0 1.5px color-mix(in srgb,var(--blue) 45%,var(--card))}
#dlg .pfseg button.on,#dlg .usflt button.on,#dlg .rc.on{background:var(--blue);color:var(--onblue);border-color:var(--blue)}
#dlg .form-check-input:checked{background-color:var(--blue);border-color:var(--blue)}
#dlg #save,#dlg .btn:not(.ghost){background:var(--blue);color:var(--onblue)}
#dlg .thumb{background:var(--blue)}

/* ---- AI models: bigger switch, aligned rows, icon dropdown ---- */
@media(max-width:700px){
#dlg[data-view=page] [data-tab=models] .aibar{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;overflow:visible;margin:12px 0 14px;padding:0}
#dlg[data-view=page] [data-tab=models] .aibar .mini{width:100%;min-height:46px;justify-content:center;border-radius:14px;font-size:14.5px;padding:0 6px}
#dlg[data-view=page] .aim{padding:16px}
#dlg[data-view=page] .aih{display:flex;align-items:center;flex-wrap:wrap;gap:10px 12px}
#dlg[data-view=page] .aih .form-check{display:flex;align-items:center;gap:12px;flex:1 1 auto;min-width:0;margin:0;padding:0}
#dlg[data-view=page] .aih .form-check-input{float:none;margin:0;flex:none;width:3.4rem;height:2rem;border-radius:2rem;border-width:1.5px;cursor:pointer}
#dlg[data-view=page] .aih .form-check-label{margin:0!important;font-size:17px;font-weight:600;color:var(--ink)!important}
#dlg[data-view=page] .aih .ks{margin-left:auto;font-size:12.5px;display:inline-flex;align-items:center}
#dlg[data-view=page] .aih .free{padding:2px 9px;border:1px solid var(--ok);border-radius:99px;color:var(--ok);font-size:11.5px}
#dlg[data-view=page] .aih .dot{width:10px;height:10px}
#dlg[data-view=page] .aih .msel{order:5;flex:1 0 100%}
#dlg[data-view=page] .msel>i.lead{left:14px;font-size:16px;color:var(--ink)}
#dlg[data-view=page] .msel>i.chev{right:14px;font-size:14px}
#dlg[data-view=page] .msel>select{min-height:48px;padding:0 38px 0 42px;font-size:15.5px;border-radius:14px;background-color:var(--bar);border:1px solid var(--line);color:var(--ink)}
#dlg[data-view=page] .air{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:12px}
#dlg[data-view=page] .rc{width:100%;min-height:44px;padding:0 6px;font-size:13.5px;text-align:center}
#dlg[data-view=page] .sel>select:focus,#dlg[data-view=page] .card select:focus,#dlg[data-view=page] .card input:focus{outline:0;border-color:var(--blue);box-shadow:0 0 0 3px color-mix(in srgb,var(--blue) 25%,transparent)}
}

/* ---- Smooth switch + card transitions (AI models) ---- */
#dlg .aim{transition:opacity .3s ease,background-color .3s ease,transform .3s cubic-bezier(.2,.8,.2,1)}
#dlg .aim .rc,#dlg .aim .mpick{transition:background-color .25s ease,color .25s ease,border-color .25s ease,opacity .25s ease}
#dlg .aim .ks,#dlg .aim .dot{transition:color .25s ease,background-color .25s ease}
#dlg .form-switch .form-check-input{transition:background-position .3s cubic-bezier(.34,1.35,.5,1),background-color .25s ease,border-color .25s ease,box-shadow .2s ease}
#dlg .form-switch .form-check-input:active{filter:brightness(.95)}
@media(prefers-reduced-motion:reduce){#dlg .aim,#dlg .aim .rc,#dlg .aim .mpick,#dlg .form-switch .form-check-input{transition:none!important}}

/* ---- Brand theme: logo blue (#0078d0) + charcoal (#282830) ---- */
:root{--bg:#14161b;--card:#1d2027;--bar:#101216;--ink:#eef2f8;--mut:#98a2b5;--line:#2c313b;--blue:#3a9bf0;--onblue:#04101c;--soft:#232a36;--ok:#5fc08a;--warn:#e0a844;--err:#ec6a62;--code:#101216;--cbbg:#101216;--cbbd:#2c313b;--fe:#3a9bf0;--be:#eef2f8;--se:#a9b4c8;--sb:#eef2f8}
@media(prefers-color-scheme:light){:root[data-theme=auto]{--bg:#fbfcfe;--card:#fff;--bar:#f1f4f9;--ink:#171a21;--mut:#5f6b80;--line:#dfe5ee;--blue:#0078d0;--onblue:#fff;--soft:#e7f1fb;--ok:#2a8a57;--warn:#a8741a;--err:#c0392b;--code:#f1f4f9;--cbbg:#f1f4f9;--cbbd:#dfe5ee;--fe:#0078d0;--be:#171a21;--se:#3d4658}}
:root[data-theme=light]{--bg:#fbfcfe;--card:#fff;--bar:#f1f4f9;--ink:#171a21;--mut:#5f6b80;--line:#dfe5ee;--blue:#0078d0;--onblue:#fff;--soft:#e7f1fb;--ok:#2a8a57;--warn:#a8741a;--err:#c0392b;--code:#f1f4f9;--cbbg:#f1f4f9;--cbbd:#dfe5ee;--fe:#0078d0;--be:#171a21;--se:#3d4658}
header{background:color-mix(in srgb,var(--bar) 92%,var(--blue))}
.send,.newc{background:var(--blue);color:var(--onblue)}
.sg i,.att:hover,.mpill i{color:var(--blue)}
.ci.on,.ci.on:hover{background:color-mix(in srgb,var(--ink) 9%,transparent);box-shadow:none}
.dt.on,.dev button.on{border-color:var(--blue)}

/* ---- Setup guide: each step is its own tappable card ---- */
@media(max-width:700px){
#dlg[data-view=page] [data-tab=guide]>.note{padding:0 6px;font-size:13px;color:var(--mut);margin-bottom:12px}
#dlg[data-view=page] #guide{display:grid;gap:10px}
#dlg[data-view=page] #guide details.g,#dlg[data-view=page] #guide .g{margin:0;padding:0;border:0;border-radius:18px;background:var(--card);overflow:hidden}
#dlg[data-view=page] #guide .g>summary{display:flex;align-items:center;gap:12px;padding:14px 16px;min-height:60px;font-size:15.5px;list-style:none}
#dlg[data-view=page] #guide .g>summary::-webkit-details-marker{display:none}
#dlg[data-view=page] #guide .g>.b{padding:0 16px 16px}
}
/* desktop sidebar footer: same two round buttons as mobile (Chat, Profile). Configuration opens from Profile. */
@media(min-width:901px){
.side .sfoot{justify-content:space-between;padding:12px 2px 14px}
.side .sfoot .setb:not(.pfb){display:none}
.side .sfoot .pfb,.side .sfoot .newc{flex:none;width:56px;height:56px;padding:0;border:0;border-radius:50%;background:var(--card);color:var(--ink);box-shadow:none;display:grid;place-items:center}
.side .sfoot .pfb .av{width:42px;height:42px}.side .sfoot .pfb .av i{font-size:21px}
.side .sfoot .newc .lbl{display:none}.side .sfoot .newc i{font-size:22px}
.side .sfoot .newc:hover,.side .sfoot .pfb:hover{filter:none;background:color-mix(in srgb,var(--ink) 8%,var(--card))}
body.sidecol .side .sfoot{justify-content:center}
body.sidecol .side .sfoot .pfb,body.sidecol .side .sfoot .newc{width:44px;height:44px}
body.sidecol .side .sfoot .pfb .av{width:34px;height:34px}body.sidecol .side .sfoot .pfb .av i{font-size:17px}
body.sidecol .side .sfoot .newc i{font-size:20px}
}
/* collapsed desktop sidebar: slightly smaller icons */
@media(min-width:901px){
body.sidecol .sbrand img{width:24px;height:24px}
body.sidecol .sn{width:38px;height:38px;border-radius:12px}
body.sidecol .sn i{font-size:18px;width:auto}
body.sidecol .ssep{width:26px}
body.sidecol .ci{width:34px;height:34px}
body.sidecol .ci::before{font-size:11px}
body.sidecol .side .sfoot .pfb,body.sidecol .side .sfoot .newc{width:40px;height:40px}
body.sidecol .side .sfoot .pfb .av{width:30px;height:30px}body.sidecol .side .sfoot .pfb .av i{font-size:15px}
body.sidecol .side .sfoot .newc i{font-size:18px}
body.sidecol .side .sfoot{gap:8px}
}
/* expanded desktop sidebar: slightly smaller icons and text */
@media(min-width:901px){
body:not(.sidecol) .sbrand img{width:25px;height:25px}
body:not(.sidecol) .sbrand span{font-size:22px}
body:not(.sidecol) .sqb{width:38px;height:38px;font-size:16px}
body:not(.sidecol) .sn{font-size:15px;gap:14px;padding:7px 10px}
body:not(.sidecol) .sn i{font-size:18px;width:24px}
body:not(.sidecol) .nb{font-size:11px;padding:2px 8px}
body:not(.sidecol) .ci{padding:7px 10px;font-size:14px}
body:not(.sidecol) .side .sfoot .pfb,body:not(.sidecol) .side .sfoot .newc{width:48px;height:48px}
body:not(.sidecol) .side .sfoot .pfb .av{width:36px;height:36px}body:not(.sidecol) .side .sfoot .pfb .av i{font-size:18px}
body:not(.sidecol) .side .sfoot .newc i{font-size:20px}
}
</style></head><body>
<header><button class="iconbtn mob" id="menu" aria-label="Show or hide chats" title="Show or hide chats" aria-expanded="true"><i class="bi bi-list"></i></button><span class="logo" aria-hidden="true"><img src="assets/asas-icon.png" alt="ASAS"></span><div class="crumb"><b>AI Lab</b><span>by</span>ASAS Development</div><span class="tag" id="mode"></span><button class="iconbtn mob" id="vtog" aria-label="Toggle preview" title="Preview"><i class="bi bi-window"></i></button><button type="button" class="tokchip" id="tokchip" aria-label="Token usage today" title="Token usage today"><i class="bi bi-lightning-charge-fill"></i><span id="tokn">0</span></button><button class="iconbtn" id="theme" aria-label="Change theme"></button></header>
<div class="scrim" id="scrim"></div>
<div class="app">
<nav class="side" id="side" aria-label="Chats"><div class="shead"><div class="sbrand"><img src="assets/asas-icon.png" alt=""><span>AI Lab</span></div><button type="button" class="sqb" id="sqb" aria-label="Search chats" title="Search chats"><i class="bi bi-search"></i></button></div><div class="snav" id="snav"></div><hr class="ssep"><input type="text" id="q" placeholder="Search chats" autocomplete="off" aria-label="Search chats"><div class="cl" id="cl"></div><button type="button" class="sall" id="sall" hidden><span>See all…</span></button><div class="sfoot"><button type="button" class="newc" id="newc" title="New chat" aria-label="New chat"><i class="bi bi-pencil-square"></i><span class="lbl">Chat</span></button><button type="button" class="setb pfb" id="pfb" aria-label="Settings and profile" title="Settings and profile"><span class="av"><i class="bi bi-person-gear"></i></span></button><button type="button" class="setb" id="setb" aria-label="Configuration" title="Configuration"><span class="av"><i class="bi bi-gear-wide-connected"></i></span></button></div></nav>
<section class="chatcol"><div class="msgs" id="msgs" aria-live="polite"></div>
<div class="composer"><div class="sugg" id="sugg"><button type="button" class="sg" data-sg="website"><i class="bi bi-window"></i>Build a website</button><button type="button" class="sg" data-sg="image"><i class="bi bi-image"></i>Make an image</button><button type="button" class="sg" data-sg="logo"><i class="bi bi-patch-check"></i>Design a logo</button><button type="button" class="sg" data-sg="tpl"><i class="bi bi-layout-text-window-reverse"></i>Start from a template</button></div><div class="qlist" id="qlist" aria-live="polite"></div><div class="cats" id="cats" role="tablist" aria-label="What to create"></div><div class="box"><div class="fchips" id="fchips"></div><button type="button" class="att tpill" id="tbtn" aria-label="Build target: language and server" title="Build target: language and server"><i class="bi bi-sliders"></i><span id="tlab"></span></button><button type="button" class="att" id="attach" aria-label="Add files and tools" aria-haspopup="menu" aria-expanded="false" title="Add photos, files or a project (.zip), or open Plugins and Extensions"><i class="bi bi-plus-lg"></i></button><button type="button" class="mpill" id="catbtn" aria-haspopup="menu" aria-expanded="false" title="What to create"></button><textarea id="prompt" rows="1" placeholder="Message AI Lab: describe anything, ask a question, or request a change"></textarea><button type="button" class="pzb" id="pause" aria-label="Pause" title="Pause after the current step" hidden><i class="bi bi-pause-fill"></i></button><button type="button" class="send" id="run" aria-label="Send"><i class="bi bi-send-fill"></i><span>Send</span></button></div><input type="file" id="file" multiple hidden><p class="hint2"><span class="hk">Enter to send · Shift+Enter new line</span><span class="hq">Messages queue while AI works</span></p></div></section>
<section class="out">
  <div class="card" id="pvcard"><div class="hd"><h2>Live preview</h2><div class="dev"><button class="on" data-m="desktop" title="Desktop view">Desktop</button><button data-m="tablet" title="Tablet view (768 × 1024)">Tablet</button><button data-m="mobile" title="Phone view (1080 × 1920)">Mobile</button><button type="button" class="ic" id="pvrot" hidden title="Rotate device" aria-label="Rotate device"><i class="bi bi-phone-landscape"></i></button><button type="button" class="ic" id="pvfsb" title="Full screen" aria-label="Full screen"><i class="bi bi-arrows-fullscreen"></i></button></div></div><div class="pv" id="pv" data-mode="desktop"><div class="bar"><i></i><i></i><i></i><span id="pvlbl">preview://frontend-agent</span></div><div class="pvs" id="pvs"><div class="pvf" id="pvf"><iframe id="prev" sandbox="allow-scripts" title="Generated frontend preview"></iframe></div></div><div class="empty"><b>No preview yet</b>Run the pipeline to render the generated page here</div></div></div>
  <div class="card"><h2>Pipeline</h2><div class="pipe" id="pipe"><div class="flow"><div class="n a-frontend"><b><span class="num">FE</span> Frontend</b><small>chatgpt + gemini</small></div><span><i class="bi bi-arrow-right"></i></span><div class="n a-backend"><b><span class="num">BE</span> Backend</b><small>claude</small></div><span><i class="bi bi-arrow-right"></i></span><div class="n a-security"><b><span class="num">SE</span> Security</b><small>claude</small></div></div><p class="fo"><b>failover</b>the backup model stands by for every step. Send a message in the chat to start.</p></div><div id="tl"></div></div>
  <div class="card" id="pkgcard" hidden><div class="hd"><h2>Build website package</h2><span class="badge" id="pkst"></span></div>
    <div class="row"><div><label for="pkn">Package name</label><input type="text" id="pkn" value="ai-lab-site" maxlength="40" autocomplete="off"></div><div><label for="pko">Output</label><select id="pko"><option value="zip">Download ZIP</option><option value="folder">Save to exports/ folder</option></select></div></div>
    <div class="opts"><label><input type="checkbox" id="pk_fe" checked>Frontend page</label><label><input type="checkbox" id="pk_be" checked>Backend code and notes</label><label><input type="checkbox" id="pk_db" checked>Database schema</label><label><input type="checkbox" id="pk_se" checked>Security report</label><label><input type="checkbox" id="pk_st" checked>Starter files</label><label><input type="checkbox" id="pk_rd" checked>README and handoff</label><label><input type="checkbox" id="pk_tr">Trace JSON</label></div>
    <div class="ft" id="ft"></div><pre id="fpre"></pre>
    <div class="row"><button class="btn ghost" id="pcopy">Copy file</button><button class="btn" id="pbuild">Build package</button></div>
    <p class="note">Generated code is a starting point. Review it, and docs/SECURITY.md, before running it.</p></div>
  <div class="card"><h2>Inspector</h2><div class="tabs"><button class="on" data-t="out">Step output</button><button data-t="trace">Trace JSON</button><button data-t="hand">Handoff</button><button id="copy" style="margin-left:auto">Copy handoff</button></div><pre id="insp">Select a step.</pre></div>
</section>
</div>
<dialog id="pvdlg" aria-label="Preview"><div class="pvd"><div class="hd"><b>Preview</b><button type="button" class="mini" id="pvclose"><i class="bi bi-x-lg"></i> Close</button></div><div class="stage"></div><div class="acts"></div></div></dialog>
<dialog id="tdlg" class="sheet" aria-labelledby="ttl"><div class="sheet-in"><div class="sh-grab" aria-hidden="true"></div>
<div class="sh-hd"><h2 id="ttl"><i class="bi bi-sliders"></i> Build target</h2><button type="button" class="iconbtn" id="tclose" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
<div class="sh-bd"><div class="tchips" id="tchips"></div>
<div class="target" id="target" role="group" aria-label="Build target">
<div class="tg full"><span class="tgl"><i class="bi bi-toggles"></i> Run on</span><div class="btn-group seg2" role="group" id="envseg"><button type="button" class="btn btn-outline-primary active" data-m="local"><i class="bi bi-pc-display"></i> Localhost</button><button type="button" class="btn btn-outline-primary" data-m="online"><i class="bi bi-cloud"></i> Online</button></div></div>
<div class="tg"><label for="lang"><i class="bi bi-code-slash"></i> Language</label><select id="lang" class="form-select"></select></div>
<div class="tg"><label for="stack"><i class="bi bi-stack"></i> Stack</label><select id="stack" class="form-select"></select></div>
<div class="tg full"><label for="srv"><i class="bi bi-hdd-network"></i> Server</label><select id="srv" class="form-select"></select></div></div>
<div class="tinfo" id="tinfo"></div></div>
<div class="sh-ft"><button type="button" class="btn btn-primary w-100" id="tdone"><i class="bi bi-check-lg"></i> Done</button></div></div></dialog>
<div class="amenu" id="cmenu" role="menu" aria-label="What to create" hidden></div>
<div class="amenu" id="amenu" role="menu" aria-label="Add to message" hidden><button type="button" class="ami" role="menuitem" data-am="cam"><i class="bi bi-camera"></i><span>Camera</span></button><button type="button" class="ami" role="menuitem" data-am="pho"><i class="bi bi-image"></i><span>Photos</span></button><button type="button" class="ami" role="menuitem" data-am="file"><i class="bi bi-file-earmark-arrow-up"></i><span>Files</span></button><button type="button" class="ami" role="menuitem" data-am="zip"><i class="bi bi-file-earmark-zip"></i><span>Project (.zip)</span></button><hr><button type="button" class="ami" role="menuitem" data-am="plugins"><i class="bi bi-plug"></i><span>Plugins</span></button><button type="button" class="ami" role="menuitem" data-am="ext"><i class="bi bi-puzzle"></i><span>Extensions</span></button><button type="button" class="ami" role="menuitem" data-am="tpl"><i class="bi bi-layout-text-window-reverse"></i><span>Templates</span></button></div>
<input type="file" id="fcam" accept="image/*" capture="environment" hidden><input type="file" id="fpho" accept="image/*" multiple hidden><input type="file" id="fzip" accept=".zip,application/zip,application/x-zip-compressed" hidden>
<dialog id="xdlg" aria-labelledby="xt"><div class="dbar"><b id="xt" style="flex:1"></b><button type="button" class="iconbtn" id="xclose" aria-label="Close"><i class="bi bi-x-lg"></i></button></div><p class="note" id="xnote"></p><div class="xs" id="xsearch" hidden><input id="xq" type="search" placeholder="Search plugins, or find packages online" autocomplete="off" enterkeyhint="search" aria-label="Search plugins"><button type="button" id="xsbtn"><i class="bi bi-globe2"></i> Online</button></div><div class="xl" id="xres"></div><div class="xl" id="xl"></div></dialog>
<dialog id="dlg"><div class="dbar"><button type="button" class="dback" id="dback" aria-label="Back"><i class="bi bi-chevron-left"></i></button><span class="dtitle" id="dtitle">Settings</span><div class="dtabs" role="tablist" aria-label="Configuration sections" id="dtabs"><i class="thumb" aria-hidden="true"></i><button type="button" class="dt" role="tab" data-t="profiles"><i class="bi bi-person-circle"></i> Profiles</button><button type="button" class="dt" role="tab" data-t="routing"><i class="bi bi-diagram-3"></i> Routing</button><button type="button" class="dt" role="tab" data-t="models"><i class="bi bi-cpu"></i> Models</button><button type="button" class="dt" role="tab" data-t="keys"><i class="bi bi-key"></i> API keys</button><button type="button" class="dt" role="tab" data-t="usage"><i class="bi bi-lightning-charge"></i> Usage</button><button type="button" class="dt" role="tab" data-t="prefs"><i class="bi bi-sliders2"></i> Preferences</button><button type="button" class="dt" role="tab" data-t="backup"><i class="bi bi-database-down"></i> Backup</button><button type="button" class="dt" role="tab" data-t="guide"><i class="bi bi-question-circle"></i> Guide</button></div><button type="button" class="mini" id="dclose" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
<div class="shome" id="shome"><label class="shsr"><i class="bi bi-search"></i><input type="search" id="shsrch" placeholder="Search settings" autocomplete="off" enterkeyhint="search" aria-label="Search settings"></label><button type="button" class="shprof" id="shprof" data-go="profiles"></button><div class="shq" id="shq"><div class="shqt"><span>Theme</span><div class="pfseg" id="shq_theme"><button type="button" data-v="auto"><i class="bi bi-circle-half"></i> Auto</button><button type="button" data-v="light"><i class="bi bi-sun"></i> Light</button><button type="button" data-v="dark"><i class="bi bi-moon-stars"></i> Dark</button></div></div><div class="shqt"><span>Density</span><div class="pfseg" id="shq_dense"><button type="button" data-v="0">Comfortable</button><button type="button" data-v="1">Compact</button></div></div></div><div class="shg">App</div><button type="button" class="shr" data-go="prefs" data-k="prefs" data-kw="theme density backup export import reset appearance" data-tone="blue"><i class="bi bi-sliders2 shi"></i><span>Preferences<small class="shs"></small></span><i class="bi bi-chevron-right shc"></i></button><button type="button" class="shr" data-go="usage" data-k="usage" data-kw="tokens cost budget limits alerts analytics" data-tone="amber"><i class="bi bi-lightning-charge shi"></i><span>Usage<small class="shs"></small></span><i class="bi bi-chevron-right shc"></i></button><button type="button" class="shr" data-go="backup" data-k="backup" data-kw="access backup database export accdb mdb msaccess copy" data-tone="teal"><i class="bi bi-database-down shi"></i><span>Access backup<small class="shs"></small></span><i class="bi bi-chevron-right shc"></i></button><div class="shg">AI</div><button type="button" class="shr" data-go="routing" data-k="routing" data-kw="backend frontend security analyzer creative failover retries image video logo presets" data-tone="violet"><i class="bi bi-diagram-3 shi"></i><span>Routing<small class="shs"></small></span><i class="bi bi-chevron-right shc"></i></button><button type="button" class="shr" data-go="models" data-k="models" data-kw="ai models enable chatgpt gemini claude grok roles" data-tone="teal"><i class="bi bi-cpu shi"></i><span>Models<small class="shs"></small></span><i class="bi bi-chevron-right shc"></i></button><button type="button" class="shr" data-go="keys" data-k="keys" data-kw="keys api groq openrouter cerebras mistral ollama" data-tone="rose"><i class="bi bi-key shi"></i><span>API keys<small class="shs"></small></span><i class="bi bi-chevron-right shc"></i></button><div class="shg">Help</div><button type="button" class="shr" data-go="guide" data-k="guide" data-kw="help guide xampp setup free" data-tone="slate"><i class="bi bi-question-circle shi"></i><span>Setup guide<small class="shs"></small></span><i class="bi bi-chevron-right shc"></i></button><p class="shnone" id="shnone" hidden>No settings match your search.</p></div>
<div class="card" data-tab="profiles"><div class="hd"><h2>Profiles</h2><button type="button" class="mini" id="pfnew"><i class="bi bi-person-plus"></i> New profile</button></div>
<p class="note">A profile is a named set of API keys, for example Personal, Work or Client A. The active profile is used by every AI. Add a key under a new profile any time you save a key from a different account.</p>
<div class="pfhero" id="pfhero"></div><div class="pfed" id="pfed" hidden></div><div class="pflist" id="pflist"></div></div>
<div class="card" data-tab="routing"><div class="hd"><h2>Routing</h2></div>
<div class="prs" id="prs" role="group" aria-label="Routing presets"><button type="button" class="mini" data-ps="free"><i class="bi bi-gift"></i> Free only</button><button type="button" class="mini" data-ps="balanced"><i class="bi bi-sliders2-vertical"></i> Balanced</button><button type="button" class="mini" data-ps="quality"><i class="bi bi-stars"></i> Best quality</button><button type="button" class="mini" data-ps="speed"><i class="bi bi-lightning-charge"></i> Fastest</button></div><p class="note" id="psnote">Presets fill the lists below with AIs that have a key. You can still change each list afterwards.</p>
<div class="row"><div><label for="fe">Frontend model</label><select id="fe"><option value="both">ChatGPT + Gemini</option><option value="openai">ChatGPT only</option><option value="gemini">Gemini only</option></select></div></div>
<div class="row"><div><label for="bp">Backend</label><select id="bp"><option value="claude">Claude</option><option value="openai">ChatGPT</option><option value="gemini">Gemini</option><option value="grok">Grok</option></select></div>
<div><label for="sp">Security agent</label><select id="sp"><option value="claude">Claude</option><option value="openai">ChatGPT</option><option value="gemini">Gemini</option><option value="grok">Grok</option></select></div></div>
<div class="row"><div><label for="an">Analyzer</label><select id="an"></select></div><div><label for="cr">Creative (director, SVG, writer)</label><select id="cr"></select></div></div>
<div class="row"><div><label for="rt">Retries before failover</label><select id="rt"><option value="0">0</option><option value="1" selected>1</option><option value="2">2</option></select></div>
<div><label for="fb">Failover</label><select id="fb"><option value="grok">Grok</option><option value="none">Off</option></select></div></div>
<div class="row"><div><label for="imgp">Image model</label><select id="imgp"><option value="pollinations">Pollinations (free)</option><option value="gemini">Gemini image</option><option value="openai">ChatGPT image</option></select></div>
<div><label for="vdp">Video</label><select id="vdp"><option value="veo">Veo (Gemini key)</option><option value="storyboard">Storyboard only (free)</option></select></div></div>
<label for="lgo">Logo and banner output</label><select id="lgo"><option value="both">Image + editable SVG</option><option value="image">Image only</option><option value="svg">SVG only</option></select>
<label for="outage">Outage simulation</label><select id="outage"><option value="none">Off</option><option value="openai">Fail ChatGPT</option><option value="gemini">Fail Gemini</option><option value="claude">Fail Claude</option></select></div>
<div class="card" data-tab="models"><h2>AI models</h2><p class="note">Turn each AI on or off and choose which functions it may do. An AI that is off, or not ticked for a function, never shows in the Routing lists above and is never called, not even as failover.</p><div class="aibar"><button type="button" class="mini" id="aiall">Enable all</button><button type="button" class="mini" id="aifree">Free only</button><button type="button" class="mini" id="aireset">Reset</button></div><div class="aimod" id="aimod"></div><p class="note warn" id="aiwarn" hidden></p></div>
<div class="card" data-tab="keys"><h2>API configuration</h2><div class="pfstrip" id="pfstrip"></div><div class="pftest" id="pftest" hidden></div><div class="acct"><div class="ah" id="ah"></div><div class="anew" id="anew" hidden><input type="text" id="aname" maxlength="40" autocomplete="off" spellcheck="false" placeholder="Profile name, e.g. personal, work, client-A" aria-label="Profile name"><button type="button" class="kb" id="aok" title="Save profile" aria-label="Save profile"><i class="bi bi-check-lg"></i></button><button type="button" class="kb" id="ano" title="Cancel" aria-label="Cancel"><i class="bi bi-x-lg"></i></button></div><p class="note" id="anote"></p></div><div class="keys" id="keys"></div>
<button class="btn ghost" id="save">Save keys to session</button><p class="note" id="keynote"></p></div>
<div class="card" id="usage" data-tab="usage"><div class="hd"><h2>Usage monitor</h2><span class="live" id="uslive"></span></div>
<div class="ustiles" id="ustiles"></div>
<div class="uschart" id="uschart"><div class="ucc-hd"><b>Usage over time</b><div class="usflt" id="usrng" role="group" aria-label="Chart range"><i class="thumb" aria-hidden="true"></i><button type="button" data-r="24h">24h</button><button type="button" data-r="7d" class="on">7 days</button><button type="button" data-r="30d">30 days</button></div></div>
<div class="ucc-stats" id="ucstats"></div><div class="ucc-leg" id="ucleg"></div><div class="ucc-plot" id="ucplot"></div><p class="ucc-note" id="ucnote"></p></div><div class="pfus" id="pfus" hidden></div>
<label class="usalrt"><input type="checkbox" id="ualon" checked><span>Pop-up alert at</span><select id="ualthr" aria-label="Alert threshold"><option value="80">80%</option><option value="90" selected>90%</option><option value="95">95%</option></select><span>of a budget or limit</span></label>
<div class="usbar"><button type="button" class="mini" id="usref"><i class="bi bi-arrow-repeat"></i> Refresh</button><button type="button" class="mini" id="uspause"><i class="bi bi-pause-fill"></i> Pause live</button><button type="button" class="mini" id="usreset"><i class="bi bi-trash"></i> Reset all</button><button type="button" class="mini" id="usexp"><i class="bi bi-download"></i> Export CSV</button></div>
<div class="usflt" id="usflt" role="group" aria-label="Filter providers"><i class="thumb" aria-hidden="true"></i><button type="button" data-f="all" class="on">All</button><button type="button" data-f="today">Used today</button><button type="button" data-f="alerts">Alerts</button></div>
<div class="uslist" id="uslist"></div>
<details class="g" id="uslogd"><summary>Recent calls</summary><div class="b" id="uslog"></div></details>
<p class="note">Tokens and cost are counted from every reply this app receives (calls made elsewhere are not included). Limits are the last values each provider sent in its response headers; the circular arrow on a row refreshes them (a ping of a few tokens, free for OpenRouter). A provider that sends no limits, such as Gemini&#39;s free tier, only shows your own counts, so set a daily budget to see what is left. Chat plan limits and prepaid balances are not exposed to API keys. Cost uses the prices in <code>PRICES</code> in <code>config.php</code>. Pop-up alerts only appear while this page is open.</p></div>
<div class="card" data-tab="prefs"><h2>Preferences</h2>
<label>Theme</label><div class="pfseg" id="pr_theme"><button type="button" data-v="auto"><i class="bi bi-circle-half"></i> Auto</button><button type="button" data-v="light"><i class="bi bi-sun"></i> Light</button><button type="button" data-v="dark"><i class="bi bi-moon-stars"></i> Dark</button></div>
<label>Density</label><div class="pfseg" id="pr_dense"><button type="button" data-v="0">Comfortable</button><button type="button" data-v="1">Compact</button></div>
<label for="pr_tab">Open Settings on</label><div class="sel"><i class="bi bi-window lead"></i><select id="pr_tab"><option value="last">The tab I used last</option><option value="profiles">Profiles</option><option value="routing">Routing</option><option value="models">Models</option><option value="keys">API keys</option><option value="guide">Guide</option></select><i class="bi bi-chevron-down chev"></i></div>
<label class="pfck"><input type="checkbox" id="pr_mail"><span>Show full profile names and emails <small>Names that look like an email address are partly hidden unless this is on.</small></span></label>
<label>Backup</label><div class="row"><button type="button" class="btn ghost" id="pr_exp"><i class="bi bi-box-arrow-up"></i> Export settings</button><button type="button" class="btn ghost" id="pr_imp"><i class="bi bi-box-arrow-in-down"></i> Import settings</button></div><input type="file" id="pr_file" accept=".json,application/json" hidden>
<p class="note">Exports routing, models, budgets, alerts and appearance as a JSON file. It never contains API keys or chats.</p>
<label>Reset</label><div class="row"><button type="button" class="btn ghost" id="pr_reset"><i class="bi bi-arrow-counterclockwise"></i> Reset settings</button><button type="button" class="btn ghost" id="pr_wipe"><i class="bi bi-trash"></i> Delete all profiles</button></div></div>
<div class="card" data-tab="backup"><div class="hd"><h2>Access backup</h2></div>
<p class="note">Copy your run history (pipeline runs and agent steps) and the usage log into a Microsoft Access database, as an alternative to the MySQL backup.</p>
<div class="ustiles" id="abtiles"></div>
<div class="usbar"><button type="button" class="btn" id="abdb"><i class="bi bi-database-down"></i> Download Access database (.accdb)</button><button type="button" class="btn ghost" id="abkit"><i class="bi bi-file-earmark-zip"></i> Download Access kit (.zip)</button></div>
<p class="note" id="abnote"></p>
<p class="note"><b>Access kit:</b> works on any server. Unzip it on a Windows PC and double-click <code>make-access-backup.vbs</code> to create <code>AI-Lab-backup.accdb</code>. <b>Direct .accdb:</b> only when this server is PHP on Windows with <code>extension=com_dotnet</code> and the Microsoft Access Database Engine.</p></div>
<div class="card" data-tab="guide"><h2>Setup guide</h2><p class="note">Start with a free one: Groq takes about a minute and needs no card, and it is the default failover for every other agent. Models marked free have a free tier; Claude, ChatGPT, Grok and Codex need paid API credit.</p><div id="guide"></div></div></dialog>

<script>
const STACKS=<?= json_encode(stacks()) ?>;const TG=<?= json_encode(targets()) ?>;const CSRF=<?= json_encode($_SESSION['csrf']) ?>;const DEMO=false;let KS=<?= json_encode(key_state()) ?>;let HAS=KS.has;const MC=<?= json_encode(MODEL_CATALOG) ?>,MDEF=<?= json_encode(MODELS) ?>;
const $=id=>document.getElementById(id);
const NAMES={groq:'Groq',github:'GitHub Models',openrouter:'OpenRouter',cerebras:'Cerebras',mistral:'Mistral',ollama:'Ollama (local)',gemini:'Gemini',grok:'Grok',claude:'Claude',openai:'ChatGPT',codex:'Codex'};
const STK=id=>id==='auto'?{label:'Auto: best fit for my request',run:['Follow the setup notes in docs/BACKEND.md for the stack the agents chose.'],fe:'frontend/index.html',be:'backend'}:(STACKS[id]||STACKS['php-mysql']||{label:id,run:[],fe:'public/index.html',be:'api'});
const SRV=id=>TG.servers[id]||{label:'Best-fit server',mode:'local',run:[],desc:''};let envMode='local';
function fillLang(){$('lang').innerHTML='<option value="auto">Auto: best fit</option>'+Object.keys(TG.languages).map(k=>`<option value="${k}">${esc(TG.languages[k].label)}</option>`).join('')}
function fillStacks(){const L=$('lang').value,keep=$('stack').value,g={};
 Object.keys(STACKS).filter(k=>L==='auto'||STACKS[k].lang===L).forEach(k=>{(g[STACKS[k].group]=g[STACKS[k].group]||[]).push(k)});
 $('stack').innerHTML='<option value="auto">Auto: best fit for my request</option>'+Object.keys(g).map(n=>`<optgroup label="${n}">`+g[n].map(k=>`<option value="${k}">${STACKS[k].label}</option>`).join('')+'</optgroup>').join('');
 const has=[...$('stack').options].map(o=>o.value);$('stack').value=has.includes(keep)?keep:(has[1]||'auto')}
function fillServers(){const L=$('lang').value,keep=$('srv').value,ids=Object.keys(TG.servers).filter(k=>TG.servers[k].mode===envMode&&(L==='auto'||TG.servers[k].langs.includes(L)));
 $('srv').innerHTML=ids.map(k=>`<option value="${k}">${esc(TG.servers[k].label)}</option>`).join('')||'<option value="auto">Auto: best fit</option>';$('srv').value=ids.includes(keep)?keep:(ids[0]||'auto')}
function drawTarget(){document.querySelectorAll('#envseg button').forEach(b=>b.classList.toggle('active',b.dataset.m===envMode));const v=SRV($('srv').value),l=TG.languages[$('lang').value],k=STACKS[$('stack').value],ch=(c,i,t)=>`<span class="badge ${c}"><i class="bi bi-${i}"></i>${esc(t)}</span>`;
 $('tchips').innerHTML=ch(envMode==='online'?'ok':'',envMode==='online'?'cloud':'pc-display',envMode==='online'?'Online':'Localhost')+ch('','code-slash',l?l.label:'Auto')+ch('','stack',k?k.label:'Auto stack')+ch('','hdd-network',v.label);$('tlab').textContent=(l?l.label:'Auto')+' · '+v.label;$('tbtn').title=$('tbtn').ariaLabel='Build target: '+$('tlab').textContent;
 $('tinfo').innerHTML='<p class="note tdesc">'+esc((k?k.desc+' ':'')+v.label+': '+(v.desc||''))+'</p>'+(v.run&&v.run.length?'<ol class="list-group list-group-numbered">'+v.run.map(x=>'<li class="list-group-item">'+esc(x.replace(/\{n\}/g,'my-site'))+'</li>').join('')+'</ol>':'')}
function saveTarget(){drawTarget();$('tbtn').title='Build target: '+$('lang').selectedOptions[0].text+' · '+SRV($('srv').value).label;try{localStorage.setItem('tri_target',JSON.stringify({m:envMode,l:$('lang').value,s:$('stack').value,v:$('srv').value}))}catch(e){}}
(function(){fillLang();let t={};try{t=JSON.parse(localStorage.getItem('tri_target')||'{}')||{}}catch(e){}
 envMode=t.m==='online'?'online':'local';$('lang').value=TG.languages[t.l]||t.l==='auto'?t.l:'php';fillStacks();if(t.s)$('stack').value=t.s;if(!$('stack').value)fillStacks();
 fillServers();if(t.v)$('srv').value=t.v;if(!$('srv').value)fillServers();drawTarget();
 $('lang').onchange=()=>{fillStacks();fillServers();saveTarget()};$('stack').onchange=saveTarget;$('srv').onchange=saveTarget;
 document.querySelectorAll('#envseg button').forEach(b=>b.onclick=()=>{envMode=b.dataset.m;fillServers();saveTarget()})})();
const FREE={groq:1,github:1,openrouter:1,cerebras:1,mistral:1,ollama:1,gemini:1};const NOKEY={ollama:1};
/* Model choice per AI: shown instead of the "free" badge once a key is saved (or for no-key AIs such as Ollama) */
const ready=p=>!!(HAS[p]||NOKEY[p]);
const curModel=p=>(KS.models&&KS.models[p])||MDEF[p]||'';
const mLabel=(p,id)=>{const m=(MC[p]||[]).find(x=>x[0]===id);return m?m[1]:id};
function modelOpts(p){const cur=curModel(p),L=MC[p]||[],inCat=L.some(x=>x[0]===cur);
  return L.map(x=>`<option value="${esc(x[0])}"${x[0]===cur?' selected':''}>${esc(x[1])}${x[2]?' · free':''}</option>`).join('')+(inCat||!cur?'':`<option value="${esc(cur)}" selected>${esc(cur)} (custom)</option>`)+'<option value="__custom">Custom model id…</option>'}
const MLS=(()=>{try{return JSON.parse(localStorage.getItem('tri_models')||'{}')||{}}catch(e){return {}}})();
const mSaveLS=()=>{try{localStorage.setItem('tri_models',JSON.stringify(MLS))}catch(e){}};
/* AI models: switch each AI on or off and choose which functions it may do */
const ROLES=[['fe','Frontend','builds the page'],['be','Backend','backend plan and schema'],['se','Security','security review'],['an','Analyzer','reads each message first'],['cr','Creative','director, SVG logos, writer'],['fb','Failover','backup when another AI fails']];
const RSEL={fe:'fe',be:'bp',se:'sp',an:'an',cr:'cr',fb:'fb'},PREF=['openai','gemini','claude','grok','codex','groq','github','openrouter','cerebras','mistral','ollama'],DEFSEL={be:'claude',se:'claude',an:'claude',cr:'claude',fb:'groq'};
let AI={};try{AI=JSON.parse(localStorage.getItem('tri_ai')||'{}')||{}}catch(e){}AI.on=AI.on||{};AI.roles=AI.roles||{};AI.sel=AI.sel||{};
const aiSave=()=>{try{localStorage.setItem('tri_ai',JSON.stringify(AI))}catch(e){}};
const aiOn=p=>AI.on[p]!==false,aiRole=(p,r)=>aiOn(p)&&!(AI.roles[p]&&AI.roles[p][r]===false),capable=r=>PREF.filter(p=>NAMES[p]&&aiRole(p,r)),optTx=p=>NAMES[p]+(ready(p)&&curModel(p)?' · '+mLabel(p,curModel(p)):FREE[p]?' (free)':'');
/* AIs that can answer right now: switched on and holding a key (or needing none) */
const liveAIs=()=>PREF.filter(p=>NAMES[p]&&aiOn(p)&&ready(p));
function fillRoles(){
  const none='<option value="" selected disabled>No AI assigned</option>';
  ROLES.forEach(([r])=>{const el=$(RSEL[r]),L=capable(r);let h,keep=AI.sel[r]!==undefined?AI.sel[r]:(DEFSEL[r]||'both');
    if(r==='fe'){h=L.length?(L.length>1?'<option value="both">Auto: '+L.slice(0,2).map(p=>NAMES[p]).join(' + ')+'</option>':'')+L.map(p=>`<option value="${p}">${optTx(p)} only</option>`).join(''):none;
      if(!L.length)keep='';else if(L.length<2||(keep!=='both'&&!L.includes(keep)))keep=L.length<2?L[0]:'both'}
    else if(r==='fb'){h=L.map(p=>`<option value="${p}">${optTx(p)}</option>`).join('')+'<option value="none">Off</option>';if(keep!=='none'&&!L.includes(keep))keep=L.includes('groq')?'groq':'none'}
    else{h=L.length?L.map(p=>`<option value="${p}">${optTx(p)}</option>`).join(''):none;if(!L.length)keep='';else if(!L.includes(keep))keep=L.includes(DEFSEL[r])?DEFSEL[r]:L[0]}
    el.innerHTML=h;el.value=keep});
  const im=$('imgp'),iv=im.value,ia=[['pollinations','Pollinations (free)'],['gemini','Gemini image'],['openai','ChatGPT image']].filter(([k])=>k==='pollinations'||aiOn(k));
  im.innerHTML=ia.map(([k,l])=>`<option value="${k}">${l}</option>`).join('');im.value=ia.some(([k])=>k===iv)?iv:'pollinations';
  const vd=$('vdp'),vv=vd.value;vd.innerHTML=(aiOn('gemini')?'<option value="veo">Veo (Gemini key)</option>':'')+'<option value="storyboard">Storyboard only (free)</option>';vd.value=[...vd.options].some(o=>o.value===vv)?vv:vd.options[0].value;
  $('outage').innerHTML='<option value="none">Off</option>'+PREF.filter(aiOn).map(p=>`<option value="${p}">Fail ${NAMES[p]}</option>`).join('')}
function drawAI(){
  $('aimod').innerHTML=PREF.map(p=>{const on=aiOn(p);return `<div class="aim${on?'':' off'}"><div class="aih"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="ao_${p}" data-ao="${p}" ${on?'checked':''}><label class="form-check-label" for="ao_${p}">${NAMES[p]}</label></div>${ready(p)&&(MC[p]||[]).length?`<div class="sel msel"><i class="bi bi-stars lead"></i><select class="form-select form-select-sm mpick" data-am="${p}" aria-label="Model for ${NAMES[p]}" ${on?'':'disabled'}>${modelOpts(p)}</select><i class="bi bi-chevron-down chev"></i></div>`:FREE[p]?'<small class="free">free</small>':''}<span class="ks">${NOKEY[p]?'no key needed':(HAS[p]?'key saved':'no key yet')}</span><i class="dot ${HAS[p]||NOKEY[p]?'on':''}"></i></div><div class="air">${ROLES.map(([k,l,t])=>`<button type="button" class="rc${aiRole(p,k)?' on':''}" data-ar="${p}:${k}" title="${l}: ${t}" aria-pressed="${aiRole(p,k)}" ${on?'':'disabled'}>${l}</button>`).join('')}</div></div>`}).join('');
  const miss=ROLES.filter(([r])=>r!=='fb'&&!capable(r)).map(x=>x[1]);const w=$('aiwarn');w.hidden=!miss.length;w.textContent=miss.length?'No AI is assigned to: '+miss.join(', ')+'. Messages that need it will stop with a message until you turn one on.':''}
function aiApply(){fillRoles();drawAI()}
$('aimod').addEventListener('change',e=>{const t=e.target.closest('[data-ao]');if(!t)return;AI.on[t.dataset.ao]=t.checked;aiSave();const card=t.closest('.aim');if(card){card.classList.toggle('off',!t.checked);card.querySelectorAll('.rc,.mpick').forEach(x=>x.disabled=!t.checked)}clearTimeout(window._aiT);window._aiT=setTimeout(aiApply,340)});
$('aimod').addEventListener('click',e=>{const b=e.target.closest('[data-ar]');if(!b||b.disabled)return;const [p,r]=b.dataset.ar.split(':');AI.roles[p]=AI.roles[p]||{};AI.roles[p][r]=!aiRole(p,r);aiSave();aiApply()});
$('aiall').onclick=()=>{AI.on={};aiSave();aiApply()};
$('aifree').onclick=()=>{PREF.forEach(p=>AI.on[p]=!!FREE[p]);aiSave();aiApply()};
$('aireset').onclick=()=>{AI={on:{},roles:{},sel:{}};aiSave();aiApply()};
Object.keys(RSEL).forEach(r=>$(RSEL[r]).addEventListener('change',()=>{AI.sel[r]=$(RSEL[r]).value;aiSave()}));
fillRoles();drawAI();
const IC={frontend:"FE",backend:"BE",security:"SE"};const ROLE={frontend:'Frontend Agent',backend:'Backend Agent',security:'Security Agent'};
let last=null,sel=0,tab='out';
async function api(a,body){
  if(a==='step'&&body&&ACTIMG.length&&['analyst','frontend','writer','director','vector'].includes(body.agent))body={...body,images:ACTIMG};
  const r=await fetch('?api='+a,{method:body?'POST':'GET',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:body?JSON.stringify(body):undefined,signal:ctl?ctl.signal:undefined});
  const j=await r.json();if(!r.ok)throw new Error(j.error||'Request failed');if(USAFTER.test(a))usageSoon();if(a==='step'&&j&&j.images_skipped&&!api.w){api.w=1;toast('This AI cannot read images, so it used your text only. Pick Gemini, ChatGPT or Claude for image input.')}return j;
}
const PICON={groq:'lightning-charge',github:'github',openrouter:'diagram-3',cerebras:'cpu',mistral:'wind',ollama:'pc-display',gemini:'stars',grok:'twitter-x',claude:'asterisk',openai:'chat-dots',codex:'code-slash'};
const SHOW={},FULL={};let SHOWMAIL=false;
function maskName(n){n=String(n||'');const at=n.indexOf('@'),loc=at>0?n.slice(0,at):n,dom=at>0?n.slice(at):'';if(loc.length<2)return n;const k=Math.min(6,Math.ceil(loc.length/2));let m=loc.slice(0,k)+'•'.repeat(Math.min(4,loc.length-k))+dom;if(m.length>22){const shortDom=dom.length>10?dom.slice(0,8)+'…':dom;m=loc.slice(0,4)+'•••'+shortDom}return m}
function acctLabel(id){const n=acctName(id);return SHOWMAIL?n:maskName(n)}
const SRCL={session:'Saved in this session',config:'From config.php',env:'From the environment',alias:'Reusing your ChatGPT key'};
function applyKS(r){KS=r;HAS=r.has;drawAcct();if(typeof relabel==='function')relabel()}
function rowKey(p){
  const has=!!HAS[p],src=(KS.src||{})[p]||'',hint=(KS.hint||{})[p]||'',show=!!SHOW[p],e=$('k_'+p);
  if(!e)return;const typed=e.value.trim()!=='';
  e.type='password';
  const full=show&&FULL[p]?FULL[p]:'';
  e.placeholder=p==='codex'&&!has?'uses OpenAI key if empty':has?(show?(full||hint):(SHOW[p]===false?'•'.repeat(12)+' (hidden)':hint)):'API key';
  e.classList.toggle('kshown',has&&!typed&&SHOW[p]!==false);
  const r=$('kr_'+p),eye=r.querySelector('[data-kv]'),sv=r.querySelector('[data-ks]'),rm=r.querySelector('[data-kr]'),st=r.querySelector('.kst');
  eye.innerHTML='<i class="bi bi-eye'+(show?'-slash':'')+'"></i>';eye.setAttribute('aria-label',(show?'Hide ':'Show ')+NAMES[p]+' key');eye.setAttribute('aria-pressed',show);
  eye.disabled=!typed&&!has;
  sv.disabled=!typed;sv.classList.toggle('dirty',typed);
  rm.hidden=src!=='acct';
  const pk=(KS.pick||{})[p]||'',AK=(KS.accts||[]).filter(a=>a.has&&a.has[p]),sw=r.querySelector('.ksw');
  if(sw){sw.hidden=AK.length<2;const un=KS.uni||'',se=sw.querySelector('select');
    se.innerHTML='<option value="">Active profile'+(un?' · '+esc(acctLabel(un))+(AK.some(a=>a.id===un)?'':' (no key)'):'')+'</option>'+AK.map(a=>`<option value="${a.id}">${esc(SHOWMAIL?a.name:maskName(a.name))} · ${a.hint[p]||''}</option>`).join('');se.value=AK.some(a=>a.id===pk)?pk:''}
  const sI=(ic,t)=>'<i class="bi bi-'+ic+'"></i><span>'+esc(t)+'</span>';
  st.innerHTML=typed?sI('exclamation-circle','Not saved yet. Press the disk icon or Enter.'):has?(src==='acct'?sI(pk?'arrow-left-right':'check-circle-fill','Using the key of '+acctLabel((KS.use||{})[p])+(pk?' (changed for this AI only)':'')):sI('check-circle-fill',SRCL[src]||'Saved')):'';
  st.className='kst'+(typed?' dirty':has?' ok':'');
  r.classList.toggle('has',has);r.classList.toggle('dirty',typed);
  r.querySelector('.dot').classList.toggle('on',has);drawModel(p)}
function drawKeys(){$('keys').innerHTML=Object.keys(NAMES).map(p=>`<div class="kr" id="kr_${p}"><span class="kpi" style="--pc:${PCOL[p]||'var(--blue)'}" aria-hidden="true"><i class="bi bi-${PICON[p]||'key'}"></i></span><div class="kbody"><div class="kt"><span class="knm">${NAMES[p]}</span>${FREE[p]?'<small class="kfree">free</small>':''}</div><div class="kline">${NOKEY[p]?'<div class="kin"><i class="bi bi-check2-circle"></i><input type="text" disabled placeholder="No key needed, runs on your machine"></div><i class="dot on"></i></div>':`<div class="kin"><i class="bi bi-key"></i><input type="password" id="k_${p}" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Paste your ${NAMES[p]} API key"></div><button type="button" class="kb" data-kv="${p}" title="Show or hide this key"><i class="bi bi-eye"></i></button><button type="button" class="kb" data-ks="${p}" aria-label="Save ${NAMES[p]} key" title="Save only this key"><i class="bi bi-floppy"></i></button><button type="button" class="kb del" data-kr="${p}" aria-label="Remove saved ${NAMES[p]} key" title="Remove the saved key" hidden><i class="bi bi-trash"></i></button><i class="dot"></i></div><div class="ksw" hidden><span class="swl"><i class="bi bi-arrow-left-right"></i> Use key from</span><div class="sel"><i class="bi bi-person lead"></i><select data-kp="${p}" aria-label="Account used for ${NAMES[p]}"></select><i class="bi bi-chevron-down chev"></i></div></div><div class="kst" aria-live="polite"></div>`}<div class="kmw" hidden></div></div></div>`).join('');
  Object.keys(NAMES).forEach(p=>{if(!NOKEY[p])rowKey(p)});
  $('keynote').textContent=DEMO?'Demo mode: keys are not used or stored. Real calls run in the PHP build.':'Keys live in your PHP session unless a profile is set to Remember (Profiles tab). Saved keys appear as a half-hidden preview. Eye: show or hide the full key. Disk: save the key you typed. Bin: remove the saved key.'}
function acctName(id){const a=(KS.accts||[]).find(x=>x.id===id);return a?a.name:''}
function drawAcct(){const h=$('ah');if(!h)return;const A=KS.accts||[],u=KS.uni||'';
  h.innerHTML=`<label for="uni"><i class="bi bi-person-badge"></i> Active profile <small style="font-weight:400;color:var(--mut)">· every AI uses its keys</small></label><div class="sel"><i class="bi bi-person-badge lead"></i><select id="uni" aria-label="Active profile"><option value="">None: use config.php / environment keys</option>${A.map(a=>`<option value="${a.id}"${a.id===u?' selected':''}>${esc(SHOWMAIL?a.name:maskName(a.name))} (${a.n} key${a.n===1?'':'s'})</option>`).join('')}</select><i class="bi bi-chevron-down chev"></i></div><button type="button" class="kb" id="aeye" title="Show or hide the full email" aria-label="${SHOWMAIL?'Hide':'Show'} full username" aria-pressed="${SHOWMAIL}"${u?'':' disabled'}><i class="bi bi-eye${SHOWMAIL?'-slash':''}"></i></button><button type="button" class="kb" id="aadd" title="Add a profile" aria-label="Add a profile"><i class="bi bi-person-plus"></i></button><button type="button" class="kb" id="aren" title="Rename this profile" aria-label="Rename this profile"${u?'':' disabled'}><i class="bi bi-pencil"></i></button><button type="button" class="kb del" id="adel" title="Delete this profile and its keys" aria-label="Delete this profile"${u?'':' disabled'}><i class="bi bi-trash"></i></button>`;
  $('anote').innerHTML=u?'Every AI uses the keys of <b>'+esc(acctLabel(u))+'</b>. Keys you save below are stored under this profile. An AI with no key here falls back to config.php or the environment. To change just one AI, use <b>Use key from</b> under its row. Picking the universal account again puts every AI back on it.':'Create a profile for each account and save its keys. Pick one here and every AI uses that profile\'s keys. Typing a key with no profile creates one called <b>Default</b>. Open the Profiles tab for colours, notes and keeping profiles after you close the browser.'}
let AMODE='';
function aOpen(m){AMODE=m;$('anew').hidden=false;const i=$('aname');i.value=m==='rename'?acctName(KS.uni):'';i.focus();i.select()}
function aClose(){$('anew').hidden=true;AMODE=''}
async function aCall(body,msg){try{applyKS(await api('account',body));drawKeys();drawAI();drawGuide();if(msg)toast(msg)}catch(e){toast(e.message||'Could not update the accounts')}}
async function aSubmit(){const n=$('aname').value.trim();if(!n){toast('Type a profile name');$('aname').focus();return}
  const m=AMODE;aClose();await aCall(m==='rename'?{op:'rename',id:KS.uni,name:n}:{op:'add',name:n},m==='rename'?'Renamed to '+n:'"'+n+'" added: every AI now uses it. Save its keys below.')}
$('ah').addEventListener('click',e=>{const b=e.target.closest('button');if(!b||b.disabled)return;
  if(b.id==='aeye'){SHOWMAIL=!SHOWMAIL;drawAcct();Object.keys(NAMES).forEach(p=>{if(!NOKEY[p])rowKey(p)})}
  else if(b.id==='aadd')aOpen('add');
  else if(b.id==='aren')aOpen('rename');
  else if(b.id==='adel'){const n=acctLabel(KS.uni);if(confirm('Delete the profile "'+n+'" and all its saved keys from this session?'))aCall({op:'delete',id:KS.uni},'"'+n+'" deleted')}});
$('ah').addEventListener('change',e=>{if(e.target.id!=='uni')return;aClose();for(const k in SHOW)delete SHOW[k];for(const k in FULL)delete FULL[k];const v=e.target.value;aCall({op:'use',id:v},v?'Every AI now uses '+acctLabel(v):'Profile off')});
$('aok').onclick=aSubmit;$('ano').onclick=aClose;
$('aname').addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();aSubmit()}else if(e.key==='Escape'){e.preventDefault();e.stopPropagation();aClose()}});
$('keys').addEventListener('change',async e=>{const s=e.target.closest('[data-kp]');if(!s)return;const p=s.dataset.kp;s.disabled=true;
  try{applyKS(await api('account',{op:'pick',provider:p,id:s.value}));rowKey(p);drawAI();drawGuide();toast(NAMES[p]+': '+(s.value?'using '+acctLabel(s.value):'following the universal account'))}
  catch(err){toast(err.message||'Could not switch');rowKey(p)}finally{s.disabled=false}});
$('keys').addEventListener('click',async e=>{
  const v=e.target.closest('[data-kv]');
  if(v){if(v.disabled)return;const p=v.dataset.kv,i=$('k_'+p);
    if(i.value.trim()!==''){i.type=i.type==='password'?'text':'password';return}
    if(SHOW[p]===true){SHOW[p]=false;delete FULL[p];rowKey(p);return}
    try{FULL[p]=(await api('reveal',{provider:p})).key;SHOW[p]=true}catch(err){toast(err.message||'Could not show the key');return}
    rowKey(p);return}
  const b=e.target.closest('[data-ks]'),d=e.target.closest('[data-kr]');
  if(b){if(b.disabled)return;
    const p=b.dataset.ks,i=$('k_'+p),val=i.value.trim();
    if(!val){toast('Type the '+NAMES[p]+' key first');i.focus();return}
    b.disabled=true;
    try{applyKS(await api('config',{keys:{[p]:val}}));
      i.value='';delete SHOW[p];delete FULL[p];rowKey(p);
      b.classList.add('ok');b.innerHTML='<i class="bi bi-check-lg"></i>';setTimeout(()=>{b.classList.remove('ok');b.innerHTML='<i class="bi bi-floppy"></i>'},1500);
      drawAI();drawGuide();toast(NAMES[p]+' key saved for '+acctLabel(KS.uni))}
    catch(err){toast(err.message||'Could not save the key');rowKey(p)}return}
  if(d){const p=d.dataset.kr,aid=(KS.use||{})[p]||'';if(!confirm('Remove the saved '+NAMES[p]+' key of '+acctLabel(aid)+'?'))return;
    d.disabled=true;
    try{applyKS(await api('config',{clear:[p],acct:aid}));$('k_'+p).value='';delete SHOW[p];delete FULL[p];rowKey(p);drawAI();drawGuide();toast(NAMES[p]+' key removed')}
    catch(err){toast(err.message||'Could not remove the key')}d.disabled=false}});
$('keys').addEventListener('input',e=>{if(e.target.id&&e.target.id.indexOf('k_')===0)rowKey(e.target.id.slice(2))});
$('keys').addEventListener('keydown',e=>{if(e.key==='Enter'&&e.target.id&&e.target.id.indexOf('k_')===0){e.preventDefault();const b=$('kr_'+e.target.id.slice(2)).querySelector('[data-ks]');if(b)b.click()}});

/* ---- Model picker: apply, test, sync ---- */
function relabel(){Object.keys(RSEL).forEach(r=>{const el=$(RSEL[r]);if(!el)return;[...el.options].forEach(o=>{if(NAMES[o.value])o.textContent=optTx(o.value)+(r==='fe'?' only':'')})})}
function drawModel(p){const r=$('kr_'+p);if(!r)return;const w=r.querySelector('.kmw'),fb=r.querySelector('.kfree'),ok=ready(p)&&(MC[p]||[]).length>0;
  if(fb)fb.style.display=ok?'none':'';w.hidden=!ok;if(!ok)return;
  const ci=w.querySelector('.kmc');if(ci&&!ci.hidden&&document.activeElement===ci)return;
  const chg=curModel(p)!==(MDEF[p]||'');
  w.innerHTML=`<span class="swl"><i class="bi bi-cpu"></i> Model</span><div class="sel"><i class="bi bi-stars lead"></i><select data-km="${p}" aria-label="Model for ${NAMES[p]}">${modelOpts(p)}</select><i class="bi bi-chevron-down chev"></i></div><input type="text" class="kmc" data-kc="${p}" placeholder="model id, then Enter" spellcheck="false" autocomplete="off" autocapitalize="off" hidden><button type="button" class="kb" data-kt="${p}" title="Test this model" aria-label="Test ${NAMES[p]} model"><i class="bi bi-activity"></i></button>${chg?`<button type="button" class="kb" data-kd="${p}" title="Back to the default model" aria-label="Reset ${NAMES[p]} model"><i class="bi bi-arrow-counterclockwise"></i></button>`:''}`}
function refreshModels(p){if(p)drawModel(p);else Object.keys(NAMES).forEach(drawModel);drawAI();relabel()}
async function setModel(p,m,quiet){
  try{applyKS(await api('model',{provider:p,model:m}));if(m)MLS[p]=m;else delete MLS[p];mSaveLS();refreshModels(p);if(!quiet)toast(NAMES[p]+': '+(m?'now using '+mLabel(p,m):'back to the default model'))}
  catch(e){toast(e.message||'Could not change the model');refreshModels(p)}}
async function testModel(p,b){if(b)b.disabled=true;
  try{const r=await api('test',{provider:p,model:curModel(p)});const L=testLine(r,p);toast(r.ok?NAMES[p]+' · '+mLabel(p,r.model)+' works ('+r.ms+' ms)':NAMES[p]+': '+L.text)}
  catch(e){toast(e.message||'Test failed')}if(b)b.disabled=false}
$('keys').addEventListener('change',e=>{const s=e.target.closest('[data-km]');if(!s)return;const p=s.dataset.km;
  if(s.value==='__custom'){const i=s.closest('.kmw').querySelector('.kmc');i.hidden=false;i.value=curModel(p);i.focus();i.select();return}
  const i=s.closest('.kmw').querySelector('.kmc');if(i)i.hidden=true;setModel(p,s.value)});
$('keys').addEventListener('keydown',e=>{const i=e.target.closest('[data-kc]');if(!i)return;const p=i.dataset.kc;
  if(e.key==='Enter'){e.preventDefault();const v=i.value.trim();if(v)setModel(p,v)}
  else if(e.key==='Escape'){e.preventDefault();e.stopPropagation();i.hidden=true;drawModel(p)}});
$('keys').addEventListener('click',e=>{const t=e.target.closest('[data-kt]'),d=e.target.closest('[data-kd]');
  if(t&&!t.disabled)testModel(t.dataset.kt,t);else if(d)setModel(d.dataset.kd,'')});
$('aimod').addEventListener('change',e=>{const s=e.target.closest('[data-am]');if(!s)return;const p=s.dataset.am;let v=s.value;
  if(v==='__custom'){v=(prompt('Model id for '+NAMES[p]+':',curModel(p))||'').trim();if(!v){drawAI();return}}
  setModel(p,v)});
setTimeout(async()=>{   // re-apply models chosen earlier in this browser if the PHP session was lost
  for(const p of Object.keys(MLS)){if(!NAMES[p]||!MLS[p])continue;const sv=(KS.custom||{})[p];
    if(sv){MLS[p]=sv;continue}
    try{applyKS(await api('model',{provider:p,model:MLS[p]}))}catch(e){delete MLS[p]}}
  mSaveLS();refreshModels()},0);
$('save').onclick=async()=>{const keys={};Object.keys(NAMES).forEach(p=>{const e=$('k_'+p);const v=e?e.value.trim():'';if(v)keys[p]=v});
  if(!Object.keys(keys).length){toast('Type a key first, or use the disk icon on one row');return}
  try{applyKS(await api('config',{keys}));Object.keys(keys).forEach(p=>{delete SHOW[p];delete FULL[p]})}catch(e){alert(e.message);return}drawKeys();drawAI();drawGuide();toast('Keys saved for '+acctLabel(KS.uni)+' ('+Object.keys(keys).length+')')};
/* friendly messages: raw provider errors stay in the tooltip, the user sees what to do next */
function friendlyErr(raw,agent){const e=String(raw||'');if(!e)return '';
  if(/no api key|no key set/i.test(e))return 'No API key is set for this AI. Add one in Settings > API keys, or change the AI model.';
  if(/no credits remaining|insufficient.?quota|insufficient_quota|billing|add credits to continue/i.test(e))return 'This AI account is low on credit. Add credit at the provider, or switch to a free model (e.g. Groq) in Settings > Routing.';
  if(agent==='video'&&/404|not found|not supported|predictLongRunning|veo|billing|permission|403|quota|402|429|too long|taking too long|no video/i.test(e))return 'Your free AI model can\u2019t generate video. Please change the AI model (Settings > Routing > AI models) or add a paid Gemini key.';
  if(/FREE_LIMIT|free limit|HTTP 402|HTTP 429|rate.?limit|quota|exhausted|resource_exhausted/i.test(e))return 'The free AI model reached its limit. Wait about a minute and try again, or change the AI model.';
  if(/HTTP 40[13]|api key|unauthor|permission|invalid.*key/i.test(e))return 'This AI model didn\u2019t accept the API key. Check your key in Settings, or change the AI model.';
  if(/HTTP 404|not found|not supported/i.test(e))return 'This AI model can\u2019t do this task. Please change the AI model.';
  if(/HTTP 5\d\d|overloaded|unavailable|timed? ?out|cURL error/i.test(e))return 'The AI model is busy or unreachable right now. Try again, or change the AI model.';
  if(/blocked|filtered|no image|no video|no svg/i.test(e))return 'The AI model returned nothing for this prompt. Try rewording it, or change the AI model.';
  return 'This AI model couldn\u2019t finish the task. Try again or change the AI model.'}
/* plain text for raw provider errors: returns [state, sentence]. state: low (key works, no credit) | bad | warn */
function errPlain(raw,p){const e=String(raw||'');
  if(/no api key|no key set/i.test(e))return ['bad','No API key is set. Paste your key in Settings > API keys.'];
  if(/credit balance|no credits|insufficient.?quota|insufficient_quota|billing|add credits|out of credit|plans & billing|doesn.t have any credits/i.test(e))return ['low','The key works, but this account is low on credit. Add credit at the provider to keep using it.'];
  if(/HTTP 40[13]\b|invalid.{0,12}key|incorrect api key|unauthor|permission/i.test(e))return ['bad','The provider did not accept this API key. Check the key and paste it again.'];
  if(/HTTP 429|rate.?limit|too many requests/i.test(e))return ['warn','Too many requests right now. Wait a minute and try again.'];
  if(/unavailable for free|paid version/i.test(e))return ['warn','This model is no longer free. Pick another free model in Settings > API keys, or use the paid version.'];
  if(/HTTP 404|not found|not exist|unavailable|not supported/i.test(e))return ['warn','This model is not available for this key. Pick another model in Settings > API keys.'];
  if(/curl error|failed to connect|couldn.t connect|could not resolve|connection refused/i.test(e))return ['bad',p==='ollama'?'Cannot connect to Ollama. Start Ollama on this PC, then press Test connection.':'Cannot reach the provider. Check your internet connection and try again.'];
  if(/HTTP 5\d\d|overloaded|timed? ?out/i.test(e))return ['warn','The provider is busy right now. Try again in a moment.'];
  if(/HTTP 400/i.test(e))return ['warn','The provider rejected the test request. Check the model name in Settings > API keys.'];
  return ['warn','The test did not finish. Try again, or pick another model.']}
/* one status line for a Test connection result: connected, connected with low credit, or not connected */
function testLine(x,p){if(x.ok)return {cls:'ok',text:'Connected \u00b7 '+(x.model||'')+(x.ms?' \u00b7 '+x.ms+' ms':'')};
  const q=errPlain(x.error,p);
  if(q[0]==='low')return {cls:'warn',text:'Connected \u00b7 low credit. '+q[1]};
  return {cls:'bad',text:'Not connected. '+q[1]}}
/* the preview runs in an iframe: keep links and forms inside it from loading this app (or any page) in there */
const PVGUARD='<script>'+"(function(){\nvar tt;function note(m){var t=document.getElementById('__pvn');if(!t){t=document.createElement('div');t.id='__pvn';t.style.cssText='position:fixed;left:50%;bottom:16px;transform:translateX(-50%);background:#111827;color:#fff;font:12px/1.4 system-ui,sans-serif;padding:8px 14px;border-radius:999px;z-index:2147483647;box-shadow:0 4px 14px rgba(0,0,0,.25);opacity:0;transition:opacity .2s;pointer-events:none;max-width:90%;text-align:center';(document.body||document.documentElement).appendChild(t)}t.textContent=m;t.style.opacity=1;clearTimeout(tt);tt=setTimeout(function(){t.style.opacity=0},2200)}\ndocument.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a');if(!a)return;var h=a.getAttribute('href');if(h===null)return;\n if(/^(mailto:|tel:|javascript:)/i.test(h)){e.preventDefault();return}\n e.preventDefault();\n if(h.charAt(0)==='#'){if(h.length>1){var el=null;try{el=document.getElementById(decodeURIComponent(h.slice(1)))||document.querySelector(h)}catch(x){}if(el){el.scrollIntoView({behavior:'smooth',block:'start'});return}}else{window.scrollTo({top:0,behavior:'smooth'});return}}\n note('Preview only: this link goes to another page that is not built yet')},true);\ndocument.addEventListener('submit',function(e){e.preventDefault();note('Preview only: no data is processed')},true);\ntry{window.open=function(){note('Preview only: pop-ups are disabled');return null}}catch(x){}\nvar of=window.fetch;window.fetch=function(u){var s=String(u&&u.url||u);if(/^(https?:)?\\/\\//i.test(s))return of.apply(this,arguments);return Promise.resolve(new Response('{}',{status:200,headers:{'Content-Type':'application/json'}}))};\nvar ox=window.XMLHttpRequest&&XMLHttpRequest.prototype.open;if(ox)XMLHttpRequest.prototype.open=function(m,u){if(!/^(https?:)?\\/\\//i.test(String(u)))arguments[1]='data:application/json,%7B%7D';return ox.apply(this,arguments)};\n})();"+'<\/script>';
function pvDoc(h){h=String(h||'');if(!h)return '';return /<head[^>]*>/i.test(h)?h.replace(/<head[^>]*>/i,m=>m+PVGUARD):PVGUARD+h}
/* logos and banners: render the SVG to a JPEG (white background, long side 2400 px) so there is a file that opens everywhere */
function loadImg(u){return new Promise((ok,no)=>{const im=new Image();im.onload=()=>ok(im);im.onerror=()=>no(new Error('Could not load the image'));im.src=u})}
async function svgJpeg(svg,aspect,bgUrl){
  const d=new DOMParser().parseFromString(String(svg),'image/svg+xml'),r=d.documentElement;
  if(!r||r.nodeName.toLowerCase()!=='svg'||d.querySelector('parsererror'))throw new Error('Bad SVG');
  let ar=1,vb=(r.getAttribute('viewBox')||'').trim().split(/[\s,]+/).map(Number);
  if(vb.length===4&&vb[2]>0&&vb[3]>0)ar=vb[2]/vb[3];
  else{const w=parseFloat(r.getAttribute('width')),h=parseFloat(r.getAttribute('height'));
    if(w>0&&h>0){ar=w/h;r.setAttribute('viewBox','0 0 '+w+' '+h)}
    else{const q=String(aspect||'1:1').split(':').map(Number);ar=(q[0]/q[1])||1;r.setAttribute('viewBox','0 0 1000 '+Math.round(1000/ar))}}
  const L=2400,W=ar>=1?L:Math.round(L*ar),H=ar>=1?Math.round(L/ar):L;
  r.setAttribute('width',W);r.setAttribute('height',H);if(!r.getAttribute('xmlns'))r.setAttribute('xmlns','http://www.w3.org/2000/svg');
  const si=await loadImg('data:image/svg+xml;charset=utf-8,'+encodeURIComponent(new XMLSerializer().serializeToString(r)));
  const bg=bgUrl?await loadImg(bgUrl):null;
  const c=document.createElement('canvas');c.width=W;c.height=H;const x=c.getContext('2d');x.fillStyle='#fff';x.fillRect(0,0,W,H);
  if(bg){const k=Math.max(W/bg.width,H/bg.height),dw=bg.width*k,dh=bg.height*k;x.drawImage(bg,(W-dw)/2,(H-dh)/2,dw,dh)}
  x.drawImage(si,0,0,W,H);return c.toDataURL('image/jpeg',.92)}
function esc(s){return String(s??'').replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]))}
/* Render AI text as markdown: paragraphs, headings, lists (nested), tables, quotes, rules, links, bold/italic,
   inline code and fenced code blocks with a Copy button. Only real code (fenced ``` or "$ " command lines) gets Copy. */
function fmtTx(s){
  const L=String(s??'').replace(/\r\n?/g,'\n').split('\n'),out=[];let i=0,para=[],m;
  const flush=()=>{if(para.length){out.push('<p>'+inlineMd(para.join('\n')).replace(/\n/g,'<br>')+'</p>');para=[]}};
  const cbox=(code,lang)=>'<div class="cb"><span class="cbl">'+esc(lang||'')+'</span><button type="button" class="cbtn" data-copy="1" title="Copy code"><i class="bi bi-clipboard"></i> Copy</button><pre>'+esc(code)+'</pre></div>';
  const cells=r=>r.trim().replace(/^\|/,'').replace(/\|\s*$/,'').split('|').map(c=>c.trim());
  const LI=/^(\s*)([-*•+]|\d+[.)])\s+(.*)$/;
  while(i<L.length){
    const ln=L[i];
    if((m=/^\s*```([^`]+)```\s*$/.exec(ln))){flush();out.push(cbox(m[1].trim(),''));i++;continue}                 // one-line ```code```
    if((m=/^\s*(```|~~~)\s*([\w+#.-]*)[^\n]*$/.exec(ln))){                                                      // fenced block (also while still streaming)
      flush();const fence=m[1],lang=m[2],buf=[],close=new RegExp('^\\s*'+fence+'\\s*$');i++;
      while(i<L.length&&!close.test(L[i])){buf.push(L[i]);i++}i++;out.push(cbox(buf.join('\n'),lang));continue}
    if(/^\s*$/.test(ln)){flush();i++;continue}
    if((m=/^\s{0,3}(#{1,6})\s+(.+?)\s*#*\s*$/.exec(ln))){flush();const h='h'+Math.min(m[1].length+1,6);out.push('<'+h+'>'+inlineMd(m[2])+'</'+h+'>');i++;continue}
    if(/^\s{0,3}([-*_])(\s*\1){2,}\s*$/.test(ln)){flush();out.push('<hr>');i++;continue}
    if(/^\s{0,3}>/.test(ln)){flush();const b=[];while(i<L.length&&/^\s{0,3}>/.test(L[i])){b.push(L[i].replace(/^\s{0,3}>\s?/,''));i++}out.push('<blockquote>'+fmtTx(b.join('\n'))+'</blockquote>');continue}
    if(ln.includes('|')&&i+1<L.length&&/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(L[i+1])&&L[i+1].includes('-')){
      flush();const head=cells(ln),al=cells(L[i+1]).map(c=>/^:-+:$/.test(c)?'center':/-+:$/.test(c)?'right':''),rows=[];i+=2;
      while(i<L.length&&L[i].includes('|')&&!/^\s*$/.test(L[i])){rows.push(cells(L[i]));i++}
      const cell=(t,c,k)=>'<'+t+(al[k]?' style="text-align:'+al[k]+'"':'')+'>'+inlineMd(c)+'</'+t+'>';
      out.push('<div class="tbl"><table><thead><tr>'+head.map((c,k)=>cell('th',c,k)).join('')+'</tr></thead><tbody>'+rows.map(r=>'<tr>'+head.map((_,k)=>cell('td',r[k]??'',k)).join('')+'</tr>').join('')+'</tbody></table></div>');continue}
    if(LI.test(ln)){
      flush();let html='';const st=[];
      while(i<L.length){
        const mm=LI.exec(L[i]);
        if(!mm){if(/^\s*$/.test(L[i])&&i+1<L.length&&LI.test(L[i+1])){i++;continue}break}
        const ind=mm[1].replace(/\t/g,'    ').length,tag=/^\d/.test(mm[2])?'ol':'ul';
        while(st.length&&ind<st[st.length-1].ind)html+='</li></'+st.pop().tag+'>';
        if(!st.length||ind>st[st.length-1].ind){html+='<'+tag+'><li>';st.push({ind,tag})}
        else if(st[st.length-1].tag!==tag){html+='</li></'+st.pop().tag+'><'+tag+'><li>';st.push({ind,tag})}
        else html+='</li><li>';
        html+=inlineMd(mm[3]);i++}
      while(st.length)html+='</li></'+st.pop().tag+'>';
      out.push(html);continue}
    if(/^\s*\$\s+\S/.test(ln)){flush();const b=[];while(i<L.length&&/^\s*\$\s+\S/.test(L[i])){b.push(L[i].replace(/^\s*\$\s+/,''));i++}out.push(cbox(b.join('\n'),'shell'));continue}
    para.push(ln);i++}
  flush();return out.join('');
}
function inlineMd(t){
  t=esc(t);const codes=[];
  t=t.replace(/`([^`\n]+)`/g,(_,c)=>{codes.push(c);return '\0'+(codes.length-1)+'\0'});
  t=t.replace(/\*\*([^*\n]+?)\*\*/g,'<strong>$1</strong>').replace(/__([^_\n]+?)__/g,'<strong>$1</strong>');
  t=t.replace(/(^|[^*\w])\*([^*\s][^*\n]*?)\*(?!\*)/g,'$1<em>$2</em>');
  t=t.replace(/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+|mailto:[^\s)]+)\)/g,'<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
  return t.replace(/\0(\d+)\0/g,(_,n)=>'<code class="ic">'+codes[n]+'</code>');
}

/* ---- Usage monitor: live tokens, limits and estimated cost ---- */
const USAFTER=/^(step|image|test|video_start)$/;
let US=null,usSkew=0,usLive=true,usT=null,usSoonT=null,usAt=0,BUD={};try{BUD=JSON.parse(localStorage.getItem('tri_budget')||'{}')||{}}catch(e){}
const nowS=()=>Date.now()/1000+usSkew;
const fmtN=n=>{n=+n||0;return n>=1e6?(n/1e6).toFixed(n>=1e7?0:1)+'M':n>=1e3?(n/1e3).toFixed(n>=1e4?0:1)+'k':String(Math.round(n))};
const fmtC=c=>c>0?(c<0.01?'<$0.01':'$'+c.toFixed(2)):'$0';
const agoS=t=>{if(!t)return 'never';const s=Math.max(0,Math.round(nowS()-t));return s<5?'just now':s<60?s+'s ago':s<3600?Math.round(s/60)+'m ago':s<86400?Math.round(s/3600)+'h ago':Math.round(s/86400)+'d ago'};
const relReset=v=>{v=String(v||'');if(!v)return '';if(/^\d{4}-\d\d-\d\dT/.test(v)){const s=Math.round(Date.parse(v)/1000-nowS());return s<=0?'resets now':'resets in '+(s<60?s+'s':s<3600?Math.round(s/60)+'m':Math.round(s/3600)+'h')}return 'resets in '+(/^\d+$/.test(v)?v+'s':v)};
async function uapi(a,body){if(DEMO)return DEMOAPI(a,body);const r=await fetch('?api='+a,{method:body?'POST':'GET',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:body?JSON.stringify(body):undefined});const j=await r.json();if(!r.ok)throw new Error(j.error||'Request failed');return j}
function applyUS(j){if(!j||!j.p)return;US=j;usSkew=j.now-Date.now()/1000;usAt=Date.now();drawUsage()}
async function usageRefresh(){try{applyUS(await uapi('usage'))}catch(e){}}
async function usAuto(){try{if(!HAS.openrouter||!US)return;const x=US.p.openrouter.extra;if(x&&nowS()-x.at<300)return;const r=await uapi('usage_probe',{provider:'openrouter'});if(r&&r.snap)applyUS(r.snap)}catch(e){}}
function usageSoon(){clearTimeout(usSoonT);usSoonT=setTimeout(usageRefresh,250)}
function usLoop(){clearTimeout(usT);if(usLive&&!document.hidden)usageRefresh();usT=setTimeout(usLoop,$('dlg').open?3000:15000)}
const winList=r=>{const w=(r.rl&&r.rl.w)||{};return Object.keys(w).map(k=>{const x=w[k],l=parseFloat(x.limit),m=parseFloat(x.remaining);return {k,label:k.replace(/-/g,' '),limit:l,left:m,reset:x.reset,pct:l>0&&m>=0?Math.max(0,Math.min(100,m/l*100)):null}}).filter(x=>x.limit>0||x.left>=0)};
const sevOf=pct=>pct===null?0:pct<=5?2:pct<=20?1:0;
function sev(p,r){const b=+BUD[p]||0;let s=0;if(b>0)s=sevOf(Math.max(0,100-(r.today.in+r.today.out)/b*100));winList(r).forEach(x=>{s=Math.max(s,sevOf(x.pct))});return s}
const bcls=pct=>pct<=5?'b':pct<=20?'w':'';
function usStat(p,r){const e=r.last_err||'';
  if(!r.calls)return ['idle','Key connected','no calls yet, press the arrow to check'];
  if(!e)return ['ok','Working','last call succeeded'];
  if(/\b40[13]\b|invalid.{0,12}key|incorrect api key|unauthori/i.test(e))return ['bad','Key rejected','check the key in API keys'];
  if(errPlain(e,p)[0]==='low')return ['warn','Connected \u00b7 low credit','the key works, add credit at the provider'];
  if(/\b429\b|rate/i.test(e))return ['bad','Rate limited','','rate limit'];
  if(/\b404\b|not exist|unavailable/i.test(e))return ['warn','Model unavailable','pick another model in API keys'];
  if(/curl|connect/i.test(e))return ['bad','Cannot connect',errPlain(e,p)[1]];
  return ['warn','Last call failed','see details below']}
function usCard(p){const r=US.p[p],t=r.today,tot=t.in+t.out,b=+BUD[p]||0,ws=winList(r),ex=r.extra,mx=Math.max(1,...r.days.map(d=>d[1])),s=sev(p,r);
  let h=`<div class="us s${s}" data-up="${p}"><div class="ush"><b>${NAMES[p]}</b>${FREE[p]?'<small class="free">free</small>':''}<span class="usn">${fmtN(tot)} today</span><button type="button" class="kb" data-upr="${p}" aria-label="Refresh ${NAMES[p]} limits" title="Refresh limits (${p==='openrouter'?'free':'uses a few tokens'})"><i class="bi bi-arrow-repeat"></i></button></div>`;
  const st=usStat(p,r);h+=st[3]?`<div class="uw lim"><span>${st[3]}</span><div class="ubar"><i class="b" style="width:100%"></i></div><em class="e">reached</em></div>`:`<div class="ust ${st[0]}"><b>${st[1]}</b><span>${st[2]}</span></div>`;
  h+=`<div class="usm">in ${fmtN(t.in)} · out ${fmtN(t.out)} · ${t.c} call${t.c===1?'':'s'}${t.e?' · <span class="e">'+t.e+' failed</span>':''} · all time ${fmtN(r.in+r.out)}${r.price[0]+r.price[1]>0?' · est '+fmtC(r.cost_today)+' today':''}</div>`;
  h+=`<div class="usb"><label>Daily budget<input type="number" min="0" step="1000" class="ubud" data-b="${p}" value="${b||''}" placeholder="tokens" inputmode="numeric" aria-label="${NAMES[p]} daily token budget"></label>`;
  if(b>0){const left=Math.max(0,b-tot),pc=left/b*100,hit=left<=0;h+=`<div class="ubar" title="${tot.toLocaleString()} of ${b.toLocaleString()} used"><i class="${hit?'b':bcls(pc)}" style="width:${hit?100:pc}%"></i></div><span>${hit?'<span class="e">reached</span>':fmtN(left)+' left'}</span>`}
  h+='</div>';
  ws.forEach(x=>{const hit=x.limit>0&&x.left<=0&&x.left>=0;h+=`<div class="uw"><span title="${esc(x.k)}">${esc(x.label)}</span><div class="ubar">${x.pct===null?'':`<i class="${hit?'b':bcls(x.pct)}" style="width:${hit?100:x.pct}%"></i>`}</div><em${hit?' class="e"':''}>${hit?'reached':(x.left>=0?fmtN(x.left):'?')+' / '+fmtN(x.limit)}</em>${x.reset&&!hit?`<small>${relReset(x.reset)}</small>`:''}</div>`});
  if(ex){if(ex.credits!=null){const left=Math.max(0,ex.credits-(ex.spent||0)),pc=ex.credits>0?left/ex.credits*100:0;h+=`<div class="uw"><span>balance</span><div class="ubar"><i class="${bcls(pc)}" style="width:${pc}%"></i></div><em>$${left.toFixed(2)} / $${(+ex.credits).toFixed(2)}</em><small>checked ${agoS(ex.at)}</small></div>`}
    else h+=`<div class="usm">Credits: used ${ex.used!=null?'$'+(+ex.used).toFixed(2):'?'}${ex.limit!=null?' of $'+(+ex.limit).toFixed(2)+' ('+(ex.left!=null?'$'+(+ex.left).toFixed(2)+' left':'')+')':' (no spending limit)'}${ex.free?' · free tier':''}</div>`}
  h+=`<div class="usd" title="Tokens per day, last 7 days">${r.days.map(d=>`<i style="height:${Math.max(6,d[1]/mx*100)}%" title="${d[0]}: ${d[1].toLocaleString()} tokens"></i>`).join('')}</div>`;
  h+=`<div class="usf">${r.calls?'last call '+agoS(r.last_at)+(r.last_model?' · '+esc(r.last_model):''):'no calls yet'}${r.rl?' · limits as of '+agoS(r.rl.at):(r.calls?' · no limit headers from this provider':'')}${r.last_err?'<br><span class="e" style="'+(errPlain(r.last_err,p)[0]==='low'?'color:var(--warn)':'')+'" title="'+esc(r.last_err)+'">'+esc(errPlain(r.last_err,p)[1])+'</span>':''}</div></div>`;
  return h}
function drawUsage(force){if(!US)return;const T=US.tot,ps=Object.keys(US.p),tk=T.in+T.out;
  $('tokn').textContent=fmtN(tk);
  const act=ps.filter(p=>HAS[p]||(NOKEY[p]&&US.p[p].calls));let worst=0;act.forEach(p=>{worst=Math.max(worst,sev(p,US.p[p]))});
  $('tokchip').className='tokchip'+(worst===2?' bad':worst===1?' warn':'');$('tokchip').title='Tokens today: '+tk.toLocaleString()+' · '+T.calls+' calls. Tap for details';
  const tl=(a,b,c)=>`<div class="ustile"><small>${a}</small><b>${b}</b><span>${c}</span></div>`;
  $('ustiles').innerHTML=tl('Tokens today',fmtN(tk),'in '+fmtN(T.in)+' · out '+fmtN(T.out))+tl('Calls today',T.calls,T.err?T.err+' failed':'no errors')+tl('Last 7 days',fmtN(T.week),'tokens')+tl('Est. cost today',fmtC(T.cost),'all time '+fmtC(T.tcost));
  checkAlerts();drawChart(false);
  const ae=document.activeElement;if(!force&&ae&&ae.classList&&ae.classList.contains('ubud'))return;
  const fl=USF==='today'?act.filter(p=>US.p[p].today.in+US.p[p].today.out>0):USF==='alerts'?act.filter(p=>sev(p,US.p[p])>0):act;
  const order=fl.sort((a,b)=>(US.p[b].today.in+US.p[b].today.out)-(US.p[a].today.in+US.p[a].today.out));
  $('uslist').innerHTML=order.length?order.map(usCard).join(''):'<div class="none">'+(USF==='all'?'No API key connected yet. Add one in the API keys tab and its usage will show here.':USF==='today'?'Nothing used today.':'No alerts. Everything has room left.')+'</div>';
  $('uslog').innerHTML=US.log.length?US.log.map(x=>`<div class="ul"><small>${new Date(x.t*1000).toLocaleTimeString()}</small><b>${NAMES[x.p]||x.p}</b><small>${esc(x.m||'')}</small><em>${x.ok?fmtN(x.in)+' → '+fmtN(x.out):'<span class="e">failed '+x.code+'</span>'}</em><small>${x.ms} ms</small></div>`).join(''):'<p class="note">No calls recorded yet.</p>'}
function usLabel(){const l=$('uslive');l.className='live'+(usLive?' on':'');l.textContent=usLive?(usAt?'Live · updated '+Math.max(0,Math.round((Date.now()-usAt)/1000))+'s ago':'Live'):'Paused';$('uspause').innerHTML=usLive?'<i class="bi bi-pause-fill"></i> Pause live':'<i class="bi bi-play-fill"></i> Resume live'}
setInterval(usLabel,1000);
$('usref').onclick=async()=>{await usageRefresh();toast('Usage refreshed')};
$('uspause').onclick=()=>{usLive=!usLive;usLabel();if(usLive)usLoop()};
$('usreset').onclick=async()=>{if(!confirm('Clear all recorded usage?'))return;try{applyUS(await uapi('usage_reset',{}));toast('Usage cleared')}catch(e){toast(e.message)}};
$('uslist').addEventListener('click',async e=>{const b=e.target.closest('[data-upr]');if(!b||b.disabled)return;const p=b.dataset.upr;b.disabled=true;b.classList.add('spin');
  try{const r=await uapi('usage_probe',{provider:p});applyUS(r.snap);toast(r.ok?NAMES[p]+' limits refreshed':NAMES[p]+': '+testLine(r,p).text)}catch(err){toast(err.message)}
  b.disabled=false;b.classList.remove('spin')});
$('uslist').addEventListener('change',e=>{const i=e.target.closest('.ubud');if(!i)return;BUD[i.dataset.b]=Math.max(0,parseInt(i.value,10)||0);try{localStorage.setItem('tri_budget',JSON.stringify(BUD))}catch(x){}FIRED={};saveUA();drawUsage(true)});
$('tokchip').onclick=()=>openDlg('usage');
document.addEventListener('visibilitychange',()=>{if(!document.hidden&&usLive)usLoop()});

/* ---- Usage chart (line chart with range, legend toggles and a touch/hover tooltip) ---- */
const PCOL={groq:'#f97316',github:'#a371f7',openrouter:'#22d3ee',cerebras:'#f43f5e',mistral:'#eab308',ollama:'#84cc16',gemini:'#4f8cff',grok:'#94a3b8',claude:'#e08a5b',openai:'#10b981',codex:'#14b8a6'};
let CH={range:'7d',hide:[]};try{Object.assign(CH,JSON.parse(localStorage.getItem('tri_chart')||'{}'))}catch(e){}
if(!['24h','7d','30d'].includes(CH.range))CH.range='7d';if(!Array.isArray(CH.hide))CH.hide=[];
let chSig='',chHover=false;
const saveCH=()=>{try{localStorage.setItem('tri_chart',JSON.stringify(CH))}catch(e){}};
function niceCeil(v){if(v<=0)return 1;const e=Math.pow(10,Math.floor(Math.log10(v))),m=v/e;return ([1,1.2,1.5,2,2.5,3,4,5,6,8,10].find(q=>m<=q+1e-9)||10)*e}
function chLabel(pt,full){const R=CH.range;if(R==='24h'){const d=new Date(pt*1000);return full?d.toLocaleString([],{weekday:'short',hour:'numeric'}):d.toLocaleTimeString([],{hour:'numeric'})}
  const [y,m,dd]=String(pt).split('-').map(Number),d=new Date(y,m-1,dd);return d.toLocaleDateString([],full?{weekday:'short',month:'short',day:'numeric'}:R==='7d'?{weekday:'short'}:{month:'short',day:'numeric'})}
function chData(){const R=CH.range,ids=Object.keys(US.p),sl=a=>R==='24h'?a.h24:R==='7d'?a.d30.slice(-7):a.d30,base=sl(US.p[ids[0]]),pts=base.map(x=>x[0]);
  const series=ids.map(p=>{const a=sl(US.p[p]),vals=a.map(x=>x[1]+x[2]);return {id:p,name:NAMES[p],color:PCOL[p]||'#8b949e',vals,sum:vals.reduce((t,v)=>t+v,0),inn:a.reduce((t,x)=>t+x[1],0),out:a.reduce((t,x)=>t+x[2],0)}}).filter(x=>x.sum>0).sort((a,b)=>b.sum-a.sum);
  const total=pts.map((_,i)=>series.reduce((t,x)=>t+x.vals[i],0));return {pts,series,total}}
function drawChart(force){if(!US||!$('ucplot'))return;const box=$('ucplot'),W=box.clientWidth;if(!W)return;
  const d=chData(),sig=[CH.range,W,CH.hide.join(),JSON.stringify(d.series.map(x=>x.vals)),JSON.stringify(BUD)].join('|');
  if(!force&&(sig===chSig||chHover))return;const animate=force||!chSig||chSig.split('|')[0]!==CH.range;chSig=sig;
  const R=CH.range,n=d.pts.length,vis=d.series.filter(x=>!CH.hide.includes(x.id)),showTot=!CH.hide.includes('_total'),sumAll=d.total.reduce((a,b)=>a+b,0);
  /* summary numbers */
  const mx=Math.max(...d.total),pk=d.total.indexOf(mx),per=R==='24h'?'hour':'day',top=d.series[0],inAll=d.series.reduce((a,x)=>a+x.inn,0),outAll=d.series.reduce((a,x)=>a+x.out,0);
  const st=(a,b,c)=>`<div class="ucs"><small>${a}</small><b>${b}</b><span>${c}</span></div>`;
  $('ucstats').innerHTML=st('Total',fmtN(sumAll),'in '+fmtN(inAll)+' · out '+fmtN(outAll))+st('Peak '+per,fmtN(mx),mx>0?chLabel(d.pts[pk],true):'no usage')+st('Average / '+per,fmtN(sumAll/n),'over '+n+' '+per+'s')+st('Top provider',top?top.name:'none',top?Math.round(top.sum/sumAll*100)+'% of tokens':'no usage');
  $('ucleg').innerHTML=(d.series.length?`<button type="button" class="ulg${showTot?'':' off'}" data-id="_total" style="--c:var(--ink)" aria-pressed="${showTot}"><i></i>Total</button>`:'')+d.series.map(x=>`<button type="button" class="ulg${CH.hide.includes(x.id)?' off':''}" data-id="${x.id}" style="--c:${x.color}" aria-pressed="${!CH.hide.includes(x.id)}"><i></i>${esc(x.name)} <small>${fmtN(x.sum)}</small></button>`).join('');
  if(!d.series.length){box.innerHTML='<div class="ucc-empty">No usage in this range yet.<br>Send a message and the lines will appear.</div>';$('ucnote').textContent='';return}
  /* geometry */
  const H=210,L=40,Rr=10,T=10,B=24,iw=W-L-Rr,ih=H-T-B,X=i=>L+iw*(n===1?.5:i/(n-1));
  const buds=R==='24h'?[]:vis.filter(x=>+BUD[x.id]>0).map(x=>({c:x.color,v:+BUD[x.id]}));
  let dm=Math.max(1,...vis.flatMap(x=>x.vals),showTot?mx:0);const bshow=buds.filter(b=>b.v<=dm*1.6);dm=Math.max(dm,...bshow.map(b=>b.v));
  const yM=niceCeil(dm*1.04),Y=v=>T+ih-ih*(v/yM);
  const P=v=>{const p=v.map((q,i)=>[X(i),Y(q)]),k=p.length,f=a=>a.map(z=>z.toFixed(1)).join(',');if(k<2)return 'M'+f(p[0]);
    const dx=[],m=[],t=[];for(let i=0;i<k-1;i++){dx[i]=p[i+1][0]-p[i][0];m[i]=(p[i+1][1]-p[i][1])/dx[i]}
    t[0]=m[0];for(let i=1;i<k-1;i++)t[i]=m[i-1]*m[i]<=0?0:(m[i-1]+m[i])/2;t[k-1]=m[k-2];
    for(let i=0;i<k-1;i++){if(m[i]===0){t[i]=0;t[i+1]=0}else{const a=t[i]/m[i],b=t[i+1]/m[i],q=a*a+b*b;if(q>9){const r=3/Math.sqrt(q);t[i]=r*a*m[i];t[i+1]=r*b*m[i]}}}
    let o='M'+f(p[0]);for(let i=0;i<k-1;i++)o+=' C'+f([p[i][0]+dx[i]/3,p[i][1]+t[i]*dx[i]/3])+' '+f([p[i+1][0]-dx[i]/3,p[i+1][1]-t[i+1]*dx[i]/3])+' '+f(p[i+1]);return o};
  let g='';for(let k=0;k<=4;k++){const v=yM*k/4,y=Y(v);g+=`<line class="gl" x1="${L}" x2="${W-Rr}" y1="${y}" y2="${y}"/><text class="ax" x="${L-6}" y="${y+3.5}" text-anchor="end">${fmtN(v)}</text>`}
  const every=R==='24h'?4:R==='7d'?1:6;for(let i=0;i<n;i++)if((n-1-i)%every===0)g+=`<text class="ax" x="${X(i)}" y="${H-6}" text-anchor="${i===0?'start':i===n-1?'end':'middle'}">${chLabel(d.pts[i])}</text>`;
  bshow.forEach(b=>{g+=`<line class="bud" x1="${L}" x2="${W-Rr}" y1="${Y(b.v)}" y2="${Y(b.v)}" stroke="${b.c}"/>`});
  let lines='';if(showTot){lines+=`<path class="ar" d="${P(d.total)} L${X(n-1)},${T+ih} L${X(0)},${T+ih} Z" fill="url(#cgr)" stroke="none"/><path class="ln tot" pathLength="1" d="${P(d.total)}"/>`}
  vis.forEach(x=>{lines+=`<path class="ln" pathLength="1" d="${P(x.vals)}" stroke="${x.color}"/>`;if(n<=8)x.vals.forEach((v,i)=>{lines+=`<circle cx="${X(i)}" cy="${Y(v)}" r="2.6" fill="${x.color}"/>`})});
  const dots=vis.map(x=>`<circle class="cd" data-s="${x.id}" r="4" fill="${x.color}" style="display:none"/>`).join('')+(showTot?'<circle class="cd" data-s="_total" r="4" fill="var(--ink)" style="display:none"/>':'');
  box.innerHTML=`<svg viewBox="0 0 ${W} ${H}" class="${animate?'draw':''}" role="img" aria-label="Token usage over time"><defs><linearGradient id="cgr" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="var(--blue)" stop-opacity=".28"/><stop offset="1" stop-color="var(--blue)" stop-opacity="0"/></linearGradient></defs>${g}${lines}<line class="cx" id="chx" y1="${T}" y2="${T+ih}" style="display:none"/>${dots}<rect id="chhit" x="${L}" y="${T}" width="${iw}" height="${ih}" fill="transparent"/></svg><div class="ustip" id="ustip"></div>`;
  $('ucnote').textContent=bshow.length?'Dashed lines are your daily budgets.':(buds.length?'A daily budget is above the top of the chart, so it is not drawn.':'');
  /* tooltip */
  const tip=$('ustip'),cx=$('chx'),svg=box.querySelector('svg'),hit=$('chhit');
  const show=(ev)=>{const r=svg.getBoundingClientRect(),px=(ev.clientX-r.left)*(W/r.width);let i=n===1?0:Math.round((px-L)/iw*(n-1));i=Math.max(0,Math.min(n-1,i));const x=X(i);
    cx.setAttribute('x1',x);cx.setAttribute('x2',x);cx.style.display='';
    box.querySelectorAll('.cd').forEach(c=>{const id=c.dataset.s,v=id==='_total'?d.total[i]:vis.find(q=>q.id===id).vals[i];c.setAttribute('cx',x);c.setAttribute('cy',Y(v));c.style.display=''});
    const rows=vis.map(q=>({q,v:q.vals[i]})).sort((a,b)=>b.v-a.v).filter(z=>z.v>0);
    tip.innerHTML='<b>'+chLabel(d.pts[i],true)+'</b>'+(rows.length?rows.map(z=>`<div><i style="background:${z.q.color}"></i>${esc(z.q.name)}<em>${z.v.toLocaleString()}</em></div>`).join(''):'<div>No usage</div>')+(showTot?`<div class="t"><i style="background:var(--ink)"></i>Total<em>${d.total[i].toLocaleString()}</em></div>`:'');
    const px2=x*(r.width/W),tw=tip.offsetWidth;tip.style.left=Math.max(2,Math.min(r.width-tw-2,px2>r.width/2?px2-tw-12:px2+12))+'px';tip.classList.add('on')};
  const hide=()=>{chHover=false;cx.style.display='none';box.querySelectorAll('.cd').forEach(c=>c.style.display='none');tip.classList.remove('on');drawChart(false)};
  hit.addEventListener('pointerenter',()=>{chHover=true});hit.addEventListener('pointermove',e=>{chHover=true;show(e)});hit.addEventListener('pointerdown',e=>{chHover=true;show(e)});hit.addEventListener('pointerleave',hide);hit.addEventListener('pointercancel',hide)}
$('ucleg').addEventListener('click',e=>{const b=e.target.closest('.ulg');if(!b)return;const id=b.dataset.id,i=CH.hide.indexOf(id);if(i>=0)CH.hide.splice(i,1);else CH.hide.push(id);saveCH();drawChart(true)});
$('usrng').addEventListener('click',e=>{const b=e.target.closest('[data-r]');if(!b||b.dataset.r===CH.range)return;CH.range=b.dataset.r;saveCH();document.querySelectorAll('#usrng button').forEach(x=>x.classList.toggle('on',x===b));moveThumb($('usrng'),b,false);chHover=false;drawChart(true)});
document.querySelectorAll('#usrng button').forEach(x=>x.classList.toggle('on',x.dataset.r===CH.range));
window.addEventListener('resize',()=>drawChart(true));

/* ---- Pop-up alerts when a budget or rate limit is nearly used up ---- */
let UA={on:true,thr:90},FIRED={};try{Object.assign(UA,JSON.parse(localStorage.getItem('tri_ualert')||'{}'));FIRED=JSON.parse(localStorage.getItem('tri_fired')||'{}')||{}}catch(e){}
if(![80,90,95].includes(+UA.thr))UA.thr=90;UA.thr=+UA.thr;
$('ualon').checked=!!UA.on;$('ualthr').value=String(UA.thr);
const saveUA=()=>{try{localStorage.setItem('tri_ualert',JSON.stringify(UA));localStorage.setItem('tri_fired',JSON.stringify(FIRED))}catch(e){}};
$('ualon').onchange=e=>{UA.on=e.target.checked;saveUA();if(UA.on)checkAlerts();else $('usalerts').querySelectorAll('.usal').forEach(closeAlert)};
$('ualthr').onchange=e=>{UA.thr=+e.target.value;saveUA();checkAlerts()};
const capF=t=>t.charAt(0).toUpperCase()+t.slice(1);
function alertItems(){const o=[];Object.keys(US.p).forEach(p=>{const r=US.p[p];if(!(r.calls||HAS[p]))return;const b=+BUD[p]||0,tot=r.today.in+r.today.out;
  if(b>0)o.push({p,kind:'bud',pct:tot/b*100,what:'daily budget',detail:'Daily budget: '+tot.toLocaleString()+' of '+b.toLocaleString()+' tokens used'+(tot>=b?'.':' ('+(b-tot).toLocaleString()+' left).')});
  if(r.rl&&nowS()-r.rl.at<900)winList(r).forEach(x=>{if(x.pct!==null)o.push({p,kind:'win:'+x.k,pct:100-x.pct,what:x.label,detail:capF(x.label)+' limit: '+fmtN(x.left)+' of '+fmtN(x.limit)+' left'+(x.reset?' ('+relReset(x.reset)+').':'.')})})});return o}
function checkAlerts(){if(!UA.on||!US)return;const now=Date.now(),day=new Date().toDateString();let ch=false;
  alertItems().forEach(it=>{const k1=it.p+'|'+it.kind+'|'+UA.thr,k2=it.p+'|'+it.kind+'|100';
    if(it.pct<UA.thr-10){if(FIRED[k1]||FIRED[k2]){delete FIRED[k1];delete FIRED[k2];ch=true}return}
    const lvl=it.pct>=100?100:it.pct>=UA.thr?UA.thr:0;if(!lvl)return;const key=lvl===100?k2:k1,f=FIRED[key];
    if(!f||(it.kind==='bud'?new Date(f).toDateString()!==day:now-f>600000)){FIRED[key]=now;ch=true;showAlert(it,lvl)}});
  if(ch)saveUA()}
function closeAlert(el){if(!el||el.classList.contains('out'))return;el.classList.add('out');setTimeout(()=>{el.remove();const h=$('usalerts');if(!h.children.length){try{h.hidePopover()}catch(e){}}},260)}
function alertsToTop(){const h=$('usalerts');try{if(h.matches(':popover-open'))h.hidePopover();h.showPopover()}catch(e){h.style.display='flex'}}
function showAlert(it,lvl){const h=$('usalerts'),crit=lvl>=100,pc=Math.min(100,it.pct),el=document.createElement('div');
  el.className='usal'+(crit?' crit':'');el.setAttribute('role','alert');el.dataset.p=it.p;
  el.innerHTML=`<i class="bi ${crit?'bi-x-octagon-fill':'bi-exclamation-triangle-fill'}" aria-hidden="true"></i><div><b>${esc(NAMES[it.p])} ${crit?'limit reached':'usage is at '+Math.floor(it.pct)+'%'}</b><span class="d">${esc(it.detail)}</span><div class="ubar"><i class="${crit?'b':'w'}" style="width:${pc}%"></i></div></div><button type="button" class="x" aria-label="Dismiss"><i class="bi bi-x-lg"></i></button><button type="button" class="mini go">View usage</button>`;
  el.querySelector('.x').onclick=()=>closeAlert(el);
  el.querySelector('.go').onclick=()=>{closeAlert(el);openDlg('usage');setTimeout(()=>{const row=document.querySelector('[data-up="'+it.p+'"]');if(row){row.scrollIntoView({behavior:'smooth',block:'center'});row.classList.remove('flash');void row.offsetWidth;row.classList.add('flash')}},420)};
  [...h.querySelectorAll('.usal')].slice(0,-2).forEach(closeAlert);h.appendChild(el);alertsToTop();
  if(!crit)setTimeout(()=>closeAlert(el),20000);try{navigator.vibrate&&navigator.vibrate(crit?[120,60,120]:90)}catch(e){}}
$('dlg').addEventListener('transitionend',e=>{if(e.target===$('dlg')&&$('dlg').open&&$('usalerts').children.length)alertsToTop()});
usLabel();usLoop();
/* ---- Settings tabs and usage filter ---- */
let USF='all',DTAB='routing';try{DTAB=localStorage.getItem('tri_tab')||'routing'}catch(e){}
if(!['routing','models','keys','usage','backup','guide'].includes(DTAB))DTAB='routing';
const DTABS=['profiles','routing','models','keys','usage','prefs','backup','guide'];
function moveThumb(box,btn,instant){const t=box.querySelector('.thumb');if(!t||!btn||!btn.offsetWidth)return;
  const first=!t.dataset.ready;if(instant||first)t.classList.add('nt');
  t.style.width=btn.offsetWidth+'px';t.style.transform='translateX('+btn.offsetLeft+'px)';
  if(instant||first){void t.offsetWidth;t.classList.remove('nt');t.dataset.ready='1'}}
function placeThumbs(instant){moveThumb($('usrng'),$('usrng').querySelector('.on'),instant);moveThumb($('dtabs'),$('dtabs').querySelector('[aria-selected=true]'),instant);moveThumb($('usflt'),$('usflt').querySelector('.on'),instant)}
/* Configuration (routing, models, API keys, guide) and Analytics (usage) are two separate views of the same panel */
function openDlg(m){const d=$('dlg');d.dataset.mode=m;document.body.classList.remove('showside');document.querySelectorAll('#dtabs .dt').forEach(b=>{b.hidden=m==='usage'?b.dataset.t!=='usage':b.dataset.t==='usage'});d.setAttribute('aria-label',m==='usage'?'Analytics':'Configuration');if(!d.open)d.showModal();dtab(m==='usage'?'usage':(DTAB==='usage'?'routing':DTAB));placeThumbs(true);d.dataset.view=(m==='config'&&innerWidth<=700)?'home':'page';setDT();if(d.dataset.view==='home')d.scrollTo({top:0})}
function setDT(){const d=$('dlg'),h=d.dataset.view==='home',T={profiles:'Profiles',routing:'Routing',models:'AI models',keys:'API keys',usage:'Usage',prefs:'Preferences',backup:'Access backup',guide:'Setup guide'};$('dtitle').textContent=h?'Settings':(T[DTAB]||'Settings')}
function dtab(n){const prev=DTAB,was=DTABS.indexOf(prev),dir=DTABS.indexOf(n)>=was?'tin-r':'tin-l';DTAB=n;$('dlg').dataset.view='page';setDT();try{localStorage.setItem('tri_tab',n)}catch(e){}
  document.querySelectorAll('#dlg [data-tab]').forEach(c=>{const show=c.dataset.tab===n;if(show&&c.hidden&&prev!==n&&$('dlg').open){c.classList.remove('tin-r','tin-l');void c.offsetWidth;c.classList.add(dir);c.addEventListener('animationend',()=>c.classList.remove('tin-r','tin-l'),{once:true})}c.hidden=!show});
  document.querySelectorAll('#dtabs .dt').forEach(b=>{const on=b.dataset.t===n;b.setAttribute('aria-selected',on);b.tabIndex=on?0:-1;if(on&&$('dlg').open)b.scrollIntoView({block:'nearest',inline:'center',behavior:'smooth'})});
  if($('dlg').open){placeThumbs(false);$('dlg').scrollTo({top:0,behavior:'smooth'})}
  if(n==='usage'){usageRefresh().then(usAuto);drawChart(true)}
  if(n==='backup')abStatus()}
/* ---- Access backup ---- */
const AB_NAMES={pipeline_runs:'Runs',agent_trace_logs:'Agent steps',usage_log:'Usage log'};
async function abStatus(){const T=$('abtiles'),N=$('abnote');
  try{const j=await api('access_status');
    T.innerHTML=Object.keys(AB_NAMES).map(k=>`<div class="ustile"><small>${AB_NAMES[k]}</small><b>${fmtN(j.counts[k]||0)}</b><span>rows</span></div>`).join('');
    $('abdb').disabled=!j.com;$('abkit').disabled=!j.zip;
    N.textContent=(j.db?'':'MySQL is not running: only the usage log can be backed up right now. ')+(j.com?'Direct .accdb is available on this server.':'Direct .accdb is not available on this server ('+j.os+'): use the Access kit.')+(j.zip?'':' The kit needs extension=zip in php.ini.')}
  catch(e){N.textContent='Could not read the backup status: '+e.message}}
async function abGet(mode){if(DEMO)return toast('Demo: the PHP server creates the backup');const b=$(mode==='accdb'?'abdb':'abkit');b.disabled=true;
  try{const r=await fetch('?api=access_backup',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:JSON.stringify({mode})});
    if(!r.ok){let m='Backup failed';try{m=(await r.json()).error||m}catch(e){}throw new Error(m)}
    const nm=(/filename="([^"]+)"/.exec(r.headers.get('Content-Disposition')||'')||[])[1]||('ai-lab-access-'+mode);
    const u=URL.createObjectURL(await r.blob()),a=document.createElement('a');a.href=u;a.download=nm;a.click();setTimeout(()=>URL.revokeObjectURL(u),2000);toast('Backup downloaded')}
  catch(e){toast(e.message)}
  abStatus()}
$('abdb').onclick=()=>abGet('accdb');$('abkit').onclick=()=>abGet('kit');
$('shome').addEventListener('click',e=>{const b=e.target.closest('[data-go]');if(!b)return;const g=b.dataset.go;dtab(g)});
$('dback').onclick=()=>{const d=$('dlg');if(d.dataset.mode==='config'&&innerWidth<=700&&d.dataset.view==='page'){d.dataset.view='home';setDT();d.scrollTo({top:0})}else $('dclose').click()};
$('dtabs').addEventListener('click',e=>{const b=e.target.closest('.dt');if(b&&b.dataset.t!==DTAB)dtab(b.dataset.t)});
let usFT=null;
$('usflt').addEventListener('click',e=>{const b=e.target.closest('[data-f]');if(!b||b.dataset.f===USF)return;USF=b.dataset.f;
  document.querySelectorAll('#usflt button').forEach(x=>x.classList.toggle('on',x===b));moveThumb($('usflt'),b,false);
  const L=$('uslist');clearTimeout(usFT);L.classList.add('out');L.classList.remove('anim');
  usFT=setTimeout(()=>{drawUsage(true);L.classList.remove('out');[...L.children].forEach((c,i)=>c.style.setProperty('--i',i));void L.offsetWidth;L.classList.add('anim');setTimeout(()=>L.classList.remove('anim'),700)},140)});
window.addEventListener('resize',()=>placeThumbs(true));
$('dlg').addEventListener('transitionend',e=>{if(e.target===$('dlg')&&$('dlg').open)placeThumbs(true)});
dtab(DTAB);

function plan(mode){const s=[];if(mode!=='gemini')s.push(['frontend','openai']);if(mode!=='openai')s.push(['frontend','gemini']);s.push(['backend','claude'],['security','claude']);return s}
function drawPipe(steps,running){
  $('pipe').innerHTML=steps.map((s,i)=>{
    const done=!running||s.output!==undefined;const used=s.used||s.p;
    const b=!s.output&&s.output!==''?'<span class="badge">waiting</span>':s.status==='error'?'<span class="badge err">error</span>':s.failover_used?'<span class="badge fo">Failover <i class="bi bi-arrow-right"></i> '+(NAMES[s.used]||s.used)+'</span>':'<span class="badge ok">OK</span>';
    return `<button class="step a-${s.agent||s.a} ${i===sel?'sel':''} ${running&&s.output===undefined&&s.live?'run':''}" data-i="${i}"><span class="num">${IC[s.agent||s.a]}</span><span><b>${ROLE[s.agent||s.a]}</b><small>${NAMES[s.requested||s.p]}${s.model&&!s.failover_used?' · '+esc(mLabel(s.requested||s.p,s.model)):''}${s.failover_used?' <i class="bi bi-x-lg"></i> <i class="bi bi-arrow-right"></i> '+NAMES[s.used]:''}${s.ms?' · '+s.ms+' ms':''}</small></span>${b}</button>`}).join('');
  document.querySelectorAll('.step').forEach(el=>el.onclick=()=>{sel=+el.dataset.i;if(last){drawPipe(last.steps);drawInsp()}});
}
let lastReq={};
function handoff(){
  if(!last)return'Run the pipeline first.';
  const by=a=>last.steps.filter(s=>s.agent===a),txt=a=>(by(a).slice(-1)[0]||{}).output||'(none)';
  const used=last.steps.map(s=>`${ROLE[s.agent]}: ${NAMES[s.used]}${s.failover_used?' (failover from '+NAMES[s.requested]+')':''}`).join('; ');
  const fe=by('frontend').slice(-1)[0];
  return `# AI Lab by ASAS Development handoff\n\n- Feature prompt: ${lastReq.prompt}\n- Target stack: ${STK(lastReq.stack).label}\n- Run on: ${SRV(lastReq.server).label} (${SRV(lastReq.server).mode==='online'?'online':'localhost'})\n- Models used: ${used}\n- Failover used: ${last.failover_used?'yes':'no'}\n\n## Security findings\n${txt('security')}\n\n## Backend plan\n${txt('backend')}\n\n## Frontend\nGenerated HTML: ${fe&&fe.html?fe.html.length+' characters (see the live preview step output)':'none'}\n\n## Next steps for the receiving agent\nExtend the code above without losing context. Fix every security finding first.`}
function drawInsp(){if(!last)return;const s=last.steps[sel];if(!s)return;
  $('insp').textContent=tab==='hand'?handoff():tab==='out'?(s.output||'(empty)')+(s.error?'\n\n— '+s.error:''):JSON.stringify({run_id:last.run_id,status:last.status,failover_used:last.failover_used,step:{...s,output:(s.output||'').slice(0,160)+'…',html:undefined}},null,2)}
$('copy').onclick=async()=>{const t=handoff();try{await navigator.clipboard.writeText(t);toast('Handoff copied')}catch(e){tab='hand';drawInsp();$('copy').textContent='Select text above'}setTimeout(()=>$('copy').textContent='Copy handoff',1800)};
function drawTl(){const t=last.steps.reduce((a,s)=>a+s.ms,0);$('tl').innerHTML='<div class="tl">'+last.steps.map(s=>`<i class="${s.failover_used?'fo':''}" style="flex:${Math.max(s.ms,1)}" title="${ROLE[s.agent]} · ${NAMES[s.used]} · ${s.ms} ms"></i>`).join('')+`</div><p class="note">Total ${t} ms · ${last.failover_used?'Grok failover used (orange)':'no failover'}</p>`}
document.querySelectorAll('.tabs button').forEach(b=>b.onclick=()=>{tab=b.dataset.t;document.querySelectorAll('.tabs button').forEach(x=>x.classList.toggle('on',x===b));drawInsp()});
async function loadHist(){}

const GUIDE={
 groq:{n:'Groq (free, failover)',u:'https://console.groq.com/keys',k:'GROQ_API_KEY',m:'openai/gpt-oss-20b',s:['Sign up at console.groq.com with just an email. No credit card is needed.','Open API Keys, Create API Key and copy it.','Paste it in the Groq field in API configuration, or set <code>API_KEYS[\'groq\']</code> in <code>config.php</code>.','Leave <code>MODELS[\'groq\']</code> as is, or pick another free model Groq lists (e.g. <code>openai/gpt-oss-120b</code> or <code>qwen/qwen3.8-27b</code>). Older Llama names are enterprise-only.','Press Test connection. Groq is the default failover, so test it first.']},
 github:{n:'GitHub Models (free, Copilot-style)',u:'https://github.com/settings/personal-access-tokens',k:'GITHUB_TOKEN',m:'openai/gpt-4.1',s:['GitHub Copilot chat itself has no public API for other apps. GitHub Models is the free GitHub route to GPT-4.1, Llama, DeepSeek and more, using only your GitHub account.','Create a fine-grained personal access token and give it the <b>Models: read</b> permission.','Paste it in the GitHub Models field, or set <code>API_KEYS[\'github\']</code>.','Model names look like <code>publisher/model</code>, for example <code>openai/gpt-4.1</code>.','Press Test connection. Free use has rate limits.']},
 openrouter:{n:'OpenRouter (free models)',u:'https://openrouter.ai/keys',k:'OPENROUTER_API_KEY',m:'meta-llama/llama-3.3-70b-instruct:free',s:['Sign up at openrouter.ai (email or Google).','Open Keys, Create Key and copy it.','Paste it in the OpenRouter field, or set <code>API_KEYS[\'openrouter\']</code>.','Free models have names ending in <code>:free</code>. The free list changes, so check openrouter.ai/models.','Press Test connection. Free models have daily request limits.']},
 cerebras:{n:'Cerebras (free tier)',u:'https://cloud.cerebras.ai',k:'CEREBRAS_API_KEY',m:'gpt-oss-120b',s:['Create an account at cloud.cerebras.ai.','Open API Keys, create a key and copy it.','Paste it in the Cerebras field, or set <code>API_KEYS[\'cerebras\']</code>.','Set <code>MODELS[\'cerebras\']</code> to a model your dashboard lists.','Press Test connection.']},
 mistral:{n:'Mistral (free Experiment tier)',u:'https://console.mistral.ai/api-keys',k:'MISTRAL_API_KEY',m:'mistral-small-latest',s:['Sign up at console.mistral.ai and choose the free Experiment plan.','Open API Keys, create a key and copy it.','Paste it in the Mistral field, or set <code>API_KEYS[\'mistral\']</code>.','Set <code>MODELS[\'mistral\']</code> to a model you can use.','Press Test connection.']},
 ollama:{n:'Ollama (free, runs on your PC)',u:'https://ollama.com/download',k:'(none)',m:'llama3.1',s:['Install Ollama and start it.','Run <code>ollama pull llama3.1</code> in a terminal.','No API key is needed. If Ollama is on another machine, change its URL in <code>PROVIDERS</code> in <code>config.php</code>.','Set <code>MODELS[\'ollama\']</code> to the model you pulled.','Press Test connection. Local models are slower and weaker than cloud ones.']},
 codex:{n:'OpenAI Codex (paid)',u:'https://platform.openai.com/api-keys',k:'OPENAI_API_KEY',m:'gpt-5.1-codex',s:['Codex models have no free API tier. They use the same OpenAI API key and billing as ChatGPT.','Leave the Codex field empty to reuse your ChatGPT key, or paste a separate key.','Codex models only work through the Responses API, which this app already uses for Codex.','Set <code>MODELS[\'codex\']</code> to a Codex model your account lists, since names change.','Press Test connection.']},
 grok:{n:'xAI Grok (paid)',u:'https://console.x.ai',k:'XAI_API_KEY',m:'grok-4',s:['Sign in at the xAI console and add credits to your team.','Open API Keys, create a key and copy it (it is shown once).','Paste it in the Grok field in API configuration, or set <code>API_KEYS[\'grok\']</code> in <code>config.php</code>.','Set <code>MODELS[\'grok\']</code> to a model your console lists.','Press Test connection.']},
 claude:{n:'Anthropic Claude (Backend + Security)',u:'https://console.anthropic.com/settings/keys',k:'ANTHROPIC_API_KEY',m:'claude-sonnet-5-5',s:['Create an Anthropic Console account and add API credits (separate from a Claude chat plan).','Open Settings, API keys, create a key and copy it.','Paste it in the Claude field, or set <code>API_KEYS[\'claude\']</code>.','Set <code>MODELS[\'claude\']</code> to a current model name. The request needs the <code>anthropic-version: 2023-06-01</code> header, which is already set.','Press Test connection.']},
 openai:{n:'OpenAI ChatGPT (Frontend)',u:'https://platform.openai.com/api-keys',k:'OPENAI_API_KEY',m:'gpt-4o',s:['Sign in to the OpenAI platform and add billing credit (a ChatGPT subscription does not include API use).','Open API keys, Create new secret key, and copy it.','Paste it in the ChatGPT field, or set <code>API_KEYS[\'openai\']</code>.','Set <code>MODELS[\'openai\']</code> to a model your account can use.','Press Test connection.']},
 gemini:{n:'Google Gemini (free tier)',u:'https://aistudio.google.com/apikey',k:'GEMINI_API_KEY',m:'gemini-2.5-flash',s:['Open Google AI Studio and sign in.','Choose Get API key, create a key and copy it. The free tier has rate limits, so keep retries low.','Paste it in the Gemini field, or set <code>API_KEYS[\'gemini\']</code>.','Set <code>MODELS[\'gemini\']</code> to a model AI Studio lists.','Press Test connection.']}};
function drawGuide(){
  const xp=`<details class="g"><summary><span class="gi" aria-hidden="true"><i class="bi bi-hdd-stack"></i></span><span class="gn">0. XAMPP setup (do this once)</span></summary><div class="b"><ol><li>Copy <code>ai-lab</code> to <code>htdocs</code>, start Apache and MySQL in the XAMPP panel.</li><li>In phpMyAdmin, import <code>database.sql</code>.</li><li>Open <code>php.ini</code> (XAMPP panel, Apache, Config) and remove the leading <code>;</code> from <code>extension=curl</code>, <code>extension=openssl</code> and <code>extension=zip</code>. Restart Apache.</li><li>If a call fails with an SSL certificate error, download <code>cacert.pem</code> from curl.se and set <code>curl.cainfo="C:\\xampp\\php\\extras\\ssl\\cacert.pem"</code> in <code>php.ini</code>. Restart Apache.</li><li>Open <code>http://localhost/ai-lab/</code>.</li></ol></div></details>`;
  $('guide').innerHTML=xp+mediaGuide()+['groq','github','openrouter','cerebras','mistral','ollama','gemini','grok','claude','openai','codex'].map((p,i)=>{const g=GUIDE[p];return `<details class="g"><summary><span class="gi" style="--pc:${PCOL[p]||'var(--blue)'}" aria-hidden="true"><i class="bi bi-${PICON[p]||'key'}"></i></span><span class="gn">${i+1}. ${g.n}</span>${FREE[p]?' <small class="free">FREE</small>':''} <i class="dot ${HAS[p]?'on':''}"></i></summary><div class="b"><p class="note">Get a key: <a href="${g.u}" target="_blank" rel="noopener">${g.u.replace('https://','')}</a> · env var <code>${g.k}</code> · example model <code>${g.m}</code></p><ol>${g.s.map(x=>'<li>'+x+'</li>').join('')}</ol><p class="note">Model: pick it in Settings &gt; API keys (list under this AI), then press Test connection.</p><button class="tst" data-p="${p}">Test connection</button><span class="res" id="r_${p}"></span></div></details>`}).join('');
  /* accordion: opening one guide closes the others */
  const gd=[...document.querySelectorAll('#guide > details.g')];
  gd.forEach(d=>d.addEventListener('toggle',()=>{if(!d.open)return;gd.forEach(o=>{if(o!==d)o.open=false});d.scrollIntoView({block:'nearest',behavior:'smooth'})}));
  document.querySelectorAll('.tst').forEach(b=>b.onclick=async()=>{const p=b.dataset.p,r=$('r_'+p);r.textContent='Testing…';try{const x=await api('test',{provider:p});const L=testLine(x,p);r.style.color=L.cls==='ok'?'var(--ok)':L.cls==='warn'?'var(--warn)':'var(--err)';r.textContent=L.text;r.title=x.error||''}catch(e){r.style.color='var(--err)';r.textContent='Not connected. '+e.message}})}
function toast(m){const t=$('toast');t.textContent=m;t.classList.add('on');clearTimeout(toast.t);toast.t=setTimeout(()=>t.classList.remove('on'),2000)}
const TH=['auto','light','dark'],TI={auto:'<i class="bi bi-circle-half"></i>',light:'<i class="bi bi-sun-fill"></i>',dark:'<i class="bi bi-moon-stars-fill"></i>'};let th='auto';try{th=localStorage.getItem('tri_theme')||'dark'}catch(e){}
function setTheme(t){if(document.readyState==='complete'){document.documentElement.classList.add('tchg');clearTimeout(setTheme.c);setTheme.c=setTimeout(()=>document.documentElement.classList.remove('tchg'),220)}th=t;document.documentElement.dataset.theme=t;$('theme').innerHTML=TI[t];document.documentElement.dataset.bsTheme=t==='light'||(t==='auto'&&matchMedia('(prefers-color-scheme: light)').matches)?'light':'dark';$('theme').title='Theme: '+t;themeNav();try{localStorage.setItem('tri_theme',t)}catch(e){}}
const sysLight=()=>matchMedia('(prefers-color-scheme: light)').matches;if(th==='auto')th=sysLight()?'light':'dark';
$('theme').onclick=()=>setTheme(th==='dark'?'light':'dark');setTheme(th);
document.querySelectorAll('.seg button').forEach(b=>b.onclick=()=>{document.querySelectorAll('.seg button').forEach(x=>x.classList.toggle('on',x===b));document.querySelectorAll('.pane').forEach(p=>p.classList.toggle('on',p.id==='p-'+b.dataset.p))});
/* Live preview: the page is drawn at a real device size (desktop 1280 px, phone 390 x 844) and scaled to fit the panel, so media queries and layouts behave like the real thing. */
const PVD={tablet:{w:768,h:1024,n:'Tablet'},mobile:{w:360,h:640,n:'Mobile'}};   /* CSS size of the device; the phone is 1080 x 1920 pixels at 3x */
let pvW=0,pvH=0,pvRot=false;
const pvFs=()=>$('pvcard').classList.contains('pvfs');
function pvLayout(){const pv=$('pv'),st=$('pvs'),fr=$('pvf'),m=pv.dataset.mode||'desktop',fs=pvFs(),W=st.clientWidth,H=st.clientHeight;if(!W||(fs&&!H))return;
  let vw,vh,k,x=0,y=0,sh,lb;
  if(m==='desktop'){vw=fs?Math.max(1280,W):1280;k=Math.min(1,W/vw);sh=fs?H:Math.round(Math.max(300,Math.min(innerHeight*.62,720)));vh=Math.round(sh/k);lb='Desktop · '+vw+' px'}
  else{const d=PVD[m],bz=9,dw=pvRot?d.h:d.w,dh=pvRot?d.w:d.h,pw=dw+bz*2,ph=dh+bz*2;
    if(fs){k=Math.min(3,(W-32)/pw,(H-32)/ph);x=(W-pw*k)/2;y=(H-ph*k)/2;sh=H}
    else{k=Math.min(1,(W-24)/pw,720/ph);x=Math.max(0,(W-pw*k)/2);y=12;sh=Math.round(ph*k)+24}
    vw=pw;vh=ph;lb=d.n+' · '+(m==='mobile'?(pvRot?'1920 × 1080':'1080 × 1920'):(pvRot?d.h+' × '+d.w:d.w+' × '+d.h))}
  fr.style.width=vw+'px';fr.style.height=vh+'px';fr.style.transform='translate('+x+'px,'+y+'px) scale('+k+')';st.style.height=fs?'':sh+'px';
  $('pvrot').hidden=m==='desktop';$('pvlbl').textContent='preview://frontend-agent · '+lb+(Math.abs(k-1)>.01?' · '+Math.round(k*100)+'%':'')}
document.querySelectorAll('.dev button[data-m]').forEach(b=>b.onclick=()=>{document.querySelectorAll('.dev button[data-m]').forEach(x=>x.classList.toggle('on',x===b));$('pv').dataset.mode=b.dataset.m;pvLayout()});
$('pvrot').onclick=()=>{pvRot=!pvRot;$('pv').dataset.rot=pvRot?'1':'0';pvLayout()};
function pvFull(on){const c=$('pvcard');on=on===undefined?!pvFs():on;c.classList.toggle('pvfs',on);document.body.classList.toggle('pvlock',on);
  $('pvfsb').innerHTML=on?'<i class="bi bi-fullscreen-exit"></i>':'<i class="bi bi-arrows-fullscreen"></i>';$('pvfsb').title=$('pvfsb').ariaLabel=on?'Exit full screen (Esc)':'Full screen';
  if(on){if(c.requestFullscreen&&!document.fullscreenElement)c.requestFullscreen().catch(()=>{})}else if(document.fullscreenElement)document.exitFullscreen().catch(()=>{});
  pvLayout();setTimeout(pvLayout,80)}
$('pvfsb').onclick=()=>pvFull();
document.addEventListener('fullscreenchange',()=>{if(!document.fullscreenElement&&pvFs())pvFull(false)});
addEventListener('keydown',e=>{if(e.key==='Escape'&&pvFs()&&!document.fullscreenElement)pvFull(false)});
if(window.ResizeObserver)new ResizeObserver(()=>{const w=$('pvs').clientWidth,h=$('pvs').clientHeight;if(w!==pvW||(pvFs()&&h!==pvH)){pvW=w;pvH=h;pvLayout()}}).observe($('pvs'));addEventListener('resize',pvLayout);pvLayout();
let pi=0,pk=[];
function sbar(){if(!$('sbmode'))return;const live=!DEMO;$('sbmode').textContent=live?'live':'demo';$('sbm').className='sg mode '+(live?'live':'demo');if(!last)return;const sv=(id,t)=>{$(id).querySelector('.v').textContent=t},t=last.steps.reduce((a,x)=>a+x.ms,0),u=!!last.failover_used;
  sv('sbstack',STK(lastReq.stack).label+' · '+SRV(lastReq.server).label);sv('sbfo',u?'failover used':'failover idle');$('sbfo').classList.toggle('warn',u);$('sbfo').querySelector('.bi').className='bi '+(u?'bi-arrow-repeat':'bi-shield-check');sv('sbrun','#'+(last.run_id||'\u2013'));sv('sbms',t>=1000?(t/1000).toFixed(1)+' s':t+' ms')}
/* edge fade on the category chips, and keep the chosen chip in view */
function fadeCats(){const c=$('cats');if(!c)return;const l=c.scrollLeft>4,r=c.scrollLeft+c.clientWidth<c.scrollWidth-4;c.style.setProperty('--fl',l?'26px':'0px');c.style.setProperty('--fr',r?'26px':'0px')}
$('cats').addEventListener('scroll',fadeCats,{passive:true});window.addEventListener('resize',fadeCats);
$('cats').addEventListener('click',e=>{if(!e.target.closest('.cat'))return;setTimeout(()=>{const on=$('cats').querySelector('.cat.on');if(on)on.scrollIntoView({inline:'center',block:'nearest',behavior:'smooth'});fadeCats()},40)});
new MutationObserver(fadeCats).observe($('cats'),{childList:true});setTimeout(fadeCats,60);
const DBPHP='<'+'?php\n// Starter PDO connection. Copy config.sample.php to config.php first.\n$cfg = require __DIR__ . "/config.php";\n$pdo = new PDO($cfg["dsn"], $cfg["user"], $cfg["pass"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);\n';
const CFGPHP='<'+'?php\nreturn ["dsn" => "mysql:host=127.0.0.1;dbname=app;charset=utf8mb4", "user" => "root", "pass" => ""];\n';
function blocks(t){const o=[];String(t||'').replace(/```(\w*)\n([\s\S]*?)```/g,(m,l,c)=>{o.push({l:l.toLowerCase(),c:c.trim()+'\n'});return m});return o}
function runSteps(){const n=($('pkn').value||'ai-lab-site'),f=a=>a.map((x,i)=>(i+1)+'. '+x.replace(/\{n\}/g,n)).join('\n'),v=SRV(lastReq.server);return f(STK(lastReq.stack).run)+(v.run&&v.run.length?'\n\n### Run on '+v.label+' ('+(v.mode==='online'?'online':'localhost')+')\n'+f(v.run):'')}
function readme(){return handoff()+'\n\n## How to run ('+STK(lastReq.stack).label+')\n'+runSteps()+'\n\n> Generated code is a starting point. Review docs/SECURITY.md and all code before using it.\n'}
function buildFiles(){
  if(!last)return[];
  const st=STK(lastReq.stack),n=($('pkn').value||'ai-lab-site'),php=lastReq.stack==='php-mysql',inc=k=>$('pk_'+k).checked;
  const get=a=>last.steps.filter(s=>s.agent===a).slice(-1)[0]||{},fe=get('frontend'),be=get('backend'),se=get('security'),f=[],seen=new Set();
  const add=(path,content)=>{let q=path,i=2;while(seen.has(q))q=path.replace(/(\.\w+)?$/,'-'+(i++)+'$1');seen.add(q);f.push({path:q,content})};
  const safe=p=>{p=String(p||'').replace(/\\/g,'/').replace(/^\.?\/+/,'');return p&&!p.includes('..')&&/^[\w.\/-]+$/.test(p)?p:''};
  if(inc('fe')&&fe.html)add(st.fe.replace(/\{n\}/g,n),fe.html);
  if(inc('be')){add('docs/BACKEND.md','# Backend plan\n\n'+(be.output||'(empty)')+'\n');
    blocks(be.output).filter(b=>b.l!=='sql').forEach((b,i)=>{
      const nm=safe((b.c.match(/^\s*(?:<\?php\s*)?(?:\/\/|#|\/\*|<!--)\s*file:\s*([\w.\/-]+)/m)||[])[1]);
      if(!nm&&['html','','md','markdown','bash','sh','text','env'].includes(b.l))return;
      const ext={php:'php',js:'js',javascript:'js',jsx:'jsx',ts:'ts',tsx:'tsx',vue:'vue',json:'json',python:'py',py:'py',css:'css',blade:'blade.php',html:'html',prisma:'prisma'}[b.l]||'txt';
      add((nm||`${st.be}/handler-${i+1}.${ext}`).replace(/\{n\}/g,n),b.c)})}
  if(inc('db')){const sql=blocks(be.output).filter(b=>b.l==='sql').map(b=>b.c).join('\n')||((be.output||'').match(/CREATE TABLE[\s\S]*?\);/gi)||[]).join('\n\n');if(sql)add('database/schema.sql',sql+'\n')}
  if(inc('se'))add('docs/SECURITY.md','# Security review\n\n'+(se.output||'(empty)')+'\n');
  if(inc('st')){
    if(php){add('api/db.php',DBPHP);add('api/config.sample.php',CFGPHP)}
    add('docs/SETUP.md','# Setup: '+st.label+'\n\n'+runSteps()+'\n');
    if(st.env)add('.env.example',st.env)}
  if(inc('rd'))add('README.md',readme());
  if(inc('tr'))add('trace.json',JSON.stringify(last.steps.map(s=>({...s,html:undefined})),null,2));
  return f}
function drawPkg(){
  if(!last){$('pkgcard').hidden=true;return}
  $('pkgcard').hidden=false;pk=buildFiles();if(pi>=pk.length)pi=0;
  $('pkst').textContent=pk.length+' files · '+STK(lastReq.stack).label;
  $('ft').innerHTML=pk.map((f,i)=>`<button type="button" class="ff ${i===pi?'on':''}" data-i="${i}"><span><i class="bi bi-file-earmark-code"></i> ${esc(f.path)}</span><small>${(f.content.length/1024).toFixed(1)} KB</small></button>`).join('')||'<p class="note">Nothing selected.</p>';
  $('fpre').textContent=pk[pi]?pk[pi].content:'';$('fpre').hidden=!pk[pi]}
$('ft').onclick=e=>{const b=e.target.closest('.ff');if(b){pi=+b.dataset.i;drawPkg()}};
document.querySelectorAll('.opts input,#pkn').forEach(e=>e.oninput=()=>{pi=0;drawPkg()});
$('pcopy').onclick=async()=>{const f=pk[pi];if(!f)return;try{await navigator.clipboard.writeText(f.content);toast('File copied')}catch(e){toast('Select the text and copy it')}};
$('pko').querySelector('[value=folder]').disabled=DEMO;$('pbuild').textContent=DEMO?'Build package (PHP build only)':'Build package';
$('pbuild').onclick=async()=>{
  const files=buildFiles();if(!files.length)return toast('Select at least one item');
  if(DEMO)return toast('Demo: the PHP build downloads the ZIP. Click files to preview or copy them.');
  const body={name:$('pkn').value,files,output:$('pko').value};$('pbuild').disabled=true;
  try{
    if(body.output==='folder'){const r=await api('package',body);toast(`Saved ${r.count} files to ${r.saved}`)}
    else{const r=await fetch('?api=package',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:JSON.stringify(body)});
      if(!r.ok){let m='Build failed';try{m=(await r.json()).error||m}catch(e){}throw new Error(m)}
      const u=URL.createObjectURL(await r.blob()),a=document.createElement('a');a.href=u;a.download=(body.name||'site')+'.zip';a.click();setTimeout(()=>URL.revokeObjectURL(u),2000);toast('ZIP downloaded')}
  }catch(e){toast(e.message)}
  $('pbuild').disabled=false};
/* ---- Conversations, files and request analysis ---- */
const LSK='tri_convs_v2',sleep=ms=>new Promise(r=>setTimeout(r,ms)),PIPE0=$('pipe').innerHTML;
let convs=[],cur=null,pend=[],pimg=[],ACTIMG=[],busy=false,lastHtml='',canSave=true;
let ctl=null,paused=false,stopped=false,resumeFn=null,queue=[],STREAM=null;
/* A refresh or closed tab cancels the running fetch(). That is not a failure: the build is checkpointed after every step and resumed on load. */
let leaving=false;addEventListener('beforeunload',()=>{leaving=true});addEventListener('pagehide',()=>{leaving=true});addEventListener('pageshow',()=>{leaving=false});
const exH=o=>{const m=String(o||'').match(/```html\s*\n([\s\S]*?)```/i);return m?m[1]:''};
function runSave(o){o.t=Date.now();try{localStorage.setItem('tri_run',JSON.stringify(o))}catch(e){try{o.done=o.done.map(d=>d&&{...d,html:undefined});o.lh='';localStorage.setItem('tri_run',JSON.stringify(o))}catch(x){}}}
function runClear(){try{localStorage.removeItem('tri_run')}catch(e){}}
let RUN=null;   // the build that is running now: {conv, el}. It belongs to ITS chat, so opening another chat does not stop it or mix into it
function touchC(c){if(!convs.includes(c))convs.unshift(c);c.t=Date.now();persist();drawSide()}
function pipeResume(c){if(busy||!c)return;let rs=null;try{rs=JSON.parse(localStorage.getItem('tri_run')||'null')}catch(e){}
  if(!rs||rs.cid!==c.id||!Array.isArray(rs.fixed)||!Array.isArray(rs.done)||!rs.an)return;
  if(Date.now()-(rs.t||0)>30*60*1000){runClear();return}   // too old to continue
  const el=bub('a',anHtml(rs.an)+'<div class="st"></div>');toast('Page was refreshed: continuing your build at step '+(rs.done.length+1)+' of '+rs.fixed.length);
  guard(()=>runPipeline(el,rs.an,rs.text,rs.refine,rs))}
const mk=()=>({id:Date.now().toString(36)+Math.random().toString(36).slice(2,5),title:'New chat',t:Date.now(),msgs:[],files:[]});
const opts=()=>({imgp:$('imgp').value,vdp:$('vdp').value,lgo:$('lgo').value,frontend:$('fe').value,stack:$('stack').value,lang:$('lang').value,server:$('srv').value,outage:$('outage').value,backend:$('bp').value,security:$('sp').value,retries:+$('rt').value,fallback:$('fb').value,analyst:$('an').value,creative:$('cr').value,disabled:PREF.filter(p=>!aiOn(p))});
const scrollEnd=()=>{$('msgs').scrollTop=1e9};
function extractHtml(o){const m=/```html\s*([\s\S]*?)```/.exec(o||'');return m?m[1].trim():(/<html/i.test(o||'')?o:'')}
function parseJSON(t){try{const m=/\{[\s\S]*\}/.exec(t||'');return m?JSON.parse(m[0]):null}catch(e){return null}}
function loadConvs(){try{const v=JSON.parse(localStorage.getItem(LSK)||'[]');convs=Array.isArray(v)?v:[]}catch(e){convs=[]}
  try{localStorage.setItem('tri_t','1');localStorage.removeItem('tri_t')}catch(e){canSave=false}
  convs.forEach(c=>c.msgs.forEach(m=>{if(m.run)m.run.steps.forEach(s=>{if(s.agent==='frontend')s.html=extractHtml(s.output)})}))}
function persist(){if(!canSave)return;convs.sort((a,b)=>b.t-a.t);
  for(let i=0;i<40;i++){try{localStorage.setItem(LSK,JSON.stringify(convs,(k,v)=>k==='html'?undefined:v));return}
  catch(e){if(!/quota/i.test((e&&e.name)||'')){canSave=false;return}if(shedImgs())continue;if(convs.length<2){toast('Storage is full: this chat will not be saved');return}convs.pop()}}}
function shedImgs(){for(let k=convs.length-1;k>=0;k--){const c=convs[k];let hit=false;c.msgs.forEach((m,j)=>{if(m.i&&m.i.length&&!(c===cur&&j>=c.msgs.length-2)){m.ig=m.i.length;m.i=null;hit=true}});if(hit)return true}return false}
function touch(){if(!convs.includes(cur))convs.unshift(cur);cur.t=Date.now();persist();drawSide()}
function resetOut(){$('pv').classList.remove('has');$('prev').srcdoc='';$('pkgcard').hidden=true;$('tl').innerHTML='';$('insp').textContent='Select a step.';$('pipe').innerHTML=PIPE0;sbar()}
function showOut(b){if(innerWidth<=900)document.body.classList.toggle('showout',b)}
/* rendering */
function bub(role,html){const d=document.createElement('div');d.className='m '+role;d.innerHTML=html;$('msgs').appendChild(d);scrollEnd();return d}
function anHtml(an){if(!an)return'';const k=an.fallback?['direct','Direct']:an.intent==='refine'?['refine','Refine']:an.intent==='question'?['question','Answer']:KL[an.intent]||['build','Build'];
  return `<div class="an"><b class="k k-${k[0]}">${k[1]}</b><span>${esc(an.summary)}</span>${an.by?`<small>${esc(an.by)}</small>`:''}</div>`}
/* plain chat answers: no 'Answer' badge or summary line, the reply is typed out like an AI writing it */
const isQA=an=>!!an&&an.intent==='question';
const txHead=an=>isQA(an)?'':anHtml(an);
const metaHtml=(an,h)=>isQA(an)&&an.by&&!an.fallback?'<div class="rmeta"'+(h?' hidden':'')+'>'+esc(an.by)+'</div>':'';
function typeInto(box){return new Promise(res=>{
  const rm=window.matchMedia&&matchMedia('(prefers-reduced-motion: reduce)').matches,nodes=[];
  const w=document.createTreeWalker(box,NodeFilter.SHOW_TEXT,{acceptNode:n=>n.nodeValue.length&&!(n.parentNode.closest&&n.parentNode.closest('button'))?NodeFilter.FILTER_ACCEPT:NodeFilter.FILTER_REJECT});
  for(let n;n=w.nextNode();)nodes.push([n,n.nodeValue]);
  const total=nodes.reduce((a,x)=>a+x[1].length,0);
  if(rm||document.hidden||!total){res();return}
  nodes.forEach(x=>{x[0].nodeValue=''});
  const caret=document.createElement('span');caret.className='tcur';
  const per=Math.max(1,Math.ceil(total/200)),box2=$('msgs');let i=0,off=0,fin=false,tm=0;
  const finish=()=>{if(fin)return;fin=true;clearInterval(tm);box.removeEventListener('click',finish);nodes.forEach(x=>{x[0].nodeValue=x[1]});caret.remove();res()};
  box.addEventListener('click',finish);
  tm=setInterval(()=>{
    if(stopped||document.hidden||!box.isConnected)return finish();
    const near=box2.scrollHeight-box2.scrollTop-box2.clientHeight<140;
    let n=per;
    while(n>0&&i<nodes.length){const [nd,full]=nodes[i],take=Math.min(n,full.length-off);off+=take;n-=take;nd.nodeValue=full.slice(0,off);if(off>=full.length){i++;off=0}}
    if(i>=nodes.length)return finish();
    const cn=nodes[i][0];if(cn.parentNode)cn.parentNode.insertBefore(caret,cn.nextSibling);
    if(near)scrollEnd();
  },18)})}
/* Response actions under every text reply: copy, share, listen, like, dislike, retry */
let SPK=null;
function speakText(t){const c=String(t).replace(/```[\s\S]*?```/g,' code block. ').replace(/`([^`]*)`/g,'$1').replace(/\[([^\]]*)\]\([^)]*\)/g,'$1').replace(/[*_#>|~-]{1,}/g,' ').replace(/\s+/g,' ').trim();
  const tl=((c.toLowerCase().match(/\b(ang|ng|mga|ko|mo|po|na|sa|ako|ikaw|ito|hindi|para)\b/g))||[]).length>=3;
  const u=new SpeechSynthesisUtterance(c.slice(0,6000));u.lang=tl?'fil-PH':(document.documentElement.lang||'en-US');return u}
function addBar(d,m){if(!d||!m||m.k!=='text'||d.querySelector('.ab'))return;
  const bar=document.createElement('div');bar.className='ab';
  const B=(ic,label,fn)=>{const b=document.createElement('button');b.type='button';b.title=label;b.setAttribute('aria-label',label);b.innerHTML='<i class="bi bi-'+ic+'"></i>';b.onclick=()=>fn(b);bar.appendChild(b);return b};
  B('copy','Copy',()=>copyText(m.t));
  B('box-arrow-up','Share',async()=>{if(navigator.share){try{await navigator.share({text:m.t})}catch(e){}}else copyText(m.t)});
  const L=B('play','Listen',b=>{if(!('speechSynthesis' in window)){toast('Listening is not supported in this browser');return}
    if(SPK&&SPK.b===b){speechSynthesis.cancel();return}
    speechSynthesis.cancel();const u=speakText(m.t),ic=b.querySelector('i'),done=()=>{ic.className='bi bi-play';b.title='Listen';if(SPK&&SPK.b===b)SPK=null};
    SPK={b};ic.className='bi bi-stop-fill';b.title='Stop';u.onend=done;u.onerror=done;speechSynthesis.speak(u)});
  const up=B('hand-thumbs-up','Good response',()=>fb2('up')),dn=B('hand-thumbs-down','Bad response',()=>fb2('down'));
  function paint(){up.classList.toggle('on',m.fb==='up');dn.classList.toggle('on',m.fb==='down');up.querySelector('i').className='bi bi-hand-thumbs-up'+(m.fb==='up'?'-fill':'');dn.querySelector('i').className='bi bi-hand-thumbs-down'+(m.fb==='down'?'-fill':'')}
  function fb2(v){m.fb=m.fb===v?'':v;persist();paint();if(m.fb)toast(m.fb==='up'?'Thanks for the feedback':'Thanks, noted. Try Retry for another answer.')}
  paint();
  B('arrow-repeat','Retry',()=>{if(busy){toast('Stop the current reply first');return}
    const i=cur.msgs.indexOf(m);if(i<1)return;let u=i-1;while(u>=0&&cur.msgs[u].r!=='u')u--;if(u<0)return;
    const um=cur.msgs[u],im=(um.i||[]).slice();cur.msgs=cur.msgs.slice(0,u);touch();openConv(cur);pimg=im;guard(()=>handle(um.t))});
  d.appendChild(bar);const n=document.createElement('div');n.className='abn';n.textContent='AI Lab is AI and can make mistakes.';d.appendChild(n)}
async function showText(el,an,t){
  el.innerHTML=txHead(an)+'<div class="tx">'+fmtTx(t)+'</div>'+metaHtml(an,true);
  await typeInto(el.querySelector('.tx'));
  const mt=el.querySelector('.rmeta');if(mt)mt.hidden=false;const lm=cur.msgs[cur.msgs.length-1];if(lm&&lm.k==='text'&&lm.t===t)addBar(el,lm);scrollEnd()}
/* activity log: what each AI is doing, live, then a collapsed summary you can open (same idea as a tool-call log) */
const DOING={director:'Planning the brief and design direction',image:'Generating the image',vector:'Drawing the vector design',video:'Rendering the video',writer:'Writing the text',frontend:'Writing the page (HTML, CSS, JavaScript)',backend:'Writing the PHP and MySQL code',security:'Reviewing the code for security issues'};
function stepNote(d){if(!d)return'';if(d.note)return d.note;if(d.html)return'Built '+Math.max(1,Math.round(d.html.length/1024))+' KB of HTML';
  if(d.output&&typeof d.output==='string'){const o=d.output.replace(/\s+/g,' ').trim();return o.length>260?o.slice(0,260)+'…':o}return''}
function stepsHtml(pl,done,c,st){
  const lg=(done&&done.log)||[],fin=c<0,errs=done.filter(x=>x&&x.status==='error').length+lg.filter(x=>x.st==='err').length;
  const ds=st&&st.dataset,open=ds&&ds.open!==undefined?ds.open==='1':(!fin||errs>0),rows=new Set(((ds&&ds.rows)||'').split(',').filter(Boolean)),t0=+((ds&&ds.t)||0)||Date.now();
  const ms=done.reduce((n,x)=>n+((x&&x.ms)||0),0)+lg.reduce((n,x)=>n+(x.ms||0),0),cnt=pl.length+lg.length;
  const head=`<button type="button" class="alh"><i class="bi bi-chevron-down alc"></i><span class="alt">${fin?'Ran '+cnt+' step'+(cnt===1?'':'s')+(errs?' · '+errs+' failed':'')+(ms?' · '+(ms/1000).toFixed(1)+' s':''):'Working · step '+(Math.min(c+1,pl.length))+' of '+pl.length}</span></button>`;
  const row=(k,cls,tag,text,right,detail,after)=>`<div class="ar s-${cls}${rows.has(k)?' open':''}" data-k="${k}"><button type="button" class="arh"><i class="dot"></i>${tag?'<b>'+tag+'</b>':''}<span class="at">${esc(text)}</span><small>${right}</small><i class="bi bi-chevron-right arc"></i></button><div class="ard">${detail}</div></div>${after||''}`;
  const dl=(a,b)=>b?`<div><span>${a}</span>${esc(b)}</div>`:'';
  let body='';
  pl.forEach(([a,p],i)=>{const d=done[i],k=d?(d.status==='error'?'err':d.failover_used?'fo':'ok'):i===c?'run':'';
    const right=d?esc(nm(d.used))+(d.failover_used?' (failover)':'')+' · '+d.ms+' ms':i===c?esc(nm(p))+' · <span data-t0="'+t0+'">0 s</span>':esc(nm(p));
    const det=d?dl('AI',nm(d.used)+(d.failover_used?' (failover from '+nm(d.requested||p)+')':''))+dl('Time',d.ms+' ms')+dl('Result',stepNote(d))+(d.error?dl('Raw error',String(d.error).slice(0,400)):''):(i===c?'<div><span>Status</span>Working on it…</div>':'<div><span>Status</span>Waiting</div>');
    const fr=d&&d.status==='error'&&d.error?`<div class="sre" title="${esc(String(d.error).slice(0,300))}">${esc(friendlyErr(d.error,d.agent||a))}</div>`:'';
    body+=row('s'+i,k,IC[a]||'',(DOING[a]||ROLE[a]||a),right,det,fr);
    lg.forEach((x,xi)=>{if(x.after===i)body+=row('x'+xi,x.st||'ok','',x.t,x.ms?x.ms+' ms':(x.st==='run'?'working…':''),dl('Result',x.n||''))})});
  return `<div class="alog${open?' open':''}">${head}<div class="alb">${body}</div></div>`}
/* ---- Result card: turns the agents' markdown notes into a clean, scannable summary (no raw markdown symbols) ---- */
const RC_KEYS=/\b(PDO|prepared statements?|SQL injection|XSS|CSRF|OWASP|password hashing|bcrypt|argon2|rate limiting|HTTPS|HSTS|CSP|input validation|sanitization|output escaping|authentication|authorization|session security|responsive|accessibility|SEO|checkout|shopping cart|admin dashboard|MySQL|XAMPP|cPanel)\b/gi;
function rcCut(s,n){s=String(s);if(s.length<=n)return s;const k=s.lastIndexOf('. ',n);return k>80?s.slice(0,k+1):s.slice(0,n).replace(/\s+\S*$/,'')}
function rcInline(t,nm0){
  let h=esc(String(t||'').replace(/\*\*(.+?)\*\*/g,'$1').replace(/__(.+?)__/g,'$1').replace(/(^|[\s(])\*(?!\s)([^*\n]+?)\*(?=[\s).,;:]|$)/g,'$1$2').replace(/^#+\s*/,''));
  h=h.replace(/`([^`]+)`/g,'<code class="rk">$1</code>');
  return nm0?h:h.split(/(<code class="rk">[^<]*<\/code>)/).map((x,i)=>i%2?x:x.replace(RC_KEYS,'<mark class="rm">$&</mark>')).join('')}
function rcParse(raw){
  const t=String(raw||'').replace(/```[\s\S]*?```/g,'\n').replace(/```[\s\S]*$/,''),intro=[],items=[];let head='';
  t.split('\n').forEach(line=>{const l=line.trim();if(!l||/^[-_*=]{3,}$/.test(l))return;
    let m=l.match(/^#{1,6}\s*(.+)$/);if(m){head=m[1].replace(/[*_`:]+/g,'').trim();return}
    m=l.match(/^\*\*([^*]+)\*\*:?$/);if(m){head=m[1].replace(/[:]+$/,'').trim();return}
    m=l.match(/^(?:[-*+•]|\d+[.)])\s+(.+)$/);
    if(m){let b=m[1],lead='',x=b.match(/^\*\*(.+?)\*\*\s*[:\-–—]?\s*(.*)$/)||b.match(/^__(.+?)__\s*[:\-–—]?\s*(.*)$/);
      if(x){lead=x[1].replace(/[:*_`]+$/,'').trim();b=x[2]}else{const c=b.match(/^([^:.]{3,42}):\s+(.+)$/);if(c){lead=c[1].replace(/[*_`]/g,'');b=c[2]}}
      items.push({lead,body:b,head});return}
    m=l.match(/^\*\*(.+?)\*\*\s*[:\-–—]?\s*(.+)$/);
    if(m){items.push({lead:m[1].replace(/[:*_`]+$/,'').trim(),body:m[2],head});return}
    if(items.length)items[items.length-1].body+=' '+l;else intro.push(l)});
  return{intro,items,text:t.trim()}}
function rcItems(list,sev){let last='',o='';
  list.forEach(it=>{if(it.head&&it.head!==last){last=it.head;o+='<div class="rhd">'+esc(it.head)+'</div>'}
    let tag='';if(sev){const m=(it.lead+' '+it.body).match(/\b(critical|high|medium|low)\s*(?:severity|risk|priority)\b|[\[(](critical|high|medium|low)[\])]/i);if(m){const v=(m[1]||m[2]).toLowerCase();tag='<span class="rsv '+v+'">'+v+'</span>'}}
    o+='<div class="rit">'+(it.lead?'<div class="rlead">'+rcInline(it.lead,1)+tag+'</div>':'')+'<div class="rb">'+rcInline(it.body)+(it.lead?'':tag)+'</div></div>'});
  return o}
function rcSection(title,p,max,sev,badge){
  if(!p.intro.length&&!p.items.length)return '';
  const shown=p.items.slice(0,max),rest=p.items.slice(max);
  return '<div class="rsec"><div class="rsh"><h4>'+esc(title)+'</h4>'+(badge||'')+'</div>'+
    (p.intro.length?'<p class="rp0">'+rcInline(rcCut(p.intro.join(' '),360))+'</p>':'')+rcItems(shown,sev)+
    (rest.length?'<details class="rmore"><summary><span class="o">Show '+rest.length+' more</span><span class="c">Show less</span></summary>'+rcItems(rest,sev)+'</details>':'')+'</div>'}
function rcVerdict(t){t=String(t||'');
  if(/\b(critical|high[- ]risk|vulnerable|insecure|must fix|unsafe)\b/i.test(t.replace(/\b(no|without|not|zero)\s+(any\s+)?(critical|high[- ]risk|major|known)?\s*(vulnerabilit\w*|issues?|flaws?)/gi,'')))return['warn','Needs attention'];
  if(/\b(no (critical|major|high|known)|secure|passed|looks good|best practices|no vulnerabilit)/i.test(t))return['ok','No major issues found'];
  return['','Reviewed']}
function rcHtml(run){
  const S=run.steps||[],fe=[...S].reverse().find(x=>x.agent==='frontend'),be=S.find(x=>x.agent==='backend'),sec=S.find(x=>x.agent==='security');
  const bad=S.filter(x=>x.status==='error'),ms=S.reduce((n,x)=>n+((x&&x.ms)||0),0),fo=S.filter(x=>x.failover_used).length;
  const ais=[...new Set(S.map(x=>nm(x.used||x.requested)).filter(Boolean))],pg=fe&&(fe.html||exH(fe.output)),kb=pg?Math.max(1,Math.round(pg.length/1024)):0;
  const ok=!bad.length&&!!pg,cls=ok?'ok':(pg?'warn':'err'),
    lede=ok?'Your page is ready in the live preview. Tap View to open it full size.':(pg?'The page was built, but '+bad.length+' step'+(bad.length===1?'':'s')+' reported a problem. Check the notes below.':'No page came back from the Frontend Agent. Try Rebuild, or change the AI model in Settings.');
  const tile=(v,l,sub)=>'<div class="rs"><b>'+esc(v)+'</b><span>'+l+'</span>'+(sub?'<small>'+esc(sub)+'</small>':'')+'</div>';
  let h='<div class="rcard"><div class="rch"><span class="rbadge '+cls+'">'+(ok?'Build complete':(pg?'Finished with issues':'Build failed'))+'</span><div class="rlede">'+lede+'</div></div>'+
    '<div class="rst">'+tile(String(S.length),'Steps')+tile(ms?(ms/1000).toFixed(1)+' s':'n/a','Total time')+tile(kb?kb+' KB':'n/a','Page size')+tile(ais[0]||'n/a',ais.length>1?'AI used, plus '+(ais.length-1)+' more':'AI used',fo?fo+' failover'+(fo>1?'s':''):'')+'</div>';
  if(bad.length)h+='<div class="rsec"><div class="rsh"><h4>What went wrong</h4></div>'+bad.map(x=>'<div class="rit er"><div class="rlead">'+esc(ROLE[x.agent]||x.agent)+'</div><div class="rb">'+esc(friendlyErr(x.error,x.agent)||'This step did not finish.')+'</div></div>').join('')+'</div>';
  const pf=rcParse(fe&&fe.output),pb=rcParse(be&&be.output),ps=rcParse(sec&&sec.output);
  h+=rcSection('Highlights',pf,6,false);
  if(pb.items.length||pb.intro.length)h+=rcSection('Backend and database',pb,4,false);
  if(sec&&sec.output){const v=rcVerdict(sec.output);h+=rcSection('Security review',ps,5,true,'<span class="rbadge sm '+v[0]+'">'+v[1]+'</span>')}
  const full=[['Highlights',pf.text],['Backend and database',pb.text],['Security review',ps.text]].filter(x=>x[1]);
  if(full.length)h+='<div class="rsec"><details class="rfull"><summary><span class="o">Read the original notes</span><span class="c">Hide the original notes</span></summary><div class="rfb">'+full.map(x=>'<h5>'+x[0]+'</h5>'+fmtTx(x[1])).join('')+'</div></details></div>';
  return h+'<div class="act"><button type="button" class="mini" data-a="rb"><i class="bi bi-arrow-repeat"></i> Rebuild</button><button type="button" class="mini" data-a="vw">View</button></div></div>'}
function addReply(el,run){
  const d=document.createElement('div');d.className='rp';d.innerHTML=rcHtml(run);
  el.appendChild(d);d.querySelector('[data-a=rb]').onclick=()=>rebuild(run);d.querySelector('[data-a=vw]').onclick=()=>{showRun(run);showOut(true)}}
function drawMsg(m){const d=document.createElement('div');
  if(m.r==='u'){d.className='m u';d._m=m;d.innerHTML=esc(m.t)+(m.i&&m.i.length?'<div class="ui">'+m.i.map((u,k)=>'<img src="'+u+'" alt="Attached image '+(k+1)+'" data-zoom>').join('')+'</div>':m.ig?'<div class="uf"><span>'+m.ig+' image'+(m.ig>1?'s':'')+' removed to save space</span></div>':'')+(m.f&&m.f.length?'<div class="uf">'+m.f.map(n=>'<span><i class="bi bi-paperclip"></i> '+esc(n)+'</span>').join('')+'</div>':'')+(/^(Rebuild|Regenerate): /.test(m.t)?'':'<button type="button" class="ed" aria-label="Edit message and resend"><i class="bi bi-pencil"></i> Edit</button>');return d}
  d.className='m a';
  if(m.k==='text'&&m.sid&&m.st==='generating'){d._m=m;paintChat(d,m);return d}   // a reply that is still being written on the server
  if(m.k==='text'){d._m=m;d.innerHTML=txHead(m.an)+'<div class="tx">'+fmtTx(m.t)+'</div>'+metaHtml(m.an,false);addBar(d,m);return d}
  if(m.k==='media'){fillMedia(d,m);return d}
  d.innerHTML=anHtml(m.an)+'<div class="st">'+stepsHtml(m.run.steps.map(s=>[s.agent,s.requested]),m.run.steps,-1)+'</div>';addReply(d,m.run);return d}
function showRun(run){last=run;lastReq={prompt:run.prompt,stack:run.stack,lang:$('lang').value,server:$('srv').value,frontend:$('fe').value,outage:'none'};sel=0;
  const f=[...run.steps].reverse().find(x=>x.agent==='frontend'&&x.html);
  if(f){lastHtml=f.html;$('prev').srcdoc=pvDoc(f.html);$('pv').classList.add('has')}else{$('prev').srcdoc='';$('pv').classList.remove('has')}
  drawPipe(run.steps);drawTl();sbar();drawInsp();pi=0;drawPkg()}
function openConv(c){cur=c;try{localStorage.setItem('ai_cur',c.id)}catch(e){}pend=[];pimg=[];last=null;sel=0;lastHtml='';resetOut();const m=$('msgs');m.innerHTML='';m.classList.remove('swap');void m.offsetWidth;m.classList.add('swap');
  if(!c.msgs.length)m.innerHTML='<div class="hero"><img class="hlogo" src="assets/asas-icon.png" alt=""><h1 class="hgreet">'+(function(){var h=new Date().getHours();return h<5?'Hey, night owl':h<12?'Good morning':h<18?'Good afternoon':'Good evening'})()+'</h1></div>';
  else c.msgs.forEach(x=>m.appendChild(drawMsg(x)));
  const runs=c.msgs.filter(x=>x.k==='run');if(runs.length)showRun(runs[runs.length-1].run);
  if(RUN&&RUN.conv===c&&!m.contains(RUN.el))m.appendChild(RUN.el);
  drawFiles();drawSide();qView();document.body.classList.remove('showside');scrollEnd();chatResume(c);if(document.readyState==='loading')addEventListener('DOMContentLoaded',()=>{if(cur===c)pipeResume(c)},{once:true});else pipeResume(c)}
let sideAll=false;const isMob=()=>matchMedia('(max-width:900px)').matches;
function drawSide(){const q=$('q').value.trim().toLowerCase(),l=convs.filter(c=>!q||c.title.toLowerCase().includes(q)),LIM=8,cut=!(document.body.classList.contains('sidecol')&&innerWidth>900)&&!q&&!sideAll&&l.length>LIM,show=cut?l.slice(0,LIM):l;
  $('cl').innerHTML=show.length?show.map((c,n)=>`<div class="ci ${cur&&c.id===cur.id?'on':''}" data-c="${c.id}" data-n="${n+1}" role="button" tabindex="0" title="${esc(c.title)}"><span>${esc(c.title)}</span><i data-del="${c.id}" title="Delete chat" role="button" aria-label="Delete chat"><i class="bi bi-x-lg"></i></i></div>`).join(''):'<p class="note">'+(q?'No matches.':'Your chats appear here.')+'</p>';
  const sa=$('sall');if(sa){const need=!(document.body.classList.contains('sidecol')&&innerWidth>900)&&!q&&l.length>LIM;sa.hidden=!need;sa.firstChild.textContent=sideAll?'Show less':'See all…'}}
$('xq').addEventListener('input',()=>{plq=$('xq').value.trim().toLowerCase();drawX()});
$('xq').addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();searchOnline()}});
['gesturestart','gesturechange','gestureend'].forEach(g=>document.addEventListener(g,e=>e.preventDefault(),{passive:false}));
document.addEventListener('touchmove',e=>{if(e.touches.length>1)e.preventDefault()},{passive:false});
(function(){const vv=window.visualViewport;if(!vv)return;let mx=vv.height;const r=document.documentElement,dbg=/[?&]debug\b/.test(location.search)?document.body.appendChild(Object.assign(document.createElement('div'),{id:'dbg'})):null;
 function typing(){const a=document.activeElement;return !!a&&/^(TEXTAREA|INPUT)$/.test(a.tagName)}
 /* keep the latest message visible while the keyboard opens: remember if the chat was at the bottom, then re-pin it during the resize */
 let stick=false,stickUntil=0;const msgsEl=()=>document.querySelector('.msgs'),nearEnd=()=>{const m=msgsEl();return !!m&&m.scrollHeight-m.scrollTop-m.clientHeight<160};
 function pin(){const m=msgsEl();if(stick&&m&&Date.now()<stickUntil)m.scrollTo({top:m.scrollHeight,behavior:'instant'})}
 addEventListener('focusin',e=>{if(e.target&&e.target.id==='prompt'){stick=nearEnd();stickUntil=Date.now()+1500}},true);
 function fit(){const h=Math.round(vv.height),w=Math.round(vv.width);if(!typing())mx=Math.max(mx,h);
  const kb=typing()&&h<mx-120;document.body.classList.toggle('kbo',kb);
  r.style.setProperty('--vvh',h+'px');
  if(kb)r.style.setProperty('--vvw',w+'px');else r.style.removeProperty('--vvw');
  const t=Math.max(0,Math.round(vv.offsetTop));if(t>0)r.style.setProperty('--vvt',t+'px');else r.style.removeProperty('--vvt');
  pin();
  if(dbg)dbg.textContent='inner '+innerWidth+'x'+innerHeight+'\nvv '+w+'x'+h+' s'+vv.scale.toFixed(2)+'\nbody '+document.body.clientWidth+' dpr '+devicePixelRatio+' kb '+kb}
 vv.addEventListener('resize',fit);vv.addEventListener('scroll',fit);addEventListener('scroll',fit);
 addEventListener('orientationchange',()=>{setTimeout(()=>{mx=vv.height;fit()},400)});
 addEventListener('focusin',()=>setTimeout(fit,120));addEventListener('focusout',()=>setTimeout(fit,120));fit()})();
const NAV=[['plugins','Plugins','plug'],['ext','Extensions','puzzle'],['tpl','Templates','layout-text-window-reverse']];
const PLUGS=[
 {id:'auth',icon:'person-lock',label:'Login & accounts',desc:'Register, log in, log out, password reset',spec:'user registration, login, logout and password reset with hashed passwords, sessions and CSRF protection'},
 {id:'admin',icon:'speedometer2',label:'Admin dashboard',desc:'Protected panel to manage the site content',spec:'a login-protected admin dashboard with tables to add, edit and delete the site content'},
 {id:'form',icon:'envelope-paper-heart',label:'Contact & booking form',desc:'Validated form saved to the database',spec:'a validated contact or booking form that saves to the database and shows a confirmation'},
 {id:'pay',icon:'credit-card',label:'Online payments',desc:'Checkout page and payment records',spec:'a checkout flow with order and payment records and a clear payment status page'},
 {id:'cart',icon:'cart3',label:'Shopping cart',desc:'Products, cart and orders',spec:'a product list, shopping cart and order history'},
 {id:'seo',icon:'search',label:'SEO & sharing tags',desc:'Meta tags, sitemap, social previews',spec:'SEO meta tags, Open Graph tags, a sitemap.xml and semantic headings'},
 {id:'dark',icon:'moon-stars',label:'Dark mode',desc:'Light and dark theme switch',spec:'a light and dark theme toggle that remembers the visitor choice'},
 {id:'lang',icon:'translate',label:'Multi-language',desc:'Language switcher for the pages',spec:'a language switcher with all page text kept in one translation file'},
 {id:'chat',icon:'robot',label:'Chat assistant widget',desc:'Floating help chat on every page',spec:'a floating chat assistant widget that is usable on phones and does not cover the main buttons'},
 {id:'stats',icon:'graph-up',label:'Analytics dashboard',desc:'Charts of visits and activity',spec:'a dashboard with simple charts of visits and activity'},
 {id:'sec',icon:'shield-lock',label:'Security hardening',desc:'Prepared statements, rate limits, headers',spec:'prepared statements everywhere, input validation, login rate limiting and secure HTTP headers'}];
const EXTS=[['auto','Auto','magic','Let AI decide: build, refine, answer or create'],['chat','Chat','chat-dots','Quick answers and conversation, no analyzing step'],['website','Website','window','Build a full website or app'],['image','Image','image','Generate a picture from a description'],['logo','Logo','patch-check','Design a brand logo'],['banner','Banner','aspect-ratio','Wide banner or hero artwork'],['video','Video','camera-video','Storyboard and prompt for a video'],['support','Support bot','headset','Fill the website support-assistant skill with your business'],['other','Other','chat-square-text','Anything else, written output']];
const TPLS=[
 {icon:'shop',t:'Business landing page',d:'Hero, services, pricing, contact',p:'Build a modern business landing page with a hero, services, pricing, testimonials and a contact form. Mobile first.'},
 {icon:'person-badge',t:'Portfolio website',d:'Projects, about, resume, contact',p:'Build a personal portfolio website with an about section, project gallery, resume download and contact form.'},
 {icon:'calendar-check',t:'Booking & scheduling',d:'Pick a date and time, admin approval',p:'Build a booking and scheduling system where visitors pick a date and time slot and an admin approves or declines the request.'},
 {icon:'cart3',t:'Online store',d:'Products, cart, checkout, orders',p:'Build an online store with product pages, a cart, checkout and an admin page for products and orders.'},
 {icon:'speedometer2',t:'Admin dashboard',d:'Login, tables, charts',p:'Build an admin dashboard with login, a sidebar, data tables with search and charts, working well on phones.'},
 {icon:'cup-hot',t:'Restaurant menu & reservations',d:'Menu, photos, table booking',p:'Build a restaurant website with a menu, photo gallery, table reservation form and location map.'},
 {icon:'newspaper',t:'Blog or news site',d:'Posts, categories, admin editor',p:'Build a blog with categories, a post page, search and an admin editor to write and publish posts.'},
 {icon:'chat-dots',t:'Customer support chat',d:'Help widget with admin inbox',p:'Build a customer support chat widget for a website with an admin inbox to read and reply to messages.'}];
function drawMode(){const b=$('catbtn');if(!b)return;const c=CATS.find(x=>x[0]===cat)||CATS[0];b.innerHTML='<i class="bi bi-'+c[2]+'"></i><span>'+c[1]+'</span><i class="bi bi-chevron-down"></i>'}
const CMN=$('cmenu');
function cmClose(){if(CMN.hidden)return;CMN.hidden=true;$('catbtn').setAttribute('aria-expanded','false')}
function cmOpen(){amClose();CMN.innerHTML=CATS.map(([k,l,i])=>`<button type="button" class="ami" role="menuitem" data-cm="${k}"><i class="bi bi-${i}"></i><span>${l}</span>${k===cat?'<i class="bi bi-check-lg ck"></i>':''}</button>`).join('');const r=$('catbtn').getBoundingClientRect();CMN.hidden=false;CMN.style.left=Math.max(10,Math.min(r.left,innerWidth-CMN.offsetWidth-10))+'px';CMN.style.bottom=(innerHeight-r.top+10)+'px';$('catbtn').setAttribute('aria-expanded','true')}
$('catbtn').onclick=e=>{e.stopPropagation();CMN.hidden?cmOpen():cmClose()};
document.addEventListener('click',e=>{if(!CMN.hidden&&!e.target.closest('#cmenu'))cmClose()});
document.addEventListener('keydown',e=>{if(e.key==='Escape')cmClose()});addEventListener('resize',cmClose);
CMN.addEventListener('click',e=>{const b=e.target.closest('[data-cm]');if(!b)return;cat=b.dataset.cm;try{localStorage.setItem('tri_cat',cat)}catch(x){}cmClose();drawCats();$('prompt').focus()});
$('sugg').addEventListener('click',e=>{const b=e.target.closest('[data-sg]');if(!b)return;const k=b.dataset.sg;if(k==='tpl'){openX('tpl');return}cat=k;try{localStorage.setItem('tri_cat',cat)}catch(x){}drawCats();$('prompt').focus()});
const escH=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
let CPL=[];try{CPL=(JSON.parse(localStorage.getItem('ai_plugins_custom')||'[]')||[]).filter(c=>c&&typeof c.id==='string'&&typeof c.label==='string'&&typeof c.spec==='string')}catch(e){}
CPL.forEach(c=>{c.custom=1;PLUGS.push(c)});
function saveCPL(){try{localStorage.setItem('ai_plugins_custom',JSON.stringify(CPL))}catch(x){}}
function savePLG(){try{localStorage.setItem('ai_plugins',JSON.stringify(PLG))}catch(x){}}
let plq='',ONL=[];
let PLG=PLUGS.map(p=>p.id);try{const sv=localStorage.getItem('ai_plugins');if(sv!==null)PLG=JSON.parse(sv)||[]}catch(e){}
function plugText(){const on=PLUGS.filter(p=>PLG.includes(p.id));return on.length?'\n\nAlso include these plugins in the build:\n'+on.map(p=>'- '+p.label+': '+p.spec).join('\n'):''}
function drawNav(){const n=$('snav');if(!n)return;n.innerHTML=NAV.map(([k,l,i])=>`<button type="button" class="sn" data-sn="${k}"><i class="bi bi-${i}"></i><span>${l}</span>${k==='plugins'&&PLG.length?'<em class="nb">'+PLG.length+' on</em>':''}</button>`).join('')}
function themeNav(){const b=$('snTheme');if(b)b.innerHTML=th==='light'?'<i class="bi bi-moon-stars"></i><span>Dark mode</span>':'<i class="bi bi-brightness-high"></i><span>Light mode</span>'}
function renderOnline(err){const o=$('xres');if(!ONL.length){o.innerHTML='<p class="note">'+escH(err||'No packages found. Try another word.')+'</p>';return}
 o.innerHTML='<p class="note">Online results. Tap Add to switch one on for every build.</p>'+ONL.map((r,i)=>{const id='c_'+r.src+'_'+r.name.replace(/[^a-z0-9]+/gi,'_'),has=PLUGS.some(p=>p.id===id);return `<div class="xi xr"><i class="bi bi-box-seam"></i><span><b>${escH(r.name)}<em class="bd">${escH(r.src)}</em></b><small>${escH(r.desc||'No description')}</small><a href="${escH(r.url)}" target="_blank" rel="noopener noreferrer">View page</a></span><button type="button" class="xadd" data-xadd="${i}"${has?' disabled':''}>${has?'Added':'Add'}</button></div>`}).join('')}
async function searchOnline(){const q=$('xq').value.trim();if(q.length<2){toast('Type at least 2 letters');return}
 $('xres').innerHTML='<p class="note">Searching Packagist and npm…</p>';
 try{const r=await fetch('?api=plugin_search',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:JSON.stringify({q})});const j=await r.json();ONL=Array.isArray(j.results)?j.results:[];renderOnline(j.error)}catch(x){ONL=[];renderOnline('Could not search right now. Check your connection and try again.')}}
function addOnline(i){const r=ONL[i];if(!r)return;const id='c_'+r.src+'_'+r.name.replace(/[^a-z0-9]+/gi,'_');if(PLUGS.some(p=>p.id===id))return;
 const pm=r.src==='Packagist'?'composer':'npm',c={id,icon:'box-seam',label:r.name,desc:r.desc||('Package from '+r.src),custom:1,spec:'the '+r.src+' package "'+r.name+'" ('+(r.desc||'no description')+'), installed with '+pm+' and wired in with a small working example'};
 PLUGS.push(c);CPL.push(c);PLG.push(id);saveCPL();savePLG();renderOnline();drawX();drawNav();toast('Plugin added and switched on')}
function delCustom(id){const i=PLUGS.findIndex(p=>p.id===id&&p.custom);if(i<0)return;PLUGS.splice(i,1);CPL=CPL.filter(c=>c.id!==id);PLG=PLG.filter(x=>x!==id);saveCPL();savePLG();if(ONL.length)renderOnline();drawX();drawNav()}
function openX(kind){const T={plugins:['Plugins','Switch on features. They are added to every website build and change request.'],ext:['Extensions','Choose what AI Lab creates next.'],tpl:['Templates','Tap one to fill the message box, then edit it or send.']}[kind];$('xt').textContent=T[0];$('xnote').textContent=T[1];$('xdlg').dataset.k=kind;plq='';ONL=[];$('xq').value='';$('xres').innerHTML='';$('xsearch').hidden=kind!=='plugins';drawX();if(!$('xdlg').open)$('xdlg').showModal()}
function drawX(){const k=$('xdlg').dataset.k;$('xl').innerHTML=k==='plugins'?`<button type="button" class="xall" data-xall="${PLG.length===PLUGS.length?'off':'on'}"><i class="bi bi-${PLG.length===PLUGS.length?'toggle-off':'toggle-on'}"></i>${PLG.length===PLUGS.length?'Turn all off':'Turn all on'}</button>`+(PLUGS.filter(p=>!plq||(p.label+' '+p.desc).toLowerCase().includes(plq)).map(p=>`<button type="button" class="xi${PLG.includes(p.id)?' on':''}" data-xp="${escH(p.id)}" role="switch" aria-checked="${PLG.includes(p.id)}"><i class="bi bi-${p.icon}"></i><span><b>${escH(p.label)}</b><small>${escH(p.desc)}</small></span>${p.custom?`<span class="xdel" role="button" aria-label="Remove plugin" data-xdel="${escH(p.id)}"><i class="bi bi-trash"></i></span>`:''}<em class="sw"></em></button>`).join('')||'<p class="note">No installed plugin matches. Tap Online to search the web.</p>'):
  k==='ext'?EXTS.map(([c,l,i,d])=>`<button type="button" class="xi${c===cat?' on':''}" data-xe="${c}"><i class="bi bi-${i}"></i><span><b>${l}</b><small>${d}</small></span>${c===cat?'<i class="bi bi-check-lg ck"></i>':''}</button>`).join(''):
  TPLS.map((t,n)=>`<button type="button" class="xi" data-xt="${n}"><i class="bi bi-${t.icon}"></i><span><b>${t.t}</b><small>${t.d}</small></span><i class="bi bi-chevron-right ck" style="color:var(--mut)"></i></button>`).join('')}
function IMGCHIPS(){return pimg.map((u,i)=>`<span class="ft"><img src="${u}" alt="Attached image ${i+1}" data-zoom><button type="button" data-ri="${i}" aria-label="Remove image ${i+1}"><i class="bi bi-x-lg"></i></button></span>`).join('')}
function zoomImg(src){const d=document.createElement('div');d.className='lb';d.innerHTML='<img alt="Attached image, enlarged">';d.firstChild.src=src;const x=()=>{d.remove();removeEventListener('keydown',k)},k=e=>{if(e.key==='Escape')x()};d.onclick=x;addEventListener('keydown',k);document.body.appendChild(d)}
function shrink(f){return new Promise((ok,no)=>{const u=URL.createObjectURL(f),im=new Image();im.onload=()=>{URL.revokeObjectURL(u);const M=960,r=Math.min(1,M/Math.max(im.width,im.height)),w=Math.max(1,Math.round(im.width*r)),h=Math.max(1,Math.round(im.height*r)),c=document.createElement('canvas');c.width=w;c.height=h;const x=c.getContext('2d');let o='';
  if(/^image\/(png|webp|gif|svg)/.test(f.type)){x.drawImage(im,0,0,w,h);o=c.toDataURL('image/png');if(o.length>350000)o=''}
  if(!o){x.fillStyle='#fff';x.fillRect(0,0,w,h);x.drawImage(im,0,0,w,h);o=c.toDataURL('image/jpeg',.75)}ok(o)};im.onerror=()=>{URL.revokeObjectURL(u);no()};im.src=u})}
async function addImages(list){for(const f of list){if(pimg.length>=4){toast('Up to 4 images per message');break}
  if(f.size>12e6){toast((f.name||'Image')+' is over 12 MB');continue}
  try{pimg.push(await shrink(f))}catch(e){toast((f.name||'Image')+': could not read this image')}}drawFiles();syncBtn();$('prompt').focus()}
function kfmt(n){return n>999?(n/1000).toFixed(1)+'k':String(n)}
function drawFiles(){const pending=cur&&cur.files?cur.files.filter(f=>pend.includes(f.name)):[],zips=new Map(),rows=[];
 for(const f of pending){const m=/^(.+?\.zip)(?: \(file list\)|\/.+)$/i.exec(f.name);
  if(m){let z=zips.get(m[1]);if(!z){z={name:m[1],n:0,len:0};zips.set(m[1],z);rows.push({z})}if(!/ \(file list\)$/.test(f.name))z.n++;z.len+=f.text.length}
  else rows.push({f})}
 $('fchips').innerHTML=IMGCHIPS()+rows.map(r=>r.z
  ?`<span class="fc" title="${esc(r.z.name)}"><i class="bi bi-file-earmark-zip"></i><span class="fn">${esc(r.z.name)}</span><small>${r.z.n} file${r.z.n===1?'':'s'} · ${kfmt(r.z.len)} chars</small><button type="button" data-rmz="${esc(r.z.name)}" aria-label="Remove ${esc(r.z.name)}"><i class="bi bi-x-lg"></i></button></span>`
  :`<span class="fc" title="${esc(r.f.name)}"><i class="bi bi-paperclip"></i><span class="fn">${esc(r.f.name)}</span><small>${kfmt(r.f.text.length)} chars</small><button type="button" data-rm="${esc(r.f.name)}" aria-label="Remove ${esc(r.f.name)}"><i class="bi bi-x-lg"></i></button></span>`).join('')}
/* files */
async function readZip(f){
  const buf=new Uint8Array(await f.arrayBuffer()),dv=new DataView(buf.buffer),dec=new TextDecoder('utf-8'),out=[],list=[];
  let e=-1;for(let i=buf.length-22;i>=Math.max(0,buf.length-65600);i--){if(dv.getUint32(i,true)===0x06054b50){e=i;break}}
  if(e<0)throw new Error('not a zip');
  let n=dv.getUint16(e+10,true),p=dv.getUint32(e+16,true);
  for(let k=0;k<n&&p+46<=buf.length&&dv.getUint32(p,true)===0x02014b50;k++){
    const fl=dv.getUint16(p+8,true),me=dv.getUint16(p+10,true),cs=dv.getUint32(p+20,true),us=dv.getUint32(p+24,true),nl=dv.getUint16(p+28,true),el=dv.getUint16(p+30,true),cl=dv.getUint16(p+32,true),lo=dv.getUint32(p+42,true);
    const nm=dec.decode(buf.subarray(p+46,p+46+nl));p+=46+nl+el+cl;
    if(nm.endsWith('/'))continue;
    list.push(nm+' ('+us+' bytes)');
    if(/(^|\/)(__MACOSX|\.git|node_modules)\//.test(nm)||(fl&1))continue;
    try{
      const ds=lo+30+dv.getUint16(lo+26,true)+dv.getUint16(lo+28,true);let data=buf.subarray(ds,ds+cs);
      if(me===8){const r=new Response(new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate-raw')));data=new Uint8Array(await r.arrayBuffer())}
      else if(me!==0)continue;
      const t=dec.decode(data);if(/\u0000/.test(t.slice(0,3000)))continue;
      out.push({name:f.name+'/'+nm,text:t})}catch(x){}}
  out.unshift({name:f.name+' (file list)',text:list.join('\n')});return out}
async function addFiles(list){list=[...list];const im=list.filter(f=>/^image\//.test(f.type));if(im.length){await addImages(im);list=list.filter(f=>!/^image\//.test(f.type))}const recs=[];for(const f of list){
  try{
    let head=new Uint8Array(await f.slice(0,4).arrayBuffer());
    if(/\.zip$/i.test(f.name)||(head[0]===0x50&&head[1]===0x4b&&head[2]===3&&head[3]===4)){try{const z=await readZip(f);recs.push(...z);toast(f.name+': unpacked '+(z.length-1)+' text file'+(z.length===2?'':'s'));continue}catch(x){}}
    let t=await f.text();
    if(/\u0000/.test(t.slice(0,3000)))t='[Binary file: '+f.name+', '+f.size+' bytes'+(f.type?', '+f.type:'')+'. Its contents cannot be read as text, only its name and size are shared with the AI.]';
    recs.push({name:f.name,text:t})}catch(e){toast(f.name+': could not be read')}}addRecs(recs)}
function addRecs(recs){for(const r of recs){
  cur.files=cur.files.filter(x=>x.name!==r.name).concat({name:r.name,text:r.text});if(!pend.includes(r.name))pend.push(r.name)}touch();drawFiles()}
function fileData(){let b=400000,o='';for(const f of cur.files){if(b<=0)break;const s=f.text.slice(0,b);b-=s.length;o+=`### ${f.name}\n${s}${s.length<f.text.length?'\n[truncated]':''}\n\n`}return o}
function analystCtx(){let c='Category chosen by the user: '+cat+'\n'+(ACTIMG.length?'Images attached to this message: '+ACTIMG.length+'\n':'')+'Existing page: '+(lastHtml?'yes':'no')+'\nTarget stack: '+STK($('stack').value).label+'\nLanguage: '+$('lang').selectedOptions[0].text+'\nRun on: '+SRV($('srv').value).label+' ('+envMode+')\n';
  if(cur.files.length){c+='Attached files:\n';let b=28000;cur.files.forEach(f=>{const per=Math.min(8000,Math.max(2000,Math.floor(b/Math.max(1,cur.files.length))));const s=f.text.slice(0,Math.min(per,b));b-=s.length;c+=`- ${f.name} (${f.text.length} chars${s.length<f.text.length?', showing first '+s.length:''}):\n${s}\n\n`})}
  const rec=cur.msgs.slice(-7,-1).map(m=>(m.r==='u'?'User: ':'Assistant: ')+String(m.t||(m.an&&m.an.summary)||'built a page').slice(0,200));
  return rec.length?c+'\nRecent conversation:\n'+rec.join('\n'):c}
/* sending */
const stoppedMsg=(el,an)=>{const t='Stopped. Nothing more was run for this message.';el.innerHTML=anHtml(an)+'<div class="tx">'+esc(t)+'</div>';cur.msgs.push({r:'a',k:'text',t,an});touch();scrollEnd()};
async function gate(){if(stopped)throw new Error('STOP');if(paused){toast('Paused: tap play to continue');await new Promise(r=>{resumeFn=r});resumeFn=null}if(stopped)throw new Error('STOP')}
function pzUI(){const b=$('pause');b.classList.toggle('on',paused);b.innerHTML='<i class="bi bi-'+(paused?'play-fill':'pause-fill')+'"></i>';b.title=paused?'Resume':'Pause after the current step';b.setAttribute('aria-label',paused?'Resume':'Pause')}
function syncBtn(){const b=$('run'),has=!!$('prompt').value.trim()||pimg.length>0;
  if(busy&&!has){b.classList.add('stop');b.innerHTML='<i class="bi bi-stop-fill"></i><span>Stop</span>';b.title=STREAM?'Stop generating':'Stop';b.setAttribute('aria-label',STREAM?'Stop generating':'Stop')}
  else{b.classList.remove('stop');b.innerHTML='<i class="bi bi-send-fill"></i><span>'+(busy?'Queue':'Send')+'</span>';b.title=busy?'Queue this message':'Send';b.setAttribute('aria-label',busy?'Queue message':'Send')}}
function stopRun(){if(!busy)return;stopped=true;paused=false;pzUI();if(resumeFn)resumeFn();
  if(STREAM){stopStream();return}   // the reply is being written on the server: stop it THERE first, then close the local reader
  if(ctl)ctl.abort()}
function togglePause(){if(!busy)return;paused=!paused;pzUI();if(!paused&&resumeFn)resumeFn();toast(paused?'Will pause after the current step finishes':'Resumed')}
function qSave(){const m=(img)=>queue.map(q=>({t:q.t,f:q.f||[],i:img?(q.i||[]):[],cv:q.cv&&q.cv.id}));try{localStorage.setItem('tri_queue',JSON.stringify(m(true)))}catch(e){try{localStorage.setItem('tri_queue',JSON.stringify(m(false)))}catch(x){}}}
function qLoad(){try{const a=JSON.parse(localStorage.getItem('tri_queue')||'[]');if(Array.isArray(a))queue=a.filter(q=>q&&typeof q.t==='string').map(q=>({t:q.t,f:Array.isArray(q.f)?q.f:[],i:Array.isArray(q.i)?q.i:[],cv:convs.find(c=>c.id===q.cv)||null}))}catch(e){queue=[]}}
function runNext(){if(busy||leaving||!queue.length)return;const n=queue.shift();drawQueue();if(n.cv&&n.cv!==cur&&convs.includes(n.cv))openConv(n.cv);pend=(n.f||[]).slice();pimg=(n.i||[]).slice();drawFiles();setTimeout(()=>guard(()=>handle(n.t)),0)}
function drawQueue(){qSave();qView()}
/* each chat shows only ITS OWN queued messages (the list keeps the real index for edit and remove) */
function qView(){const q0=$('qlist');if(!q0)return;q0.innerHTML=queue.map((q,i)=>[q,i]).filter(([q])=>!q.cv||q.cv===cur).map(([q,i])=>`<div class="qi"><i class="bi bi-hourglass-split q"></i><span>${esc(q.t)}</span><small>queued</small><button type="button" data-qe="${i}" aria-label="Edit queued message"><i class="bi bi-pencil"></i></button><button type="button" data-qx="${i}" aria-label="Remove queued message"><i class="bi bi-x-lg"></i></button></div>`).join('')}
async function guard(fn){if(busy)return;busy=true;stopped=false;paused=false;ctl=new AbortController();$('pause').hidden=false;pzUI();syncBtn();
  try{await fn()}catch(e){
    if(stopped||(e&&(e.name==='AbortError'||e.message==='STOP'))){const t='Stopped.';bub('a','<div class="tx">'+t+'</div>');cur.msgs.push({r:'a',k:'text',t});touch()}
    else{const raw=String(e&&e.message||e||''),t=friendlyErr(raw)||('Something went wrong. '+(raw?raw.slice(0,160):'Please try again.'));const d=bub('a','<div class="tx" title="'+esc(raw.slice(0,300))+'">'+esc(t)+'</div>');cur.msgs.push({r:'a',k:'text',t});touch()}}
  busy=false;ctl=null;stopped=false;paused=false;resumeFn=null;$('pause').hidden=true;syncBtn();
  runNext()}
function send(){let t=$('prompt').value.trim();if(!t&&!pimg.length)return;if(matchMedia('(pointer:coarse)').matches)$('prompt').blur();if(!t)t='Use the attached image'+(pimg.length>1?'s':'')+'.';
  if(busy){queue.push({t,f:pend.slice(),i:pimg.slice(),cv:cur});pend=[];pimg=[];drawFiles();$('prompt').value='';grow();syncBtn();drawQueue();toast('Queued: it runs right after the current reply');return}
  $('prompt').value='';grow();syncBtn();guard(()=>handle(t))}
function startEdit(d){const m=d&&d._m;if(!m)return;if(busy){toast('Stop the current reply first');return}
  d.classList.add('editing');d.innerHTML='<textarea class="eta" rows="3" aria-label="Edit message"></textarea><div class="eb"><button type="button" class="mini ec">Cancel</button><button type="button" class="mini es">Save and resend</button></div>';
  const ta=d.querySelector('textarea');ta.value=m.t;ta.focus();ta.setSelectionRange(ta.value.length,ta.value.length)}
function editResend(d){const m=d._m,text=d.querySelector('textarea').value.trim();if(!text||busy)return;
  const i=cur.msgs.indexOf(m);if(i<0)return;const f=(m.f||[]).slice(),im=(m.i||[]).slice();
  cur.msgs=cur.msgs.slice(0,i);if(i===0)cur.title=text.slice(0,44);touch();openConv(cur);pend=f;pimg=im;guard(()=>handle(text))}
const KW=[['logo',/\blogo\b/],['banner',/\bbanner\b|\bheader graphic\b/],['video',/\bvideo\b|\banimation\b/],['image',/\b(image|picture|photo|illustration|poster)\b/]];
/* every kind of deliverable named in the text, in the order it was written */
function kindsIn(t){const l=t.toLowerCase();return KW.map(([k,re])=>[k,l.search(re)]).filter(x=>x[1]>=0).sort((a,b)=>a[1]-b[1]).map(x=>x[0])}
function taskList(text,ks,by){return ks.map(k=>({intent:k,summary:'Create the '+k+' from your request',brief:text+'\n\nCreate ONLY the '+k+' part of this request.',reply:'',by}))}
const fb=(text,why)=>{
  const w=String(why||''),t=text.trim(),l=t.toLowerCase(),words=t.split(/\s+/).filter(Boolean).length;
  const tip=friendlyErr(w,'analyst')||'';
  const ks=kindsIn(t),base={brief:t,reply:'',fallback:true,by:tip||w.slice(0,120)};
  if(ks.length>1)return{...base,intent:ks[0],summary:'Analyzer unavailable — doing each part of your request: '+ks.join(' + '),tasks:taskList(t,ks,(tip||w).slice(0,90))};
  if(ks.length)return{...base,intent:ks[0],summary:'Analyzer unavailable — using the '+ks[0]+' request as written'};
  // Config / chat about AI Lab itself → treat as question, not a website refine
  const aboutLab=/\b(grok|gemini|claude|openai|chatgpt|api key|api keys|model|models|routing|failover|settings|config\.php|provider|analyzer|readme|how (do|does|to)|what (is|are)|explain|read (this|the) file)\b/.test(l);
  if(aboutLab)return{...base,intent:'question',summary:'Analyzer unavailable — answering from your message',reply:tip||('I could not fully analyze that, but it looks like a question about settings or files. Open Settings → API keys / Routing to change models, or rephrase your question.')};
  const build=/\b(website|web ?site|landing page|page|app|dashboard|form|login|shop|store|portfolio|blog|navbar|build|create|make|design)\b/.test(l)&&words>=4;
  const changePage=/\b(change|update|fix|refine|edit|modify)\b/.test(l)&&/\b(page|site|website|layout|section|colour|color|button|header|footer|style)\b/.test(l)&&words>=4;
  if(lastHtml&&changePage)return{...base,intent:'refine',summary:'Analyzer unavailable — applying your change directly'};
  if(build)return{...base,intent:'build',summary:'Analyzer unavailable — building your request directly'};
  const help=tip||'The Analyzer AI did not answer.';
  return{...base,intent:'question',summary:'Could not read your message',
    reply:help+' I tried every AI that is switched on and none could answer, so nothing was built. Open Settings → API keys, check one AI (Gemini and Groq both have free keys), press Test connection, then send your message again.'};
};
async function handle(text){const imgs=pimg.slice();pimg=[];ACTIMG=imgs;api.w=0;drawFiles();try{await handle0(text,imgs)}finally{ACTIMG=[]}}
async function handle0(text,imgs){
  runClear();
  if(!cur.msgs.length)$('msgs').innerHTML='';
  const um={r:'u',t:text,f:pend.slice(),i:imgs};pend=[];drawFiles();cur.msgs.push(um);if(cur.title==='New chat')cur.title=text.slice(0,44);
  $('msgs').appendChild(drawMsg(um));touch();scrollEnd();
  const ro=opts(),ael=bub('a','<div class="an"><span class="sp"></span><span>Analyzing your request…</span></div>');let an;
  if(cat==='auto'||cat==='chat'){learnName(text);if(cat==='chat'||GREET.test(text.trim())||(cat==='auto'&&quickChat(text,imgs))){await runChat(ael,text,ro);return}}
  if(CREATIVE.includes(cat)){const ks=kindsIn(text);if(ks.length>1&&ks.includes(cat)){await runTasks(ael,{intent:ks[0],summary:'',tasks:taskList(text,ks,'Category: '+cat)},text);return}
    if(cat==='support'){const h=supportHist(),r=await supportIntake(text,h,ro);if(stopped)return stoppedMsg(ael,null);
      const a0={intent:'support',summary:text.slice(0,160),brief:r.brief||h||text,reply:'',by:'Category: support'};
      if(!r.ready){cur.msgs.push({r:'a',k:'text',t:r.reply,an:a0});touch();await showText(ael,a0,r.reply);return}
      ael.innerHTML=anHtml(a0)+'<div class="st"></div>';await runCreative(ael,a0,a0.brief);return}
    an={intent:cat,summary:text.slice(0,160),brief:text,reply:'',by:'Category: '+cat};ael.innerHTML=anHtml(an)+'<div class="st"></div>';await runCreative(ael,an,text);return}
  const aby=s=>(s.failover_used&&s.requested!==s.used?(NAMES[s.requested]||s.requested)+' unavailable \u2192 ':'')+(NAMES[s.used]||s.used)+' \u00b7 '+s.ms+' ms';
  if(!liveAIs().length)an=fb(text,'No AI is active');else try{const lv=liveAIs(),pv=ro.analyst&&lv.includes(ro.analyst)?ro.analyst:lv[0],s=await api('step',{agent:'analyst',provider:pv,n:0,prompt:text,ctx:analystCtx(),...ro}),j=s.status==='ok'?parseJSON(s.output):null;
    if(j&&ALLINT.includes(j.intent))an={intent:j.intent==='refine'&&!lastHtml?'build':j.intent,summary:String(j.summary||text).slice(0,160),brief:String(j.brief||text),reply:String(j.reply||''),by:aby(s)};
    else if(s.status==='ok'&&s.output){/* the AI answered in plain words instead of JSON: use its words as the reply */const g=fb(text,'');an=g.intent==='question'?{intent:'question',summary:text.slice(0,160),brief:text,reply:String(s.output).trim(),by:aby(s)}:{...g,by:aby(s)}}
    else an=fb(text,s.error);
    if(j&&Array.isArray(j.tasks)){const by=aby(s),tl=j.tasks.filter(x=>x&&ALLINT.includes(x.intent)&&x.intent!=='question').slice(0,4).map(x=>({intent:x.intent==='refine'&&!lastHtml?'build':x.intent,summary:String(x.summary||x.brief||text).slice(0,160),brief:String(x.brief||text),reply:'',by}));if(tl.length>1)an.tasks=tl}
    if(!an.tasks&&!an.fallback){const ks=kindsIn(text);if(ks.length>1&&CREATIVE.includes(an.intent)&&ks.includes(an.intent))an.tasks=taskList(text,ks,an.by)}}
  catch(e){an=fb(text,e.message)}
  if(stopped)return stoppedMsg(ael,null);
  if(an.intent==='question'){
    // Large attached files: run a deeper review pass with more of the file content (writer agent)
    const big=cur.files.some(f=>f.text&&f.text.length>4000);
    if(big&&ro.creative){ael.innerHTML='<div class="an"><span class="sp"></span><span>Reading your files…</span></div>';
      try{const data=fileData(),s=await api('step',{n:1,agent:'writer',kind:'other',provider:ro.creative,prompt:text+(an.reply?'\n\nFirst-pass notes from the Analyzer:\n'+an.reply:''),data,ctx:'The user attached file(s) and asked for analysis or review. Use the attached data. Be specific: quote relevant lines, name risky rules or patterns, and give concrete findings. If the file is truncated, say so.',...ro});
        if(stopped)return stoppedMsg(ael,an);
        const t=(s.status==='ok'&&s.output)?String(s.output).trim():(an.reply||an.summary);
        cur.msgs.push({r:'a',k:'text',t,an:{...an,by:(an.by?an.by+' → ':'')+(NAMES[s.used]||ro.creative)+' · '+(s.ms||0)+' ms'}});touch();await showText(ael,cur.msgs[cur.msgs.length-1].an,t);return}
      catch(e){/* fall through to analyzer-only reply */}}
    const t=an.reply||an.summary;cur.msgs.push({r:'a',k:'text',t,an});touch();await showText(ael,an,t);return}
  if(an.tasks&&an.tasks.length>1){await runTasks(ael,an,text);return}
  ael.innerHTML=anHtml(an)+'<div class="st"></div>';
  if(CREATIVE.includes(an.intent)){await runCreative(ael,an,text);return}
  await runPipeline(ael,an,text,an.intent==='refine')}
/* One message that asks for several things (for example a logo AND a banner): run each one in turn, each in its own reply. */
async function runTasks(ael,an,text){const list=an.tasks,n=list.length;
  for(let i=0;i<n;i++){if(stopped)break;const t={...list[i],summary:'('+(i+1)+'/'+n+') '+list[i].summary},el=i?bub('a',''):ael;
    el.innerHTML=anHtml(t)+'<div class="st"></div>';
    if(CREATIVE.includes(t.intent))await runCreative(el,t,t.brief||text);else await runPipeline(el,t,t.brief||text,t.intent==='refine')}}
function rebuild(run){guard(async()=>{const um={r:'u',t:'Rebuild: '+run.prompt.slice(0,80)};cur.msgs.push(um);$('msgs').appendChild(drawMsg(um));
  const an={intent:'build',summary:'Rebuilding from the saved brief',brief:run.brief||run.prompt},el=bub('a',anHtml(an)+'<div class="st"></div>');touch();await runPipeline(el,an,run.prompt,false)})}
async function runPipeline(el,an,text,refine,rs){
  {const pt=plugText();if(pt&&an&&typeof an.brief==='string'&&!an.brief.includes('Also include these plugins'))an={...an,brief:an.brief+pt}}
  const mode=$('fe').value,ro=opts(),fes=mode==='both'?capable('fe').slice(0,refine?1:2):(mode?[mode]:[]),data=fileData();lastReq={prompt:text,...ro};
  const fixed=rs?rs.fixed:[...fes.map(p=>['frontend',p]),['backend',ro.backend],['security',ro.security]],lack=rs?null:(fes.length?fixed.find(([a,p])=>!p):['frontend']);
  if(lack)throw new Error('No AI is assigned to the '+ROLE[lack[0]]+'. Open Settings > Routing > AI models and turn one on for it.');
  const conv=cur,here=()=>cur===conv,st=el.querySelector('.st'),done=rs?rs.done.slice():[];RUN={conv,el};
  if(rs){lastHtml=refine?(rs.lh||''):'';const f=[...done].reverse().find(x=>x&&x.agent==='frontend'&&(x.html||x.output));if(f){const h=f.html||exH(f.output);if(h){lastHtml=h;$('prev').srcdoc=pvDoc(h);$('pv').classList.add('has')}}}
  const cl={run_id:null,status:'running',failover_used:false,steps:[]};last=cl;sel=0;$('pkgcard').hidden=true;$('insp').textContent='Running…';
  const paint=c=>{st.innerHTML=stepsHtml(fixed,done,c,st);if(here()){drawPipe(fixed.map(([a,p],i)=>done[i]||{a,p,live:i===c}),true);scrollEnd()}};
  try{
    const rid=rs?rs.rid:(await api('begin',{prompt:text,...ro})).run_id;let fe=rs?rs.fe||'':'',be=rs?rs.be||'':'';
    const ck=()=>runSave({cid:conv.id,text,an,refine,rid,fixed,done:done.filter(Boolean),fe,be,lh:refine?(rs?rs.lh:lastHtml)||'':''});ck();
    for(let i=rs?done.length:0;i<fixed.length;i++){await gate();st.dataset.t=Date.now();paint(i);const [a,p]=fixed[i];let variant='draft',ctx='',ctx2='';
      if(a==='frontend'){if(refine){variant='refine';ctx=lastHtml}else if(i===1){variant='improve';ctx=done[0].output}}else if(a==='backend')ctx=fe;else{ctx=fe;ctx2=be}
      const s=await api('step',{run_id:rid,n:i+1,agent:a,provider:p,variant,prompt:an.brief,data,ctx,ctx2,...ro});
      done[i]=s;if(here()){last=cl;cl.steps=done.filter(Boolean)}
      if(a==='frontend'){fe=s.output||'';if(s.html){if(here()){lastHtml=s.html;$('prev').srcdoc=pvDoc(s.html);$('pv').classList.add('has')}(done.log=done.log||[]).push({t:'Updated the live preview',after:i,st:'ok',n:Math.max(1,Math.round(s.html.length/1024))+' KB of HTML shown in the preview'})}}else if(a==='backend')be=s.output||'';
      ck();if(here())drawInsp()}
    const fo=done.some(x=>x.failover_used),stt=done.some(x=>x.status==='error')?'error':'ok';
    await api('finish',{run_id:rid,status:stt,failover_used:fo});
    const run={prompt:text,brief:an.brief,stack:ro.stack,run_id:rid,status:stt,failover_used:fo,steps:done.filter(Boolean)};runClear();RUN=null;
    paint(-1);addReply(el,run);conv.msgs.push({r:'a',k:'run',an,run});touchC(conv);
    if(here()){last=run;drawPipe(done);drawTl();sbar();drawInsp();pi=0;drawPkg();if(innerWidth<=900)toast('Preview ready: tap the preview button')}else toast('Your build is ready in \u201c'+conv.title+'\u201d')
  }catch(e){RUN=null;if(stopped){runClear();const t='Stopped. Nothing more was run for this message.';el.innerHTML=anHtml(an)+'<div class="tx">'+esc(t)+'</div>';conv.msgs.push({r:'a',k:'text',t,an});touchC(conv);return}
    if(leaving||(/failed to fetch|networkerror|load failed|network request failed|aborted/i.test(String(e&&e.message||e))&&(await new Promise(r=>setTimeout(r,300)),leaving)))return;   // refresh in progress: keep the checkpoint, resume on load
    runClear();const raw=String(e&&e.message||e||''),t=friendlyErr(raw)||('Something went wrong. '+(raw?raw.slice(0,160):'Please try again.'));el.innerHTML=anHtml(an)+'<div class="tx" title="'+esc(raw.slice(0,300))+'">'+esc(t)+'</div>';conv.msgs.push({r:'a',k:'text',t,an});touchC(conv)}}
function grow(){const p=$('prompt');p.style.height='auto';p.style.height=Math.min(p.scrollHeight,160)+'px'}
/* ---- Creative studio: image, logo, banner, video and other written content ---- */
const CREATIVE=['image','logo','banner','video','support','other'],ALLINT=['build','refine','question',...CREATIVE],ASP=['1:1','16:9','9:16','4:3','3:4','3:2','2:3','21:9'];
const KL={image:['image','Image'],logo:['logo','Logo'],banner:['banner','Banner'],video:['video','Video'],support:['support','Support bot'],other:['other','Write']};
const MN={pollinations:'Pollinations',veo:'Veo'},nm=x=>NAMES[x]||MN[x]||x;
Object.assign(IC,{director:'CD',image:'IM',vector:'SV',video:'VD',writer:'WR'});
Object.assign(ROLE,{director:'Creative Director',image:'Image Generator',vector:'Vector Designer',video:'Video Generator',writer:'Writer'});
const CATS=[['auto','Auto','magic'],['chat','Chat','chat-dots'],['website','Website','window'],['image','Image','image'],['logo','Logo','patch-check'],['banner','Banner','aspect-ratio'],['video','Video','camera-video'],['support','Support bot','headset'],['other','Other','chat-square-text']];
const PH={auto:'Ask anything',chat:'Say hi or ask anything',website:'Describe the website or page to build',image:'Describe the image you want',logo:'Brand name and style, for example: AI Lab, modern, blue, minimal',banner:'Banner purpose and text, for example: sale banner for a coffee shop',video:'Describe the video: scene, motion, mood (about 8 seconds)',support:'Business name, what you sell, persona, support email, live-agent link',other:'Ask for copy, captions, scripts, names, plans or documents'};
let cat='auto';try{cat=localStorage.getItem('tri_cat')||'auto'}catch(e){}if(!PH[cat])cat='auto';
function drawCats(){$('cats').innerHTML=CATS.map(([k,l,i])=>`<button type="button" class="cat ${k===cat?'on':''}" data-k="${k}" role="tab" aria-selected="${k===cat}"><i class="bi bi-${i}"></i>${l}</button>`).join('');$('prompt').placeholder=PH[cat];drawNav();drawMode();const on=$('cats').querySelector('.on');if(on&&on.scrollIntoView)on.scrollIntoView({block:'nearest',inline:'nearest'})}
$('cats').onclick=e=>{const b=e.target.closest('.cat');if(!b)return;cat=b.dataset.k;try{localStorage.setItem('tri_cat',cat)}catch(x){}drawCats();$('prompt').focus()};
(function(){let t={};try{t=JSON.parse(localStorage.getItem('tri_media')||'{}')||{}}catch(e){}
 ['imgp','vdp','lgo'].forEach(id=>{if(t[id]&&[...$(id).options].some(o=>o.value===t[id]))$(id).value=t[id];$(id).onchange=()=>{t[id]=$(id).value;try{localStorage.setItem('tri_media',JSON.stringify(t))}catch(e){}}})})();
function mediaGuide(){return `<details class="g"><summary>Images, logos, banners, video <small class="free">free option</small></summary><div class="b"><ol><li><b>Free, no key:</b> choose Pollinations as the image model in Settings &gt; Routing. Prompts go to pollinations.ai, so keep private text out of them.</li><li><b>Gemini image or ChatGPT image</b> use the Gemini or ChatGPT key you already saved. If one fails, the app retries on Pollinations.</li><li><b>Logos and banners</b> can also come back as an editable SVG written by your Backend model. Any model works, including free Groq.</li><li><b>Video</b> uses Veo through your Gemini key (paid, a minute or more per clip, about 8 seconds long). Pick Storyboard only for a free shot list and a ready-to-paste prompt.</li><li>Files are saved in the <code>media</code> folder next to <code>index.php</code> and deleted after 30 days. Model names are in <code>config.php</code> (MEDIA_MODELS).</li></ol></div></details>`}
/* Support bot intake: an AI reads every message so far, keeps the details already given and asks only for what is missing */
const SUPEX='Example: Business: Aron Gadgets, online store selling phones and accessories. Persona: friendly, patient Pinoy tech specialist. Support email: support@arongadgets.com. Live agent link: arongadgets.com/live-chat';
function supportHist(){const o=[];for(let i=cur.msgs.length-1;i>=0&&o.length<8;i--){const m=cur.msgs[i];if(m.r==='a'){if(m.k==='media'&&m.kind==='support')break;if(!(m.an&&m.an.intent==='support'))break}else if(m.r==='u')o.unshift(m.t)}return o.join('\n')}
function supportBrief(f){const L=[['name','Website or business name'],['offer','What it sells or does'],['persona','Assistant persona'],['contact','Support email or contact link'],['live','Live-agent button or link']];return L.filter(([k])=>f&&String(f[k]||'').trim()).map(([k,l])=>l+': '+String(f[k]).trim()).join('\n')}
function supportLocal(h){const w=h.split(/\s+/).filter(Boolean).length,ok=w>=10&&/(sell|store|shop|business|website|service|app|offer)/i.test(h);
  return{ready:ok,brief:h,reply:ok?'':'I could not tell your business name and what it offers yet. Please send:\n\n1. Website or business name\n2. What you sell or offer\n3. Persona, support email and live-agent link (optional)\n\n'+SUPEX}}
async function supportIntake(text,h,ro){
  if(!ro.creative)return supportLocal(h||text);
  try{const s=await api('step',{n:1,agent:'writer',kind:'supportintake',provider:ro.creative,prompt:text,ctx:h||text,...ro}),j=s.status==='ok'?parseJSON(s.output):null;
    if(!j||typeof j!=='object')return supportLocal(h||text);
    const f=j.fields&&typeof j.fields==='object'?j.fields:{},ready=j.ready===true&&String(f.name||'').trim()&&String(f.offer||'').trim();
    if(ready)return{ready:true,brief:supportBrief(f)||h||text,reply:''};
    const rp=String(j.reply||'').trim();return{ready:false,brief:'',reply:rp||supportLocal(h||text).reply}}
  catch(e){return supportLocal(h||text)}}
/* Chat: instant greeting that knows your name, and a fast direct reply with no analyzer step */
function userName(){let n='';try{n=localStorage.getItem('tri_name')||''}catch(e){}if(n)return n;const a=(typeof acctName==='function'&&KS&&KS.uni?acctName(KS.uni):'')||'';return /^(default|personal|work|client.*)?$/i.test(a.trim())?'':a.trim()}
function learnName(t){const m=t.match(/\b(?:my name is|call me|ako si|ako po si|ang pangalan ko ay|tawagin mo akong)\s+([A-Za-z\u00C0-\u024F][A-Za-z\u00C0-\u024F.-]{1,24})\b/i);if(!m)return'';const n=m[1][0].toUpperCase()+m[1].slice(1);try{localStorage.setItem('tri_name',n)}catch(e){}return n}
const GREET=/^(hi+|hello+|hey+|yo|hola|uy|oi|kumusta|kamusta|musta|kumusta ka|good (morning|afternoon|evening)|magandang (umaga|hapon|gabi)|hi there|hello there)[\s!.?,]*$/i;
function chatAI(ro){const lv=liveAIs();return ro.creative&&lv.includes(ro.creative)?ro.creative:(ro.analyst&&lv.includes(ro.analyst)?ro.analyst:lv[0])}
/* Auto fast path: plain questions and small talk go straight to one AI; anything that looks like a build, a change or a creative job still goes through the Analyzer */
const BUILDY=/\b(build|create|make|generate|design|develop|code|program|implement|website|web ?site|web ?app|webpage|page|landing|app|application|dashboard|form|login|logo|banner|image|picture|photo|video|poster|illustration|refine|rebuild|redesign|change|update|modify|edit|fix|add|remove|replace|rename|convert|package|zip|stack|gumawa|lagyan|palitan|ayusin)\b/i;
const ASKY=/^(what|whats|what's|how|why|who|whom|when|where|which|can|could|would|should|is|are|am|do|does|did|will|tell|explain|define|meaning|ano|anong|paano|bakit|sino|saan|kailan|ilan|pwede|puwede|may|meron|okay|ok|thanks|thank|salamat|hi|hello|hey|kumusta|good)\b/i;
function quickChat(text,imgs){const t=text.trim();if(!t||t.length>400||(imgs&&imgs.length)||(cur.files&&cur.files.length)||BUILDY.test(t))return false;return /\?\s*$/.test(t)||ASKY.test(t)||t.split(/\s+/).length<=5}
/* ---- Resumable chat ----
   The reply is written by a worker on the server and saved in MySQL as it grows. Refreshing or closing this page never stops it:
   the page reads it again (history, then a read-only stream or 1-second polling). Only the Stop button calls ?api=chat_stop. */
async function capi(a,body,q){const r=await fetch('?api='+a+(q||''),{method:body?'POST':'GET',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:body?JSON.stringify(body):undefined,cache:'no-store'});
  let j={};try{j=await r.json()}catch(e){}
  if(!r.ok){const er=new Error(j.error||('HTTP '+r.status));er.status=r.status;er.nodb=!!j.nodb;throw er}return j}
const byLine=j=>{const mt=j.meta||{},u=mt.used||j.provider;return u?(mt.failover_used&&mt.requested&&mt.requested!==u?(NAMES[mt.requested]||mt.requested)+' unavailable \u2192 ':'')+(NAMES[u]||u)+' \u00b7 '+(mt.ms||j.ms||0)+' ms'+(j.status==='stopped'?' \u00b7 stopped':''):'Chat'};
function paintChat(el,m){const gen=m.st==='generating';
  if(gen&&!m.t){el.innerHTML='<div class="an"><span class="sp"></span><span>Thinking…</span></div>';return}
  el.innerHTML=txHead(m.an)+'<div class="tx">'+fmtTx(m.t)+(gen?'<span class="tcur"></span>':'')+'</div>'+(m.err&&m.t?'<div class="tx">'+esc(friendlyErr(m.err,'writer')||m.err)+'</div>':'')+metaHtml(m.an,gen)}
/* Follow one generation until it is completed, stopped or failed. Used right after sending AND after a page load. Resolves when it ends. */
function followStream(el,m,o){return new Promise(resolve=>{
  const S={sid:m.sid,m,es:null,tm:0,wd:0,pt:0,fin:false,stopping:false};STREAM=S;$('pause').hidden=true;syncBtn();
  const near=()=>{const b=$('msgs');return b.scrollHeight-b.scrollTop-b.clientHeight<140};
  const paint=()=>{S.pt=0;if(S.fin)return;const n=near();paintChat(el,m);if(n)scrollEnd()};
  const soon=()=>{if(!S.pt)S.pt=setTimeout(paint,80)};
  const close=()=>{if(S.es){S.es.close();S.es=null}clearTimeout(S.tm);clearTimeout(S.wd);clearTimeout(S.pt);S.pt=0};
  S.end=j=>{if(S.fin)return;S.fin=true;close();
    const st=(j&&j.status)||'stopped';if(j&&typeof j.content==='string')m.t=j.content;
    m.st=st;m.err=(j&&j.error)||'';m.an={...m.an,by:byLine(j||{status:st})};
    if(!m.t){m.t=st==='stopped'?'Stopped before any text arrived.':(friendlyErr(m.err,'writer')||'The AI did not answer. Try again.');m.err=''}
    paintChat(el,m);addBar(el,m);if(STREAM===S)STREAM=null;touch();syncBtn();scrollEnd();resolve()};
  const got=j=>{if(S.fin)return;if(j.status==='generating'){if(j.content!==m.t){m.t=j.content;soon()}}else S.end(j)};
  const poll=async()=>{if(S.fin)return;
    try{got(await capi('chat_status',null,'&id='+S.sid))}catch(e){if(e.status===404){S.end({status:'error',content:m.t,error:'This reply is no longer on the server.',meta:{}});return}}
    if(!S.fin)S.tm=setTimeout(poll,1000)};
  const live=()=>{if(typeof EventSource==='undefined')return poll();let ok=false;
    try{S.es=new EventSource('?api=chat_stream&id='+S.sid)}catch(e){return poll()}
    const fall=()=>{if(S.fin)return;if(S.es){S.es.close();S.es=null}clearTimeout(S.wd);poll()};   // stream blocked, buffered or dropped: poll instead (the server keeps writing either way)
    S.wd=setTimeout(()=>{if(!ok)fall()},5000);
    S.es.addEventListener('snap',e=>{ok=true;clearTimeout(S.wd);m.t=JSON.parse(e.data).content;soon()});
    S.es.addEventListener('delta',e=>{ok=true;m.t+=JSON.parse(e.data).t;soon()});
    S.es.addEventListener('done',e=>{ok=true;S.end(JSON.parse(e.data))});
    S.es.addEventListener('gone',()=>S.end({status:'error',content:m.t,error:'This reply is no longer on the server.',meta:{}}));
    S.es.onerror=fall};
  paint();live();
  if(o&&o.stopNow)stopStream()})}
/* Stop button: tell the server FIRST (it aborts the upstream AI call and saves the partial text), then close the local reader. */
async function stopStream(){const S=STREAM;if(!S||S.stopping||S.fin)return;S.stopping=true;let j;
  try{j=await capi('chat_stop',{},'&id='+S.sid)}
  catch(e){if(e.status===404){S.end({status:'stopped',content:S.m.t,meta:{}});return}S.stopping=false;stopped=false;toast('Could not stop the reply: '+e.message);return}
  S.end(j)}
/* Page load / switching chats: read the saved conversation from MySQL. A reply that is still "generating" is shown with what it has so far and followed to the end. */
async function chatResume(c){
  if(DEMO||!c||busy)return;let h;
  try{h=await capi('chat_history',null,'&conv='+encodeURIComponent(c.id))}catch(e){return}
  if(cur!==c||busy)return;   // switched chats or started a new message meanwhile
  const rows=(h.messages||[]),asst=rows.filter(r=>r.role==='assistant'&&r.stream_id),elOf=m=>[...$('msgs').children].find(x=>x._m===m);
  c.msgs.filter(x=>x.sid&&x.st==='generating'&&!asst.some(r=>r.stream_id===x.sid)).forEach(m=>{   // the server no longer has it (database was reset)
    m.st='error';m.t=m.t||'This reply is no longer on the server.';const e=elOf(m);if(e)e.replaceWith(drawMsg(m))});
  asst.forEach(r=>{const m=c.msgs.find(x=>x.sid===r.stream_id);
    if(!m||m.st!=='generating'||r.status==='generating')return;
    m.t=r.content;m.st=r.status;m.err=r.error||'';m.an={...m.an,by:byLine(r)};   // it finished while this page was closed
    if(!m.t){m.t=r.status==='stopped'?'Stopped before any text arrived.':(friendlyErr(m.err,'writer')||'The AI did not answer. Try again.');m.err=''}
    const e=elOf(m);if(e)e.replaceWith(drawMsg(m))});
  const lastRow=rows[rows.length-1],lastMsg=c.msgs[c.msgs.length-1];
  if(lastRow&&lastRow.role==='assistant'&&lastRow.stream_id&&lastMsg&&lastMsg.r==='u'&&!c.msgs.some(x=>x.sid===lastRow.stream_id)){   // the page was reloaded before it saved this reply
    const prev=rows[rows.length-2];
    if(lastRow.status==='generating'||(prev&&prev.role==='user'&&prev.content===lastMsg.t)){
      const m={r:'a',k:'text',t:lastRow.content,an:{intent:'question',summary:'',brief:'',reply:'',by:byLine(lastRow)},sid:lastRow.stream_id,st:lastRow.status,err:lastRow.error||''};
      c.msgs.push(m);$('msgs').appendChild(drawMsg(m))}}
  persist();
  const m=c.msgs[c.msgs.length-1],row=m&&m.sid?asst.find(r=>r.stream_id===m.sid):null;
  if(m&&m.sid&&row&&row.status==='generating'){   // still running: show what it has and follow it (this is what makes a refresh harmless)
    m.t=row.content;m.st='generating';let e=elOf(m);if(!e){e=drawMsg(m);$('msgs').appendChild(e)}else paintChat(e,m);
    guard(()=>followStream(e,m))}}
async function runChat(ael,text,ro){
  const p=chatAI(ro);
  if(!p){const a0={intent:'question',summary:text.slice(0,160),brief:text,reply:'',by:'Chat'},t0='No AI is switched on. Open Settings > API keys, save a key (Groq and Gemini are free) and try again.';cur.msgs.push({r:'a',k:'text',t:t0,an:a0});touch();await showText(ael,a0,t0);return}
  ael.innerHTML='<div class="an"><span class="sp"></span><span>Thinking…</span></div>';
  const hist=cur.msgs.slice(-13,-1).filter(m=>(m.r==='u'&&m.t)||(m.r==='a'&&m.k==='text'&&m.t)).map(m=>(m.r==='u'?'User: ':'Assistant: ')+String(m.t).slice(0,1200)).join('\n'),
    ctx=(userName()||'(name unknown)')+'\n'+hist;
  let st=null,s=null;
  try{st=await capi('chat',{conv:cur.id,prompt:text,ctx,data:fileData(),images:ACTIMG,provider:p,...ro})}   // saved + started on the server: it no longer depends on this page
  catch(e){
    if(e.nodb||e.status===503){try{s=await api('step',{n:1,agent:'writer',kind:'chat',provider:p,prompt:text,ctx,data:fileData(),...ro})}catch(e2){s={status:'error',error:e2.message}}}   // no MySQL: the old one-shot call
    else s={status:'error',error:e.message}}
  if(!st){if(stopped)return stoppedMsg(ael,null);
    const ok=s.status==='ok'&&s.output,t=ok?String(s.output).trim():(friendlyErr(s.error,'writer')||'The AI did not answer. Try again.');
    const a0={intent:'question',summary:text.slice(0,160),brief:text,reply:'',by:ok?(NAMES[s.used]||s.used)+' \u00b7 '+s.ms+' ms':'Chat'};
    cur.msgs.push({r:'a',k:'text',t,an:a0});touch();await showText(ael,a0,t);return}
  const a0={intent:'question',summary:text.slice(0,160),brief:text,reply:'',by:'Chat'},m={r:'a',k:'text',t:'',an:a0,sid:st.stream_id,st:'generating'};
  cur.msgs.push(m);touch();   // saved at once, so a refresh finds it and resumes
  await followStream(ael,m,{stopNow:stopped})}
function creativePlan(kind,ro){
  if(!ro.creative)throw new Error('No AI is assigned to the Creative function (director, SVG, writer). Open Settings > Routing > AI models and turn one on for it.');
  if(kind==='other'||kind==='support')return[['writer',ro.creative]];
  const d=['director',ro.creative];
  if(kind==='video')return[d,ro.vdp==='storyboard'?['writer',ro.creative]:['video','veo']];
  const o=[d];
  if(kind==='logo'||kind==='banner'){if(ro.lgo!=='svg')o.push(['image',ro.imgp]);if(ro.lgo!=='image')o.push(['vector',ro.creative])}
  else o.push(['image',ro.imgp]);
  return o}
async function pollVideo(op,tick){for(let i=0;i<110;i++){await sleep(i<2?4000:8000);if(stopped)throw new Error('STOP');const r=await api('video_poll',{op});if(r.status==='done')return r;if(r.status==='error')throw new Error(r.error||'Video failed');tick(i)}throw new Error('The video is taking too long. Try again later.')}
async function runCreative(el,an,text){
  const ro=opts(),kind=an.intent,plan=creativePlan(kind,ro),st=el.querySelector('.st'),done=[],items=[],t0=Date.now();
  const defA={logo:'1:1',banner:'21:9',video:'16:9',image:'1:1'}[kind]||'1:1';let dir={prompt:an.brief,aspect:defA,title:kind,notes:''};
  const paint=c=>{st.innerHTML=stepsHtml(plan,done,c,st);scrollEnd()};
  for(let i=0;i<plan.length;i++){try{await gate()}catch(e){return stoppedMsg(el,an)}st.dataset.t=Date.now();paint(i);const [a,p]=plan[i];let s;const t1=Date.now();
    try{
      if(a==='director'){s=await api('step',{n:i+1,agent:'director',kind,provider:p,prompt:an.brief,...ro});
        const j=s.status==='ok'?parseJSON(s.output):null;
        if(j&&j.prompt){dir={prompt:String(j.prompt).slice(0,1800),aspect:ASP.includes(j.aspect)?j.aspect:defA,title:String(j.title||kind).slice(0,60),notes:String(j.notes||'').slice(0,200),text:String(j.text||'').slice(0,160)}}
        if(kind==='logo')dir.aspect='1:1';if(kind==='video'&&!['16:9','9:16'].includes(dir.aspect))dir.aspect='16:9'}
      else if(a==='writer'){const sb=kind==='video';s=await api('step',{n:i+1,agent:'writer',kind:sb?'storyboard':(kind==='support'?'support':'other'),provider:p,prompt:sb?dir.prompt:an.brief,data:fileData(),...ro});
        if(s.status==='ok'&&s.output){let tt=s.output.trim(),ex='';if(kind==='support'){const fm=tt.match(/```[a-z]*\r?\n([\s\S]*?)```/i);if(fm){ex=tt.replace(fm[0],'').trim();tt=fm[1].trim()}}items.push({type:'text',t:tt,extra:ex})}}
      else if(a==='vector'){
        const bgItem=kind==='banner'?items.find(x=>x.type==='image'&&!/vector|final/.test(x.title||'')):null,ov=bgItem?'overlay':'';
        const vp=an.brief+(dir.text?'\n\nExact text to show (spell it exactly): "'+dir.text+'"':'')+(dir.notes?'\n\nStyle notes: '+dir.notes:'');
        s=await api('step',{n:i+1,agent:'vector',kind,provider:p,prompt:vp,ctx:ov,...ro});
        if(!s.svg){(done.log||(done.log=[])).push({t:'The Vector Designer returned no SVG, retrying with a simpler brief',after:i,st:'err',n:String(s.error||s.output||'').slice(0,200)});paint(i);
          s=await api('step',{n:i+1,agent:'vector',kind,provider:p,prompt:vp+'\n\nKeep it very simple: a background, the text and 2 or 3 shapes. Reply with the ```svg block first.',ctx:ov,...ro})}
        if(!s.svg)throw new Error('No SVG returned by the Vector Designer');
        const lg=done.log||(done.log=[]),le={t:bgItem?'Placing the text over the background image and saving a JPEG (2400 px)':'Rendering the SVG to a JPEG (2400 px, white background)',after:i,st:'run',n:'',ms:0},tj=Date.now();lg.push(le);paint(i);
        try{const jp=await svgJpeg(s.svg,dir.aspect,bgItem?bgItem.url:''),u=await api('media_jpeg',{data:jp});
          if(bgItem)items.unshift({type:'image',url:u.url,title:dir.title+' final'});else items.push({type:'image',url:u.url,title:dir.title+' vector'});le.n='Saved '+u.url;le.st='ok'}
        catch(e){le.st='err';le.n=e.message;toast('JPEG export failed: '+e.message+'. The SVG is still available.')}
        le.ms=Date.now()-tj;paint(i);
        items.push({type:'svg',svg:s.svg,title:dir.title+(ov?' text overlay':'')})}
      else if(a==='image'){s=await api('image',{prompt:dir.prompt,aspect:dir.aspect,kind,provider:p,fallback:true});
        if(s.url)items.push({type:'image',url:s.url,title:dir.title})}
      else if(a==='video'){const v=await api('video_start',{prompt:dir.prompt,aspect:dir.aspect});
        const r=await pollVideo(v.op,()=>{const sm=st.querySelector('.s-run small');if(sm)sm.textContent='Veo rendering… '+Math.round((Date.now()-t1)/1000)+' s'});
        s={status:'ok',used:'veo',requested:'veo',ms:Date.now()-t1};items.push({type:'video',url:r.url,demo:!!r.demo,title:dir.title})}
    }catch(e){if(stopped)return stoppedMsg(el,an);s={status:'error',used:p,requested:p,failover_used:false,ms:Date.now()-t1,error:e.message}}
    const note=a==='director'?'Aspect '+dir.aspect+' · '+String(dir.prompt).slice(0,220):a==='image'?(s.url?'Saved '+s.url:''):a==='vector'?(s.svg?'SVG, '+(Math.round(s.svg.length/102.4)/10)+' KB':''):a==='video'?(items.some(x=>x.type==='video')?'Video file saved':''):a==='writer'?String(s.output||'').slice(0,220):'';
    done[i]={agent:a,requested:p,used:s.used||p,failover_used:!!s.failover_used,status:s.status||'ok',ms:s.ms||0,error:s.error||null,note};
    if(a==='video'&&s.status==='error'&&ro.vdp==='veo'){/* keep going: user still sees the prompt */}
  }
  (done.log||(done.log=[])).push({t:items.length?'Prepared '+items.length+' file'+(items.length===1?'':'s')+' for preview and download':'No files were produced',after:plan.length-1,st:items.length?'ok':'err',n:items.map(it=>it.type==='svg'?'SVG':it.type==='image'?EXT(it.url,'png').toUpperCase():it.type==='video'?'Video':'Text').join(' · ')});
  paint(-1);
  const m={r:'a',k:'media',an,kind,prompt:text,dir:{title:dir.title,notes:dir.notes,prompt:dir.prompt,aspect:dir.aspect},items,steps:done,log:done.log};
  cur.msgs.push(m);touch();const nd=drawMsg(m);el.replaceWith(nd);scrollEnd()}
function mkBtn(label,icon,fn){const b=document.createElement('button');b.type='button';b.className='mini';b.innerHTML='<i class="bi bi-'+icon+'"></i> '+label;b.onclick=fn;return b}
function mkLink(label,icon,href,dlname){const a=document.createElement('a');a.className='mini';a.href=href;a.innerHTML='<i class="bi bi-'+icon+'"></i> '+label;if(dlname!==undefined)a.download=dlname;else{a.target='_blank';a.rel='noopener'}return a}
function saveBlob(name,blob){const u=URL.createObjectURL(blob),a=document.createElement('a');a.href=u;a.download=name;document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(u),2000)}
async function copyText(t){let ok=false;try{await navigator.clipboard.writeText(t);ok=true}catch(e){try{const a=document.createElement('textarea');a.value=t;a.setAttribute('readonly','');a.style.cssText='position:fixed;top:0;left:0;opacity:0';document.body.appendChild(a);a.select();a.setSelectionRange(0,t.length);ok=document.execCommand('copy');a.remove()}catch(e2){}}toast(ok?'Copied':'Could not copy. Select the text and copy it');return ok}
function slug(s){return String(s||'ai-lab').toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'').slice(0,40)||'ai-lab'}
const EXT=(u,d)=>{const m=String(u).match(/\.(png|jpe?g|webp|gif|svg|mp4|webm)(\?|$)/i);if(m)return m[1].toLowerCase().replace('jpeg','jpg');if(/^data:image\/svg/.test(u))return 'svg';if(/^data:image\/(png|jpe?g|webp|gif)/.test(u))return RegExp.$1.replace('jpeg','jpg');return d};
function itemInfo(it,m,idx){const base=slug((it.title&&it.title!==m.kind?it.title:'')||(m.dir&&m.dir.title)||m.kind),tag=(m.items.length>1&&(m.items.filter(x=>x.type===it.type).length>1))?'-'+(idx+1):'';
  if(it.type==='svg')return{name:base+tag+'.svg',kind:'SVG vector'};
  if(it.type==='video')return{name:base+tag+'.'+EXT(it.url||'','mp4'),kind:'Video'};
  if(it.type==='text')return{name:base+tag+'.txt',kind:'Text'};
  const e=EXT(it.url||'','png');return{name:base+tag+'.'+e,kind:e.toUpperCase()+' image'}}
function thumb(it){const t=document.createElement('span');t.className='th';
  if(it.type==='svg'){t.classList.add('sv');const im=new Image();im.alt='';im.src='data:image/svg+xml;charset=utf-8,'+encodeURIComponent(it.svg);t.appendChild(im)}
  else if(it.type==='image'){const im=new Image();im.alt='';im.loading='lazy';im.src=it.url;im.onerror=()=>{t.className='th ic';t.innerHTML='<i class="bi bi-image"></i>'};t.appendChild(im)}
  else if(it.type==='video'){t.classList.add('ic','k-video');t.innerHTML='<i class="bi bi-play-circle-fill"></i>'}
  else{t.classList.add('ic','k-text');t.innerHTML='<i class="bi bi-file-earmark-text"></i>'}
  return t}
function fileRow(it,m,idx){const inf=itemInfo(it,m,idx),b=document.createElement('button');b.type='button';b.className='fl';b.title='Preview '+inf.name;
  b.appendChild(thumb(it));const n=document.createElement('span');n.className='nm';n.innerHTML='<b>'+esc(inf.name)+'</b><small>'+esc(inf.kind)+' · tap to preview</small>';b.appendChild(n);
  const g=document.createElement('i');g.className='bi bi-arrows-angle-expand go';b.appendChild(g);b.onclick=()=>openItem(it,m,idx);return b}
function openItem(it,m,idx){const inf=itemInfo(it,m,idx),dl=$('pvdlg'),st=dl.querySelector('.stage'),ac=dl.querySelector('.acts');
  dl.querySelector('.hd b').textContent=inf.name;st.className='stage';st.innerHTML='';ac.innerHTML='';
  const ph=t=>{const d=document.createElement('div');d.className='ph';d.innerHTML=t;return d};
  if(it.type==='text'){st.classList.add('txt');const d=document.createElement('div');d.className='tx';d.textContent=it.t;st.appendChild(d);
    ac.append(mkBtn('Copy','clipboard',()=>copyText(it.t)),mkBtn('Save .txt','download',()=>saveBlob(inf.name,new Blob([it.t],{type:'text/plain'}))))}
  else if(it.type==='svg'){const im=new Image();im.alt=inf.name;im.src='data:image/svg+xml;charset=utf-8,'+encodeURIComponent(it.svg);st.appendChild(im);
    ac.append(mkBtn('Download SVG','download',()=>saveBlob(inf.name,new Blob([it.svg],{type:'image/svg+xml'}))),mkBtn('Copy code','clipboard',()=>copyText(it.svg)))}
  else if(it.type==='video'){if(it.demo||!it.url)st.appendChild(ph('<i class="bi bi-camera-video" style="font-size:26px"></i>No video file was returned. Check the Veo setup in Settings, or use Storyboard only.'));
    else{const v=document.createElement('video');v.src=it.url;v.controls=true;v.playsInline=true;v.autoplay=true;st.appendChild(v);ac.append(mkLink('Download','download',it.url,inf.name),mkLink('Open','box-arrow-up-right',it.url))}}
  else{const im=new Image();im.alt=inf.name;im.src=it.url;im.onerror=()=>im.replaceWith(ph('This file is gone from the media folder (files are deleted after 30 days). Regenerate it.'));st.appendChild(im);
    ac.append(mkLink('Download','download',it.url,inf.name),mkLink('Open','box-arrow-up-right',it.url))}
  if(!dl.open)dl.showModal()}
function fillMedia(d,m){
  d.innerHTML=anHtml(m.an)+'<div class="st">'+stepsHtml(m.steps.map(s=>[s.agent,s.requested||s.used]),Object.assign(m.steps.slice(),{log:m.log||[]}),-1)+'</div>'+(m.dir&&m.dir.notes?'<p class="note">'+esc(m.dir.notes)+'</p>':'')+'<div class="gal"></div><div class="act"></div>';
  const g=d.querySelector('.gal'),act=d.querySelector('.act');
  if(m.kind==='support'){m.items.forEach((it,i)=>{if(it.type!=='text'){g.appendChild(fileRow(it,m,i));return}
    const pre=document.createElement('div');pre.className='spr';pre.textContent=it.t;g.appendChild(pre);
    if(it.extra){const n=document.createElement('p');n.className='note';n.textContent=it.extra;g.appendChild(n)}
    act.append(mkBtn('Copy','clipboard',()=>copyText(it.t)),mkBtn('Save .txt','download',()=>saveBlob('support-assistant-prompt.txt',new Blob([it.t],{type:'text/plain'}))),mkBtn('Expand','arrows-angle-expand',()=>openItem(it,m,i)))})}
  else m.items.forEach((it,i)=>g.appendChild(fileRow(it,m,i)));
  if(!m.items.length){const fs=m.steps.find(s=>s.status==='error'&&s.error)||{};const x=document.createElement('div');x.className='tx';x.textContent='Nothing was created.'+(fs.error?' '+friendlyErr(fs.error,fs.agent):'');if(fs.error)x.title=String(fs.error).slice(0,300);d.insertBefore(x,act)}
  if(m.kind==='video'&&m.dir&&m.dir.prompt&&!m.items.some(i=>i.type==='video')){const x=document.createElement('p');x.className='note';x.innerHTML='<b>Prompt used:</b> '+esc(m.dir.prompt);d.insertBefore(x,act)}
  act.appendChild(mkBtn('Regenerate','arrow-repeat',()=>regen(m)))}
function regen(m){guard(async()=>{const um={r:'u',t:'Regenerate: '+m.prompt.slice(0,80)};cur.msgs.push(um);$('msgs').appendChild(drawMsg(um));
  const an={...m.an,fallback:false},el=bub('a',anHtml(an)+'<div class="st"></div>');touch();await runCreative(el,an,m.prompt)})}
/* wiring */
document.addEventListener('click',e=>{const h=e.target.closest('.alh');
  if(h){const lg=h.parentElement,box=h.closest('.st'),o=!lg.classList.contains('open');lg.classList.toggle('open',o);if(box)box.dataset.open=o?'1':'0';return}
  const r=e.target.closest('.arh');if(r){const row=r.parentElement,box=r.closest('.st');row.classList.toggle('open');
    if(box){const set=new Set((box.dataset.rows||'').split(',').filter(Boolean));row.classList.contains('open')?set.add(row.dataset.k):set.delete(row.dataset.k);box.dataset.rows=[...set].join(',')}}});
setInterval(()=>document.querySelectorAll('[data-t0]').forEach(n=>{n.textContent=Math.max(0,Math.round((Date.now()-n.dataset.t0)/1000))+' s'}),1000);
document.addEventListener('click',e=>{
  const cp=e.target.closest('[data-copy]');if(cp){const pre=cp.parentElement&&cp.parentElement.querySelector('pre');if(pre&&!cp.dataset.busy){cp.dataset.busy='1';copyText(pre.textContent).then(ok=>{cp.innerHTML=ok?'<i class="bi bi-check2"></i> Copied':'<i class="bi bi-x-lg"></i> Failed';setTimeout(()=>{cp.innerHTML='<i class="bi bi-clipboard"></i> Copy';delete cp.dataset.busy},1500)})}return}
  const ed=e.target.closest('.m.u .ed');if(ed){startEdit(ed.closest('.m.u'));return}
  const ec=e.target.closest('.m.u .ec');if(ec){const d=ec.closest('.m.u');d.replaceWith(drawMsg(d._m));return}
  const es=e.target.closest('.m.u .es');if(es){editResend(es.closest('.m.u'));return}
  const qx=e.target.closest('[data-qx]');if(qx){queue.splice(+qx.dataset.qx,1);drawQueue();return}
  const qe=e.target.closest('[data-qe]');if(qe){const q=queue.splice(+qe.dataset.qe,1)[0];if(q){$('prompt').value=q.t;pend=q.f.slice();pimg=(q.i||[]).slice();drawFiles();grow();syncBtn();$('prompt').focus()}drawQueue();return}
  const zi=e.target.closest('img[data-zoom]');if(zi){zoomImg(zi.src);return}
  const ri=e.target.closest('[data-ri]');if(ri){pimg.splice(+ri.dataset.ri,1);drawFiles();syncBtn();return}
  const rmz=e.target.closest('[data-rmz]');if(rmz){const z=rmz.dataset.rmz,mine=n=>n===z+' (file list)'||n.startsWith(z+'/');pend=pend.filter(n=>!mine(n));cur.files=cur.files.filter(x=>!mine(x.name));touch();drawFiles();return}
  const rm=e.target.closest('[data-rm]');if(rm){const name=rm.dataset.rm;pend=pend.filter(n=>n!==name);cur.files=cur.files.filter(x=>x.name!==name);touch();drawFiles();return}
  const dc=e.target.closest('[data-del]');if(dc){const id=dc.dataset.del;
    if(dc.dataset.arm){convs=convs.filter(c=>c.id!==id);persist();if(cur.id===id)openConv(mk());else drawSide()}
    else{dc.dataset.arm='1';dc.textContent='Delete?';dc.classList.add('arm');setTimeout(()=>{dc.dataset.arm='';dc.innerHTML='<i class="bi bi-x-lg"></i>';dc.classList.remove('arm')},2500)}return}
  const c=e.target.closest('[data-c]');if(c){const x=convs.find(v=>v.id===c.dataset.c);if(busy&&!RUN&&x&&x!==cur){toast('Stop the current reply before switching chats');return}if(x&&x!==cur)openConv(x);document.body.classList.remove('showside')}});
$('cl').addEventListener('keydown',e=>{if((e.key==='Enter'||e.key===' ')&&e.target.dataset.c){e.preventDefault();e.target.click()}});
$('q').oninput=drawSide;$('newc').onclick=()=>{if(busy&&!RUN){toast('Stop the current reply before starting a new chat');return}openConv(mk());document.body.classList.remove('showside');$('prompt').focus()};
$('sall').onclick=()=>{sideAll=!sideAll;drawSide()};
$('snav').addEventListener('click',e=>{const b=e.target.closest('[data-sn]');if(!b)return;const k=b.dataset.sn;document.body.classList.remove('showside');
  openX(k)});
$('sqb').onclick=()=>{const o=$('side').classList.toggle('qopen');if(o)$('q').focus();else{$('q').value='';drawSide()}};
$('xclose').onclick=()=>$('xdlg').close();$('xdlg').addEventListener('click',e=>{if(e.target===$('xdlg')){$('xdlg').close();return}
  const pad=e.target.closest('[data-xadd]');if(pad){addOnline(+pad.dataset.xadd);return}
  const pdl=e.target.closest('[data-xdel]');if(pdl){delCustom(pdl.dataset.xdel);return}
  if(e.target.closest('#xsbtn')){searchOnline();return}
  const pa=e.target.closest('[data-xall]');if(pa){PLG=pa.dataset.xall==='on'?PLUGS.map(p=>p.id):[];try{localStorage.setItem('ai_plugins',JSON.stringify(PLG))}catch(x){}drawX();drawNav();return}
  const pl=e.target.closest('[data-xp]');if(pl){const id=pl.dataset.xp;PLG=PLG.includes(id)?PLG.filter(x=>x!==id):[...PLG,id];try{localStorage.setItem('ai_plugins',JSON.stringify(PLG))}catch(x){}drawX();drawNav();return}
  const ex=e.target.closest('[data-xe]');if(ex){cat=ex.dataset.xe;try{localStorage.setItem('tri_cat',cat)}catch(x){}drawCats();$('xdlg').close();$('prompt').focus();return}
  const tp=e.target.closest('[data-xt]');if(tp){cat='website';try{localStorage.setItem('tri_cat',cat)}catch(x){}drawCats();$('prompt').value=TPLS[+tp.dataset.xt].p;grow();syncBtn();$('xdlg').close();$('prompt').focus()}});
matchMedia('(max-width:900px)').addEventListener&&matchMedia('(max-width:900px)').addEventListener('change',drawSide);
$('run').onclick=()=>{if(busy&&!$('prompt').value.trim())stopRun();else send()};$('pause').onclick=togglePause;$('prompt').addEventListener('input',()=>{grow();syncBtn()});
$('prompt').addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing){e.preventDefault();send()}});
$('prompt').addEventListener('paste',e=>{const cd=e.clipboardData,pim=cd?[...cd.files].filter(f=>/^image\//.test(f.type)):[];if(pim.length){e.preventDefault();addImages(pim);return}const t=e.clipboardData&&e.clipboardData.getData('text');if(t&&t.length>1500){e.preventDefault();addRecs([{name:'pasted-data-'+(cur.files.length+1)+'.txt',text:t}])}});
const AMN=$('amenu');
function amClose(){if(AMN.hidden)return;AMN.hidden=true;$('attach').setAttribute('aria-expanded','false')}
function amOpen(){cmClose();const r=$('attach').getBoundingClientRect();AMN.hidden=false;AMN.style.left=Math.max(10,Math.min(r.left-4,innerWidth-AMN.offsetWidth-10))+'px';AMN.style.bottom=(innerHeight-r.top+10)+'px';$('attach').setAttribute('aria-expanded','true');const f=AMN.querySelector('.ami');if(f&&matchMedia('(pointer:fine)').matches)f.focus()}
$('attach').onclick=e=>{e.stopPropagation();AMN.hidden?amOpen():amClose()};
document.addEventListener('click',e=>{if(!AMN.hidden&&!e.target.closest('#amenu'))amClose()});
document.addEventListener('keydown',e=>{if(e.key==='Escape')amClose()});addEventListener('resize',amClose);
AMN.addEventListener('click',e=>{const b=e.target.closest('[data-am]');if(!b)return;const k=b.dataset.am;amClose();
  if(k==='cam')$('fcam').click();else if(k==='pho')$('fpho').click();else if(k==='file')$('file').click();else if(k==='zip')$('fzip').click();else openX(k)});
for(const id of ['file','fcam','fpho','fzip'])$(id).onchange=async e=>{await addFiles(e.target.files);e.target.value=''};
const cc=document.querySelector('.chatcol'),cmp=document.querySelector('.composer');let dzn=0;
cc.addEventListener('dragenter',e=>{e.preventDefault();dzn++;cmp.classList.add('dz')});cc.addEventListener('dragleave',()=>{if(--dzn<=0){dzn=0;cmp.classList.remove('dz')}});
cc.addEventListener('dragover',e=>e.preventDefault());
cc.addEventListener('drop',async e=>{e.preventDefault();dzn=0;cmp.classList.remove('dz');const dt=e.dataTransfer;if(!dt)return;
  if(dt.files&&dt.files.length){addFiles(dt.files);return}
  const u=(dt.getData('text/uri-list')||'').split('\n')[0].trim();   // an image dragged from another web page
  if(/^https?:/i.test(u)){try{const r=await fetch(u),b=await r.blob();if(/^image\//.test(b.type)){addImages([b]);return}}catch(x){}toast('That site blocks copying its image. Save it first, then drop the file.')}});
$('scrim').onclick=()=>document.body.classList.remove('showside');document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!document.querySelector('dialog[open]'))document.body.classList.remove('showside','showout')});$('prev').addEventListener('load',()=>{const f=$('prev');f.classList.remove('fin');void f.offsetWidth;f.classList.add('fin')});
/* collapsed sidebar: chats show as C1, C2, ... and hovering/focusing/tapping one pops its title over the page */
(function(){const pop=document.createElement('div');pop.className='cpop';pop.setAttribute('role','tooltip');document.body.appendChild(pop);let hide=0,held=null;
function ttl(el){const c=convs.find(x=>String(x.id)===el.dataset.c);return c?c.title:(el.getAttribute('title')||el.dataset.t||'')}
function show(el){if(!(document.body.classList.contains('sidecol')&&innerWidth>900)||innerWidth<=900)return;clearTimeout(hide);
  if(el.hasAttribute('title')){el.dataset.t=el.getAttribute('title');el.removeAttribute('title')}
  held=el;pop.textContent=el.dataset.t||ttl(el);const r=el.getBoundingClientRect();pop.style.left=(r.right+10)+'px';pop.style.top='0px';
  const h=pop.offsetHeight;pop.style.top=Math.max(8,Math.min(innerHeight-h-8,r.top+r.height/2-h/2))+'px';pop.classList.add('show')}
function off(){pop.classList.remove('show');if(held&&held.dataset.t&&!held.hasAttribute('title'))held.setAttribute('title',held.dataset.t);held=null}
const cl=$('cl');
cl.addEventListener('pointerover',e=>{const el=e.target.closest('.ci');if(el)show(el)});
cl.addEventListener('pointerout',e=>{if(e.target.closest('.ci'))off()});
cl.addEventListener('focusin',e=>{const el=e.target.closest('.ci');if(el)show(el)});
cl.addEventListener('focusout',off);
cl.addEventListener('pointerdown',e=>{if(e.pointerType==='touch'){const el=e.target.closest('.ci');if(el){show(el);clearTimeout(hide);hide=setTimeout(off,1600)}}});
cl.addEventListener('scroll',off,{passive:true});
})();
function sideToggle(){if(innerWidth>900){const c=document.body.classList.toggle('sidecol');try{localStorage.setItem('ai_side',c?'0':'1')}catch(e){}sideState()}else document.body.classList.toggle('showside')}
function sideState(){const c=document.body.classList.contains('sidecol');$('menu').setAttribute('aria-expanded',String(!c));$('menu').title=c?'Expand sidebar':'Collapse sidebar';drawSide()}
try{if(localStorage.getItem('ai_side')==='0')document.body.classList.add('sidecol')}catch(e){}sideState();addEventListener('resize',()=>drawSide());
$('menu').onclick=sideToggle;$('vtog').onclick=()=>document.body.classList.toggle('showout');
$('setb').onclick=()=>openDlg('config');$('tbtn').onclick=()=>$('tdlg').showModal();$('tclose').onclick=()=>$('tdlg').close();$('tdone').onclick=()=>$('tdlg').close();$('tdlg').addEventListener('click',e=>{if(e.target===$('tdlg'))$('tdlg').close()});$('dclose').onclick=()=>$('dlg').close();$('pvclose').onclick=()=>$('pvdlg').close();$('pvdlg').addEventListener('click',e=>{if(e.target===$('pvdlg'))$('pvdlg').close()});$('pvdlg').addEventListener('close',()=>{const v=$('pvdlg').querySelector('video');if(v)v.pause()});$('dlg').addEventListener('click',e=>{if(e.target===$('dlg'))$('dlg').close()});
drawCats();loadConvs();let sid=null;try{sid=localStorage.getItem('ai_cur')}catch(e){}openConv(sid===null?(convs[0]||mk()):(convs.find(c=>c.id===sid)||mk()));
qLoad();drawQueue();setTimeout(runNext,1200);   // queued messages survive a refresh; if no build is resuming they start now
$('mode').textContent=DEMO?'Demo mode · simulated agents':'Live mode · PHP + MySQL';drawAcct();drawKeys();drawGuide();loadHist();sbar();
</script><footer class="sb" role="contentinfo" aria-label="Status"><span class="sg mode demo" id="sbm"><i class="dot" aria-hidden="true"></i><b id="sbmode">demo</b></span><span class="sg opt" id="sbstack" title="Stack and server of the last build"><i class="bi bi-stack" aria-hidden="true"></i><span class="v">&ndash;</span></span><span class="sg" id="sbfo" title="Failover status of the last run"><i class="bi bi-shield-check" aria-hidden="true"></i><span class="v">failover idle</span></span><span class="sg opt" id="sbrun" title="Run number"><i class="bi bi-hash" aria-hidden="true"></i><span class="v">&ndash;</span></span><span class="sg" id="sbms" title="Total time of the last run"><i class="bi bi-stopwatch" aria-hidden="true"></i><span class="v">0 ms</span></span><span class="r opt">ASAS Development</span></footer><div class="usalerts" id="usalerts" popover="manual" aria-live="assertive"></div><div class="toast" id="toast" role="status"></div><script>sbar();</script><script id="pf-js">
(()=>{
const PCOLORS=['#4f8ef7','#7fb77e','#d9a441','#e5655c','#b07be8','#2fb6b0','#e57fb0','#8a8f98'];
const PICONS=['person','briefcase','building','house','rocket-takeoff','code-slash','mortarboard','shop','controller','star','heart','lightning-charge'];
const KEYP=Object.keys(NAMES).filter(p=>!NOKEY[p]);
const LS={get:k=>{try{return localStorage.getItem(k)}catch(e){return null}},set:(k,v)=>{try{localStorage.setItem(k,v)}catch(e){}},del:k=>{try{localStorage.removeItem(k)}catch(e){}}};
const A=()=>KS.accts||[];
const nm=a=>a.name.includes('@')&&!SHOWMAIL?maskName(a.name):a.name;
const av=(a,c)=>`<span class="pfav${c?' '+c:''}" style="--pc:${a.color}" aria-hidden="true"><i class="bi bi-${a.icon}"></i></span>`;
function syncProfUI(cur){const p=$('shprof');if(p)p.innerHTML=(cur?'<span class="pfavw">'+av(cur,'lg')+'<span class="shedit"><i class="bi bi-pencil-fill"></i></span></span>':'<span class="pfav lg" style="--pc:var(--mut)"><i class="bi bi-person-dash"></i></span>')+`<div class="pfhm"><b>${cur?esc(nm(cur)):'No active profile'}</b><small>${cur?cur.n+' of '+KEYP.length+' AI keys saved':'Tap to create a profile'}</small></div>`}
const fk=n=>n>=1e6?(n/1e6).toFixed(1)+'M':n>=1e3?(n/1e3).toFixed(n>=1e4?0:1)+'k':String(n);
const clearShow=()=>{for(const k in SHOW)delete SHOW[k];for(const k in FULL)delete FULL[k]};
const redrawAll=()=>{drawKeys();drawAI();drawGuide()};
const redrawRows=()=>{drawAcct();Object.keys(NAMES).forEach(p=>{if(!NOKEY[p])rowKey(p)})};

/* ---------- Profiles tab ---------- */
let EDIT=null,QA=false;
function drawProfiles(){
  const L=A(),u=KS.uni||'',cur=L.find(a=>a.id===u),tot=KEYP.length,hero=$('pfhero'),list=$('pflist');
  if(hero)hero.innerHTML=cur?`<div class="pfh"><button type="button" class="pfavb" data-pf="avatar" aria-label="Edit avatar" title="Edit avatar">${av(cur,'lg')}<span class="pfedit"><i class="bi bi-pencil-fill"></i></span></button><div class="pfhm"><b>${esc(nm(cur))}</b><small>${esc(cur.note||'Active profile: every AI uses its keys')}</small><div class="pfbar" title="${cur.n} of ${tot} AIs have a key"><i style="width:${Math.round(cur.n/tot*100)}%"></i></div><small>${cur.n} of ${tot} API keys saved</small></div></div><div class="pfqa" id="pfqa"${QA?'':' hidden'}><label>Avatar colour</label><div class="pfsw">${PCOLORS.map(c=>`<button type="button" class="${c===cur.color?'on':''}" data-qc="${c}" style="--pc:${c}" aria-label="Colour ${c}"></button>`).join('')}</div><label>Avatar icon</label><div class="pfic">${PICONS.map(i=>`<button type="button" class="${i===cur.icon?'on':''}" data-qi="${i}" aria-label="Icon ${i}"><i class="bi bi-${i}"></i></button>`).join('')}</div></div>`
    :`<div class="pfh"><span class="pfav lg" style="--pc:var(--mut)"><i class="bi bi-person-dash"></i></span><div class="pfhm"><b>No active profile</b><small>Create a profile and save your keys in it, or keep using keys from config.php or the environment.</small></div></div>`;
  if(list)list.innerHTML=L.length?L.map(a=>{const on=a.id===u;
    const chips=KEYP.filter(p=>a.has&&a.has[p]).map(p=>`<span class="pfchip" style="--pc:${PCOL[p]||'#888'}" title="${esc(NAMES[p])} ${esc(a.hint[p]||'')}"><i class="bi bi-${PICON[p]||'key'}"></i></span>`).join('')||'<span class="pfnok">No keys yet</span>';
    return `<div class="pfcard${on?' on':''}" data-id="${a.id}">${av(a)}<div class="pfm"><div class="pft"><b>${esc(nm(a))}</b>${on?'<span class="pfbadge on">Active</span>':''}${a.remember?'<span class="pfbadge" title="Encrypted and kept on this computer"><i class="bi bi-shield-lock"></i> Remembered</span>':''}</div>${a.note?`<small>${esc(a.note)}</small>`:''}<div class="pfchips">${chips}</div></div><div class="pfact">${on?'':`<button type="button" class="kb" data-pf="use" title="Use this profile" aria-label="Use ${esc(a.name)}"><i class="bi bi-check2-circle"></i></button>`}<button type="button" class="kb" data-pf="edit" title="Edit" aria-label="Edit ${esc(a.name)}"><i class="bi bi-pencil"></i></button><button type="button" class="kb del" data-pf="del" title="Delete" aria-label="Delete ${esc(a.name)}"><i class="bi bi-trash"></i></button></div></div>`}).join('')
    :'<div class="none">No profiles yet. Press New profile to add one together with its API keys.</div>';
  const b=$('pfb');if(b){const x=b.querySelector('.av');x.style.background=cur?cur.color:'';x.innerHTML='<i class="bi bi-person-gear"></i>';b.title='Settings and profile';b.setAttribute('aria-label',b.title)}
  syncProfUI(cur);drawStrip();drawPfUsage()}
function drawStrip(){const s=$('pfstrip');if(!s)return;const cur=A().find(a=>a.id===KS.uni);
  s.innerHTML=`${cur?av(cur):'<span class="pfav" style="--pc:var(--mut)"><i class="bi bi-person-dash"></i></span>'}<div class="pfhm"><b>${cur?esc(nm(cur)):'No active profile'}</b><small>${cur?cur.n+' of '+KEYP.length+' AI keys saved':'Keys come from config.php or the environment'}</small></div><button type="button" class="mini" id="pfs_new"><i class="bi bi-person-plus"></i> New profile</button><button type="button" class="mini" id="pfs_test" title="Sends a tiny ping (a few tokens) to every AI that has a key"><i class="bi bi-activity"></i> Test all</button>`}
async function testAll(){const box=$('pftest'),ps=KEYP.filter(p=>HAS[p]);
  if(!ps.length){toast('Save at least one API key first');return}
  const btn=$('pfs_test');if(btn)btn.disabled=true;box.hidden=false;
  box.innerHTML=ps.map(p=>`<div class="pft1" id="pt_${p}"><b>${NAMES[p]}</b><span>waiting…</span></div>`).join('');
  for(const p of ps){const row=$('pt_'+p);row.querySelector('span').textContent='testing…';
    try{const x=await api('test',{provider:p,model:curModel(p)}),r=testLine(x,p);row.className='pft1 '+(r.cls||'');row.querySelector('span').textContent=r.text}
    catch(e){row.className='pft1 bad';row.querySelector('span').textContent=e.message||'Failed'}}
  const b2=$('pfs_test');if(b2)b2.disabled=false}
function pfClose(){EDIT=null;const e=$('pfed');e.hidden=true;e.innerHTML=''}
function pfAddRow(){const d=document.createElement('div');d.className='pfrow';
  const used=[...document.querySelectorAll('#pf_rows select')].map(x=>x.value),have=EDIT&&EDIT.has||{};
  d.innerHTML=`<div class="sel"><i class="bi bi-cpu lead"></i><select aria-label="Which AI">${KEYP.map(p=>`<option value="${p}">${NAMES[p]}${FREE[p]?' (free)':''}</option>`).join('')}</select><i class="bi bi-chevron-down chev"></i></div><div class="kin"><i class="bi bi-key"></i><input type="password" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Paste API key" aria-label="API key"></div><button type="button" class="kb" data-eye aria-label="Show or hide the key"><i class="bi bi-eye"></i></button><button type="button" class="kb del" data-x aria-label="Remove this row"><i class="bi bi-x-lg"></i></button>`;
  d.querySelector('select').value=KEYP.find(p=>!used.includes(p)&&!have[p])||KEYP.find(p=>!used.includes(p))||KEYP[0];
  $('pf_rows').appendChild(d);d.querySelector('input').focus()}
function pfOpen(id){const a=A().find(x=>x.id===id);
  EDIT={id:a?a.id:'',color:a?a.color:PCOLORS[A().length%PCOLORS.length],icon:a?a.icon:'person',has:a?a.has:{}};
  const act=a&&a.id===KS.uni,ed=$('pfed');ed.hidden=false;
  ed.innerHTML=`<h3>${a?'Edit profile':'New profile'}</h3>
<label for="pf_name">Profile name</label><input type="text" id="pf_name" maxlength="40" autocomplete="off" spellcheck="false" placeholder="e.g. Personal, Work, Client A" value="${esc(a?a.name:'')}">
<label>Colour</label><div class="pfsw" id="pf_col">${PCOLORS.map(c=>`<button type="button" class="${c===EDIT.color?'on':''}" data-c="${c}" style="--pc:${c}" aria-label="Colour ${c}"></button>`).join('')}</div>
<label>Icon</label><div class="pfic" id="pf_ic">${PICONS.map(i=>`<button type="button" class="${i===EDIT.icon?'on':''}" data-i="${i}" aria-label="Icon ${i}"><i class="bi bi-${i}"></i></button>`).join('')}</div>
<label for="pf_note">Note <small>optional</small></label><input type="text" id="pf_note" maxlength="120" autocomplete="off" placeholder="e.g. Free keys for side projects" value="${esc(a?a.note:'')}">
<label>API keys</label>${a&&a.n?`<div class="pfsaved">${KEYP.filter(p=>a.has[p]).map(p=>`<span class="pfsk">${NAMES[p]} <code>${esc(a.hint[p]||'')}</code><button type="button" data-rm="${p}" aria-label="Remove the ${NAMES[p]} key"><i class="bi bi-x"></i></button></span>`).join('')}</div>`:''}
<div id="pf_rows"></div><button type="button" class="mini" id="pf_addrow"><i class="bi bi-plus-lg"></i> Add an API key</button>
<label class="pfck"><input type="checkbox" id="pf_rem"${a&&a.remember?' checked':''}${KS.canstore===false?' disabled':''}><span>Remember this profile on this computer<small>Keys are encrypted and kept outside the web folder, so they are still here after you close the browser.${KS.canstore===false?' This needs the PHP openssl extension.':''}</small></span></label>
${act?'':`<label class="pfck"><input type="checkbox" id="pf_use"${a?'':' checked'}><span>Use this profile for every AI</span></label>`}
<div class="row"><button type="button" class="btn ghost" id="pf_cancel">Cancel</button><button type="button" class="btn" id="pf_save">Save profile</button></div>`;
  if(!a)pfAddRow();else $('pf_name').focus();
  ed.scrollIntoView({behavior:'smooth',block:'nearest'})}
async function pfSave(){const name=$('pf_name').value.trim();if(!name){toast('Give the profile a name');$('pf_name').focus();return}
  const keys={};document.querySelectorAll('#pf_rows .pfrow').forEach(r=>{const p=r.querySelector('select').value,v=r.querySelector('input').value.trim();if(v)keys[p]=v});
  const n=Object.keys(keys).length,b=$('pf_save');b.disabled=true;
  try{const u=$('pf_use');
    const r=await api('profile',{id:EDIT.id,name,color:EDIT.color,icon:EDIT.icon,note:$('pf_note').value.trim(),remember:$('pf_rem').checked,use:u?u.checked:false,keys});
    clearShow();applyKS(r);redrawAll();pfClose();toast('"'+name+'" saved'+(n?' with '+n+' key'+(n>1?'s':''):''))}
  catch(e){toast(e.message||'Could not save the profile');const b2=$('pf_save');if(b2)b2.disabled=false}}
$('pfhero').addEventListener('click',async e=>{const t=e.target.closest('[data-pf="avatar"],[data-qc],[data-qi]');if(!t)return;
  if(t.dataset.pf==='avatar'){QA=!QA;const q=$('pfqa');if(q)q.hidden=!QA;return}
  const a=A().find(x=>x.id===KS.uni);if(!a)return;const color=t.dataset.qc||a.color,icon=t.dataset.qi||a.icon;if(color===a.color&&icon===a.icon)return;
  try{const r=await api('profile',{id:a.id,name:a.name,color,icon,note:a.note,remember:a.remember,use:false,keys:{}});applyKS(r);redrawAll();toast('Avatar updated')}
  catch(x){toast(x.message||'Could not update the avatar')}});
$('pfnew').onclick=()=>pfOpen('');
$('pfstrip').addEventListener('click',e=>{if(e.target.closest('#pfs_new')){dtab('profiles');pfOpen('')}else if(e.target.closest('#pfs_test'))testAll()});
$('pflist').addEventListener('click',async e=>{const b=e.target.closest('[data-pf]');if(!b)return;const id=b.closest('.pfcard').dataset.id,a=A().find(x=>x.id===id);if(!a)return;
  if(b.dataset.pf==='edit')pfOpen(id);
  else if(b.dataset.pf==='use'){clearShow();await aCall({op:'use',id},'Every AI now uses '+nm(a))}
  else if(b.dataset.pf==='del'&&confirm('Delete the profile "'+nm(a)+'" and its saved keys?'+(a.remember?' It is also removed from this computer.':''))){if(EDIT&&EDIT.id===id)pfClose();await aCall({op:'delete',id},'"'+nm(a)+'" deleted')}});
$('pfed').addEventListener('click',async e=>{const t=e.target;let b;
  if(b=t.closest('[data-c]')){EDIT.color=b.dataset.c;document.querySelectorAll('#pf_col button').forEach(x=>x.classList.toggle('on',x===b))}
  else if(b=t.closest('[data-i]')){EDIT.icon=b.dataset.i;document.querySelectorAll('#pf_ic button').forEach(x=>x.classList.toggle('on',x===b))}
  else if(t.closest('#pf_addrow'))pfAddRow();
  else if(b=t.closest('[data-x]'))b.closest('.pfrow').remove();
  else if(b=t.closest('[data-eye]')){const i=b.closest('.pfrow').querySelector('input');i.type=i.type==='password'?'text':'password';b.innerHTML='<i class="bi bi-eye'+(i.type==='text'?'-slash':'')+'"></i>'}
  else if(t.closest('#pf_cancel'))pfClose();
  else if(t.closest('#pf_save'))pfSave();
  else if(b=t.closest('[data-rm]')){const p=b.dataset.rm;if(!confirm('Remove the saved '+NAMES[p]+' key from this profile?'))return;
    try{const r=await api('config',{clear:[p],acct:EDIT.id});clearShow();applyKS(r);redrawAll();b.closest('.pfsk').remove();delete EDIT.has[p];toast(NAMES[p]+' key removed')}catch(err){toast(err.message||'Could not remove the key')}}});
$('pfed').addEventListener('keydown',e=>{if(e.key==='Enter'&&e.target.id&&/^pf_(name|note)$/.test(e.target.id)||e.key==='Enter'&&e.target.tagName==='INPUT'&&e.target.closest('.pfrow')){e.preventDefault();pfSave()}else if(e.key==='Escape'&&EDIT){e.preventDefault();e.stopPropagation();pfClose()}});

/* ---------- Routing presets ---------- */
const FL=['gemini','groq','cerebras','mistral','openrouter','github','ollama'],PQ=['claude','openai','grok','gemini'];
const PRESETS={
 free:{n:'Free only',bp:FL,sp:FL,an:FL,cr:FL,fb:FL,fe:['gemini','both'],rt:['1'],imgp:['pollinations'],vdp:['storyboard'],lgo:['both']},
 balanced:{n:'Balanced',bp:[...PQ,...FL],sp:[...PQ,...FL],an:FL,cr:['gemini',...PQ,...FL],fb:FL,fe:['both'],rt:['1'],imgp:['pollinations'],vdp:['veo','storyboard'],lgo:['both']},
 quality:{n:'Best quality',bp:PQ,sp:PQ,an:['claude','openai','gemini','grok'],cr:['claude','openai','gemini','grok'],fb:['openai','claude','groq','gemini'],fe:['both'],rt:['2'],imgp:['gemini','openai','pollinations'],vdp:['veo','storyboard'],lgo:['both']},
 speed:{n:'Fastest',bp:['groq','cerebras','gemini','mistral'],sp:['groq','cerebras','gemini','mistral'],an:['groq','cerebras','gemini'],cr:['groq','cerebras','gemini'],fb:['cerebras','groq','gemini'],fe:['gemini','both'],rt:['0'],imgp:['pollinations'],vdp:['storyboard'],lgo:['image','both']}};
const KEYLESS=new Set(['both','pollinations','storyboard','image','svg','none','0','1','2']);
const SELID={bp:'bp',sp:'sp',an:'an',cr:'cr',fb:'fb',fe:'fe',rt:'rt',imgp:'imgp',vdp:'vdp',lgo:'lgo'};
function selOk(id,v){const el=$(SELID[id]);return !!el&&[...el.options].some(o=>o.value===v)&&(KEYLESS.has(v)||!!HAS[v]||!!NOKEY[v]||(v==='veo'&&!!HAS.gemini))}
function selSet(id,v){const el=$(SELID[id]);if(!el||el.value===v)return false;el.value=v;el.dispatchEvent(new Event('change',{bubbles:true}));return true}
$('prs').addEventListener('click',e=>{const b=e.target.closest('[data-ps]');if(!b)return;const P=PRESETS[b.dataset.ps];let n=0;
  Object.keys(SELID).forEach(id=>{const v=(P[id]||[]).find(x=>selOk(id,x));if(v!==undefined&&selSet(id,v))n++});
  const lab=[['bp','Backend'],['sp','Security'],['an','Analyzer'],['cr','Creative'],['fb','Failover']].map(([id,l])=>{const o=$(SELID[id]).selectedOptions[0];return o?l+' '+o.text:''}).filter(Boolean).join(' · ');
  $('psnote').textContent=n?'Applied '+P.n+'. '+lab+'.':P.n+': nothing to change. Save an API key in Profiles or API keys to unlock more choices.';
  toast(n?P.n+' preset applied':'Already set')});

/* ---------- Usage by profile and CSV ---------- */
function drawPfUsage(){const el=$('pfus');if(!el)return;const m=(typeof US!=='undefined'&&US&&US.acct)||{},ids=Object.keys(m);
  if(!ids.length){el.hidden=true;el.innerHTML='';return}
  el.hidden=false;const mx=Math.max(1,...ids.map(i=>m[i].week));ids.sort((a,b)=>m[b].week-m[a].week);
  el.innerHTML='<div class="ucc-hd"><b>By profile</b><small>tokens: today / 7 days</small></div>'+ids.map(id=>{const a=A().find(x=>x.id===id);
    return `<div class="pfur">${a?av(a):'<span class="pfav" style="--pc:var(--mut)"><i class="bi bi-person-x"></i></span>'}<div class="pfhm"><b>${esc(a?nm(a):'Deleted profile')}</b><div class="pfbar"><i style="width:${Math.round(m[id].week/mx*100)}%;background:${a?a.color:'var(--mut)'}"></i></div></div><span class="pfun">${fk(m[id].today)} / ${fk(m[id].week)}</span></div>`}).join('')}
const _au=applyUS;applyUS=function(j){_au(j);drawPfUsage()};
$('usexp').onclick=()=>{if(!US||!US.p){toast('No usage data yet');return}
  const q=v=>{v=String(v);if(/^[=+\-@]/.test(v))v="'"+v;return '"'+v.replace(/"/g,'""')+'"'};
  const rows=[['AI','Calls','Errors','Tokens in','Tokens out','Tokens today','Est. cost today USD','Est. cost total USD']];
  Object.keys(US.p).forEach(p=>{const r=US.p[p];rows.push([NAMES[p]||p,r.calls,r.err,r.in,r.out,((r.today||{}).in||0)+((r.today||{}).out||0),(r.cost_today||0).toFixed(4),(r.cost_total||0).toFixed(4)])});
  rows.push([]);rows.push(['Profile','Tokens today','Tokens 7 days']);
  Object.keys(US.acct||{}).forEach(id=>{const a=A().find(x=>x.id===id);rows.push([a?a.name:'Deleted profile',US.acct[id].today,US.acct[id].week])});
  const blob=new Blob([rows.map(r=>r.map(q).join(',')).join('\n')],{type:'text/csv'}),u=URL.createObjectURL(blob),l=document.createElement('a');
  l.href=u;l.download='ai-lab-usage-'+new Date().toISOString().slice(0,10)+'.csv';document.body.appendChild(l);l.click();l.remove();setTimeout(()=>URL.revokeObjectURL(u),1000);toast('Usage exported')};

/* ---------- Preferences ---------- */
const SETKEYS=['tri_target','tri_models','tri_ai','tri_budget','tri_chart','tri_ualert','tri_media','tri_theme','tri_dense','tri_tab','tri_deftab','tri_showmail','tri_cat'];
function drawPrefs(){
  document.querySelectorAll('#pr_theme button').forEach(b=>b.classList.toggle('on',b.dataset.v===document.documentElement.dataset.theme));
  const d=document.body.classList.contains('dense')?'1':'0';document.querySelectorAll('#pr_dense button').forEach(b=>b.classList.toggle('on',b.dataset.v===d));
  $('pr_mail').checked=!!SHOWMAIL;$('pr_tab').value=LS.get('tri_deftab')||'last'}
$('pr_theme').addEventListener('click',e=>{const b=e.target.closest('[data-v]');if(!b)return;setTheme(b.dataset.v);drawPrefs()});
$('pr_dense').addEventListener('click',e=>{const b=e.target.closest('[data-v]');if(!b)return;document.body.classList.toggle('dense',b.dataset.v==='1');LS.set('tri_dense',b.dataset.v);drawPrefs();placeThumbs(true)});
$('pr_mail').onchange=e=>{SHOWMAIL=e.target.checked;LS.set('tri_showmail',SHOWMAIL?'1':'0');redrawRows();drawProfiles()};
$('pr_tab').onchange=e=>LS.set('tri_deftab',e.target.value);
$('pr_exp').onclick=()=>{const data={};SETKEYS.forEach(k=>{const v=LS.get(k);if(v!==null)data[k]=v});
  const blob=new Blob([JSON.stringify({app:'ai-lab',v:1,at:new Date().toISOString(),data},null,2)],{type:'application/json'}),u=URL.createObjectURL(blob),l=document.createElement('a');
  l.href=u;l.download='ai-lab-settings.json';document.body.appendChild(l);l.click();l.remove();setTimeout(()=>URL.revokeObjectURL(u),1000);toast('Settings exported')};
$('pr_imp').onclick=()=>$('pr_file').click();
$('pr_file').onchange=async e=>{const f=e.target.files[0];e.target.value='';if(!f)return;
  try{const j=JSON.parse(await f.text());if(!j||j.app!=='ai-lab'||typeof j.data!=='object')throw 0;let n=0;
    SETKEYS.forEach(k=>{if(typeof j.data[k]==='string'&&j.data[k].length<200000){LS.set(k,j.data[k]);n++}});
    toast(n+' settings imported, reloading…');setTimeout(()=>location.reload(),700)}
  catch(err){toast('That file is not an AI Lab settings export')}};
$('pr_reset').onclick=()=>{if(confirm('Reset routing, models, budgets, alerts and appearance to their defaults? API keys and profiles are not touched.')){SETKEYS.forEach(k=>LS.del(k));location.reload()}};
$('pr_wipe').onclick=async()=>{const L=A();if(!L.length){toast('There are no profiles');return}
  if(!confirm('Delete all '+L.length+' profile'+(L.length>1?'s':'')+' and their saved keys? Remembered profiles are also removed from this computer.'))return;
  try{let r;for(const a of L)r=await api('account',{op:'delete',id:a.id});pfClose();clearShow();applyKS(r);redrawAll();toast('All profiles deleted')}catch(err){toast(err.message||'Could not delete every profile');try{applyKS(await api('config',{}));redrawAll()}catch(x){}}};

/* ---------- Wiring ---------- */
const _ak=applyKS;applyKS=function(r){_ak(r);drawProfiles()};
const _dt=dtab;dtab=function(n){_dt(n);if(n==='prefs')drawPrefs();else if(n==='profiles')drawProfiles()};
$('pfb').onclick=()=>{openDlg('config');if(innerWidth>700)dtab('profiles')};
$('setb').onclick=()=>{openDlg('config');const t=LS.get('tri_deftab');if(t&&t!=='last'&&DTABS.includes(t))dtab(t)};
if(LS.get('tri_dense')==='1')document.body.classList.add('dense');
if(LS.get('tri_showmail')==='1'){SHOWMAIL=true;redrawRows()}
drawProfiles();drawPrefs();
})();

/* ---- Settings home: live status, quick toggles, search, edge-swipe back ---- */
try{(function(){
const $$=id=>document.getElementById(id),dlg=$$('dlg');if(!dlg)return;
const txt=(id)=>{const e=$$(id);return e&&e.selectedOptions&&e.selectedOptions[0]?e.selectedOptions[0].textContent.trim():''};
const segOn=id=>{const b=document.querySelector('#'+id+' button.on');return b?b.dataset.v:''};
function subs(){
 const set=(k,t,warn)=>{const r=document.querySelector('.shr[data-k="'+k+'"]');if(!r)return;r.querySelector('.shs').textContent=t||'';r.classList.toggle('warn',!!warn)};
 try{set('routing',txt('bp')?('Backend '+txt('bp')+(txt('fb')?' · Failover '+txt('fb'):'')):'')}catch(e){}
 try{const a=[...document.querySelectorAll('#aimod .aim')];if(a.length){const on=a.filter(x=>!x.classList.contains('off')).length;set('models',on+' of '+a.length+' AIs turned on')}}catch(e){}
 try{if(typeof HAS!=='undefined'&&typeof KEYP!=='undefined'){const n=KEYP.filter(p=>HAS[p]).length;set('keys',n+' of '+KEYP.length+' keys saved'+(n?'':' · add one to start'),!n)}}catch(e){}
 try{const th=segOn('pr_theme'),dn=segOn('pr_dense');set('prefs',(th?th[0].toUpperCase()+th.slice(1)+' theme':'')+(dn==='1'?' · Compact':' · Comfortable'))}catch(e){}
 set('usage','Tokens, cost and limits');set('guide','Get started with free AIs');
 ['shq_theme:pr_theme','shq_dense:pr_dense'].forEach(p=>{const[a,b]=p.split(':');const v=segOn(b);document.querySelectorAll('#'+a+' button').forEach(x=>x.classList.toggle('on',x.dataset.v===v))});
}
$$('shq').addEventListener('click',e=>{const b=e.target.closest('button[data-v]');if(!b)return;const src=b.parentElement.id==='shq_theme'?'pr_theme':'pr_dense',t=document.querySelector('#'+src+' button[data-v="'+b.dataset.v+'"]');if(t)t.click();setTimeout(subs,60)});
['click','change','input'].forEach(ev=>dlg.addEventListener(ev,()=>setTimeout(subs,80)));
new MutationObserver(()=>subs()).observe(dlg,{attributes:true,attributeFilter:['data-view','open']});
function filt(){
 const q=$$('shsrch').value.trim().toLowerCase(),home=$$('shome');home.classList.toggle('searching',!!q);
 let any=false;
 home.querySelectorAll('.shr').forEach(r=>{const hit=!q||(r.textContent+' '+(r.dataset.kw||'')).toLowerCase().includes(q);r.hidden=!hit;if(hit)any=true});
 home.querySelectorAll('.shg').forEach(g=>{let n=g.nextElementSibling,vis=false;while(n&&!n.classList.contains('shg')&&!n.classList.contains('shnone')){if(n.classList.contains('shr')&&!n.hidden)vis=true;n=n.nextElementSibling}g.hidden=!vis});
 $$('shnone').hidden=any;
}
$$('shsrch').addEventListener('input',filt);
dlg.addEventListener('close',()=>{$$('shsrch').value='';filt()});
/* swipe from the left edge to go back to the settings list */
let sx=0,sy=0,edge=false;
dlg.addEventListener('touchstart',e=>{const t=e.touches[0];sx=t.clientX;sy=t.clientY;edge=sx<28&&innerWidth<=700&&dlg.dataset.mode==='config'&&dlg.dataset.view==='page'},{passive:true});
dlg.addEventListener('touchend',e=>{if(!edge)return;const t=e.changedTouches[0];if(t.clientX-sx>70&&Math.abs(t.clientY-sy)<60)$$('dback').click();edge=false},{passive:true});
subs();setTimeout(subs,600);
})()}catch(e){console.warn('settings home',e)}
</script></body></html>
