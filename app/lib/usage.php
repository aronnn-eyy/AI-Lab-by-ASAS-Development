<?php
/* Usage monitor: tokens, rate limits, estimated cost. */
/** Folder for the usage log: inside the private data folder, never served. */
function usage_dir(): string { return data_path('usage'); }
function usage_blank(): array { return ['since' => time(), 'p' => [], 'log' => []]; }
/** Read-modify-write the usage file under an exclusive lock, so parallel steps never lose each other's counts. */
function usage_mutate(callable $fn): void {
    $h = @fopen(usage_dir() . '/usage.json', 'c+');
    if (!$h) return;
    if (flock($h, LOCK_EX)) {
        $d = json_decode((string)stream_get_contents($h), true);
        if (!is_array($d) || !isset($d['p'])) $d = usage_blank();
        $fn($d);
        ftruncate($h, 0); rewind($h); fwrite($h, json_encode($d)); fflush($h); flock($h, LOCK_UN);
    }
    fclose($h);
}
function usage_read(): array {
    $f = usage_dir() . '/usage.json';
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($d) && isset($d['p']) ? $d : usage_blank();
}
/** Input and output tokens from any provider reply: OpenAI-style, Responses/Anthropic-style or Gemini. */
function usage_tokens($j): array {
    if (!is_array($j)) return [0, 0];
    if (isset($j['usage']) && is_array($j['usage'])) {
        $u = $j['usage'];
        return [(int)($u['prompt_tokens'] ?? $u['input_tokens'] ?? 0) + (int)($u['cache_creation_input_tokens'] ?? 0) + (int)($u['cache_read_input_tokens'] ?? 0),
                (int)($u['completion_tokens'] ?? $u['output_tokens'] ?? 0)];
    }
    if (isset($j['usageMetadata']) && is_array($j['usageMetadata'])) {
        $m = $j['usageMetadata'];
        return [(int)($m['promptTokenCount'] ?? 0), (int)($m['candidatesTokenCount'] ?? 0) + (int)($m['thoughtsTokenCount'] ?? 0)];
    }
    return [0, 0];
}
/** Rate-limit windows from response headers, e.g. requests / tokens with limit, remaining and reset. Covers x-ratelimit-limit-<k>, ratelimit-*, and anthropic-ratelimit-<k>-limit. */
function usage_windows(array $hdr): array {
    $w = [];
    foreach ($hdr as $name => $val) {
        if (preg_match('/^(?:x-)?ratelimit-(limit|remaining|reset)-(.+)$/', $name, $m)) $w[$m[2]][$m[1]] = $val;
        elseif (preg_match('/^anthropic-ratelimit-(.+)-(limit|remaining|reset)$/', $name, $m)) $w[$m[1]][$m[2]] = $val;
    }
    return $w;
}
function usage_record(string $p, $j, array $hdr, int $code, bool $ok, int $ms, string $model, string $err = ''): void {
    if ($p === '' || !isset(PROVIDERS[$p])) return;
    [$in, $out] = usage_tokens($j);
    $win = usage_windows($hdr); $ra = $hdr['retry-after'] ?? null; $day = date('Y-m-d'); $now = time();
    $aid = acct_of($p);   // the profile whose key made this call
    usage_mutate(function (&$d) use ($p, $in, $out, $win, $ra, $day, $now, $ok, $ms, $model, $err, $code, $aid) {
        $r = &$d['p'][$p];
        $r = ($r ?? []) + ['calls' => 0, 'ok' => 0, 'err' => 0, 'in' => 0, 'out' => 0, 'ms' => 0, 'days' => []];
        $r['calls']++; $ok ? $r['ok']++ : $r['err']++;
        $r['in'] += $in; $r['out'] += $out; $r['ms'] += $ms; $r['last_at'] = $now; $r['last_model'] = $model;
        $r['last_err'] = $ok ? '' : substr($err, 0, 160);
        $x = &$r['days'][$day]; $x = ($x ?? []) + ['c' => 0, 'in' => 0, 'out' => 0, 'e' => 0];
        $x['c']++; $x['in'] += $in; $x['out'] += $out; if (!$ok) $x['e']++;
        $hk = date('Y-m-d H', $now); $hh = &$r['hrs'][$hk]; $hh = ($hh ?? []) + ['in' => 0, 'out' => 0, 'c' => 0];   // hourly buckets feed the 24 h chart
        $hh['in'] += $in; $hh['out'] += $out; $hh['c']++;
        $hkeep = date('Y-m-d H', $now - 72 * 3600);
        foreach (array_keys($r['hrs']) as $k) if ($k < $hkeep) unset($r['hrs'][$k]);
        $keep = date('Y-m-d', $now - USAGE_KEEP_DAYS * 86400);
        foreach (array_keys($r['days']) as $k) if ($k < $keep) unset($r['days'][$k]);
        if ($win) $r['rl'] = ['at' => $now, 'w' => $win, 'retry' => $ra];
        elseif ($ra !== null) $r['rl'] = ['at' => $now, 'w' => $r['rl']['w'] ?? [], 'retry' => $ra];
        if ($aid !== '') {   // tokens per profile and day, for the "By profile" view
            $d['acct'][$aid][$day] = (int)($d['acct'][$aid][$day] ?? 0) + $in + $out;
            foreach (array_keys($d['acct'][$aid]) as $k) if ($k < $keep) unset($d['acct'][$aid][$k]);
        }
        $d['log'][] = ['t' => $now, 'p' => $p, 'm' => $model, 'in' => $in, 'out' => $out, 'ms' => $ms, 'ok' => $ok, 'code' => $code, 'a' => $aid];
        $d['log'] = array_slice($d['log'], -40);
    });
}
function usage_cost(string $p, int $in, int $out): float {
    $pr = PRICES[$p] ?? [0, 0];
    return ($in * $pr[0] + $out * $pr[1]) / 1e6;
}
/** Everything the Usage monitor shows. Day buckets use the server's date. */
function usage_snapshot(): array {
    $d = usage_read(); $today = date('Y-m-d'); $now = time(); $out = []; $tot = ['in' => 0, 'out' => 0, 'calls' => 0, 'err' => 0, 'cost' => 0.0, 'tin' => 0, 'tout' => 0, 'tcalls' => 0, 'tcost' => 0.0, 'week' => 0];
    foreach (array_keys(PROVIDERS) as $p) {
        $r = $d['p'][$p] ?? null;
        $t = $r['days'][$today] ?? ['c' => 0, 'in' => 0, 'out' => 0, 'e' => 0];
        $days = []; $wk = 0;
        for ($i = 6; $i >= 0; $i--) { $k = date('Y-m-d', $now - $i * 86400); $v = $r['days'][$k] ?? null; $n = $v ? $v['in'] + $v['out'] : 0; $days[] = [$k, $n]; $wk += $n; }
        $d30 = []; for ($i = 29; $i >= 0; $i--) { $k = date('Y-m-d', $now - $i * 86400); $v = $r['days'][$k] ?? null; $d30[] = [$k, (int)($v['in'] ?? 0), (int)($v['out'] ?? 0)]; }
        $h24 = []; $hs = $now - (int)date('i', $now) * 60 - (int)date('s', $now);   // start of the current local hour
        for ($i = 23; $i >= 0; $i--) { $ts = $hs - $i * 3600; $v = $r['hrs'][date('Y-m-d H', $ts)] ?? null; $h24[] = [$ts, (int)($v['in'] ?? 0), (int)($v['out'] ?? 0), (int)($v['c'] ?? 0)]; }
        $out[$p] = ['d30' => $d30, 'h24' => $h24, 'calls' => $r['calls'] ?? 0, 'err' => $r['err'] ?? 0, 'in' => $r['in'] ?? 0, 'out' => $r['out'] ?? 0, 'ms' => $r['ms'] ?? 0,
            'last_at' => $r['last_at'] ?? null, 'last_model' => $r['last_model'] ?? '', 'last_err' => $r['last_err'] ?? '',
            'today' => $t, 'week' => $wk, 'days' => $days, 'rl' => $r['rl'] ?? null, 'extra' => $r['extra'] ?? null,
            'cost_today' => usage_cost($p, $t['in'], $t['out']), 'cost_total' => usage_cost($p, $r['in'] ?? 0, $r['out'] ?? 0), 'price' => PRICES[$p] ?? [0, 0]];
        $tot['in'] += $t['in']; $tot['out'] += $t['out']; $tot['calls'] += $t['c']; $tot['err'] += $t['e']; $tot['cost'] += $out[$p]['cost_today']; $tot['week'] += $wk;
        $tot['tin'] += $r['in'] ?? 0; $tot['tout'] += $r['out'] ?? 0; $tot['tcalls'] += $r['calls'] ?? 0; $tot['tcost'] += $out[$p]['cost_total'];
    }
    $ac = [];
    foreach (($d['acct'] ?? []) as $aid => $days) {
        if (!is_array($days)) continue;
        $wk = 0; for ($i = 6; $i >= 0; $i--) $wk += (int)($days[date('Y-m-d', $now - $i * 86400)] ?? 0);
        $ac[$aid] = ['today' => (int)($days[$today] ?? 0), 'week' => $wk];
    }
    return ['now' => $now, 'today' => $today, 'since' => $d['since'], 'p' => $out, 'tot' => $tot, 'acct' => (object)$ac, 'log' => array_reverse(array_slice($d['log'], -15))];
}
function usage_reset(?string $p): void {
    usage_mutate(function (&$d) use ($p) {
        if ($p === null) { $d = usage_blank(); return; }
        unset($d['p'][$p]); $d['log'] = array_values(array_filter($d['log'], fn($x) => $x['p'] !== $p));
    });
}
