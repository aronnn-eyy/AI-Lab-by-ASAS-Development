<?php
/*
 * Resumable chat streaming for AI Lab.
 *
 * - POST ?api=chat            saves the user message, creates the assistant row (status "generating", content "", stream_id)
 *                             and runs the LLM stream in a worker that is DETACHED from the browser request.
 * - POST ?api=chat_stop&id=   the ONLY thing that cancels a generation (sets the cancel flag, aborts the upstream call,
 *                             saves the partial text, status "stopped").
 * - GET  ?api=chat_stream&id= read-only live stream (Server-Sent Events) of an existing generation.
 * - GET  ?api=chat_status&id= same data as one JSON object (polling fallback).
 * - GET  ?api=chat_history&conv=  the conversation rows from MySQL (used on page load to resume).
 *
 * PHP has no shared memory between requests, so the "AbortController map / Redis cancel:{stream_id} flag" of the
 * spec is the cancel_requested column of chat_messages. The worker checks it on every streamed chunk and once a
 * second while the provider is silent (cURL progress callback) and aborts the cURL transfer when it is set.
 * The worker never looks at the browser connection: ignore_user_abort(true).
 */

const CHAT_FLUSH_MS   = 250;    // how often new text is written to MySQL
const CHAT_STALE_SECS = 45;     // a "generating" row with no heartbeat for this long is marked as interrupted
const CHAT_KEEP_DAYS  = 90;     // finished rows older than this are deleted now and then
const CHAT_MAX_ACTIVE = 6;      // generations running at the same time (each holds one web server thread)

function chat_db(): ?PDO {
    $pdo = db_secure();
    if (!$pdo) return null;
    static $ok = false;
    if (!$ok) {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS chat_messages (
                id INT AUTO_INCREMENT PRIMARY KEY,
                conv_id VARCHAR(40) NOT NULL,
                role VARCHAR(10) NOT NULL,
                content MEDIUMTEXT NOT NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'completed',
                stream_id CHAR(32) NULL,
                provider VARCHAR(16) NULL,
                model VARCHAR(100) NULL,
                ms INT NOT NULL DEFAULT 0,
                meta MEDIUMTEXT NULL,
                error MEDIUMTEXT NULL,
                cancel_requested TINYINT(1) NOT NULL DEFAULT 0,
                created_at INT NOT NULL,
                updated_at INT NOT NULL,
                UNIQUE KEY uq_stream (stream_id),
                KEY idx_conv (conv_id, id),
                KEY idx_status (status, updated_at)
            ) CHARACTER SET utf8mb4");
            $ok = true;
        } catch (Throwable $e) { return null; }
    }
    return $pdo;
}
function chat_id_ok($v): bool { return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $v) === 1; }
function chat_sid_ok($v): bool { return is_string($v) && preg_match('/^[a-f0-9]{32}$/', $v) === 1; }

/** One row by stream id. A "generating" row whose worker stopped sending heartbeats is closed as interrupted (partial text is kept). */
/** Opens the encrypted text columns of one chat_messages row. */
function chat_row_open(array $r): array {
    foreach (['content', 'meta', 'error'] as $c) if (array_key_exists($c, $r)) $r[$c] = db_open($r[$c], 'chat_messages.' . $c);
    return $r;
}
function chat_get(string $sid): ?array {
    $pdo = chat_db(); if (!$pdo) return null;
    $q = $pdo->prepare('SELECT * FROM chat_messages WHERE stream_id=?'); $q->execute([$sid]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    if ($r['status'] === 'generating' && time() - (int)$r['updated_at'] > CHAT_STALE_SECS) {
        $pdo->prepare("UPDATE chat_messages SET status='error', error=?, updated_at=? WHERE stream_id=? AND status='generating'")
            ->execute([db_seal('Generation was interrupted (the server stopped working on it). The text above is what was received.', 'chat_messages.error'), time(), $sid]);
        $q->execute([$sid]); $r = $q->fetch(PDO::FETCH_ASSOC);
    }
    return chat_row_open($r);
}
function chat_public(array $r, bool $withContent = true): array {
    $meta = $r['meta'] ? json_decode((string)$r['meta'], true) : null;
    $o = ['id' => (int)$r['id'], 'role' => $r['role'], 'status' => $r['status'], 'stream_id' => $r['stream_id'], 'provider' => $r['provider'],
          'model' => $r['model'], 'ms' => (int)$r['ms'], 'meta' => is_array($meta) ? $meta : (object)[], 'error' => $r['error'], 'created_at' => (int)$r['created_at']];
    if ($withContent) $o['content'] = (string)$r['content'];
    return $o;
}

/** Answer the browser now, then keep running after it is gone (refresh, closed tab, dropped connection). */
function chat_detach(array $payload): void {
    ignore_user_abort(true);
    set_time_limit(0);
    $body = json_encode($payload);
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    @ini_set('zlib.output_compression', '0');
    header('Content-Type: application/json');
    header('Connection: close');
    header('Content-Length: ' . strlen($body));
    echo $body;
    while (ob_get_level() > 0) @ob_end_flush();
    flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
}

/** Start a generation: saves both rows, answers the browser, then runs the worker in this same (detached) request. */
function chat_begin(string $conv, string $userText, string $provider, string $system, string $prompt, array $imgs, array $o): void {
    $pdo = chat_db();
    if (!$pdo) { http_response_code(503); exit(json_encode(['error' => (crypto_enabled() && !crypto_ready()) ? 'Chat is stored encrypted and the encryption key is not available. Check the data folder (see README, Security).' : 'Resumable chat needs MySQL (import database/schema.sql and start MySQL).', 'nodb' => true])); }
    $now = time();
    $act = (int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE status='generating' AND updated_at > " . ($now - CHAT_STALE_SECS))->fetchColumn();
    if ($act >= CHAT_MAX_ACTIVE) { http_response_code(429); exit(json_encode(['error' => 'Too many replies are being written right now. Wait for one to finish or stop it.'])); }
    $sid = bin2hex(random_bytes(16));
    try {
        if (random_int(1, 25) === 1) $pdo->prepare("DELETE FROM chat_messages WHERE status<>'generating' AND updated_at < ?")->execute([$now - CHAT_KEEP_DAYS * 86400]);
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO chat_messages (conv_id,role,content,status,created_at,updated_at) VALUES (?,?,?,'completed',?,?)")->execute([$conv, 'user', db_seal($userText, 'chat_messages.content'), $now, $now]);
        $pdo->prepare("INSERT INTO chat_messages (conv_id,role,content,status,stream_id,provider,created_at,updated_at) VALUES (?,?,'','generating',?,?,?,?)")->execute([$conv, 'assistant', $sid, $provider, $now, $now]);
        $mid = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500); exit(json_encode(['error' => 'Could not save the message: ' . substr($e->getMessage(), 0, 160)]));
    }
    chat_detach(['ok' => true, 'stream_id' => $sid, 'msg_id' => $mid, 'conv' => $conv, 'status' => 'generating']);
    // ---- from here on the browser is not involved any more ----
    try { chat_run($sid, $provider, $system, $prompt, $imgs, $o); }
    catch (Throwable $e) { chat_finish($sid, 'error', null, substr($e->getMessage(), 0, 500), []); }
}

/** Final state of a row. Only the first writer wins: a row that is no longer "generating" is never touched again. */
function chat_finish(string $sid, string $status, ?string $fullText, ?string $err, array $meta): void {
    $pdo = chat_db(); if (!$pdo) return;
    $sql = "UPDATE chat_messages SET status=?, error=?, meta=?, updated_at=?" . ($fullText !== null ? ', content=?' : '') . " WHERE stream_id=? AND status='generating'";
    $args = [$status, db_seal($err, 'chat_messages.error'), $meta ? db_seal(json_encode($meta), 'chat_messages.meta') : null, time()];
    if ($fullText !== null) $args[] = db_seal($fullText, 'chat_messages.content');
    $args[] = $sid;
    try { $pdo->prepare($sql)->execute($args); } catch (Throwable $e) { /* nothing more to do */ }
}

/** Has the row been cancelled (Stop pressed) or closed by someone else? */
function chat_cancelled(string $sid): bool {
    $pdo = chat_db(); if (!$pdo) return false;
    try {
        $q = $pdo->prepare('SELECT status, cancel_requested FROM chat_messages WHERE stream_id=?'); $q->execute([$sid]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return !$r || $r['status'] !== 'generating' || (int)$r['cancel_requested'] === 1;
    } catch (Throwable $e) { return false; }
}

/** The worker. Streams the answer into MySQL; tries the retry / failover chain only while nothing has been received yet. */
function chat_run(string $sid, string $provider, string $system, string $prompt, array $imgs, array $o): void {
    $pdo = chat_db(); $t0 = microtime(true);
    $text = ''; $pending = ''; $lastFlush = 0.0; $beat = 0.0; $cancelled = false;
    $flush = function (bool $force = false) use (&$text, &$pending, &$lastFlush, &$cancelled, $pdo, $sid): void {
        $now = microtime(true);
        if (!$force && ($now - $lastFlush) * 1000 < CHAT_FLUSH_MS) return;
        $lastFlush = $now;
        try {
            if ($pending !== '') {
                $pdo->prepare("UPDATE chat_messages SET content=CONCAT(content,?), updated_at=? WHERE stream_id=? AND status='generating'")->execute([db_seal_piece($pending, 'chat_messages.content'), time(), $sid]);
                $pending = '';
            } else {
                $pdo->prepare("UPDATE chat_messages SET updated_at=? WHERE stream_id=? AND status='generating'")->execute([time(), $sid]);   // heartbeat
            }
        } catch (Throwable $e) { /* keep going, the next flush retries */ }
        if (chat_cancelled($sid)) $cancelled = true;
    };
    $onDelta = function (string $d) use (&$text, &$pending, $flush): void { $text .= $d; $pending .= $d; $flush(); };
    $abort = function () use (&$cancelled, $flush, &$beat): bool {   // called on every chunk and about once a second while the provider is silent
        $n = microtime(true);
        if ($n - $beat > 1.0) { $beat = $n; $flush(true); }
        return $cancelled;
    };

    $dis = $o['disabled'] ?? []; $fbp = $o['fallback'] ?? 'none'; $retries = (int)($o['retries'] ?? 1);
    $cands = [$provider];
    if ($fbp !== 'none' && $fbp !== $provider && isset(PROVIDERS[$fbp]) && !in_array($fbp, $dis, true) && api_key($fbp) !== '') $cands[] = $fbp;
    $cands = array_values(array_unique(array_merge($cands, failover_chain($provider, $fbp, $dis))));
    $used = $provider; $failover = false; $error = null; $skipped = false; $tries = 0; $broke = false;

    foreach ($cands as $ci => $p) {
        if ($ci > 0 && ($tries >= 4 || microtime(true) - $t0 > 120)) break;   // same limits as run_agent
        if ($ci > 0) $tries++;
        $attempts = $ci === 0 ? $retries + 1 : 1;
        for ($i = 0; $i < $attempts; $i++) {
            if ($cancelled || chat_cancelled($sid)) { $cancelled = true; break 2; }
            try {
                if (($o['outage'] ?? 'none') === $p) throw new RuntimeException("Simulated outage on $p");
                try { chat_stream_provider($p, $system, $prompt, $imgs, $onDelta, $abort); }
                catch (Throwable $e) {
                    if ($imgs && $text === '' && preg_match('/HTTP (400|404|413|415|422)\b/', $e->getMessage())) {   // text-only model: run again without the images
                        $skipped = true; chat_stream_provider($p, $system, $prompt, [], $onDelta, $abort);
                    } else throw $e;
                }
                if ($cancelled) { $used = $p; break 2; }
                if ($text !== '') { $used = $p; $failover = $ci > 0; if ($failover) $error = ($error ?? '') . " | retried on $p"; break 2; }
                throw new RuntimeException("Empty reply from $p");
            } catch (Throwable $e) {
                if ($cancelled) { $used = $p; break 2; }
                $error = ($error !== null ? $error . ' | ' : '') . ($ci > 0 ? "$p failed: " : '') . $e->getMessage();
                if ($text !== '') { $used = $p; $broke = true; break 2; }   // the stream broke after some text arrived: keep it, never mix in another AI
                if (preg_match('/No API key|HTTP (400|401|402|403|404)\b/', $e->getMessage())) continue 2;   // retrying can never work
                if ($i < $attempts - 1) usleep(400000 * (2 ** $i));
            }
        }
    }
    $ms = (int)((microtime(true) - $t0) * 1000);
    $meta = ['requested' => $provider, 'used' => $used, 'model' => model_of($used), 'failover_used' => $failover, 'images_skipped' => $skipped, 'ms' => $ms];
    try { $pdo->prepare('UPDATE chat_messages SET provider=?, model=?, ms=? WHERE stream_id=?')->execute([$used, $meta['model'], $ms, $sid]); } catch (Throwable $e) {}
    if ($cancelled || chat_cancelled($sid)) { chat_finish($sid, 'stopped', $text, null, $meta); return; }   // no-op when the Stop request already closed the row
    if ($text === '') { chat_finish($sid, 'error', '', substr($error ?? 'The AI did not answer.', 0, 500), $meta); return; }
    if ($broke) { chat_finish($sid, 'error', $text, substr($error ?? 'The connection to the AI broke.', 0, 500), $meta); return; }
    chat_finish($sid, 'completed', $text, null, $meta);
}

/**
 * Stream one provider call, calling $onDelta(text) for every piece and $abort() on every chunk and about once a second.
 * Throws RuntimeException with the same message shapes as post_json() ("No API key set for x", "HTTP 401: ...", "cURL error: ...").
 * The browser's AbortSignal is NOT involved: only the cancel flag ($abort) stops the upstream call.
 */
function chat_stream_provider(string $p, string $system, string $prompt, array $imgs, callable $onDelta, callable $abort): void {
    $c = PROVIDERS[$p] ?? null; $key = api_key($p);
    if (!$c) throw new RuntimeException("Unknown provider $p");
    if ($key === '') throw new RuntimeException("No API key set for $p");
    $m = model_of($p); $h = [];
    switch ($c['kind']) {
        case 'chat':
            $url = $c['url']; $h = $c['headers'] ?? []; if (empty($c['nokey'])) $h[] = "Authorization: Bearer $key";
            $body = ['model' => $m, 'stream' => true, 'messages' => [['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $imgs ? array_merge([['type' => 'text', 'text' => $prompt]], array_map(fn($i) => ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $i[0] . ';base64,' . $i[1]]], $imgs)) : $prompt]]];
            break;
        case 'responses':
            $url = $c['url']; $h = ["Authorization: Bearer $key"];
            $body = ['model' => $m, 'stream' => true, 'instructions' => $system, 'input' => $imgs ? [['role' => 'user', 'content' => array_merge([['type' => 'input_text', 'text' => $prompt]], array_map(fn($i) => ['type' => 'input_image', 'image_url' => 'data:' . $i[0] . ';base64,' . $i[1]], $imgs))]] : $prompt];
            break;
        case 'gemini':
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($m) . ':streamGenerateContent?alt=sse'; $h = ["x-goog-api-key: $key"];
            $body = ['system_instruction' => ['parts' => [['text' => $system]]],
                     'contents' => [['role' => 'user', 'parts' => array_merge([['text' => $prompt]], array_map(fn($i) => ['inline_data' => ['mime_type' => $i[0], 'data' => $i[1]]], $imgs))]]];
            break;
        case 'anthropic':
            $url = 'https://api.anthropic.com/v1/messages'; $h = ["x-api-key: $key", 'anthropic-version: 2023-06-01'];
            $body = ['model' => $m, 'max_tokens' => 4096, 'stream' => true, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $imgs ? array_merge(array_map(fn($i) => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $i[0], 'data' => $i[1]]], $imgs), [['type' => 'text', 'text' => $prompt]]) : $prompt]]];
            break;
        default: throw new RuntimeException("Unknown provider $p");
    }
    $kind = $c['kind']; $code = 0; $hdr = []; $raw = ''; $other = ''; $errBody = ''; $in = 0; $out = 0; $got = ''; $apiErr = null; $t0 = microtime(true); $aborted = false;
    $handle = function (string $data) use ($kind, $onDelta, &$in, &$out, &$got, &$apiErr): void {   // one SSE "data:" payload
        if ($data === '' || $data === '[DONE]') return;
        $j = json_decode($data, true); if (!is_array($j)) return;
        if (isset($j['error']) && !isset($j['choices'])) { $apiErr = is_array($j['error']) ? (string)($j['error']['message'] ?? json_encode($j['error'])) : (string)$j['error']; return; }
        $d = '';
        if ($kind === 'chat') {
            $d = (string)($j['choices'][0]['delta']['content'] ?? '');
            if (isset($j['usage']) && is_array($j['usage'])) { $in = (int)($j['usage']['prompt_tokens'] ?? $in); $out = (int)($j['usage']['completion_tokens'] ?? $out); }
            elseif (isset($j['x_groq']['usage'])) { $in = (int)($j['x_groq']['usage']['prompt_tokens'] ?? $in); $out = (int)($j['x_groq']['usage']['completion_tokens'] ?? $out); }
        } elseif ($kind === 'responses') {
            $ty = (string)($j['type'] ?? '');
            if ($ty === 'response.output_text.delta') $d = (string)($j['delta'] ?? '');
            elseif ($ty === 'response.completed' || $ty === 'response.failed' || $ty === 'response.incomplete') {
                $u = $j['response']['usage'] ?? []; $in = (int)($u['input_tokens'] ?? $in); $out = (int)($u['output_tokens'] ?? $out);
                if ($ty === 'response.failed') $apiErr = (string)($j['response']['error']['message'] ?? 'Response failed');
            } elseif ($ty === 'error') $apiErr = (string)($j['message'] ?? 'Stream error');
        } elseif ($kind === 'gemini') {
            foreach ($j['candidates'][0]['content']['parts'] ?? [] as $pt) if (empty($pt['thought']) && isset($pt['text'])) $d .= $pt['text'];
            if (isset($j['usageMetadata'])) { $in = (int)($j['usageMetadata']['promptTokenCount'] ?? $in); $out = (int)($j['usageMetadata']['candidatesTokenCount'] ?? 0) + (int)($j['usageMetadata']['thoughtsTokenCount'] ?? 0); }
        } elseif ($kind === 'anthropic') {
            $ty = (string)($j['type'] ?? '');
            if ($ty === 'content_block_delta' && ($j['delta']['type'] ?? '') === 'text_delta') $d = (string)($j['delta']['text'] ?? '');
            elseif ($ty === 'message_start') $in = (int)($j['message']['usage']['input_tokens'] ?? 0) + (int)($j['message']['usage']['cache_creation_input_tokens'] ?? 0) + (int)($j['message']['usage']['cache_read_input_tokens'] ?? 0);
            elseif ($ty === 'message_delta') $out = (int)($j['usage']['output_tokens'] ?? $out);
            elseif ($ty === 'error') $apiErr = (string)($j['error']['message'] ?? 'Stream error');
        }
        if ($d !== '') { $got .= $d; $onDelta($d); }
    };
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => false, CURLOPT_TIMEOUT => 1800, CURLOPT_CONNECTTIMEOUT => 20,   // no compression: it would buffer the stream
       
        CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 120,   // no data at all for 2 minutes: give up
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: text/event-stream'], $h), CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HEADERFUNCTION => function ($c2, $l) use (&$hdr, &$code) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $l, $mm)) { $code = (int)$mm[1]; $hdr = []; }
            elseif (($q = strpos($l, ':')) > 0) $hdr[strtolower(trim(substr($l, 0, $q)))] = trim(substr($l, $q + 1));
            return strlen($l);
        },
        CURLOPT_WRITEFUNCTION => function ($c2, $chunk) use (&$code, &$errBody, &$raw, &$other, $handle, $abort, &$aborted) {
            if ($abort()) { $aborted = true; return 0; }   // returning less than strlen($chunk) makes cURL stop the transfer
            if ($code >= 400 || $code === 0) { if (strlen($errBody) < 4000) $errBody .= $chunk; return strlen($chunk); }
            $raw .= $chunk;
            while (($nl = strpos($raw, "\n")) !== false) {
                $ln = rtrim(substr($raw, 0, $nl), "\r"); $raw = substr($raw, $nl + 1);
                if (strncmp($ln, 'data:', 5) === 0) $handle(ltrim(substr($ln, 5)));
                elseif ($ln !== '' && $ln[0] !== ':' && !preg_match('/^(event|id|retry):/', $ln) && strlen($other) < 400000) $other .= $ln . "\n";   // a gateway that ignored stream:true
            }
            return strlen($chunk);
        },
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => function () use ($abort, &$aborted) { if ($abort()) { $aborted = true; return 1; } return 0; },
    ]);
    curl_exec($ch); $err = curl_error($ch); $errno = curl_errno($ch); $ms = (int)((microtime(true) - $t0) * 1000); curl_close($ch);
    if ($raw !== '' && strncmp($raw, 'data:', 5) === 0) $handle(ltrim(substr($raw, 5)));   // last line without a trailing newline
    if ($got === '' && $other !== '' && $code >= 200 && $code < 300 && !$aborted) {          // plain (non-stream) JSON reply
        $j = json_decode($other . $raw, true); $d = '';
        if (is_array($j)) { $d = (string)($j['choices'][0]['message']['content'] ?? ''); if ($d === '') foreach ($j['content'] ?? [] as $b) $d .= (string)($b['text'] ?? ''); }
        if ($d !== '') { $got = $d; $onDelta($d); [$in, $out] = usage_tokens($j); }
    }
    $okRun = !$aborted && $errno === 0 && $code >= 200 && $code < 300 && $apiErr === null;
    if ($in === 0 && $out === 0 && $got !== '') { $in = (int)ceil((strlen($system) + strlen($prompt)) / 4); $out = (int)ceil(strlen($got) / 4); }   // provider sent no usage: estimate (about 4 characters per token)
    usage_record($p, ['usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out]], $hdr, $code, $okRun || $aborted, $ms, $m, $okRun || $aborted ? '' : ($errBody !== '' ? substr(trim(preg_replace('/\s+/', ' ', strip_tags($errBody))), 0, 120) : $err));
    if ($aborted) return;   // Stop: not an error, the caller saves what was received
    if ($errno !== 0) throw new RuntimeException("cURL error: $err" . (stripos($err, 'SSL') !== false ? ' (XAMPP: set curl.cainfo to cacert.pem in php.ini, see the setup guide)' : ''));
    if ($code >= 400 || $code === 0) throw new RuntimeException("HTTP $code: " . substr(trim(preg_replace('/\s+/', ' ', strip_tags($errBody))), 0, 200));
    if ($apiErr !== null) throw new RuntimeException("HTTP $code: " . substr($apiErr, 0, 200));
}

/** Read-only Server-Sent Events for one generation: a "snap" with everything so far, then "delta" events, then "done". */
function chat_sse(string $sid): void {
    @ini_set('zlib.output_compression', '0');
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    set_time_limit(0); ignore_user_abort(false);
    header('Content-Type: text/event-stream; charset=utf-8'); header('Cache-Control: no-cache, no-transform'); header('X-Accel-Buffering: no'); header('Connection: keep-alive');
    while (ob_get_level() > 0) @ob_end_flush();
    ob_implicit_flush(true);
    $send = function (string $ev, array $d): void { echo "event: $ev\ndata: " . json_encode($d) . "\n\n"; flush(); };
    echo "retry: 2000\n\n"; flush();
    $sent = null; $ping = time(); $until = time() + 900;
    while (time() < $until) {
        $r = chat_get($sid);
        if (!$r) { $send('gone', ['error' => 'Stream not found']); return; }
        $c = (string)$r['content'];
        if ($sent === null) { $send('snap', ['content' => $c, 'status' => $r['status']]); $sent = strlen($c); }
        elseif (strlen($c) > $sent) { $send('delta', ['t' => substr($c, $sent)]); $sent = strlen($c); $ping = time(); }
        if ($r['status'] !== 'generating') { $send('done', chat_public($r)); return; }
        if (time() - $ping >= 15) { echo ": ping\n\n"; flush(); $ping = time(); }
        if (connection_aborted()) return;   // the viewer left: only this read-only stream ends, the worker keeps going
        usleep(250000);
    }
    $send('timeout', ['status' => 'generating']);   // the browser reconnects
}

/** Stop button. Sets the cancel flag, waits for the worker to save the partial text; if no worker answers, closes the row itself. */
function chat_stop(string $sid): ?array {
    $pdo = chat_db(); if (!$pdo) return null;
    $r = chat_get($sid); if (!$r) return null;
    if ($r['status'] === 'generating') {
        $pdo->prepare("UPDATE chat_messages SET cancel_requested=1 WHERE stream_id=? AND status='generating'")->execute([$sid]);
        for ($i = 0; $i < 20; $i++) {   // up to 4 s for the worker to abort the upstream call and save
            usleep(200000);
            $q = $pdo->prepare('SELECT status FROM chat_messages WHERE stream_id=?'); $q->execute([$sid]);
            if ($q->fetchColumn() !== 'generating') break;
        }
        $pdo->prepare("UPDATE chat_messages SET status='stopped', updated_at=? WHERE stream_id=? AND status='generating'")->execute([time(), $sid]);   // worker gone or too slow: keep the partial text saved so far
    }
    return chat_get($sid);
}

/** The saved conversation (last 200 rows, oldest first). Stale "generating" rows are closed on the way. */
function chat_history(string $conv): ?array {
    $pdo = chat_db(); if (!$pdo) return null;
    $q = $pdo->prepare('SELECT * FROM (SELECT * FROM chat_messages WHERE conv_id=? ORDER BY id DESC LIMIT 200) t ORDER BY id'); $q->execute([$conv]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r = ($r['status'] === 'generating' && $r['stream_id']) ? (chat_get((string)$r['stream_id']) ?: chat_row_open($r)) : chat_row_open($r);   // applies the stale check
        $out[] = chat_public($r);
    }
    return $out;
}
