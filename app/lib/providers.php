<?php
/* Calling the AI providers: HTTP, images in prompts, retries, failover. */
/** POST JSON. $prov (the provider id) turns on usage tracking: tokens, rate-limit headers, timing, errors. */
function post_json(string $url, array $headers, array $body, string $prov = ''): array {
    $ch = curl_init($url); $hdr = []; $t0 = microtime(true);
    $model = (string)($body['model'] ?? (preg_match('#/models/([^:/]+)#', $url, $mm) ? $mm[1] : ''));
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => TRIAGENT_TIMEOUT, CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers), CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$hdr) {
            $p = strpos($line, ':'); if ($p > 0) $hdr[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            return strlen($line);
        }]);
    $res = curl_exec($ch); $err = curl_error($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $ms = (int)((microtime(true) - $t0) * 1000);
    if ($res === false) {
        usage_record($prov, null, [], 0, false, $ms, $model, "cURL error: $err");
        throw new RuntimeException("cURL error: $err" . (stripos($err, 'SSL') !== false ? ' (XAMPP: set curl.cainfo to cacert.pem in php.ini, see the setup guide)' : ''));
    }
    $j = json_decode($res, true);
    // Some OpenAI-compatible gateways answer 200 with the bare reply text instead of JSON (e.g. just "OK"). That is a working
    // connection, so accept it as the reply instead of reporting "HTTP 200" as a failure. HTML (proxy or login page) is still an error.
    $t = trim((string)$res);
    if ($code >= 200 && $code < 300 && !is_array($j) && $t !== '' && !in_array($t[0], ['<', '{', '['], true) && ($prov === '' || (PROVIDERS[$prov]['kind'] ?? '') === 'chat')) {
        $j = ['choices' => [['message' => ['content' => $t]]]];
    }
    if ($code >= 400 || !is_array($j)) {
        $why = $code >= 400 ? "HTTP $code: " : "HTTP $code but the reply was not JSON: ";
        $body = trim(preg_replace('/\s+/', ' ', strip_tags((string)$res)));
        usage_record($prov, null, $hdr, $code, false, $ms, $model, $why . substr($body, 0, 120));
        throw new RuntimeException($why . substr($body, 0, 200));
    }
    usage_record($prov, $j, $hdr, $code, true, $ms, $model);
    return $j;
}
/** Pasted or dropped images arrive as data: URLs. Returns [mime, base64] pairs (max 4, each under about 1.5 MB). */
function clean_images($v): array {
    $o = [];
    foreach (array_slice(is_array($v) ? $v : [], 0, 4) as $u) {
        if (!is_string($u) || strlen($u) > 2000000 || !preg_match('#^data:(image/(?:png|jpeg|webp|gif));base64,#', $u, $m)) continue;
        $b = substr($u, strlen($m[0]));
        $raw = $b === '' ? false : base64_decode($b, true);
        $info = $raw === false ? false : @getimagesizefromstring($raw);   // the bytes must really be an image of the declared type
        if ($info === false || $info['mime'] !== $m[1]) continue;
        $o[] = [$m[1], $b];
    }
    return $o;
}
/** Try with the images and tools; if the model rejects them (a text-only model, or one without tool support), run again without. Returns ['text', 'calls']. */
function call_with_images(string $p, string $sys, string $prompt, array $imgs, bool &$skipped, array $tools = []): array {
    $go = fn(array $im, array $tl) => call_provider_ex($p, $sys, $prompt, $im, null, $tl);
    $soft = fn(Throwable $e) => (bool)preg_match('/HTTP (400|404|413|415|422)\b/', $e->getMessage());
    try { return $go($imgs, $tools); }
    catch (Throwable $e) {
        if (!$soft($e)) throw $e;
        if ($tools) { try { return $go($imgs, []); } catch (Throwable $e2) { if (!$imgs || !$soft($e2)) throw $e2; } }   // no tool support: ask again without the tools
        if ($imgs) { $skipped = true; return $go([], []); }
        throw $e;
    }
}
function call_provider(string $p, string $system, string $prompt, array $imgs = [], ?string $model = null): string {
    return call_provider_ex($p, $system, $prompt, $imgs, $model)['text'];
}
/** One call to one provider. The system text goes into that provider's own place (system message, instructions, system_instruction, system field).
 *  $tools = names of the skill actions to offer (skills.php turns them into the provider's own tool format).
 *  Returns one standard shape for every provider: ['text' => string, 'calls' => [['name' => ..., 'args' => [...]], ...]]. */
function call_provider_ex(string $p, string $system, string $prompt, array $imgs = [], ?string $model = null, array $tools = []): array {
    $key = api_key($p);
    if ($key === '') throw new RuntimeException("No API key set for $p");
    $m = ($model !== null && model_clean($model) !== '') ? model_clean($model) : model_of($p); $c = PROVIDERS[$p];
    $tl = tools_native($c['kind'], $tools);
    $pj = function (string $url, array $hdr, array $body) use ($p, $tl): array { if ($tl) $body['tools'] = $tl; return post_json($url, $hdr, $body, $p); };
    switch ($c['kind']) {
        case 'chat':
            $h = $c['headers'] ?? []; if (empty($c['nokey'])) $h[] = "Authorization: Bearer $key";
            $j = $pj($c['url'], $h, ['model' => $m, 'messages' => [
                ['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $imgs ? array_merge([['type' => 'text', 'text' => $prompt]], array_map(fn($i) => ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $i[0] . ';base64,' . $i[1]]], $imgs)) : $prompt]]]);
            return ai_parse('chat', $j);
        case 'responses':   // OpenAI Codex models are served by the Responses API only
            $j = $pj($c['url'], ["Authorization: Bearer $key"], ['model' => $m, 'instructions' => $system, 'input' => $imgs ? [['role' => 'user', 'content' => array_merge([['type' => 'input_text', 'text' => $prompt]], array_map(fn($i) => ['type' => 'input_image', 'image_url' => 'data:' . $i[0] . ';base64,' . $i[1]], $imgs))]] : $prompt]);
            return ai_parse('responses', $j);
        case 'gemini':
            $j = $pj("https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($m) . ":generateContent", ["x-goog-api-key: $key"], [
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => array_merge([['text' => $prompt]], array_map(fn($i) => ['inline_data' => ['mime_type' => $i[0], 'data' => $i[1]]], $imgs))]]]);
            return ai_parse('gemini', $j);
        case 'anthropic':
            $j = $pj('https://api.anthropic.com/v1/messages', ["x-api-key: $key", 'anthropic-version: 2023-06-01'], [
                'model' => $m, 'max_tokens' => 8192, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $imgs ? array_merge(array_map(fn($i) => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $i[0], 'data' => $i[1]]], $imgs), [['type' => 'text', 'text' => $prompt]]) : $prompt]]]);
            return ai_parse('anthropic', $j);
    }
    throw new RuntimeException("Unknown provider $p");
}
/** Run one agent step: retry with backoff, then (optionally) fail over to the chosen backup provider. $o = retries, fallback, outage */
/** Other AIs that can take over when the chosen one fails: switched on (not in $dis), have a key. Free ones first, local Ollama last. */
function failover_chain(string $skip, string $fbp, array $dis): array {
    $r = [];
    foreach (['groq', 'gemini', 'github', 'openrouter', 'cerebras', 'mistral', 'openai', 'claude', 'grok', 'codex', 'ollama'] as $p)
        if ($p !== $skip && $p !== $fbp && isset(PROVIDERS[$p]) && !in_array($p, $dis, true) && api_key($p) !== '') $r[] = $p;
    return $r;
}
/** Run one agent step: retry with backoff, then fail over to the chosen backup AI, then to any other active AI that has a key. $o = retries, fallback, outage, disabled, failover (bool, default true), chain (bool, default true) */
function run_agent(int $n, string $agent, string $provider, string $system, string $prompt, array $o): array {
    $skipped = false; $t = microtime(true); $used = $provider; $failover = false; $error = null; $out = ''; $acts = $files = []; $html = ''; $tools = $o['tools'] ?? [];   // $tools: skill actions the AI may call (see skills.php)
    for ($i = 0; $i <= $o['retries']; $i++) {
        try {
            if ($o['outage'] === $provider) throw new RuntimeException("Simulated outage on $provider");
            [$out, $acts, $files, $html] = skill_merge_reply(call_with_images($provider, $system, $prompt, $o['images'] ?? [], $skipped, $tools), $tools); $error = null; break;
        } catch (Throwable $e) { $error = $e->getMessage(); if (preg_match('/No API key|HTTP (400|401|402|403|404)\b/', $error)) break; if ($i < $o['retries']) usleep(400000 * (2 ** $i)); }   // retrying a missing key or a 4xx can never work
    }
    if ($out === '' && !$error) $error = "Empty reply from $provider";
    $dis = $o['disabled'] ?? []; $fbp = $o['fallback'] ?? 'none'; $tries = 0;
    $allow = $o['failover'] ?? true; $chain = $o['chain'] ?? true;   // Settings > Routing > Failover: master switch, and "try other active AIs" switch
    $cands = [];
    if ($allow && $fbp !== 'none' && $fbp !== $provider && isset(PROVIDERS[$fbp]) && !in_array($fbp, $dis, true) && api_key($fbp) !== '') $cands[] = $fbp;
    if ($allow && $chain) $cands = array_merge($cands, failover_chain($provider, $fbp, $dis));
    foreach ($cands as $alt) {   // the backup first, then other active AIs (at most 4 tries, stop after 120 s)
        if ($out !== '' || $tries >= 4 || microtime(true) - $t > 120) break;
        $tries++;
        try { [$out, $acts, $files, $html] = skill_merge_reply(call_with_images($alt, $system, $prompt, $o['images'] ?? [], $skipped, $tools), $tools); if ($out === '') throw new RuntimeException('empty reply'); $failover = true; $used = $alt; $error .= " | retried on $alt"; }
        catch (Throwable $e2) { $out = ''; $acts = $files = []; $html = ''; $error .= " | $alt failed: " . $e2->getMessage(); }
    }
    return ['images_skipped' => $skipped, 'step' => $n, 'agent' => $agent, 'requested' => $provider, 'used' => $used, 'model' => model_of($used), 'failover_used' => $failover,
            'status' => $out === '' ? 'error' : 'ok', 'ms' => (int)((microtime(true) - $t) * 1000), 'error' => $error, 'output' => $out]
            + ($acts ? ['actions' => $acts] : []) + ($files ? ['files' => $files] : []) + ($html !== '' ? ['html' => $html] : []);
}
function test_provider(string $p, ?string $model = null): array {
    $t = microtime(true); $m = ($model !== null && model_clean($model) !== '') ? model_clean($model) : model_of($p); $base = ['model' => $m];
    try { $r = call_provider($p, 'Reply with the single word OK.', 'ping', [], $m); return $base + ['ok' => true, 'ms' => (int)((microtime(true) - $t) * 1000), 'reply' => substr(trim($r), 0, 40)]; }
    catch (Throwable $e) { return $base + ['ok' => false, 'ms' => (int)((microtime(true) - $t) * 1000), 'error' => $e->getMessage()]; }
}
function extract_html(string $s): string {
    // Also works when the closing fence is missing (reply cut off) or there is text before the page; a stray ```html never reaches the preview.
    $h = '';
    if (preg_match('/```html[ \t]*\r?\n?(.*?)(?:```|\z)/is', $s, $m)) $h = $m[1];
    if (trim($h) === '') {
        if (!preg_match('/<!doctype html|<html[\s>]/i', $s, $mm, PREG_OFFSET_CAPTURE)) return '';
        $h = substr($s, $mm[0][1]);
    }
    $h = trim((string)preg_replace('/```.*\z/s', '', $h));
    if (preg_match('/<!doctype|<html|<head|<body/i', $h, $mm, PREG_OFFSET_CAPTURE) && $mm[0][1] > 0) $h = substr($h, $mm[0][1]);
    return strpos($h, '<') === false ? '' : $h;
}
