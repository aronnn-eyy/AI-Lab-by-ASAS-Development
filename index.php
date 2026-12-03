<?php
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax']);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
require_once __DIR__ . '/orchestrator.php';
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
accts_init();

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
                if ($nm === '') $bad('Type a username');
                if (acct_dup($nm, $op === 'rename' ? $id : '')) $bad('That username already exists');
            }
            if ($op === 'add') {
                if (count($_SESSION['accts']) >= 20) $bad('Up to 20 accounts');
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
        case 'finish':
            pipeline_finish(isset($in['run_id']) ? (int)$in['run_id'] : null, (string)($in['status'] ?? 'ok'), !empty($in['failover_used']));
            echo '{"ok":true}'; break;
        case 'load':
            $lr = pipeline_load((int)($_GET['id'] ?? 0));
            if (!$lr) { http_response_code(404); exit('{"error":"Run not found (history needs MySQL)"}'); }
            echo json_encode($lr); break;
        case 'history': echo json_encode(history()); break;
        default: http_response_code(404); echo '{}';
    }
    exit;
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>AI Lab by ASAS Development</title>
<link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css">

<style>
:root{--bg:#0a0c10;--card:#11141a;--bar:#0d1015;--ink:#e6e9ef;--mut:#8a92a3;--line:#222834;--blue:#58a6ff;--onblue:#06101f;--soft:#142033;--ok:#3fb950;--warn:#d29922;--err:#f85149;--code:#07090c;--codeink:#c9d1d9;--fe:#c084fc;--be:#58a6ff;--se:#3fb950;--sb:#1d4ed8;--mono:ui-monospace,"SF Mono","JetBrains Mono",Menlo,Consolas,monospace;--e:cubic-bezier(.2,.7,.2,1);color-scheme:dark;box-sizing:border-box;padding-top:env(safe-area-inset-top,0px)}
@media(prefers-color-scheme:light){:root[data-theme=auto]{--bg:#f6f8fa;--card:#fff;--bar:#f6f8fa;--ink:#1f2328;--mut:#656d76;--line:#d0d7de;--blue:#0969da;--onblue:#fff;--soft:#ddf4ff;--ok:#1a7f37;--warn:#9a6700;--err:#cf222e;--code:#0d1117;--codeink:#e6edf3;--fe:#8250df;--be:#0969da;--se:#1a7f37;color-scheme:light}}
:root[data-theme=light]{--bg:#f6f8fa;--card:#fff;--bar:#f6f8fa;--ink:#1f2328;--mut:#656d76;--line:#d0d7de;--blue:#0969da;--onblue:#fff;--soft:#ddf4ff;--ok:#1a7f37;--warn:#9a6700;--err:#cf222e;--code:#0d1117;--codeink:#e6edf3;--fe:#8250df;--be:#0969da;--se:#1a7f37;color-scheme:light}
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
.usalerts[popover]{position:fixed;inset:auto;left:0;right:0;top:calc(env(safe-area-inset-top,0px) + 62px);margin:0;padding:0 12px;border:0;background:none;overflow:visible;width:auto;height:auto;max-height:none;color:inherit;display:none;flex-direction:column;align-items:center;gap:8px;pointer-events:none}.usalerts[popover]:popover-open{display:flex}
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
.an{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.an small{margin-left:auto;color:var(--mut);font:11.5px var(--mono)}
.k{font:700 11px var(--mono);padding:2px 8px;border-radius:99px;border:1px solid currentColor}.k-build{color:var(--fe)}.k-refine{color:var(--be)}.k-question{color:var(--se)}.k-direct{color:var(--warn)}
.sp{width:12px;height:12px;border:2px solid var(--line);border-top-color:var(--blue);border-radius:50%;animation:spin .8s linear infinite}@keyframes spin{to{transform:rotate(360deg)}}
.st{margin-top:8px;padding:4px 12px;border:1px solid var(--line);border-radius:10px;background:var(--card)}.st:empty{display:none}
.sr{display:flex;align-items:center;gap:8px;padding:5px 0;font:12.5px var(--mono)}.sr i{width:8px;height:8px;border-radius:50%;background:var(--line);flex:none}.sr b{color:var(--mut)}.sr small{margin-left:auto;color:var(--mut)}
.sr.s-run i{background:var(--blue);animation:p 1s infinite}.sr.s-ok i{background:var(--ok)}.sr.s-fo i{background:var(--warn)}.sr.s-err i{background:var(--err)}
.rp{margin-top:10px}.rp p{margin:6px 0;white-space:pre-line}.act{display:flex;gap:6px;margin-top:8px}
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
.pvd .stage.txt{display:block;background:var(--card)}.pvd .stage .tx{margin:0;max-height:none;font-size:13.5px}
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
html.tchg *,html.tchg *::before,html.tchg *::after{transition:background-color .3s,color .3s,border-color .3s,fill .3s!important}}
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
</style></head><body>
<header><button class="iconbtn mob" id="menu" aria-label="Show or hide chats" title="Show or hide chats" aria-expanded="true"><i class="bi bi-layout-sidebar"></i></button><span class="logo" aria-hidden="true"><img src="assets/asas-icon.png" alt="ASAS"></span><div class="crumb"><b>AI Lab</b><span>by</span>ASAS Development</div><span class="tag" id="mode"></span><button class="iconbtn mob" id="vtog" aria-label="Toggle preview" title="Preview"><i class="bi bi-window"></i></button><button type="button" class="tokchip" id="tokchip" aria-label="Token usage today" title="Token usage today"><i class="bi bi-lightning-charge-fill"></i><span id="tokn">0</span></button><button class="iconbtn" id="theme" aria-label="Change theme"></button></header>
<div class="scrim" id="scrim"></div>
<div class="app">
<nav class="side" id="side" aria-label="Chats"><button type="button" class="newc" id="newc" title="New chat" aria-label="New chat"><i class="bi bi-plus-lg"></i><span class="lbl"> New chat</span></button><input type="text" id="q" placeholder="Search chats" autocomplete="off" aria-label="Search chats"><div class="cl" id="cl"></div><button type="button" class="setb" id="setb"><i class="bi bi-gear"></i><span class="lbl"> Settings &amp; API keys</span></button></nav>
<section class="chatcol"><div class="msgs" id="msgs" aria-live="polite"></div>
<div class="composer"><div class="qlist" id="qlist" aria-live="polite"></div><div class="fchips" id="fchips"></div><div class="cats" id="cats" role="tablist" aria-label="What to create"></div><div class="box"><button type="button" class="att tpill" id="tbtn" aria-label="Build target: language and server" title="Build target: language and server"><i class="bi bi-sliders"></i><span id="tlab"></span></button><button type="button" class="att" id="attach" aria-label="Attach files" title="Attach any file (zip files are unpacked)"><i class="bi bi-paperclip"></i></button><textarea id="prompt" rows="1" placeholder="Message AI Lab: describe anything, ask a question, or request a change"></textarea><button type="button" class="pzb" id="pause" aria-label="Pause" title="Pause after the current step" hidden><i class="bi bi-pause-fill"></i></button><button type="button" class="send" id="run" aria-label="Send"><i class="bi bi-send-fill"></i></button></div><input type="file" id="file" multiple hidden><p class="hint2"><span class="hk">Enter to send · Shift+Enter new line</span><span class="hq">Messages queue while AI works</span></p></div></section>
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
<dialog id="dlg"><div class="dbar"><div class="dtabs" role="tablist" aria-label="Settings sections" id="dtabs"><i class="thumb" aria-hidden="true"></i><button type="button" class="dt" role="tab" data-t="routing"><i class="bi bi-diagram-3"></i> Routing</button><button type="button" class="dt" role="tab" data-t="models"><i class="bi bi-cpu"></i> Models</button><button type="button" class="dt" role="tab" data-t="keys"><i class="bi bi-key"></i> API keys</button><button type="button" class="dt" role="tab" data-t="usage"><i class="bi bi-lightning-charge"></i> Usage</button><button type="button" class="dt" role="tab" data-t="guide"><i class="bi bi-question-circle"></i> Guide</button></div><button type="button" class="mini" id="dclose" aria-label="Close settings"><i class="bi bi-x-lg"></i></button></div>
<div class="card" data-tab="routing"><div class="hd"><h2>Routing</h2></div>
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
<div class="card" data-tab="keys"><h2>API configuration</h2><div class="acct"><div class="ah" id="ah"></div><div class="anew" id="anew" hidden><input type="text" id="aname" maxlength="40" autocomplete="off" spellcheck="false" placeholder="Username, e.g. personal, work, client-A" aria-label="Username"><button type="button" class="kb" id="aok" title="Save username" aria-label="Save username"><i class="bi bi-check-lg"></i></button><button type="button" class="kb" id="ano" title="Cancel" aria-label="Cancel"><i class="bi bi-x-lg"></i></button></div><p class="note" id="anote"></p></div><div class="keys" id="keys"></div>
<button class="btn ghost" id="save">Save keys to session</button><p class="note" id="keynote"></p></div>
<div class="card" id="usage" data-tab="usage"><div class="hd"><h2>Usage monitor</h2><span class="live" id="uslive"></span></div>
<div class="ustiles" id="ustiles"></div>
<div class="uschart" id="uschart"><div class="ucc-hd"><b>Usage over time</b><div class="usflt" id="usrng" role="group" aria-label="Chart range"><i class="thumb" aria-hidden="true"></i><button type="button" data-r="24h">24h</button><button type="button" data-r="7d" class="on">7 days</button><button type="button" data-r="30d">30 days</button></div></div>
<div class="ucc-stats" id="ucstats"></div><div class="ucc-leg" id="ucleg"></div><div class="ucc-plot" id="ucplot"></div><p class="ucc-note" id="ucnote"></p></div>
<label class="usalrt"><input type="checkbox" id="ualon" checked><span>Pop-up alert at</span><select id="ualthr" aria-label="Alert threshold"><option value="80">80%</option><option value="90" selected>90%</option><option value="95">95%</option></select><span>of a budget or limit</span></label>
<div class="usbar"><button type="button" class="mini" id="usref"><i class="bi bi-arrow-repeat"></i> Refresh</button><button type="button" class="mini" id="uspause"><i class="bi bi-pause-fill"></i> Pause live</button><button type="button" class="mini" id="usreset"><i class="bi bi-trash"></i> Reset all</button></div>
<div class="usflt" id="usflt" role="group" aria-label="Filter providers"><i class="thumb" aria-hidden="true"></i><button type="button" data-f="all" class="on">All</button><button type="button" data-f="today">Used today</button><button type="button" data-f="alerts">Alerts</button></div>
<div class="uslist" id="uslist"></div>
<details class="g" id="uslogd"><summary>Recent calls</summary><div class="b" id="uslog"></div></details>
<p class="note">Tokens and cost are counted from every reply this app receives (calls made elsewhere are not included). Limits are the last values each provider sent in its response headers; the circular arrow on a row refreshes them (a ping of a few tokens, free for OpenRouter). A provider that sends no limits, such as Gemini&#39;s free tier, only shows your own counts, so set a daily budget to see what is left. Chat plan limits and prepaid balances are not exposed to API keys. Cost uses the prices in <code>PRICES</code> in <code>config.php</code>. Pop-up alerts only appear while this page is open.</p></div>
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
  $('aimod').innerHTML=PREF.map(p=>{const on=aiOn(p);return `<div class="aim${on?'':' off'}"><div class="aih"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="ao_${p}" data-ao="${p}" ${on?'checked':''}><label class="form-check-label" for="ao_${p}">${NAMES[p]}</label></div>${ready(p)&&(MC[p]||[]).length?`<select class="form-select form-select-sm mpick" style="width:auto;max-width:170px" data-am="${p}" aria-label="Model for ${NAMES[p]}" ${on?'':'disabled'}>${modelOpts(p)}</select>`:FREE[p]?'<small class="free">free</small>':''}<span class="ks">${NOKEY[p]?'no key needed':(HAS[p]?'key saved':'no key yet')}</span><i class="dot ${HAS[p]||NOKEY[p]?'on':''}"></i></div><div class="air">${ROLES.map(([k,l,t])=>`<button type="button" class="rc${aiRole(p,k)?' on':''}" data-ar="${p}:${k}" title="${l}: ${t}" aria-pressed="${aiRole(p,k)}" ${on?'':'disabled'}>${l}</button>`).join('')}</div></div>`}).join('');
  const miss=ROLES.filter(([r])=>r!=='fb'&&!capable(r)).map(x=>x[1]);const w=$('aiwarn');w.hidden=!miss.length;w.textContent=miss.length?'No AI is assigned to: '+miss.join(', ')+'. Messages that need it will stop with a message until you turn one on.':''}
function aiApply(){fillRoles();drawAI()}
$('aimod').addEventListener('change',e=>{const t=e.target.closest('[data-ao]');if(!t)return;AI.on[t.dataset.ao]=t.checked;aiSave();aiApply()});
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
    se.innerHTML='<option value="">Universal account'+(un?' · '+esc(acctLabel(un))+(AK.some(a=>a.id===un)?'':' (no key)'):'')+'</option>'+AK.map(a=>`<option value="${a.id}">${esc(SHOWMAIL?a.name:maskName(a.name))} · ${a.hint[p]||''}</option>`).join('');se.value=AK.some(a=>a.id===pk)?pk:''}
  const sI=(ic,t)=>'<i class="bi bi-'+ic+'"></i><span>'+esc(t)+'</span>';
  st.innerHTML=typed?sI('exclamation-circle','Not saved yet. Press the disk icon or Enter.'):has?(src==='acct'?sI(pk?'arrow-left-right':'check-circle-fill','Using the key of '+acctLabel((KS.use||{})[p])+(pk?' (changed for this AI only)':'')):sI('check-circle-fill',SRCL[src]||'Saved')):'';
  st.className='kst'+(typed?' dirty':has?' ok':'');
  r.classList.toggle('has',has);r.classList.toggle('dirty',typed);
  r.querySelector('.dot').classList.toggle('on',has);drawModel(p)}
function drawKeys(){$('keys').innerHTML=Object.keys(NAMES).map(p=>`<div class="kr" id="kr_${p}"><span class="kpi" style="--pc:${PCOL[p]||'var(--blue)'}" aria-hidden="true"><i class="bi bi-${PICON[p]||'key'}"></i></span><div class="kbody"><div class="kt"><span class="knm">${NAMES[p]}</span>${FREE[p]?'<small class="kfree">free</small>':''}</div><div class="kline">${NOKEY[p]?'<div class="kin"><i class="bi bi-check2-circle"></i><input type="text" disabled placeholder="No key needed, runs on your machine"></div><i class="dot on"></i></div>':`<div class="kin"><i class="bi bi-key"></i><input type="password" id="k_${p}" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Paste your ${NAMES[p]} API key"></div><button type="button" class="kb" data-kv="${p}" title="Show or hide this key"><i class="bi bi-eye"></i></button><button type="button" class="kb" data-ks="${p}" aria-label="Save ${NAMES[p]} key" title="Save only this key"><i class="bi bi-floppy"></i></button><button type="button" class="kb del" data-kr="${p}" aria-label="Remove saved ${NAMES[p]} key" title="Remove the saved key" hidden><i class="bi bi-trash"></i></button><i class="dot"></i></div><div class="ksw" hidden><span class="swl"><i class="bi bi-arrow-left-right"></i> Use key from</span><div class="sel"><i class="bi bi-person lead"></i><select data-kp="${p}" aria-label="Account used for ${NAMES[p]}"></select><i class="bi bi-chevron-down chev"></i></div></div><div class="kst" aria-live="polite"></div>`}<div class="kmw" hidden></div></div></div>`).join('');
  Object.keys(NAMES).forEach(p=>{if(!NOKEY[p])rowKey(p)});
  $('keynote').textContent=DEMO?'Demo mode: keys are not used or stored. Real calls run in the PHP build.':'Keys live in your PHP session only. Saved keys appear as a half-hidden preview. Eye: show or hide the full key. Disk: save the key you typed. Bin: remove the saved key.'}
function acctName(id){const a=(KS.accts||[]).find(x=>x.id===id);return a?a.name:''}
function drawAcct(){const h=$('ah');if(!h)return;const A=KS.accts||[],u=KS.uni||'';
  h.innerHTML=`<label for="uni"><i class="bi bi-person-badge"></i> Universal account <small style="font-weight:400;color:var(--mut)">· username used by every AI</small></label><div class="sel"><i class="bi bi-person-badge lead"></i><select id="uni" aria-label="Universal account"><option value="">None: use config.php / environment keys</option>${A.map(a=>`<option value="${a.id}"${a.id===u?' selected':''}>${esc(SHOWMAIL?a.name:maskName(a.name))} (${a.n} key${a.n===1?'':'s'})</option>`).join('')}</select><i class="bi bi-chevron-down chev"></i></div><button type="button" class="kb" id="aeye" title="Show or hide the full email" aria-label="${SHOWMAIL?'Hide':'Show'} full username" aria-pressed="${SHOWMAIL}"${u?'':' disabled'}><i class="bi bi-eye${SHOWMAIL?'-slash':''}"></i></button><button type="button" class="kb" id="aadd" title="Add a username" aria-label="Add a username"><i class="bi bi-person-plus"></i></button><button type="button" class="kb" id="aren" title="Rename this username" aria-label="Rename this username"${u?'':' disabled'}><i class="bi bi-pencil"></i></button><button type="button" class="kb del" id="adel" title="Delete this username and its keys" aria-label="Delete this username"${u?'':' disabled'}><i class="bi bi-trash"></i></button>`;
  $('anote').innerHTML=u?'Every AI uses the keys of <b>'+esc(acctLabel(u))+'</b>. Keys you save below are stored under this username. An AI with no key here falls back to config.php or the environment. To change just one AI, use <b>Use key from</b> under its row. Picking the universal account again puts every AI back on it.':'Add a username for each account and save its keys. Pick one here and every AI uses that username\'s keys. Typing a key with no username creates one called <b>Default</b>.'}
let AMODE='';
function aOpen(m){AMODE=m;$('anew').hidden=false;const i=$('aname');i.value=m==='rename'?acctName(KS.uni):'';i.focus();i.select()}
function aClose(){$('anew').hidden=true;AMODE=''}
async function aCall(body,msg){try{applyKS(await api('account',body));drawKeys();drawAI();drawGuide();if(msg)toast(msg)}catch(e){toast(e.message||'Could not update the accounts')}}
async function aSubmit(){const n=$('aname').value.trim();if(!n){toast('Type a username');$('aname').focus();return}
  const m=AMODE;aClose();await aCall(m==='rename'?{op:'rename',id:KS.uni,name:n}:{op:'add',name:n},m==='rename'?'Renamed to '+n:'"'+n+'" added: every AI now uses it. Save its keys below.')}
$('ah').addEventListener('click',e=>{const b=e.target.closest('button');if(!b||b.disabled)return;
  if(b.id==='aeye'){SHOWMAIL=!SHOWMAIL;drawAcct();Object.keys(NAMES).forEach(p=>{if(!NOKEY[p])rowKey(p)})}
  else if(b.id==='aadd')aOpen('add');
  else if(b.id==='aren')aOpen('rename');
  else if(b.id==='adel'){const n=acctLabel(KS.uni);if(confirm('Delete the username "'+n+'" and all its saved keys from this session?'))aCall({op:'delete',id:KS.uni},'"'+n+'" deleted')}});
$('ah').addEventListener('change',e=>{if(e.target.id!=='uni')return;aClose();for(const k in SHOW)delete SHOW[k];for(const k in FULL)delete FULL[k];const v=e.target.value;aCall({op:'use',id:v},v?'Every AI now uses '+acctLabel(v):'Universal account off')});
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
/* Render AI text: light markdown (paragraphs, lists, bold, inline code) + copyable terminal blocks. */
function fmtTx(s){s=String(s??'');
  // Protect fenced ``` ... ``` blocks (optional language tag)
  s=s.replace(/```[\w+-]*\n?([\s\S]*?)```/g,(_,code)=>'\0CB\0'+code.replace(/\n$/, '')+'\0/CB\0');
  // Shell-looking lines → code blocks
  s=s.replace(/(^|\n)((?:[ \t]*(?:\$|#|>)\s+[^\n]+|(?:grep|seinfo|sesearch|semanage|ausearch|audit2allow|cat|ls|cd|sudo|chmod|chown|curl|wget|php|python|node|npm|git|docker|adb|fastboot)\b[^\n]+)(?:\n(?:[ \t]*(?:\$|#|>)\s+[^\n]+|(?:grep|seinfo|sesearch|semanage|ausearch|audit2allow)\b[^\n]+))*)/g,(m,pre,block)=>{
    if(m.includes('\0CB\0'))return m;const t=block.trim();if(t.length<4||t.includes('\0'))return m;return pre+'\0CB\0'+t+'\0/CB\0'});
  // Split into blocks on blank lines, then format each
  const blocks=s.split(/\n{2,}/);
  let html=blocks.map(block=>{
    block=block.trim();if(!block)return '';
    if(block.includes('\0CB\0')){
      // Already a protected code block (or mixed) — escape and restore later
      return '\0P\0'+block+'\0/P\0';
    }
    const lines=block.split('\n');
    // Unordered list
    if(lines.every(l=>/^\s*[-*•]\s+/.test(l)||l.trim()==='')){
      const items=lines.filter(l=>l.trim()).map(l=>'<li>'+inlineMd(l.replace(/^\s*[-*•]\s+/,''))+'</li>').join('');
      return '<ul>'+items+'</ul>';
    }
    // Ordered list
    if(lines.every(l=>/^\s*\d+[.)]\s+/.test(l)||l.trim()==='')){
      const items=lines.filter(l=>l.trim()).map(l=>'<li>'+inlineMd(l.replace(/^\s*\d+[.)]\s+/,''))+'</li>').join('');
      return '<ol>'+items+'</ol>';
    }
    // Normal paragraph (preserve single newlines as <br>)
    return '<p>'+inlineMd(lines.join('\n')).replace(/\n/g,'<br>')+'</p>';
  }).join('');
  // Restore protected paragraphs that contain code blocks
  html=html.replace(/\0P\0([\s\S]*?)\0\/P\0/g,(_,raw)=>{
    let out=esc(raw);
    out=out.replace(/\0CB\0([\s\S]*?)\0\/CB\0/g,(_,code)=>'<div class="cb"><button type="button" class="cbtn" data-copy="1" title="Copy command"><i class="bi bi-clipboard"></i> Copy</button><pre>'+code+'</pre></div>');
    out=out.replace(/`([^`\n]{1,120})`/g,'<code class="ic">$1</code>');
    return out.replace(/\n/g,'<br>');
  });
  // Final pass for any remaining CB tokens at top level
  html=html.replace(/\0CB\0([\s\S]*?)\0\/CB\0/g,(_,code)=>'<div class="cb"><button type="button" class="cbtn" data-copy="1" title="Copy command"><i class="bi bi-clipboard"></i> Copy</button><pre>'+esc(code)+'</pre></div>');
  return html;
}
function inlineMd(t){
  t=esc(t);
  // **bold** or __bold__
  t=t.replace(/\*\*([^*]+)\*\*/g,'<strong>$1</strong>').replace(/__([^_]+)__/g,'<strong>$1</strong>');
  // `inline code`
  t=t.replace(/`([^`\n]{1,120})`/g,'<code class="ic">$1</code>');
  return t;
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
$('tokchip').onclick=()=>{const d=$('dlg');if(!d.open)d.showModal();dtab('usage');placeThumbs(true)};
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
  el.querySelector('.go').onclick=()=>{closeAlert(el);const d=$('dlg');if(!d.open)d.showModal();dtab('usage');placeThumbs(true);setTimeout(()=>{const row=document.querySelector('[data-up="'+it.p+'"]');if(row){row.scrollIntoView({behavior:'smooth',block:'center'});row.classList.remove('flash');void row.offsetWidth;row.classList.add('flash')}},420)};
  [...h.querySelectorAll('.usal')].slice(0,-2).forEach(closeAlert);h.appendChild(el);alertsToTop();
  if(!crit)setTimeout(()=>closeAlert(el),20000);try{navigator.vibrate&&navigator.vibrate(crit?[120,60,120]:90)}catch(e){}}
$('dlg').addEventListener('transitionend',e=>{if(e.target===$('dlg')&&$('dlg').open&&$('usalerts').children.length)alertsToTop()});
usLabel();usLoop();
/* ---- Settings tabs and usage filter ---- */
let USF='all',DTAB='routing';try{DTAB=localStorage.getItem('tri_tab')||'routing'}catch(e){}
if(!['routing','models','keys','usage','guide'].includes(DTAB))DTAB='routing';
const DTABS=['routing','models','keys','usage','guide'];
function moveThumb(box,btn,instant){const t=box.querySelector('.thumb');if(!t||!btn||!btn.offsetWidth)return;
  const first=!t.dataset.ready;if(instant||first)t.classList.add('nt');
  t.style.width=btn.offsetWidth+'px';t.style.transform='translateX('+btn.offsetLeft+'px)';
  if(instant||first){void t.offsetWidth;t.classList.remove('nt');t.dataset.ready='1'}}
function placeThumbs(instant){moveThumb($('usrng'),$('usrng').querySelector('.on'),instant);moveThumb($('dtabs'),$('dtabs').querySelector('[aria-selected=true]'),instant);moveThumb($('usflt'),$('usflt').querySelector('.on'),instant)}
function dtab(n){const prev=DTAB,was=DTABS.indexOf(prev),dir=DTABS.indexOf(n)>=was?'tin-r':'tin-l';DTAB=n;try{localStorage.setItem('tri_tab',n)}catch(e){}
  document.querySelectorAll('#dlg [data-tab]').forEach(c=>{const show=c.dataset.tab===n;if(show&&c.hidden&&prev!==n&&$('dlg').open){c.classList.remove('tin-r','tin-l');void c.offsetWidth;c.classList.add(dir);c.addEventListener('animationend',()=>c.classList.remove('tin-r','tin-l'),{once:true})}c.hidden=!show});
  document.querySelectorAll('#dtabs .dt').forEach(b=>{const on=b.dataset.t===n;b.setAttribute('aria-selected',on);b.tabIndex=on?0:-1;if(on&&$('dlg').open)b.scrollIntoView({block:'nearest',inline:'center',behavior:'smooth'})});
  if($('dlg').open){placeThumbs(false);$('dlg').scrollTo({top:0,behavior:'smooth'})}
  if(n==='usage'){usageRefresh().then(usAuto);drawChart(true)}}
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
function setTheme(t){if(document.readyState==='complete'){document.documentElement.classList.add('tchg');clearTimeout(setTheme.c);setTheme.c=setTimeout(()=>document.documentElement.classList.remove('tchg'),420)}th=t;document.documentElement.dataset.theme=t;$('theme').innerHTML=TI[t];document.documentElement.dataset.bsTheme=t==='light'||(t==='auto'&&matchMedia('(prefers-color-scheme: light)').matches)?'light':'dark';$('theme').title='Theme: '+t;try{localStorage.setItem('tri_theme',t)}catch(e){}}
$('theme').onclick=()=>setTheme(TH[(TH.indexOf(th)+1)%3]);setTheme(th);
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
let ctl=null,paused=false,stopped=false,resumeFn=null,queue=[];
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
function addReply(el,run){
  const fe=[...run.steps].reverse().find(x=>x.agent==='frontend'),sec=run.steps.find(x=>x.agent==='security');
  const notes=((fe&&fe.output)||'').replace(/```html[\s\S]*?```/,'').trim().slice(0,420);
  const d=document.createElement('div');d.className='rp';
  d.innerHTML=(run.status==='error'?'Some steps failed. ':'Done. ')+(fe&&fe.html?'The page is in the live preview.':'No page came back from the Frontend Agent.')+(notes?`<p>${esc(notes)}</p>`:'')+(sec&&sec.output?`<p class="note"><b>Security:</b> ${esc(sec.output.slice(0,220))}…</p>`:'')+'<div class="act"><button type="button" class="mini" data-a="rb"><i class="bi bi-arrow-repeat"></i> Rebuild</button><button type="button" class="mini" data-a="vw">View</button></div>';
  el.appendChild(d);d.querySelector('[data-a=rb]').onclick=()=>rebuild(run);d.querySelector('[data-a=vw]').onclick=()=>{showRun(run);showOut(true)}}
function drawMsg(m){const d=document.createElement('div');
  if(m.r==='u'){d.className='m u';d._m=m;d.innerHTML=esc(m.t)+(m.i&&m.i.length?'<div class="ui">'+m.i.map((u,k)=>'<img src="'+u+'" alt="Attached image '+(k+1)+'" data-zoom>').join('')+'</div>':m.ig?'<div class="uf"><span>'+m.ig+' image'+(m.ig>1?'s':'')+' removed to save space</span></div>':'')+(m.f&&m.f.length?'<div class="uf">'+m.f.map(n=>'<span><i class="bi bi-paperclip"></i> '+esc(n)+'</span>').join('')+'</div>':'')+(/^(Rebuild|Regenerate): /.test(m.t)?'':'<button type="button" class="ed" aria-label="Edit message and resend"><i class="bi bi-pencil"></i> Edit</button>');return d}
  d.className='m a';
  if(m.k==='text'){d.innerHTML=anHtml(m.an)+'<div class="tx">'+fmtTx(m.t)+'</div>';return d}
  if(m.k==='media'){fillMedia(d,m);return d}
  d.innerHTML=anHtml(m.an)+'<div class="st">'+stepsHtml(m.run.steps.map(s=>[s.agent,s.requested]),m.run.steps,-1)+'</div>';addReply(d,m.run);return d}
function showRun(run){last=run;lastReq={prompt:run.prompt,stack:run.stack,lang:$('lang').value,server:$('srv').value,frontend:$('fe').value,outage:'none'};sel=0;
  const f=[...run.steps].reverse().find(x=>x.agent==='frontend'&&x.html);
  if(f){lastHtml=f.html;$('prev').srcdoc=pvDoc(f.html);$('pv').classList.add('has')}else{$('prev').srcdoc='';$('pv').classList.remove('has')}
  drawPipe(run.steps);drawTl();sbar();drawInsp();pi=0;drawPkg()}
function openConv(c){cur=c;try{localStorage.setItem('ai_cur',c.id)}catch(e){}pend=[];pimg=[];last=null;sel=0;lastHtml='';resetOut();const m=$('msgs');m.innerHTML='';m.classList.remove('swap');void m.offsetWidth;m.classList.add('swap');
  if(!c.msgs.length)m.innerHTML='<div class="hero"><h1>What should we create?</h1><p>Websites, images, logos, banners, video or written content. Pick a category below or just type: I analyze your request first, then the right agents make it. Attached files stay with this chat.</p></div>';
  else c.msgs.forEach(x=>m.appendChild(drawMsg(x)));
  const runs=c.msgs.filter(x=>x.k==='run');if(runs.length)showRun(runs[runs.length-1].run);
  drawFiles();drawSide();document.body.classList.remove('showside');scrollEnd()}
function drawSide(){const q=$('q').value.trim().toLowerCase(),l=convs.filter(c=>!q||c.title.toLowerCase().includes(q));
  $('cl').innerHTML=l.length?l.map((c,n)=>`<div class="ci ${cur&&c.id===cur.id?'on':''}" data-c="${c.id}" data-n="${n+1}" role="button" tabindex="0" title="${esc(c.title)}"><span>${esc(c.title)}</span><i data-del="${c.id}" title="Delete chat" role="button" aria-label="Delete chat"><i class="bi bi-x-lg"></i></i></div>`).join(''):'<p class="note">'+(q?'No matches.':'Your chats appear here.')+'</p>'}
function IMGCHIPS(){return pimg.map((u,i)=>`<span class="ft"><img src="${u}" alt="Attached image ${i+1}" data-zoom><button type="button" data-ri="${i}" aria-label="Remove image ${i+1}"><i class="bi bi-x-lg"></i></button></span>`).join('')}
function zoomImg(src){const d=document.createElement('div');d.className='lb';d.innerHTML='<img alt="Attached image, enlarged">';d.firstChild.src=src;const x=()=>{d.remove();removeEventListener('keydown',k)},k=e=>{if(e.key==='Escape')x()};d.onclick=x;addEventListener('keydown',k);document.body.appendChild(d)}
function shrink(f){return new Promise((ok,no)=>{const u=URL.createObjectURL(f),im=new Image();im.onload=()=>{URL.revokeObjectURL(u);const M=960,r=Math.min(1,M/Math.max(im.width,im.height)),w=Math.max(1,Math.round(im.width*r)),h=Math.max(1,Math.round(im.height*r)),c=document.createElement('canvas');c.width=w;c.height=h;const x=c.getContext('2d');let o='';
  if(/^image\/(png|webp|gif|svg)/.test(f.type)){x.drawImage(im,0,0,w,h);o=c.toDataURL('image/png');if(o.length>350000)o=''}
  if(!o){x.fillStyle='#fff';x.fillRect(0,0,w,h);x.drawImage(im,0,0,w,h);o=c.toDataURL('image/jpeg',.75)}ok(o)};im.onerror=()=>{URL.revokeObjectURL(u);no()};im.src=u})}
async function addImages(list){for(const f of list){if(pimg.length>=4){toast('Up to 4 images per message');break}
  if(f.size>12e6){toast((f.name||'Image')+' is over 12 MB');continue}
  try{pimg.push(await shrink(f))}catch(e){toast((f.name||'Image')+': could not read this image')}}drawFiles();syncBtn();$('prompt').focus()}
function drawFiles(){const pending=cur&&cur.files?cur.files.filter(f=>pend.includes(f.name)):[];$('fchips').innerHTML=IMGCHIPS()+pending.map((f,i)=>`<span class="fc" title="${esc(f.name)}"><i class="bi bi-paperclip"></i> ${esc(f.name)} <small>${f.text.length>999?(f.text.length/1000).toFixed(1)+'k':f.text.length} chars</small><button type="button" data-rm="${esc(f.name)}" aria-label="Remove ${esc(f.name)}"><i class="bi bi-x-lg"></i></button></span>`).join('')}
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
  if(busy&&!has){b.classList.add('stop');b.innerHTML='<i class="bi bi-stop-fill"></i>';b.title='Stop';b.setAttribute('aria-label','Stop')}
  else{b.classList.remove('stop');b.innerHTML='<i class="bi bi-send-fill"></i>';b.title=busy?'Queue this message':'Send';b.setAttribute('aria-label',busy?'Queue message':'Send')}}
function stopRun(){if(!busy)return;stopped=true;paused=false;pzUI();if(resumeFn)resumeFn();if(ctl)ctl.abort()}
function togglePause(){if(!busy)return;paused=!paused;pzUI();if(!paused&&resumeFn)resumeFn();toast(paused?'Will pause after the current step finishes':'Resumed')}
function drawQueue(){$('qlist').innerHTML=queue.map((q,i)=>`<div class="qi"><i class="bi bi-hourglass-split q"></i><span>${esc(q.t)}</span><small>queued</small><button type="button" data-qe="${i}" aria-label="Edit queued message"><i class="bi bi-pencil"></i></button><button type="button" data-qx="${i}" aria-label="Remove queued message"><i class="bi bi-x-lg"></i></button></div>`).join('')}
async function guard(fn){if(busy)return;busy=true;stopped=false;paused=false;ctl=new AbortController();$('pause').hidden=false;pzUI();syncBtn();
  try{await fn()}catch(e){
    if(stopped||(e&&(e.name==='AbortError'||e.message==='STOP'))){const t='Stopped.';bub('a','<div class="tx">'+t+'</div>');cur.msgs.push({r:'a',k:'text',t});touch()}
    else{const raw=String(e&&e.message||e||''),t=friendlyErr(raw)||('Something went wrong. '+(raw?raw.slice(0,160):'Please try again.'));const d=bub('a','<div class="tx" title="'+esc(raw.slice(0,300))+'">'+esc(t)+'</div>');cur.msgs.push({r:'a',k:'text',t});touch()}}
  busy=false;ctl=null;stopped=false;paused=false;resumeFn=null;$('pause').hidden=true;syncBtn();
  if(queue.length){const n=queue.shift();drawQueue();pend=n.f.slice();pimg=(n.i||[]).slice();drawFiles();setTimeout(()=>guard(()=>handle(n.t)),0)}else $('prompt').focus()}
function send(){let t=$('prompt').value.trim();if(!t&&!pimg.length)return;if(!t)t='Use the attached image'+(pimg.length>1?'s':'')+'.';
  if(busy){queue.push({t,f:pend.slice(),i:pimg.slice()});pend=[];pimg=[];drawFiles();$('prompt').value='';grow();syncBtn();drawQueue();toast('Queued: it runs right after the current reply');return}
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
  if(!cur.msgs.length)$('msgs').innerHTML='';
  const um={r:'u',t:text,f:pend.slice(),i:imgs};pend=[];drawFiles();cur.msgs.push(um);if(cur.title==='New chat')cur.title=text.slice(0,44);
  $('msgs').appendChild(drawMsg(um));touch();scrollEnd();
  const ro=opts(),ael=bub('a','<div class="an"><span class="sp"></span><span>Analyzing your request…</span></div>');let an;
  if(CREATIVE.includes(cat)){const ks=kindsIn(text);if(ks.length>1&&ks.includes(cat)){await runTasks(ael,{intent:ks[0],summary:'',tasks:taskList(text,ks,'Category: '+cat)},text);return}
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
    if(big&&ro.creative){ael.innerHTML=anHtml(an)+'<div class="st"></div>';
      try{const data=fileData(),s=await api('step',{n:1,agent:'writer',kind:'other',provider:ro.creative,prompt:text+(an.reply?'\n\nFirst-pass notes from the Analyzer:\n'+an.reply:''),data,ctx:'The user attached file(s) and asked for analysis or review. Use the attached data. Be specific: quote relevant lines, name risky rules or patterns, and give concrete findings. If the file is truncated, say so.',...ro});
        if(stopped)return stoppedMsg(ael,an);
        const t=(s.status==='ok'&&s.output)?String(s.output).trim():(an.reply||an.summary);
        ael.innerHTML=anHtml({...an,by:(an.by?an.by+' → ':'')+(NAMES[s.used]||ro.creative)+' · '+(s.ms||0)+' ms'})+'<div class="tx">'+fmtTx(t)+'</div>';
        cur.msgs.push({r:'a',k:'text',t,an});touch();scrollEnd();return}
      catch(e){/* fall through to analyzer-only reply */}}
    const t=an.reply||an.summary;ael.innerHTML=anHtml(an)+'<div class="tx">'+fmtTx(t)+'</div>';cur.msgs.push({r:'a',k:'text',t,an});touch();scrollEnd();return}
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
async function runPipeline(el,an,text,refine){
  const mode=$('fe').value,ro=opts(),fes=mode==='both'?capable('fe').slice(0,refine?1:2):(mode?[mode]:[]),data=fileData();lastReq={prompt:text,...ro};
  const fixed=[...fes.map(p=>['frontend',p]),['backend',ro.backend],['security',ro.security]],lack=fes.length?fixed.find(([a,p])=>!p):['frontend'];
  if(lack)throw new Error('No AI is assigned to the '+ROLE[lack[0]]+'. Open Settings > Routing > AI models and turn one on for it.');
  const st=el.querySelector('.st'),done=[];
  last={run_id:null,status:'running',failover_used:false,steps:[]};sel=0;$('pkgcard').hidden=true;$('insp').textContent='Running…';
  const paint=c=>{st.innerHTML=stepsHtml(fixed,done,c,st);drawPipe(fixed.map(([a,p],i)=>done[i]||{a,p,live:i===c}),true);scrollEnd()};
  try{
    const rid=(await api('begin',{prompt:text,...ro})).run_id;let fe='',be='';
    for(let i=0;i<fixed.length;i++){await gate();st.dataset.t=Date.now();paint(i);const [a,p]=fixed[i];let variant='draft',ctx='',ctx2='';
      if(a==='frontend'){if(refine){variant='refine';ctx=lastHtml}else if(i===1){variant='improve';ctx=done[0].output}}else if(a==='backend')ctx=fe;else{ctx=fe;ctx2=be}
      const s=await api('step',{run_id:rid,n:i+1,agent:a,provider:p,variant,prompt:an.brief,data,ctx,ctx2,...ro});
      done[i]=s;last.steps=done.filter(Boolean);
      if(a==='frontend'){fe=s.output||'';if(s.html){lastHtml=s.html;$('prev').srcdoc=pvDoc(s.html);$('pv').classList.add('has');(done.log=done.log||[]).push({t:'Updated the live preview',after:i,st:'ok',n:Math.max(1,Math.round(s.html.length/1024))+' KB of HTML shown in the preview'})}}else if(a==='backend')be=s.output||'';
      drawInsp()}
    const fo=done.some(x=>x.failover_used),stt=done.some(x=>x.status==='error')?'error':'ok';
    await api('finish',{run_id:rid,status:stt,failover_used:fo});
    const run={prompt:text,brief:an.brief,stack:ro.stack,run_id:rid,status:stt,failover_used:fo,steps:done};last=run;
    paint(-1);drawPipe(done);drawTl();sbar();drawInsp();pi=0;drawPkg();addReply(el,run);cur.msgs.push({r:'a',k:'run',an,run});touch();
    if(innerWidth<=900)toast('Preview ready: tap the preview button')
  }catch(e){if(stopped)return stoppedMsg(el,an);const raw=String(e&&e.message||e||''),t=friendlyErr(raw)||('Something went wrong. '+(raw?raw.slice(0,160):'Please try again.'));el.innerHTML=anHtml(an)+'<div class="tx" title="'+esc(raw.slice(0,300))+'">'+esc(t)+'</div>';cur.msgs.push({r:'a',k:'text',t,an});touch()}}
function grow(){const p=$('prompt');p.style.height='auto';p.style.height=Math.min(p.scrollHeight,160)+'px'}
/* ---- Creative studio: image, logo, banner, video and other written content ---- */
const CREATIVE=['image','logo','banner','video','other'],ALLINT=['build','refine','question',...CREATIVE],ASP=['1:1','16:9','9:16','4:3','3:4','3:2','2:3','21:9'];
const KL={image:['image','Image'],logo:['logo','Logo'],banner:['banner','Banner'],video:['video','Video'],other:['other','Write']};
const MN={pollinations:'Pollinations',veo:'Veo'},nm=x=>NAMES[x]||MN[x]||x;
Object.assign(IC,{director:'CD',image:'IM',vector:'SV',video:'VD',writer:'WR'});
Object.assign(ROLE,{director:'Creative Director',image:'Image Generator',vector:'Vector Designer',video:'Video Generator',writer:'Writer'});
const CATS=[['auto','Auto','magic'],['website','Website','window'],['image','Image','image'],['logo','Logo','patch-check'],['banner','Banner','aspect-ratio'],['video','Video','camera-video'],['other','Other','chat-square-text']];
const PH={auto:'Message AI Lab: describe anything, ask a question, or request a change',website:'Describe the website or page to build',image:'Describe the image you want',logo:'Brand name and style, for example: AI Lab, modern, blue, minimal',banner:'Banner purpose and text, for example: sale banner for a coffee shop',video:'Describe the video: scene, motion, mood (about 8 seconds)',other:'Ask for copy, captions, scripts, names, plans or documents'};
let cat='auto';try{cat=localStorage.getItem('tri_cat')||'auto'}catch(e){}if(!PH[cat])cat='auto';
function drawCats(){$('cats').innerHTML=CATS.map(([k,l,i])=>`<button type="button" class="cat ${k===cat?'on':''}" data-k="${k}" role="tab" aria-selected="${k===cat}"><i class="bi bi-${i}"></i>${l}</button>`).join('');$('prompt').placeholder=PH[cat];const on=$('cats').querySelector('.on');if(on&&on.scrollIntoView)on.scrollIntoView({block:'nearest',inline:'nearest'})}
$('cats').onclick=e=>{const b=e.target.closest('.cat');if(!b)return;cat=b.dataset.k;try{localStorage.setItem('tri_cat',cat)}catch(x){}drawCats();$('prompt').focus()};
(function(){let t={};try{t=JSON.parse(localStorage.getItem('tri_media')||'{}')||{}}catch(e){}
 ['imgp','vdp','lgo'].forEach(id=>{if(t[id]&&[...$(id).options].some(o=>o.value===t[id]))$(id).value=t[id];$(id).onchange=()=>{t[id]=$(id).value;try{localStorage.setItem('tri_media',JSON.stringify(t))}catch(e){}}})})();
function mediaGuide(){return `<details class="g"><summary>Images, logos, banners, video <small class="free">free option</small></summary><div class="b"><ol><li><b>Free, no key:</b> choose Pollinations as the image model in Settings &gt; Routing. Prompts go to pollinations.ai, so keep private text out of them.</li><li><b>Gemini image or ChatGPT image</b> use the Gemini or ChatGPT key you already saved. If one fails, the app retries on Pollinations.</li><li><b>Logos and banners</b> can also come back as an editable SVG written by your Backend model. Any model works, including free Groq.</li><li><b>Video</b> uses Veo through your Gemini key (paid, a minute or more per clip, about 8 seconds long). Pick Storyboard only for a free shot list and a ready-to-paste prompt.</li><li>Files are saved in the <code>media</code> folder next to <code>index.php</code> and deleted after 30 days. Model names are in <code>config.php</code> (MEDIA_MODELS).</li></ol></div></details>`}
function creativePlan(kind,ro){
  if(!ro.creative)throw new Error('No AI is assigned to the Creative function (director, SVG, writer). Open Settings > Routing > AI models and turn one on for it.');
  if(kind==='other')return[['writer',ro.creative]];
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
      else if(a==='writer'){const sb=kind==='video';s=await api('step',{n:i+1,agent:'writer',kind:sb?'storyboard':'other',provider:p,prompt:sb?dir.prompt:an.brief,data:fileData(),...ro});
        if(s.status==='ok'&&s.output)items.push({type:'text',t:s.output.trim()})}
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
async function copyText(t){try{await navigator.clipboard.writeText(t);toast('Copied')}catch(e){toast('Select the text and copy it')}}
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
  const g=d.querySelector('.gal'),act=d.querySelector('.act');m.items.forEach((it,i)=>g.appendChild(fileRow(it,m,i)));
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
  const cp=e.target.closest('[data-copy]');if(cp){const pre=cp.parentElement&&cp.parentElement.querySelector('pre');if(pre){copyText(pre.textContent);cp.innerHTML='<i class="bi bi-check2"></i> Copied';setTimeout(()=>{cp.innerHTML='<i class="bi bi-clipboard"></i> Copy'},1500)}return}
  const ed=e.target.closest('.m.u .ed');if(ed){startEdit(ed.closest('.m.u'));return}
  const ec=e.target.closest('.m.u .ec');if(ec){const d=ec.closest('.m.u');d.replaceWith(drawMsg(d._m));return}
  const es=e.target.closest('.m.u .es');if(es){editResend(es.closest('.m.u'));return}
  const qx=e.target.closest('[data-qx]');if(qx){queue.splice(+qx.dataset.qx,1);drawQueue();return}
  const qe=e.target.closest('[data-qe]');if(qe){const q=queue.splice(+qe.dataset.qe,1)[0];if(q){$('prompt').value=q.t;pend=q.f.slice();pimg=(q.i||[]).slice();drawFiles();grow();syncBtn();$('prompt').focus()}drawQueue();return}
  const zi=e.target.closest('img[data-zoom]');if(zi){zoomImg(zi.src);return}
  const ri=e.target.closest('[data-ri]');if(ri){pimg.splice(+ri.dataset.ri,1);drawFiles();syncBtn();return}
  const rm=e.target.closest('[data-rm]');if(rm){const name=rm.dataset.rm;pend=pend.filter(n=>n!==name);cur.files=cur.files.filter(x=>x.name!==name);touch();drawFiles();return}
  const dc=e.target.closest('[data-del]');if(dc){const id=dc.dataset.del;
    if(dc.dataset.arm){convs=convs.filter(c=>c.id!==id);persist();if(cur.id===id)openConv(mk());else drawSide()}
    else{dc.dataset.arm='1';dc.textContent='Delete?';dc.classList.add('arm');setTimeout(()=>{dc.dataset.arm='';dc.innerHTML='<i class="bi bi-x-lg"></i>';dc.classList.remove('arm')},2500)}return}
  const c=e.target.closest('[data-c]');if(c){const x=convs.find(v=>v.id===c.dataset.c);if(busy&&x&&x!==cur){toast('Stop the current reply before switching chats');return}if(x&&x!==cur)openConv(x);document.body.classList.remove('showside')}});
$('cl').addEventListener('keydown',e=>{if((e.key==='Enter'||e.key===' ')&&e.target.dataset.c){e.preventDefault();e.target.click()}});
$('q').oninput=drawSide;$('newc').onclick=()=>{if(!busy)openConv(mk());$('prompt').focus()};
$('run').onclick=()=>{if(busy&&!$('prompt').value.trim())stopRun();else send()};$('pause').onclick=togglePause;$('prompt').addEventListener('input',()=>{grow();syncBtn()});
$('prompt').addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing){e.preventDefault();send()}});
$('prompt').addEventListener('paste',e=>{const cd=e.clipboardData,pim=cd?[...cd.files].filter(f=>/^image\//.test(f.type)):[];if(pim.length){e.preventDefault();addImages(pim);return}const t=e.clipboardData&&e.clipboardData.getData('text');if(t&&t.length>1500){e.preventDefault();addRecs([{name:'pasted-data-'+(cur.files.length+1)+'.txt',text:t}])}});
$('attach').onclick=()=>$('file').click();$('file').onchange=async e=>{await addFiles(e.target.files);e.target.value=''};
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
function show(el){if(!document.body.classList.contains('sidecol')||innerWidth<=900)return;clearTimeout(hide);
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
function sideState(){const c=document.body.classList.contains('sidecol');$('menu').setAttribute('aria-expanded',String(!c));$('menu').title=c?'Expand sidebar':'Collapse sidebar';$('menu').innerHTML='<i class="bi bi-layout-sidebar'+(c?'':'-inset')+'"></i>'}
try{if(localStorage.getItem('ai_side')==='0')document.body.classList.add('sidecol')}catch(e){}sideState();
$('menu').onclick=sideToggle;$('vtog').onclick=()=>document.body.classList.toggle('showout');
$('setb').onclick=()=>{$('dlg').showModal();dtab(DTAB);placeThumbs(true)};$('tbtn').onclick=()=>$('tdlg').showModal();$('tclose').onclick=()=>$('tdlg').close();$('tdone').onclick=()=>$('tdlg').close();$('tdlg').addEventListener('click',e=>{if(e.target===$('tdlg'))$('tdlg').close()});$('dclose').onclick=()=>$('dlg').close();$('pvclose').onclick=()=>$('pvdlg').close();$('pvdlg').addEventListener('click',e=>{if(e.target===$('pvdlg'))$('pvdlg').close()});$('pvdlg').addEventListener('close',()=>{const v=$('pvdlg').querySelector('video');if(v)v.pause()});$('dlg').addEventListener('click',e=>{if(e.target===$('dlg'))$('dlg').close()});
drawCats();loadConvs();let sid=null;try{sid=localStorage.getItem('ai_cur')}catch(e){}openConv(sid===null?(convs[0]||mk()):(convs.find(c=>c.id===sid)||mk()));
$('mode').textContent=DEMO?'Demo mode · simulated agents':'Live mode · PHP + MySQL';drawAcct();drawKeys();drawGuide();loadHist();sbar();
</script><footer class="sb" role="contentinfo" aria-label="Status"><span class="sg mode demo" id="sbm"><i class="dot" aria-hidden="true"></i><b id="sbmode">demo</b></span><span class="sg opt" id="sbstack" title="Stack and server of the last build"><i class="bi bi-stack" aria-hidden="true"></i><span class="v">&ndash;</span></span><span class="sg" id="sbfo" title="Failover status of the last run"><i class="bi bi-shield-check" aria-hidden="true"></i><span class="v">failover idle</span></span><span class="sg opt" id="sbrun" title="Run number"><i class="bi bi-hash" aria-hidden="true"></i><span class="v">&ndash;</span></span><span class="sg" id="sbms" title="Total time of the last run"><i class="bi bi-stopwatch" aria-hidden="true"></i><span class="v">0 ms</span></span><span class="r opt">ASAS Development</span></footer><div class="usalerts" id="usalerts" popover="manual" aria-live="assertive"></div><div class="toast" id="toast" role="status"></div><script>sbar();</script></body></html>
