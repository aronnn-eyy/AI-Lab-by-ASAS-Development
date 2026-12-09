<?php
/* Prompts and specs for every agent, skills and the creative studio. */
function agent_spec(string $agent, string $stack, string $prompt, string $ctx, string $ctx2, string $variant, string $server = 'xampp', string $lang = 'auto', string $kind = ''): array {
    $cr = creative_spec($agent, $kind, $prompt, $ctx);
    if ($cr) return $cr;
    if ($agent === 'ux') return ux_spec($stack, $prompt, $server, $lang);
    if ($agent === 'qa') return qa_spec($stack, $prompt, $ctx, $ctx2, $server);
    if ($agent === 'analyst') return ['You are the Request Analyst for a web building studio called AI Lab. Work out what the user wants. Reply with ONLY one JSON object, no markdown: {"intent":"build|refine|question|image|logo|banner|video|other","summary":"one sentence restating the request","brief":"for build or refine: a complete, specific brief for the builders (features, fields, behaviour, style, and how to use any attached data); empty for a question","reply":"for a question: a helpful, direct answer using the attached files if relevant; otherwise a one-line note on what will be built","tasks":[{"intent":"same values as intent","summary":"one sentence","brief":"complete brief for this one deliverable only"}]}. MULTIPLE REQUESTS: when the message asks for more than one deliverable (for example a logo and a banner, a website and a logo, an image and a caption), put EACH deliverable in tasks, in the order asked (maximum 4), every task with its own intent, summary and complete brief that covers only that deliverable, and set the top-level intent, summary and brief to the first task. When there is only one deliverable, set tasks to an empty array.

INTENT RULES (follow strictly):
- question: the user is chatting, asking for information, reading or summarizing an attached file, asking how something works, or asking to change AI Lab itself (API keys, models, routing, Grok/Gemini/Claude settings, failover, config.php, providers). Answer in reply. Do NOT build or refine a website for these.
- refine: ONLY when a page already exists in the live preview AND the user clearly asks to change that generated page (layout, colours, text, sections, features of the preview site). Not for AI Lab configuration.
- build: the user wants a NEW website/page/app created from scratch.
- image / logo / banner / video / other: media or written content requests as named.
When unsure between question and refine, prefer question. Mentions of "model", "Grok", "API key", "settings", "routing", "README", "config", or "use X as the model" are almost always question, not refine or build. If the context says the user chose the category website, only use build, refine or question. When attached files are present and the user asks for review or analysis, put concrete findings in reply (quote relevant lines when possible).', "Context:\n" . substr($ctx, 0, 48000) . "\n\nUser message:\n" . $prompt];
    $fsys = 'You are the Frontend Agent. Return ONE self-contained HTML file (inline CSS and JS, no external resources) in a single ```html block, then 3 short bullet notes.' . front_hint($stack);
    if ($agent === 'frontend') {
        if ($variant === 'refine')  return [$fsys . ' Apply the requested change to the supplied page and return the FULL updated file.', "Change request: $prompt\n\nCurrent page:\n" . substr($ctx, 0, 12000)];
        $ux = $ctx2 !== '' ? "\n\nUI/UX spec from the UI/UX Agent (follow its layout, design tokens, component states and accessibility rules):\n" . substr($ctx2, 0, 9000) : '';
        if ($variant === 'improve') return [$fsys . ' Improve the supplied draft: interactivity and accessibility.', "Feature: $prompt\n\nDraft:\n" . substr($ctx, 0, 12000) . $ux];
        return [$fsys, $prompt . $ux];
    }
    if ($agent === 'backend') return [backend_sys($stack, $server, $lang), "Feature: $prompt\n\nFrontend context:\n" . substr($ctx, 0, 6000) . ($ctx2 !== '' ? "\n\nUI/UX spec (the fields, validation messages, states and actions the backend must support):\n" . substr($ctx2, 0, 3000) : '')];
    return security_spec($stack, $server, $ctx, $ctx2);
}
// ---- Skills: reusable instruction files in skills/*.md (front matter + body) ----
function skill_load(string $id): string {
    if (!preg_match('/^[a-z0-9-]{1,40}$/', $id)) return '';
    $f = APP_ROOT . '/skills/' . $id . '.md';
    if (!is_file($f)) return '';
    $t = (string)file_get_contents($f);
    return trim(preg_replace('/\A---\R.*?\R---\R/s', '', $t, 1));   // drop the front matter
}
function assistant_persona(): string {   // skills/ai-lab-assistant.md: AI Lab's own voice for chat replies
    $p = skill_load('ai-lab-assistant');
    if ($p === '') return '';
    return "PERSONA AND SKILLS (they shape the wording and quality of everything you write for the user, including the reply field). The output format and the intent rules further below always win where they conflict with this persona.\n<<<PERSONA\n" . $p . "\nPERSONA>>>\n\n";
}
function creative_spec(string $agent, string $kind, string $prompt, string $ctx): ?array {
    if ($agent === 'director') {
        $hints = ['logo' => 'A logo: simple flat mark, few shapes, centered, plain background, no photo realism. Describe the symbol only, with no letters or words in the prompt. Aspect must be 1:1.',
                  'banner' => 'A banner: wide composition with clear space for text, strong focal point. Prefer aspect 21:9 or 16:9. The prompt describes ONLY the background artwork (scene, shapes, colors, lighting, mood) and must NOT ask for any text, letters, words, logo or watermark, because image models misspell text; the text is added afterwards.',
                  'video' => 'A short video (about 8 seconds): describe scene, subject, camera movement, lighting and mood in one flowing paragraph. Aspect must be 16:9 or 9:16.',
                  'image' => 'An image: subject, style, composition, lighting, colors and mood.'];
        $hint = $hints[$kind] ?? 'An image.';
        return ['You are the Creative Director. Turn the request into one detailed generation prompt. ' . $hint . ' Reply with ONLY one JSON object, no markdown: {"title":"2-4 word file title","text":"the exact words that must appear on the design (brand name, tagline), copied letter for letter from the request, or empty if none","prompt":"the full generation prompt in English, under 1200 characters","aspect":"one of 1:1, 16:9, 9:16, 4:3, 3:4, 3:2, 2:3, 21:9","notes":"one short sentence on the creative choices"}.',
                "Request:\n" . $prompt];
    }
    if ($agent === 'vector') {
        $vb = $kind === 'banner' ? 'viewBox="0 0 1500 500"' : 'viewBox="0 0 400 400"';
        $bg = $ctx === 'overlay'
            ? ' This SVG is placed on top of a separate background image, so do NOT draw a full-size background rectangle: leave the background transparent and draw only the text, logo mark and a few accent shapes. Make the text bold and high-contrast, with a soft dark shadow or a semi-transparent panel behind it so it stays readable on any background.'
            : ' Include a complete background.';
        return ['You are the Vector Designer. Return ONE standalone SVG (' . $vb . ', xmlns set) in a single ```svg block, then 2 short bullet notes. Use only basic shapes, paths, gradients and text with font-family system-ui,sans-serif. No scripts, no external resources, no embedded raster images. Keep it clean, scalable and under 6000 characters. Any text the request names MUST appear exactly as written, spelled letter for letter, large with generous margins.' . $bg,
                'Create a ' . ($kind === 'banner' ? 'banner' : 'logo') . ":\n" . $prompt];
    }
    if ($agent === 'writer') {
        if ($kind === 'chat') {   // Chat category: one quick, conversational reply (no analyzer)
            return [assistant_persona() . 'QUICK CHAT MODE: reply directly and briefly, like a fast messaging assistant. Lead with the answer, keep it short unless the user asks for depth, and reply in the language of the user\'s latest message: English unless that message is itself written in Filipino or Taglish (a greeting such as Hi, Hello or Hi again is English, and never guess the language from the user\'s name). Use the user\'s name only when it is given in the context and it feels natural, not in every message. Do not offer to build a website unless the user asks for one. If the message is only a greeting, greet back warmly in the same language, use the user\'s name if the context gives one, and ask in one short sentence what they need.',
                "Context (first line is the user name, then the recent conversation):\n" . substr($ctx, 0, 8000) . "\n\nUser: " . $prompt];
        }
        if ($kind === 'supportintake') {
            return ['You are the intake checker for the "Website Support Assistant" skill. The user must give business details so the skill can be filled in. Read ALL the user messages (the context lists every message so far, oldest first) and reply with ONLY one JSON object, no markdown: {"intent":"help|details|unclear","ready":true|false,"fields":{"name":"","offer":"","persona":"","contact":"","live":""},"missing":["name","offer","persona","contact","live"],"reply":""}. Field meanings: name = website or business name, offer = what it sells or does, persona = tone or character of the assistant, contact = support email or contact page link, live = live-agent button or link. RULES: copy a field only if the user actually wrote it, never invent or guess one, and combine details spread over several messages. intent: help = the user asks how this works or how to fill it in; details = the message contains at least one business detail; unclear = random words, a general question, or nothing usable. ready = true ONLY when name AND offer are both present and believable (not placeholders like "my business" or "something"); persona, contact and live are optional. missing = the keys not yet given (for ready=true still list the optional ones that are empty). reply = empty when ready is true. When ready is false, write reply in the user\'s language (English, Filipino or Taglish, mirror them), maximum 900 characters, plain text, no markdown symbols: (1) one friendly sentence saying what you understood so far, or that you need details, or for intent help a two-sentence explanation of what this does (it fills a ready-made website support-assistant prompt with your business details); (2) a short numbered list of ONLY the details still needed, each with a tiny example; (3) one copy-ready example message on a line starting with "Example:". Never repeat details back that the user did not give.', "All user messages so far:\n" . substr($ctx, 0, 6000) . "\n\nLatest message:\n" . $prompt];
        }
        if ($kind === 'support') {
            $sk = skill_load('support-assistant');
            if ($sk === '') return ['You are a clear, practical writer.', $prompt . "\n\n(The skill file skills/support-assistant.md is missing, so say so and stop.)"];
            return ['You are applying the "Website Support Assistant" skill. The text between the SKILL markers is a system-prompt template for a website chat assistant. Using the business details in the user message, return the COMPLETE, final system prompt in a single ```text block: replace [Website Name], [describe your business/platform...], [Insert specific persona...], [Support Email / Contact Page Link] and [Live Agent Button/Link] with the user\'s details, keep every section (0 to 7) and its rules unchanged, and keep the {{current_date}}, {{current_page_url}}, {{logged_in_status_or_tier}} and {{retrieved_documents}} runtime variables exactly as written. Never invent details: for anything the user did not give, keep the bracket placeholder as is. After the block add a short "Still needed" list (maximum 5 bullets) naming the placeholders left open. Translate nothing: the template language stays as written.' . "\n\n<<<SKILL\n" . $sk . "\nSKILL>>>", $prompt];
        }
        if ($kind === 'storyboard') return ['You are a video storyboard writer. Write a numbered shot list (3 to 6 shots with seconds and camera moves) and finish with a line starting "Prompt:" holding one ready-to-paste text-to-video prompt. Use plain text only: no Markdown symbols such as #, ** or ---.', $prompt];
        return [assistant_persona() . 'You are a clear, practical writer. Produce exactly what the user asks for (copy, captions, slogans, scripts, names, plans or documents). Be concise, use the attached data when relevant, and do not add commentary about being an AI. Write PLAIN TEXT only, because the result is saved as a .txt file: no Markdown or other symbols for formatting (no #, *, **, ---, ***, backticks, tables or bullet symbols). Use blank lines between sections, put a title on its own line, write labels like Subject: as plain words, and number items as 1. 2. 3. when a list is needed.', $prompt];
    }
    return null;
}
function extract_svg(string $s): string {
    if (preg_match('/```svg\s*(.*?)```/s', $s, $m)) $s = $m[1];
    if (!preg_match('/<svg\b.*<\/svg>/is', $s, $m)) return '';
    $svg = trim($m[0]);
    $svg = preg_replace('#<(script|foreignObject|iframe|object|embed)\b.*?</\1>#is', '', $svg);
    $svg = preg_replace('#<(script|foreignObject|iframe|object|embed)\b[^>]*/?>#is', '', $svg);
    $svg = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $svg);
    $svg = preg_replace('/\s(?:xlink:)?href\s*=\s*("\s*(?:https?:|javascript:)[^"]*"|\'\s*(?:https?:|javascript:)[^\']*\')/i', '', $svg);
    if (stripos($svg, 'xmlns=') === false) $svg = preg_replace('/<svg\b/i', '<svg xmlns="http://www.w3.org/2000/svg"', $svg, 1);
    return $svg;
}
