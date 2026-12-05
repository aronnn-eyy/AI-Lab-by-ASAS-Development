<?php
/* API: pictures and video (generation, saving and serving). Every function receives the decoded JSON body and writes its own JSON reply. */
function api_media_gen(array $in): void {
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
        echo json_encode(gen_image((string)($in['provider'] ?? 'pollinations'), $p, $asp, !empty($in['fallback']))); return;
    }
    if ($_GET['api'] === 'video_start') {
        $p = trim(substr((string)($in['prompt'] ?? ''), 0, 1500));
        if ($p === '') { http_response_code(422); exit('{"error":"Prompt is required"}'); }
        session_write_close();
        try { echo json_encode(['op' => veo_start($p, $asp)]); }
        catch (Throwable $e) { http_response_code(502); echo json_encode(['error' => $e->getMessage()]); }
        return;
    }
    session_write_close();
    set_time_limit(300);
    echo json_encode(veo_poll((string)($in['op'] ?? ''))); return;
}
function api_media_jpeg(array $in): void {
    session_write_close();
    try { echo json_encode(['url' => media_save_jpeg_dataurl((string)($in['data'] ?? ''))]); }
    catch (Throwable $e) { http_response_code(422); echo json_encode(['error' => $e->getMessage()]); }
    return;
}

/** GET ?api=media&f=NAME : one stored picture or video, decrypted. */
function api_media(array $in): void { session_write_close(); media_serve((string)($_GET['f'] ?? '')); }
/** POST: stores the generated page (encrypted) for the sandboxed preview frame; returns its id. */
function api_preview_put(array $in): void {
    $h = (string)($in['html'] ?? '');
    if ($h === '' || strlen($h) > 3000000) fail(422, 'Nothing to preview');
    try { $id = preview_put($h); } catch (Throwable $e) { fail(500, $e->getMessage()); }
    echo json_encode(['id' => $id]);
}
/** GET ?api=preview&id=ID : the generated page inside a sandbox (no network, no access to this app). */
function api_preview(array $in): void {
    $h = preview_get((string)($_GET['id'] ?? '')); session_write_close();
    if ($h === null) { http_response_code(404); header('Content-Type: text/plain'); exit('Preview expired. Run the build again.'); }
    preview_headers(); echo $h; exit;
}
