<?php
/* Self-tests for the security layer. Run:  php tests/run.php     (uses a temporary private folder; touches no real data) */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('APP_ROOT', dirname(__DIR__));
$tmp = sys_get_temp_dir() . '/ailab-test-' . bin2hex(random_bytes(4)); putenv("AI_LAB_DATA=$tmp"); putenv('AI_LAB_MASTER_KEY=');
require APP_ROOT . '/app/bootstrap_cli.php';

$pass = 0; $fail = 0;
function t(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "  FAIL  $m\n"; } }
function section(string $s): void { echo "$s\n"; }

section('Strings');
t(crypto_ready(), 'encryption is ready');
$s = seal("héllo 你好 \0 binary", 'chat_messages.content');
t(crypto_sealed($s) && strpos($s, 'llo') === false, 'sealed text hides the plain text');
t(unseal($s, 'chat_messages.content') === "héllo 你好 \0 binary", 'round trip, unicode and NUL bytes');
t(unseal($s, 'chat_messages.error') === null, 'value will not open under another column name');
$bad = $s; $bad[strlen($bad) - 4] = $bad[strlen($bad) - 4] === 'A' ? 'B' : 'A';
t(unseal($bad, 'chat_messages.content') === null, 'tampered value is rejected');
t(unseal('plain text from before encryption', 'x') === 'plain text from before encryption', 'old plain text still readable');
t(seal('a', 'c') !== seal('a', 'c'), 'every value gets a fresh random IV');
t(unseal($s, 'chat_messages.content', random_bytes(32)) === null, 'wrong key is rejected');
t(db_open(db_seal_piece('one ', 'c') . db_seal_piece('two', 'c'), 'c') === 'one two', 'streamed pieces join back together');
t(db_seal(null, 'c') === null && db_open(null, 'c') === null, 'NULL stays NULL');

section('Saved profile keys');
$pj = json_encode(['claude' => 'sk-ant-PROFILE-SECRET-123']);
$ps = seal($pj, PROF_CTX);
t(crypto_sealed($ps) && strpos($ps, 'PROFILE-SECRET') === false, 'a profile key document is stored as ciphertext');
t(unseal($ps, PROF_CTX) === $pj, 'profile keys round trip');
t(unseal($ps, 'chat_messages.content') === null, 'profile keys will not open as another column');
t(in_array('api_keys', DB_SEALED['saved_profiles'], true), 'saved_profiles.api_keys is part of key rotation and migrate');

section('Key file');
$kf = crypto_key_file();
t(is_file($kf) && (fileperms($kf) & 0777) === 0600, 'key file exists with mode 0600');
t(strlen(crypto_master_key()) === 32, 'master key is 32 bytes');
t(!data_dir_exposed(), 'private folder is outside the project');

section('Encrypted files');
foreach ([0, 1, 4096, FS_CHUNK - 1, FS_CHUNK, FS_CHUNK + 1, FS_CHUNK * 2 + 17] as $n) {
    $plain = $n ? random_bytes($n) : ''; $p = data_path('media') . "/t$n.enc"; fs_put($p, $plain);
    t(fs_is_encrypted($p) && fs_plain_size($p) === $n, "size $n");
    t(fs_read($p) === $plain, "read all $n");
    if ($n > 100) { $a = intdiv($n, 3); $b = min($n - 1, $a + FS_CHUNK + 9); t(fs_read($p, $a, $b) === substr($plain, $a, $b - $a + 1), "range $n"); }
    if ($n >= 64) t(strpos((string)file_get_contents($p), substr($plain, 0, 32)) === false, "no plain text on disk $n");
}
$p = data_path('media') . '/t' . (FS_CHUNK * 2 + 17) . '.enc'; $b = file_get_contents($p);
file_put_contents($p, substr($b, 0, -2000)); t(fs_read($p) === null, 'cut-off file is detected');
$p = data_path('media') . '/t4096.enc'; $b = file_get_contents($p); $b[FS_HEADER + 5] = chr(ord($b[FS_HEADER + 5]) ^ 1); file_put_contents($p, $b);
t(fs_read($p) === null, 'a flipped byte is detected');

section('Web checks');
$_SERVER['HTTP_HOST'] = 'localhost:8000'; t(host_allowed(), 'localhost allowed');
$_SERVER['HTTP_HOST'] = '192.168.1.20'; t(host_allowed(), 'IP address allowed');
$_SERVER['HTTP_HOST'] = 'evil.example'; t(!host_allowed(), 'unknown host name refused');
$_SERVER['HTTP_HOST'] = 'localhost:8000'; unset($_SERVER['HTTP_SEC_FETCH_SITE']);
$_SERVER['HTTP_ORIGIN'] = 'http://localhost:8000'; t(origin_ok(), 'same origin accepted');
$_SERVER['HTTP_ORIGIN'] = 'http://localhost:9999'; t(!origin_ok(), 'other port refused');
$_SERVER['HTTP_ORIGIN'] = 'http://evil.example'; t(!origin_ok(), 'other site refused');
$_SERVER['HTTP_ORIGIN'] = ''; $_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site'; t(!origin_ok(), 'cross-site fetch refused');
t(safe_file('/x', '../etc/passwd') === '' && safe_file('/x', 'a/b') === '' && safe_file('/x', 'ok-file_1.txt') !== '', 'file names are validated');
t(!media_name_ok('../../x.jpg') && media_name_ok('20260101-101010-aabbccdd.jpg'), 'media names are validated');
try { media_check('<script>alert(1)</script>', 'jpg'); t(false, 'fake image refused'); } catch (RuntimeException $e) { t(true, 'fake image refused'); }

section('Algorithm choices');
$h = access_hash_new('correct horse battery');
t(strpos($h, '$argon2id$') === 0 && password_verify('correct horse battery', $h) && !password_verify('wrong', $h), 'access password hashes with Argon2id');
$legacy = []; $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/app', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) if ($f->isFile() && substr($f->getFilename(), -4) === '.php') {
    $src = (string)file_get_contents($f->getPathname());
    if (preg_match('/\b(md5|sha1|crc32|mt_rand|mcrypt_\w+)\s*\(|aes-\d+-(ecb|cbc)|\bdes-|[\'"]md5[\'"]|[\'"]sha1[\'"]/i', $src)) $legacy[] = $f->getFilename();
}
t(!$legacy, 'no MD5 / SHA-1 / DES / AES-ECB/CBC / mt_rand in app code' . ($legacy ? ': ' . implode(', ', $legacy) : ''));
t(in_array('aes-256-gcm', openssl_get_cipher_methods(), true), 'AES-256-GCM available');

section('Advanced build settings');
$ad = adv_pick(null);
t($ad['noemoji'] === true && $ad['iconlib'] === 'bootstrap', 'icons only is on by default, with Bootstrap Icons');
$ad = adv_pick(['iconlib' => 'nope', 'theme' => ['x'], 'extras' => ['toasts', 'bogus', 7], 'brand' => "red\n<script>", 'custom' => str_repeat('a', 900) . "\nline", 'noemoji' => 'false']);
t($ad['iconlib'] === 'bootstrap' && $ad['theme'] === 'auto', 'unknown or wrong-typed choices fall back to the default');
t($ad['extras'] === ['toasts'] && $ad['brand'] === '' && $ad['noemoji'] === false, 'checkbox list, color and toggle are validated');
t(strlen($ad['custom']) === 300 && strpos($ad['custom'], "\n") === false, 'free text is cut to 300 characters and kept on one line');
$GLOBALS['ailab_adv'] = adv_pick(['iconlib' => 'lucide', 'iconsize' => 'lg', 'extras' => ['toasts', 'readme'], 'custom' => 'no gradients']);
$n = adv_note(); $np = adv_note(true);
t(strpos($n, 'never use emoji') !== false && strpos($n, 'Lucide') !== false && strpos($n, '24px') !== false, 'note asks for icons only, the chosen library and size');
t(strpos($n, 'toast notifications') !== false && strpos($n, 'no gradients') !== false, 'note carries the extras and the custom rule');
t(strpos($np, 'inline SVG') !== false && strpos($n, 'preview cannot load icon fonts') === false, 'only the preview note mentions inline SVG icons');
$GLOBALS['ailab_adv'] = adv_pick(['noemoji' => false, 'iconlib' => 'auto']);
t(adv_note() === '', 'emoji allowed + all Auto adds nothing to the prompt');
$em = "Hi " . json_decode('"\ud83d\ude80"') . " there " . json_decode('"\u2764\ufe0f"') . json_decode('"\ud83d\udc68\u200d\ud83d\udcbb"') . " ok \u{2713} <i class=\"bi bi-rocket\"></i>";
$cl = adv_strip_emoji($em);
t($cl === 'Hi  there  ok ' . "\u{2713}" . ' <i class="bi bi-rocket"></i>', 'emoji and joined emoji sequences are removed, check mark and icon markup stay');
t(adv_strip_emoji("Привет мир, 你好, café") === "Привет мир, 你好, café", 'normal text in other languages is untouched');
$st = ['agent' => 'frontend', 'output' => 'A ' . json_decode('"\ud83d\ude80"') . ' B']; adv_clean($st, ['adv' => ['noemoji' => true]]); t($st['output'] === 'A  B', 'adv_clean cleans the agent output when icons only is on');
$st = ['agent' => 'security', 'output' => 'A ' . json_decode('"\ud83d\ude80"') . ' B']; adv_clean($st, ['adv' => ['noemoji' => true]]); t(strpos($st['output'], 'A ') === 0 && strlen($st['output']) > 5, 'security notes are not touched');

section('Pipeline stages and security checklist');
t(pipe_stage_ids() === ['ux', 'frontend', 'backend', 'security', 'qa'], 'pipeline.json lists the five stages in order');
t(count(sec_items()) >= 20, 'the security checklist loads');
t(count(sec_pick(null)) > 0 && count(sec_pick([])) === 0 && count(sec_pick(['INJ-01', 'nope'])) === 1, 'sec_pick: default set, empty list, unknown ids ignored');
$GLOBALS['ailab_sec'] = sec_pick(['INJ-01', 'WEB-01']);
$j = '```json' . "\n" . '{"results":[{"id":"INJ-01","status":"pass","finding":"","fix":""},{"id":"WEB-01","status":"fail","finding":"innerHTML","fix":"textContent"},{"id":"ZZZ-9","status":"pass"}],"summary":"ok",}' . "\n```\n## Top fixes";
$p = sec_parse($j, $GLOBALS['ailab_sec']);
t($p['ok'] && count($p['items']) === 2 && $p['items'][1]['status'] === 'fail', 'sec_parse reads the JSON block, tolerates a trailing comma, drops unknown ids');
t(sec_parse('no json here', $GLOBALS['ailab_sec'])['items'][0]['status'] === 'unchecked', 'items the agent did not report are "unchecked"');
$sc = sec_score($p['items']); t($sc['score'] === 63, 'score is weighted (critical 5 pass, high 3 fail = 5 of 8)');
$scan = sec_scan([['label' => 'backend', 'text' => "```php\n// file: api/a.php\n\$q = \"SELECT * FROM u WHERE id=\" . \$_GET['id'];\n```"]]);
t(count($scan['findings']) >= 1 && $scan['findings'][0]['id'] === 'INJ-01' && $scan['findings'][0]['where'] === 'api/a.php', 'code scan finds SQL built from input and names the file');
t(!array_filter(sec_scan([['label' => 'x', 'text' => "```php\n\$s = \$pdo->prepare('SELECT 1 WHERE a=?'); echo htmlspecialchars(\$_GET['a']);\n```"]])['findings'], fn($f) => $f['id'] === 'INJ-01' || $f['id'] === 'WEB-01'), 'safe code is not flagged');
$m = sec_merge([['id' => 'INJ-01', 'cat' => 'INJ', 'sev' => 'critical', 'title' => 't', 'status' => 'pass', 'finding' => '', 'fix' => '', 'scan' => false]], $scan['findings']);
t($m[0]['status'] === 'fail' && $m[0]['scan'] === true, 'a scan finding overrides an AI "pass"');
t(strpos(security_spec('php-mysql', 'xampp', '', '')[0], 'INJ-01 | critical') !== false, 'the Security Agent prompt lists the enabled checklist items');
t(ux_spec('php-mysql', 'x', 'xampp', 'auto')[0] !== '' && qa_spec('php-mysql', 'x', '', '', 'xampp')[0] !== '', 'UI/UX and QA prompts exist');

section('Skills: catalog, Smart skills, conflicts, references');
$cat = skill_catalog();
t(isset($cat['php-secure-crud']) && $cat['php-secure-crud']['refs'] === ['crud-checklist.md', 'file-layout.md'], 'a folder skill (SKILL.md) loads and lists its reference files');
t(isset($cat['ui-polish']) && $cat['ui-polish']['auto'] && in_array('landing page', $cat['ui-polish']['triggers'], true), 'front matter triggers are read');
foreach ($cat as $id => $sk) {
    foreach (array_merge($sk['requires'], $sk['conflicts']) as $r) t(isset($cat[$r]), "skill $id: requires/conflicts names a real skill ($r)");
    if (!$sk['hidden'] && !$sk['core']) t(mb_strlen($sk['prompt']) <= SKILL_MAX_CHARS_EACH, "skill $id fits the per-skill size limit");   // hidden and core skills are loaded whole by skill_load, not merged
    if ($sk['auto']) t(count($sk['triggers']) >= 3, "skill $id: a Smart skill needs at least 3 triggers");
}
$p = skills_plan([], 'frontend', 'Build a landing page for my bakery with a contact form', true);
t(in_array('ui-polish', $p['ids'], true) && in_array('forms-and-validation', $p['ids'], true), 'Smart skills picks skills from the words of the request');
t(count($p['auto']) <= SKILL_MAX_AUTO, 'Smart skills adds at most ' . SKILL_MAX_AUTO . ' skills');
t(skills_plan([], 'frontend', 'Build a landing page', false)['auto'] === [], 'Smart skills off adds nothing');
t(!in_array('ui-polish', skills_plan([], 'frontend', 'Build a landing page', true, ['ui-polish'])['ids'], true), 'a skill the user switched off is never added');
t(!in_array('debugging-method', skills_plan([], 'frontend', 'there is an error', true)['ids'], true), 'a skill for other stages (chat, writer) is not added to the frontend stage');
t(in_array('debugging-method', skills_plan([], 'chat', 'I get a fatal error on line 12', true)['ids'], true), 'the debugging skill is added for a chat about an error');
t(skills_plan([], 'writer', 'What is the capital of France?', true)['ids'] === [], 'a plain question adds no skill');
$pb = skills_plan([], 'backend', 'PHP and MySQL inventory with login', true);
t(in_array('php-secure-crud', $pb['ids'], true) && in_array('security-hardening', $pb['ids'], true), 'a required skill comes along (php-secure-crud needs security-hardening)');
$pc = skills_plan(['concise-replies'], 'writer', 'Write an email to my landlord', true);
t(in_array('concise-replies', $pc['ids'], true) && !in_array('document-writer', $pc['ids'], true), 'a switched-on skill beats an automatic one it conflicts with');
$pr = skills_plan(['seo-basics', 'security-hardening'], 'backend', '', false)['ids'];
t($pr[0] === 'security-hardening', 'higher priority goes first in the merged prompt');
$sys = skills_system('BASE', ['php-secure-crud'], 'backend');
t(strpos($sys, '[reference: crud-checklist.md]') !== false && substr($sys, -4) === 'BASE', 'reference files are merged in only for an active skill, and the agent prompt stays last');
t(strpos(skills_system('BASE', [], 'backend'), '[reference') === false, 'inactive skills load no reference text');
t(skills_system('BASE', [], 'backend') === 'BASE', 'no skills means the prompt is unchanged');
t(skill_score(['triggers' => ['form'], 'blocks' => ['formal'], 'auto' => true], 'a formal letter') === 0, 'a word match respects word boundaries and blocking words');
t(strlen(skills_system('B', array_keys($cat), 'all')) <= SKILL_MAX_CHARS_TOTAL + 2500, 'the merged block stays inside the size budget');


echo "\n" . ($fail ? "FAILED: $fail failed, $pass passed" : "OK: all $pass checks passed") . "\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
