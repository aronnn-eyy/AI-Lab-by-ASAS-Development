<?php
/* API: plugin package search (Packagist, npm). Every function receives the decoded JSON body and writes its own JSON reply. */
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
function api_plugin_search(array $in): void {
    // find packages online that can be added as a plugin
    session_write_close();
    $pq = substr(trim((string)($in['q'] ?? '')), 0, 60);
    echo json_encode(strlen($pq) < 2 ? ['results' => []] : plugin_search($pq)); return;
}
