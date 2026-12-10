<?php
/* API: resumable chat. Every function receives the decoded JSON body and writes its own JSON reply. */
function api_chat(array $in): void {
    // resumable chat reply: saves both messages, answers at once, keeps generating on the server even if this browser goes away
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
    $sys = skills_system($sys, $opt['skills'], 'chat', $prompt, $opt['autoskills'], $opt['skillsoff']);   // switched-on skills (+ Smart skills) for chat replies
    session_write_close();   // the worker below can run for minutes: never hold the session lock (the key and model choices stay readable in $_SESSION)
    chat_begin($conv, $prompt, $pvd, $sys, $pr, $imgs, ['retries' => $opt['retries'], 'fallback' => $opt['fallback'], 'outage' => $out, 'disabled' => $dis, 'failover' => $opt['failover'], 'chain' => $opt['chain']]);
    return;
}
function api_chat_stop(array $in): void {
    // the ONLY way a generation is cancelled: POST /api/chat/:stream_id/stop
    $sid = (string)($_GET['id'] ?? '');
    if (!chat_sid_ok($sid)) { http_response_code(422); exit('{"error":"bad stream id"}'); }
    session_write_close(); set_time_limit(30);
    $r = chat_stop($sid);
    if (!$r) { http_response_code(404); exit('{"error":"Stream not found"}'); }
    echo json_encode(chat_public($r)); return;
}
function api_chat_stream(array $in): void {
    // GET /api/chat/:stream_id/stream  (read-only live stream, Server-Sent Events)
    $sid = (string)($_GET['id'] ?? '');
    if (!chat_sid_ok($sid)) { http_response_code(422); exit('{"error":"bad stream id"}'); }
    session_write_close();
    chat_sse($sid); exit;
}
function api_chat_status(array $in): void {
    // GET /api/chat/:stream_id  (the same data as one JSON object, for polling)
    $sid = (string)($_GET['id'] ?? '');
    if (!chat_sid_ok($sid)) { http_response_code(422); exit('{"error":"bad stream id"}'); }
    session_write_close();
    $r = chat_get($sid);
    if (!$r) { http_response_code(404); exit('{"error":"Stream not found"}'); }
    echo json_encode(chat_public($r)); return;
}
function api_chat_history(array $in): void {
    // the saved conversation, used on page load to find a reply that is still generating
    $cv = (string)($_GET['conv'] ?? '');
    if (!chat_id_ok($cv)) { http_response_code(422); exit('{"error":"bad conversation id"}'); }
    session_write_close();
    $h = chat_history($cv);
    if ($h === null) { http_response_code(503); exit('{"error":"Chat history needs MySQL","nodb":true}'); }
    echo json_encode(['messages' => $h]); return;
}
