<?php
/* Pictures and video: generation, JPEG conversion, encrypted storage. */
/* ---- Encrypted picture and video store -------------------------------------------------------------------------
 * Files live in <private data folder>/media as NAME.enc (AES-256-GCM, see security/filestore.php). The browser never gets a file path:
 * it gets ?api=media&f=NAME, and that endpoint decrypts for a signed-in session only. */
function media_dir(): string { return data_path('media'); }
function media_name_ok(string $n): bool { return preg_match('/^\d{8}-\d{6}-[a-f0-9]{8}\.(png|jpg|webp|gif|mp4)$/', $n) === 1; }
function media_path(string $name): string { return media_dir() . DIRECTORY_SEPARATOR . $name . '.enc'; }
function media_url(string $name): string { return '?api=media&f=' . $name; }
function media_cleanup(): void {
    $lim = time() - MEDIA_DAYS * 86400;
    foreach (glob(media_dir() . '/*.enc') ?: [] as $f) if (is_file($f) && filemtime($f) < $lim) @unlink($f);
}
/** Checks that the bytes really are the kind of file the extension says (a renamed script or HTML page is refused). */
function media_check(string $bytes, string $ext): void {
    $ok = false;
    if ($ext === 'mp4') $ok = strlen($bytes) > 12 && substr($bytes, 4, 4) === 'ftyp';
    else { $i = @getimagesizefromstring($bytes); $ok = $i !== false && in_array($i[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) && $i[0] > 0 && $i[1] > 0 && $i[0] * $i[1] < 120000000; }
    if (!$ok) throw new RuntimeException('That file is not a valid ' . strtoupper($ext) . '.');
}
/** Re-encodes a JPEG so camera data (location, device, timestamps) is dropped. Needs PHP GD; without it the original bytes are kept. */
function jpeg_strip(string $bytes): string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return $bytes;
    $src = @imagecreatefromstring($bytes); if (!$src) return $bytes;
    ob_start(); $ok = imagejpeg($src, null, 92); $out = (string)ob_get_clean();
    return ($ok && $out !== '') ? $out : $bytes;
}
function media_save(string $bytes, string $ext): string {
    $ext = preg_replace('/[^a-z0-9]/', '', strtolower($ext));
    if (!in_array($ext, ['png', 'jpg', 'webp', 'gif', 'mp4'], true)) $ext = 'png';
    if (strlen($bytes) > 150000000) throw new RuntimeException('The file is too large to save.');
    media_check($bytes, $ext);
    if ($ext === 'jpg') $bytes = jpeg_strip($bytes);
    $name = date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    fs_put(media_path($name), $bytes);
    media_cleanup();
    return media_url($name);
}
/** Sends one stored picture or video, decrypted, with HTTP Range support so videos can seek. */
function media_serve(string $name): void {
    if (!media_name_ok($name)) fail(404, 'Not found');
    $p = media_path($name);
    if (!is_file($p)) fail(404, 'This file is gone from the media folder (files are deleted after ' . MEDIA_DAYS . ' days).');
    $size = fs_plain_size($p);
    $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'mp4' => 'video/mp4'];
    $start = 0; $end = max(0, $size - 1); $code = 200;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); } else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
        if ($start > $end || $start >= $size) { http_response_code(416); header('Content-Range: bytes */' . $size); exit; }
        $code = 206;
    }
    if (fs_read($p, 0, 0) === null) fail(500, 'This file cannot be opened with the current encryption key.');
    http_response_code($code);
    header('Content-Type: ' . $types[pathinfo($name, PATHINFO_EXTENSION)]);
    header('Content-Disposition: inline; filename="' . $name . '"');
    header('Accept-Ranges: bytes'); header('Cache-Control: private, max-age=300'); header('Content-Length: ' . ($end - $start + 1));
    if ($code === 206) header("Content-Range: bytes $start-$end/$size");
    if ($size === 0) exit;
    while (ob_get_level() > 0) @ob_end_clean();
    for ($o = $start; $o <= $end; $o += FS_CHUNK) {
        $part = fs_read($p, $o, min($end, $o + FS_CHUNK - 1));
        if ($part === null) exit;
        echo $part; flush();
        if (connection_aborted()) exit;
    }
    exit;
}

/* ---- Live preview documents: kept encrypted for an hour and only served inside the sandbox (see preview_headers) ---- */
function preview_dir(): string { return data_path('tmp' . DIRECTORY_SEPARATOR . 'preview'); }
function preview_put(string $html): string {
    $id = bin2hex(random_bytes(16));
    fs_put(preview_dir() . DIRECTORY_SEPARATOR . $id . '.enc', $html);
    $ids = array_values(array_filter((array)($_SESSION['pv'] ?? []), 'is_string')); $ids[] = $id;
    while (count($ids) > 6) @unlink(preview_dir() . DIRECTORY_SEPARATOR . array_shift($ids) . '.enc');
    $_SESSION['pv'] = $ids;
    if (random_int(1, 20) === 1) foreach (glob(preview_dir() . '/*.enc') ?: [] as $f) if (@filemtime($f) < time() - 3600) @unlink($f);
    return $id;
}
function preview_get(string $id): ?string {
    if (!preg_match('/^[a-f0-9]{32}$/', $id) || !in_array($id, (array)($_SESSION['pv'] ?? []), true)) return null;
    $p = preview_dir() . DIRECTORY_SEPARATOR . $id . '.enc';
    return is_file($p) ? fs_read($p) : null;
}
/** Universal format: re-encode PNG/WebP/GIF as JPEG (white background, quality 92). Needs PHP GD; without it the original file is kept. */
function to_jpeg(string $bytes, string $ext): array {
    if ($ext === 'jpg' || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return [$bytes, $ext];
    $src = @imagecreatefromstring($bytes); if (!$src) return [$bytes, $ext];
    $w = imagesx($src); $h = imagesy($src); $dst = imagecreatetruecolor($w, $h);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
    ob_start(); $ok = imagejpeg($dst, null, 92); $out = (string)ob_get_clean();
    return ($ok && $out !== '') ? [$out, 'jpg'] : [$bytes, $ext];
}
/** Saves a JPEG sent by the browser as a data: URL (used for SVG logos and banners rendered to JPEG). */
function media_save_jpeg_dataurl(string $u): string {
    if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $u, $m) || strlen($u) > 12000000) throw new RuntimeException('Not a valid JPEG');
    $b = base64_decode($m[1], true);
    if ($b === false || strncmp($b, "\xFF\xD8", 2) !== 0) throw new RuntimeException('Not a valid JPEG');
    return media_save($b, 'jpg');
}
function http_get(string $url, array $headers = [], int $timeout = 120): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4, CURLOPT_TIMEOUT => $timeout, CURLOPT_HTTPHEADER => $headers]);
    $res = curl_exec($ch); $err = curl_error($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); curl_close($ch);
    if ($res === false) throw new RuntimeException("cURL error: $err" . (stripos($err, 'SSL') !== false ? ' (XAMPP: set curl.cainfo to cacert.pem in php.ini, see the setup guide)' : ''));
    return [$code, $res, $ct];
}
function aspect_dims(string $a): array {
    $m = ['1:1' => [1024, 1024], '16:9' => [1280, 720], '9:16' => [720, 1280], '4:3' => [1024, 768], '3:4' => [768, 1024], '3:2' => [1152, 768], '2:3' => [768, 1152], '21:9' => [1344, 576]];
    return $m[$a] ?? [1024, 1024];
}
function ext_from_mime(string $mime): string {
    if (stripos($mime, 'jpeg') !== false || stripos($mime, 'jpg') !== false) return 'jpg';
    if (stripos($mime, 'webp') !== false) return 'webp';
    if (stripos($mime, 'gif') !== false) return 'gif';
    return 'png';
}
/** Returns [bytes, ext]. Throws on failure. */
function image_bytes(string $provider, string $prompt, string $aspect): array {
    [$w, $h] = aspect_dims($aspect);
    if ($provider === 'pollinations') {
        $url = 'https://image.pollinations.ai/prompt/' . rawurlencode(substr($prompt, 0, 900)) . "?width=$w&height=$h&model=" . rawurlencode(MEDIA_MODELS['pollinations']) . '&nologo=true&seed=' . random_int(1, 999999);
        for ($try = 0; $try < 3; $try++) {   // the free service answers 429 or 5xx when busy: wait a little and retry
            [$code, $body, $ct] = http_get($url, [], 150);
            if (($code === 429 || $code >= 500) && $try < 2) { sleep(3 * ($try + 1)); continue; }
            break;
        }
        if ($code >= 400 || stripos($ct, 'image/') !== 0) throw new RuntimeException("Pollinations HTTP $code: " . substr(trim(strip_tags($body)), 0, 160));
        return [$body, ext_from_mime($ct)];
    }
    if ($provider === 'gemini') {
        $key = api_key('gemini'); if ($key === '') throw new RuntimeException('No API key set for gemini');
        $j = post_json('https://generativelanguage.googleapis.com/v1beta/models/' . MEDIA_MODELS['gemini'] . ':generateContent', ["x-goog-api-key: $key"], [
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE'], 'imageConfig' => ['aspectRatio' => $aspect]]], 'gemini');
        foreach ($j['candidates'][0]['content']['parts'] ?? [] as $p) {
            $d = $p['inlineData'] ?? $p['inline_data'] ?? null;
            if ($d && !empty($d['data'])) return [base64_decode($d['data']), ext_from_mime($d['mimeType'] ?? $d['mime_type'] ?? 'image/png')];
        }
        throw new RuntimeException('Gemini returned no image (the prompt may have been blocked)');
    }
    if ($provider === 'openai') {
        $key = api_key('openai'); if ($key === '') throw new RuntimeException('No API key set for openai');
        $m = MEDIA_MODELS['openai']; $wide = $w > $h; $tall = $h > $w;
        $size = $m === 'dall-e-3' ? ($wide ? '1792x1024' : ($tall ? '1024x1792' : '1024x1024')) : ($wide ? '1536x1024' : ($tall ? '1024x1536' : '1024x1024'));
        $body = ['model' => $m, 'prompt' => $prompt, 'size' => $size, 'n' => 1];
        if ($m === 'dall-e-3' || $m === 'dall-e-2') $body['response_format'] = 'b64_json';
        $j = post_json('https://api.openai.com/v1/images/generations', ["Authorization: Bearer $key"], $body, 'openai');
        $d = $j['data'][0] ?? [];
        if (!empty($d['b64_json'])) return [base64_decode($d['b64_json']), 'png'];
        if (!empty($d['url'])) { [$code, $b, $ct] = http_get($d['url']); if ($code < 400 && $b !== '') return [$b, ext_from_mime($ct)]; }
        throw new RuntimeException('OpenAI returned no image');
    }
    throw new RuntimeException("Unknown image model $provider");
}
function gen_image(string $provider, string $prompt, string $aspect, bool $fallback): array {
    $t = microtime(true); $err = null; $img = null; $failover = false;
    if (!in_array($provider, ['pollinations', 'gemini', 'openai'], true)) $provider = 'pollinations';
    $used = $provider;
    $prompt = trim(substr($prompt, 0, 1800));
    try { $img = image_bytes($provider, $prompt, $aspect); } catch (Throwable $e) { $err = $e->getMessage(); }
    if ($img === null && $fallback && $provider !== 'pollinations') {
        $failover = true; $used = 'pollinations'; $err .= ' | retried on pollinations';
        try { $img = image_bytes('pollinations', $prompt, $aspect); } catch (Throwable $e2) { $err .= ' | pollinations failed: ' . $e2->getMessage(); }
    }
    $r = ['step' => 0, 'agent' => 'image', 'requested' => $provider, 'used' => $used, 'failover_used' => $failover, 'ms' => (int)((microtime(true) - $t) * 1000), 'model' => MEDIA_MODELS[$used] ?? $used];
    if ($img === null || $img[0] === '') return $r + ['status' => 'error', 'error' => $err ?: 'No image returned', 'url' => ''];
    try { $img = to_jpeg($img[0], $img[1]); $url = media_save($img[0], $img[1]); } catch (Throwable $e3) { return $r + ['status' => 'error', 'error' => $e3->getMessage(), 'url' => '']; }
    return $r + ['status' => 'ok', 'error' => $err, 'url' => $url];
}
function veo_start(string $prompt, string $aspect): string {
    $key = api_key('gemini'); if ($key === '') throw new RuntimeException('No API key set for gemini (Veo uses your Gemini key)');
    $j = post_json('https://generativelanguage.googleapis.com/v1beta/models/' . MEDIA_MODELS['veo'] . ':predictLongRunning', ["x-goog-api-key: $key"], [
        'instances' => [['prompt' => substr(trim($prompt), 0, 1500)]],
        'parameters' => ['aspectRatio' => $aspect === '9:16' ? '9:16' : '16:9']], 'gemini');
    if (empty($j['name'])) throw new RuntimeException('Veo did not return an operation id');
    return (string)$j['name'];
}
function veo_poll(string $op): array {
    if (!preg_match('#^models/[\w.\-]+/operations/[\w.\-]+$#', $op)) return ['status' => 'error', 'error' => 'Bad operation id'];
    $key = api_key('gemini'); if ($key === '') return ['status' => 'error', 'error' => 'No API key set for gemini'];
    try {
        [$code, $body] = http_get("https://generativelanguage.googleapis.com/v1beta/$op", ["x-goog-api-key: $key"], 60);
        $j = json_decode($body, true);
        if ($code >= 400 || !is_array($j)) return ['status' => 'error', 'error' => "HTTP $code: " . substr($body, 0, 200)];
        if (!empty($j['error'])) return ['status' => 'error', 'error' => (string)($j['error']['message'] ?? 'Video failed')];
        if (empty($j['done'])) return ['status' => 'running'];
        $resp = $j['response']['generateVideoResponse'] ?? [];
        $uri = $resp['generatedSamples'][0]['video']['uri'] ?? '';
        if ($uri === '') return ['status' => 'error', 'error' => 'No video returned' . (!empty($resp['raiMediaFilteredReasons'][0]) ? ': ' . $resp['raiMediaFilteredReasons'][0] : ' (the prompt may have been blocked)')];
        [$c2, $mp4] = http_get($uri, ["x-goog-api-key: $key"], 240);
        if ($c2 >= 400 || $mp4 === '') return ['status' => 'error', 'error' => "Could not download the video (HTTP $c2)"];
        return ['status' => 'done', 'url' => media_save($mp4, 'mp4')];
    } catch (Throwable $e) { return ['status' => 'error', 'error' => $e->getMessage()]; }
}
