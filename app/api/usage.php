<?php
/* API: usage monitor. Every function receives the decoded JSON body and writes its own JSON reply. */
function api_usage(array $in): void {
    session_write_close();   // read-only and polled often: never hold the session lock
    echo json_encode(usage_snapshot()); return;
}
function api_usage_reset(array $in): void {
    $rp = $in['provider'] ?? null; session_write_close();
    usage_reset(is_string($rp) && isset(PROVIDERS[$rp]) ? $rp : null);
    echo json_encode(usage_snapshot()); return;
}
function api_usage_probe(array $in): void {
    // refresh one provider's limits. OpenRouter has a free credit endpoint; the others send a tiny ping (a few tokens)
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
    echo json_encode(['ok' => $ok, 'error' => $msg, 'snap' => usage_snapshot()]); return;
}
