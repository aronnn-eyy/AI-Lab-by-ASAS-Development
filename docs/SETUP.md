# AI Lab: full setup and usage guide

> Short overview: [README.md](../README.md). Security design: [SECURITY.md](SECURITY.md).


Defaults: Frontend = ChatGPT + Gemini, Backend = Claude, Security = Claude, failover = Groq (free). Any model below can fill any role in Advanced routing.
Everything below is also in the app's **Setup guide** panel, with a Test connection button per model.

## 0. XAMPP (once)
1. Copy this folder to `C:\xampp\htdocs\ai-lab`. Start **Apache** and **MySQL**.
2. phpMyAdmin → Import → `database/schema.sql`.
3. XAMPP panel → Apache → Config → `php.ini`: remove the `;` before `extension=curl`, `extension=openssl` and `extension=zip`. Restart Apache.
4. SSL certificate error? Download `cacert.pem` from curl.se, then set `curl.cainfo="C:\xampp\php\extras\ssl\cacert.pem"` in `php.ini`. Restart Apache.
5. Open http://localhost/ai-lab/

## Where keys can live (first match wins)
Web UI account (PHP session only) → `API_KEYS` in `config/config.php` → environment variable. Never commit real keys.

### Several keys per AI: usernames, universal account and switch (Settings > API keys)
- **Username (account).** Press the person+ button to add a username (for example `personal`, `work`, `client-A`). Each username holds its own set of keys, one per AI. Rename or delete it with the pencil and bin next to the list. Up to 20 usernames.
- **Universal account.** The list at the top picks the username every AI uses. Select `work` and Groq, Gemini, Claude and the rest all use the `work` keys at once. An AI that has no key under that username falls back to `config/config.php` or the environment. Codex reuses that username's ChatGPT key when it has no Codex key of its own.
- **Save keys.** A key you type (disk icon, Enter or *Save keys to session*) is saved under the username selected at the top. If no username exists yet it is saved under `Default`.
- **Switch one AI.** When two or more usernames have a key for the same AI, a small list appears under that row. Choose another username to use it for that AI only, or `Follow universal` to go back. Choosing a universal account again clears these per-AI switches.
- Profiles and their keys are saved in MySQL (`saved_profiles`), encrypted with AES-256-GCM, and are never deleted automatically (not by a session timeout, not by closing the browser). Only the Delete button removes them. Profiles an older version kept in `~/.ai-lab/profiles.enc` are imported once. Only the last 4 characters of a key are ever sent back to the browser.

| Model | Cost | Get a key | Env variable | Example `MODELS` value |
|---|---|---|---|---|
| Groq | **free**, no card | console.groq.com/keys | `GROQ_API_KEY` | `llama-3.3-70b-versatile` |
| GitHub Models (the free GitHub/Copilot-style route) | **free** with a GitHub account | github.com/settings/personal-access-tokens, give it **Models: read** | `GITHUB_TOKEN` | `openai/gpt-4.1` |
| OpenRouter | **free** `:free` models | openrouter.ai/keys | `OPENROUTER_API_KEY` | `meta-llama/llama-3.3-70b-instruct:free` |
| Cerebras | **free** tier | cloud.cerebras.ai | `CEREBRAS_API_KEY` | `gpt-oss-120b` |
| Mistral | **free** Experiment tier | console.mistral.ai/api-keys | `MISTRAL_API_KEY` | `mistral-small-latest` |
| Ollama (local) | **free**, runs on your PC, no key | ollama.com/download, then `ollama pull llama3.1` | none | `llama3.1` |
| Google Gemini | **free** tier | aistudio.google.com/apikey | `GEMINI_API_KEY` | `gemini-2.5-flash` |
| xAI Grok | paid | console.x.ai → API Keys | `XAI_API_KEY` | `grok-4` |
| Anthropic Claude | paid | console.anthropic.com → Settings → API keys | `ANTHROPIC_API_KEY` | `claude-sonnet-5-5` |
| OpenAI ChatGPT | paid | platform.openai.com → API keys | `OPENAI_API_KEY` | `gpt-4o` |
| OpenAI Codex | paid (reuses your OpenAI key) | platform.openai.com → API keys | `OPENAI_API_KEY` | `gpt-5.1-codex` |

**About Copilot and Codex.** GitHub Copilot chat has no public API for other apps, so it cannot be added directly. GitHub Models is the free GitHub equivalent. Codex models have no free API tier and only work through the OpenAI Responses API (already built in). Free-tier model lists and limits change often, so check each provider's page if a Test connection fails.

Model names change often. Set `MODELS` in `config/config.php` to names your account lists.
API plans are billed separately from chat subscriptions, so add API credit first.

## Per-model steps
**Groq (do first, free).** Sign up with email → create key → paste in the Groq field → Test connection. It is the default failover.
**GitHub Models (free).** Create a fine-grained token with Models: read → paste in the GitHub Models field → Test.
**OpenRouter, Cerebras, Mistral (free).** Create a key → paste → Test. For OpenRouter use model names ending in `:free`.
**Ollama (free, local).** Install, run `ollama pull llama3.1`, no key needed → Test.
**Grok.** Add credits → create key → paste → set `MODELS['grok']` → Test.
**Claude.** Add credits → create key → paste → set `MODELS['claude']` → Test. Headers `x-api-key` and `anthropic-version: 2023-06-01` are already set.
**ChatGPT.** Add billing credit → create secret key → paste → set `MODELS['openai']` → Test.
**Gemini.** Create key in AI Studio → paste → set `MODELS['gemini']` → Test. Free tier is rate limited, so use 0–1 retries.
**Codex.** Uses your OpenAI key (leave the Codex field empty to reuse it) → set `MODELS['codex']` to a Codex model your account lists → Test.

### Choosing the model per AI (Settings > API keys and AI models)
- Once an AI has a key (or needs none, like Ollama), its **free** badge is replaced by a **Model** list: Claude (Fable 5.2, Opus 5.5, Sonnet 5.5, Haiku 5.5), ChatGPT, Codex, Grok, Gemini and every free AI (Groq, GitHub Models, OpenRouter, Cerebras, Mistral, Ollama) each have their own list, with the free ones marked.
- Pick **Custom model id...** for any name not listed (letters, digits and `. _ - : /` only). The arrow button returns to the `MODELS` default in `config/config.php`; the pulse button tests the chosen model.
- The same list appears on each row of the **AI models** tab. The choice is used by every agent, the failover, and Test connection, and is shown in the routing lists and run steps.
- It is kept in the PHP session and in this browser (re-applied automatically if the session is lost). Add or edit the lists in `MODEL_CATALOG` in `config/config.php`.

## Resumable chat (refresh or close the page, the reply keeps going)
Chat replies (the **Chat** category, greetings and short Auto messages) are written by a worker on the server, not by the open page. Needs MySQL (`chat_messages` is created automatically; it is also in `database/schema.sql`). Without MySQL the old one-shot reply is used.

| What | Endpoint (query form works everywhere; the `api/...` form needs `.htaccess` + mod_rewrite) |
|---|---|
| Send: saves the user message and an assistant row (`status: generating`, `stream_id`), then streams the AI answer into MySQL | `POST index.php?api=chat` or `POST api/chat` |
| **Stop**: the only thing that cancels. Sets the cancel flag, aborts the upstream AI call, saves the partial text, `status: stopped` | `POST index.php?api=chat_stop&id=STREAM_ID` or `POST api/chat/STREAM_ID/stop` |
| Read-only live stream (Server-Sent Events: `snap`, `delta`, `done`) | `GET index.php?api=chat_stream&id=STREAM_ID` or `GET api/chat/STREAM_ID/stream` |
| Same data as JSON, polled every second if the stream is blocked | `GET index.php?api=chat_status&id=STREAM_ID` |
| Saved conversation, read on every page load | `GET index.php?api=chat_history&conv=CHAT_ID` |

- The worker ignores the browser connection (`ignore_user_abort(true)`), so a refresh, a closed tab or a lost connection never touches it. The page has no `beforeunload`, `unload` or cleanup code that calls Stop.
- On page load the page reads the history. A reply with `status: generating` shows the text so far and reconnects to the stream (or polls), and the **Stop** button is shown, also right after a refresh.
- PHP has no memory shared between requests, so the cancel flag is the `cancel_requested` column. The worker checks it on every chunk and once a second while the AI is silent.
- A reply whose worker disappeared (Apache restarted) is closed as an error after 45 seconds with the text received so far.
- Each running reply uses one web server thread. XAMPP Apache has plenty. For the **built-in dev server** start it with several workers, for example `PHP_CLI_SERVER_WORKERS=4 php -S localhost:8000`, otherwise Stop and the stream cannot be answered while a reply is being written.
- Other work (website builds, images, video, the Analyzer) still runs from the open page as before.

## Stacks (what to build with)
Open **Routing > Target stack** and pick the tools your website should be built with. The agents write the backend, the schema, the security review and the file layout for that stack, and the package gets a `docs/SETUP.md` with the exact commands.

| Group | Options |
|---|---|
| Auto | The agents choose the best fit (they prefer native PHP + MySQL on XAMPP unless your request needs more) |
| Classic, XAMPP ready | Native PHP + MySQL, CodeIgniter 4 + MySQL |
| Laravel | Laravel + Blade, Laravel API + React (Vite), Laravel API + Vue 3 (Vite), Laravel + Livewire + Tailwind |
| JavaScript | React + Node/Express + MySQL, MERN, Next.js + Prisma + MySQL, Vue 3 + Node/Express |
| Python | Django, Flask + SQLite, FastAPI + React |
| CMS | WordPress theme/plugin on XAMPP |
| Static | HTML + CSS + JavaScript, no backend |

The stack list lives in `config/stacks.json`. To add your own combination, copy one entry and change its `label`, `group`, `spec` (instructions for the agents), `fe`/`be` (where files go) and `run` (setup steps). Laravel, CodeIgniter and WordPress need Composer or an installer, and your XAMPP PHP version must match what the framework requires. The generated files are meant to be copied into a fresh project made with the commands in `docs/SETUP.md`.

## Build target: language and server
Above the chat box pick **Run on** (Localhost or Online), **Language**, **Stack** and **Server**. Language filters the stack list; Run on + Language filter the server list. The choice is remembered in your browser and sent with every message, so the agents write code for that language and server (for Online servers the Security agent also reviews for production: HTTPS, secrets in environment variables, debug off). The package's `docs/SETUP.md` and README get a "Run on <server>" section with the steps.

| Run on | Servers |
|---|---|
| Localhost | XAMPP, Laragon, Built-in dev server, Docker Compose |
| Online | Shared hosting (cPanel), VPS (Ubuntu + Nginx), Render / Railway, Netlify / Vercel / GitHub Pages |

Languages and servers live in `config/targets.json` (add your own entry: `label`, `mode` local/online, `langs`, `desc`, `spec`, `run`). Each stack in `config/stacks.json` has a `lang` field.

## Chat
**Images:** paste a screenshot (Ctrl+V) into the message box, drag image files onto the chat, or use the paperclip. Up to 4 per message; they are shrunk to 960 px, shown in the message (click to enlarge) and sent to the Analyzer, Frontend, Creative and Writer AIs. Vision works with Gemini, ChatGPT, Claude and GitHub Models (GPT-4.1); a text-only model (for example the default Groq Llama) gets your text without the picture and a notice appears.

The app is a chat with a sidebar. **Sidebar:** every conversation is saved in your browser (localStorage), so you can search, reopen and delete past chats. **Attach** (paperclip, drag and drop, or paste a long block of text) adds text/CSV/JSON/code files up to 150 KB each (400 KB per chat). They stay with the chat and are sent to the agents on every prompt until you remove them. **Free typing:** there are no suggestions. A Request Analyst (the Backend provider, with retries and backup-model failover) reads each message first and decides: build a new page, refine the current one, or just answer your question. If the analyzer is unavailable the message is run directly. Builds run Frontend, Backend and Security one step at a time with live progress, the **Live preview** updates as soon as the page is ready, and every run is still logged to MySQL.

## Using the app
- **Advanced routing:** choose the provider for Backend and Security, retries (0–2, with backoff), and whether failover to a backup model is on.
- **Outage simulation:** fails the chosen provider on purpose so you can see the backup-model failover (orange in the timeline, `failover_used` in the log).
- **Handoff tab:** one-click summary (prompt, stack, models, security findings, backend plan) for another developer or AI.
- **Limits:** 6 runs per minute per session. History and traces are stored in MySQL (`pipeline_runs`, `agent_trace_logs`).

## AI models: turn each AI on or off and assign its functions
Open **Settings > Routing > AI models**. Every AI has an on/off switch and six function chips: **Frontend**, **Backend**, **Security**, **Analyzer** (reads each message first), **Creative** (director, SVG logos and banners, writer) and **Failover** (backup).
- An AI that is off, or not ticked for a function, no longer appears in that function's list in Routing, and it is never called, not even as failover. The server also refuses calls to an AI you turned off.
- Turning Gemini off also removes Gemini image and Veo video. Turning ChatGPT off removes ChatGPT image.
- **Frontend: Auto** uses the first two AIs ticked for Frontend (ChatGPT then Gemini when both are on).
- If a function has no AI left, the chat stops with a clear message instead of failing in the middle of a run.
- Buttons: **Enable all**, **Free only** (turns off every paid AI), **Reset**. Your choices are remembered in this browser.

## Footer and composer
The bottom status bar is now a slim, theme-aware strip: a mode pill (DEMO or a pulsing LIVE), stack and server of the last build, failover status (turns amber with a different icon when failover was used), run number and total time (shown in seconds from 1 s). On phones it keeps only mode, failover and time. The hint under the message box is one short line (keyboard tips are hidden on touch devices), and the category chips fade at the edges when they scroll and keep the selected chip in view.

## Settings tabs
Settings is split into tabs so each job has its own screen: **Routing**, **Models**, **API keys**, **Usage** and **Guide**. The app remembers the last tab you used. The lightning chip in the header opens Settings straight on **Usage**. Changing tab or filter is animated: a highlight slides to the selected button, tab panels slide in from the side, and the provider list fades out and back in one card after another (turned off automatically if the device asks for reduced motion). In Usage, the filter buttons show **All**, **Used today** or **Alerts** (only providers near a limit or budget).

## API keys: per-key save, show/hide and remove
In **Settings > API configuration** each model row has its own controls:
- **Eye**: show or hide. With a typed key it reveals the text you typed. With a saved key it switches between `saved (hidden)` and `saved ••••1234` (last 4 characters only). Greyed out when the row is empty.
- **Disk**: saves only that key (Enter in the box does the same). Greyed out until you type something; turns blue while there is an unsaved key.
- **Bin**: removes that key from its saved profile. Shown only for keys saved in the web UI.
- A small line under each row says where the key comes from: saved in this session, from `config/config.php`, from the environment, or reusing the ChatGPT key (Codex). Keys from `config/config.php` or the environment cannot be removed from the UI.
- The green dot shows a key is available. The full key is never sent back to the browser. **Save keys to session** still saves every box you filled in at once.
- On phones each row wraps to two lines (name above, box and buttons below).

## Usage monitor: live tokens, limits and cost
Open **Settings > Usage monitor**, or tap the **lightning chip** in the header (it shows today's tokens and turns amber or red when something is nearly used up).
- **Live:** the panel refreshes every 3 seconds while it is open (15 s in the background) and right after every model call. **Pause live** stops it; **Refresh** forces it.
- **Tokens:** read from each provider's own reply (OpenAI-style, Responses, Anthropic and Gemini formats), per provider, per day, with a 7-day bar chart and all-time totals. Image and Veo calls made with your keys are counted too.
- **Available usage:** (1) the rate-limit windows each provider sends in its response headers (requests, tokens, with remaining, limit and time to reset; Groq, OpenAI, Anthropic, Cerebras, Mistral and others), shown as bars; (2) OpenRouter's credit used and left; (3) an optional **Daily budget** you type per provider, which shows how many tokens are left today. Gemini's free tier and Ollama send no limit headers, so use a budget there.
- **Usage over time (line chart):** pick 24 hours (per hour), 7 days or 30 days (per day). Each provider has its own colour plus a white Total line with a soft fill; tap a legend chip to hide or show a line. Touch or hover anywhere on the chart for an exact tooltip (every provider's tokens at that time and the total). Above it you get Total (in and out), Peak, Average and the Top provider with its share. Dashed lines mark your daily budgets (day ranges). Hourly data starts being recorded after you install this version.
- **Pop-up alerts:** when a daily budget or a provider's rate-limit window (requests or tokens) reaches the chosen level (80, 90 or 95 %, default 90 %), a card slides in with a progress bar and a **View usage** button that jumps to that provider. At 100 % it becomes a red "limit reached" card that stays until dismissed; the 90 % card closes itself after 20 s. Each alert fires once per budget per day (rate-limit windows at most every 10 minutes), appears even while Settings is open, and the header chip turns amber or red. Alerts only work while the page is open, and a provider needs a daily budget or send limit headers to be measured.
- **Refresh limits** (circular arrow on a row): free for OpenRouter, a ping of a few tokens for the others.
- **Cost:** an estimate from `PRICES` in `config/config.php` (USD per million tokens, input and output). Check each provider's pricing page and edit the numbers. Free tiers and Ollama are 0.
- **Recent calls:** the last 15 calls with model, tokens, time and failures. **Reset all** clears the history.
- **Not available through API keys:** chat plan limits (claude.ai, ChatGPT Plus) and prepaid balances. Only calls made through this app are counted.
- Data lives in `usage/usage.json` inside the private data folder (`~/.ai-lab`, outside the web folder; written with a file lock). Day buckets use the server's date and are kept for 35 days. Budgets are stored in your browser.

## Motion and review notes
- **Smooth transitions:** buttons, chips and list rows fade colour and give a small press effect. Settings, Build target and preview pop-ups fade and slide in and out (a bottom sheet on phones). On phones the sidebar slides over a dimmed backdrop (tap the backdrop or press Esc to close) and the Preview panel slides up. Switching chats, changing theme, loading a new preview and opening guide sections are all animated. Everything is switched off automatically if the device asks for reduced motion.
- **Hardening added during the review:** session cookie is HttpOnly and SameSite=Lax; security headers and a Content-Security-Policy are sent; "Save to folder" now writes outside the AI Lab folder so generated PHP can never run inside AI Lab (copy the generated project to its own folder to run it). More in [SECURITY.md](SECURITY.md).

## Chat controls: pause, stop, queue, edit
- **Pause / Resume** (button left of Send while the AI works): the current step finishes, then the run waits until you tap Resume.
- **Stop** (the Send button turns into a red stop button when the box is empty): cancels the request in your browser right away and keeps everything finished so far.
- **Queue:** type while the AI is generating and press Send. The message waits above the box (edit or remove it with the pencil or X) and runs automatically after the current reply, in the same chat. The queue lives in the page, so a reload clears it.
- **Edit and resend:** tap *Edit* under any of your messages, change it, then *Save and resend*. That message and every reply after it are replaced by a fresh run. Switching chats is blocked while a reply is running.
- Server note: the API calls now release the PHP session lock before calling a model, so Stop and queued messages are never stuck behind a slow request.

## Creative studio: images, logos, banners, video, writing
Pick **Image, Logo, Banner, Video or Other** in the chips above the chat box (or leave **Auto** and just describe it). A Creative Director agent writes the generation prompt, then the Image Generator (Pollinations free, Gemini image, or ChatGPT image) or the Vector Designer (editable SVG for logos and banners) makes the file. Video uses Veo through your Gemini key (about 8 seconds, paid), or **Storyboard only** for a free shot list.

**Results are shown as files.** Each generated item appears as a row with a small icon preview and its file name (for example `ai-lab-logo.png`, `ai-lab-logo.svg`). Tap a row to open a popup with the full preview and its actions: Download, Open, Copy code (SVG), Copy / Save .txt (text). **Regenerate** stays under the rows.

Files are saved **encrypted** (AES-256-GCM) in `~/.ai-lab/media` (created automatically; it needs write permission) and deleted after 30 days. The browser shows them through `?api=media`, which decrypts them for your session only. Model names and the retention time are in `config/config.php` (`MEDIA_MODELS`, `MEDIA_DAYS`). Image requests fall back to Pollinations if the chosen model fails. Free option: choose Pollinations in Settings > Routing, no key needed (prompts are sent to pollinations.ai, so keep private text out of them).

## Build a website package
After a run, the **Build website package** card appears. Pick what to include (frontend page, backend code and notes, database schema, security report, starter files, README and handoff, trace), set a package name, then choose:
- **Download ZIP**: needs `extension=zip` in `php.ini`.
- **Save to a folder**: writes the files to `~/.ai-lab/exports/<name>/` (outside the AI Lab web folder). Copy that folder into `htdocs` (or run `php -S` in it) to open the site.

Layout: PHP/MySQL runs get `public/`, `api/`, `database/`, `docs/`; React/Node runs get `client/`, `server/`, `database/`, `docs/`.
Paths are validated (no `..`, no absolute paths) and the package is limited to 60 files / 2 MB. Review all generated code before running it.

## Build target (every category)
The sliders button next to the category chip opens **Build target**. What it shows depends on the category you are in:

- **Website / Auto:** Run on (Localhost or Online), Language, Stack, Server and **Styling**. Styling is **Native CSS** by default (hand-written CSS, no framework); choose Tailwind CSS or Bootstrap if you want them, or Auto to let the AI pick. The choice overrides any CSS framework named in a stack description (for example Laravel + Livewire + Tailwind). New styles can be added in `config/targets.json` under `styles`.
- **Image:** aspect ratio, style, mood, lighting, number of variations (1 to 4), image model, and an Avoid list.
- **Logo:** brand name and tagline (placed exactly as typed), style, logo type, main color (hex or name, with a color picker), background, variations, output (image, SVG or both), image model, Avoid.
- **Banner:** headline and subtext or button text (placed exactly as typed), size, style, text position, main color, variations, output, image model, Avoid.
- **Video:** orientation, style, mood, camera motion, video mode (Veo or free storyboard), Avoid.
- **Chat:** tone, reply length. **Other:** format, tone, length.
- The model, output and video-mode fields are the same switches as in Settings > Routing, so changing one changes the other. **Reset to defaults** clears the options of the current category. Variations make one image request each (the limit is 12 image or video requests per minute).

Choices are saved in your browser and added to every request in that category. Auto means the AI decides. The option lists live in `assets/js/14-category-options.js` (`COPT`).

### Advanced (Website / Auto)
Under the main target there is an **Advanced** panel with presets (Clean and minimal, Modern SaaS, Admin dashboard, Offline first) and five tabs. Every choice is saved in this browser, sent with each request and checked again on the server; anything unknown falls back to its default.

- **Icons:** **Icons only, never emoji** (on by default), icon library (Bootstrap Icons by default; Lucide, Font Awesome, Tabler, Phosphor, Heroicons, Material Symbols, Remix or hand-written inline SVG), style (outline, filled, duotone), size, color, icon-only buttons with aria-labels, and delivery (CDN, local files for offline use, or inline SVG). When icons only is on, any emoji the AI still types in the frontend or backend output is also removed automatically; the preview draws its icons as inline SVG because it cannot load icon fonts.
- **Design:** page type, light/dark theme, brand color, typography, corner radius, spacing, animation.
- **Quality:** accessibility level (Basic, WCAG AA, AAA), mobile-first or desktop-first, text language, SEO basics, code comment level.
- **Backend:** database, login (none, session, roles, roles with lockout), security level (Standard or Hardened), sample data.
- **Extras:** toast notifications, loading skeletons, 404/500 pages, form validation, search and pagination, setup README, .htaccess, and up to 300 characters of your own rules.

**What the AI will be told** (under the tabs) shows the exact instructions that your choices add. To add a field, a library or a preset, edit `config/targets.json` under `advanced`: each choice is `[value, label, sentence for the AI]`, and the dialog and the server both read it, so no code change is needed. The choices are stored under `tri_adv` and included in Settings backup.
## Skills (one catalog, every AI)
**Sidebar > Skills** switches skills on and off. A skill is `skills/<id>.md`: front matter (settings) and a body (the behavioral instruction prompt).

```
---
id: accessibility
name: Accessibility
description: Pages that work with keyboards and screen readers
stages: frontend            all, or a comma list: analyst, ux, director, vector, writer, frontend, backend, security, qa, chat
actions: update_preview     optional allowed actions: update_preview, add_file
default: off                starting state in the Skills panel (on or off)
core: true                  optional: AI Lab applies it by itself, always on, no switch
hidden: true                optional: not shown in the panel
---
Instruction text the AI must follow...
```

How a request flows (code in `app/lib/skills.php`):
1. **One catalog.** `skill_catalog()` reads every skill file once: name, instruction prompt, stages and optional actions.
2. **Only ids from the browser.** Every request carries the ids of the switched-on skills (`skills`), next to the message, the pipeline step (`agent`) and the chosen AI. Unknown, hidden and core ids are dropped; at most 8 are used.
3. **One merged block.** `skills_system()` puts the instructions of the skills that apply to that step into a single system block in front of the agent's own prompt (16,000 characters at most).
4. **Native format per AI.** The same system block goes into each provider's own place: system message (ChatGPT, Grok, Groq, Mistral, Ollama and other OpenAI-compatible APIs), `instructions` (Codex), `system_instruction` (Gemini) or the top-level `system` field (Claude).
5. **Actions in each AI's tool format.** `tools_native()` turns the allowed actions into each provider's tool format: `tools[].function` (OpenAI-compatible), `tools[]` with `type: function` (Responses), `function_declarations` (Gemini) or `tools[].input_schema` (Claude). The same step runs for an AI that takes over after a failure, so the backup gets the same skills and actions. If a model rejects tools (HTTP 400), the call is repeated once without them.
6. **One standard reply.** `ai_parse()` reads each provider's reply into text plus a list of calls, and `skill_merge_result()` keeps only allowed, well-formed actions. The browser always gets the same fields: `output` (text), `html` (page from `update_preview`), `files` (from `add_file`) and `actions` (short summaries). It never needs provider-specific logic.

Actions: `update_preview` replaces the live preview (Frontend step only); `add_file` adds a file to the download package (Frontend and Backend steps; paths use the same rules as the package export). An AI that cannot call functions can still answer with an ```html block and the preview works as before.

To add a skill, drop a new `.md` file into `skills/` and reload. To add a new kind of action, add it to `skill_actions()` in `app/lib/skills.php` (one definition, translated for every provider).

## Skills (`skills/`)
A skill is a Markdown file in `skills/` (front matter, then the instructions). The folder is blocked from web access; the server reads them with `skill_load('<id>')` in `app/lib/agents.php`.


**AI Lab assistant (skill `ai-lab-assistant`).** This is AI Lab's own voice: a general multi-skill assistant, not a support bot. It is added in front of the Request Analyst prompt (so answers to questions use it) and the Writer's **Other** category. The JSON output format and the build/refine/question rules of the Analyst still win where they conflict. Edit `skills/ai-lab-assistant.md` to change the persona; delete the file to switch it off.

**Chat category and Auto fast path.** Pick **Chat** for quick answers: no Analyzer step, one direct reply with the last messages as context, written in the AI Lab assistant voice. It uses whichever AI you set for the **Creative** function (then the Analyzer's AI, then the first AI that is on), with your retries and failover, so any AI works: Gemini, Groq, Claude, ChatGPT, Mistral and the rest. In **Auto**, plain questions, greetings and small talk (no build/change/creative words, no attached files or images) take the same fast path and skip the Analyzer; anything that looks like building, changing or creating still goes through the Analyzer. The Analyzer itself no longer carries the long assistant persona, so it is lighter and faster. Your name comes from what you say ("call me Harvs", "my name is ...", "ako si ..."), kept in this browser, or else from the selected profile name in Settings > API keys (generic names like Default, personal and work are ignored).

## Troubleshooting
| Symptom | Fix |
|---|---|
| `cURL error: SSL certificate problem` | Step 4 above |
| `No API key set for X` | Paste the key and press Save keys, or set it in `config/config.php` |
| `HTTP 401` | Wrong key or key from another provider |
| `HTTP 404 / model not found` | Change `MODELS[...]` to a model your account lists |
| `HTTP 429` | Rate limit or no credit; raise retries or add credit |
| `Enable extension=zip` | Enable `extension=zip` in `php.ini`, restart Apache |
| History empty | MySQL off or `database/schema.sql` not imported (the app still runs) |

## Access backup (alternative to the MySQL backup)
Open **Configuration > Backup**. It copies `pipeline_runs`, `agent_trace_logs` and the recent usage log into Microsoft Access.
- **Access kit (.zip), works on any server** (Windows, Linux, a phone server). Unzip on a Windows PC and double-click `make-access-backup.vbs`. It creates `AI-Lab-backup.accdb` next to the files (tables `pipeline_runs`, `agent_trace_logs`, `usage_log`). It needs the Microsoft Access Database Engine, which comes with Microsoft Access / Office or the free "Access Database Engine 2016 Redistributable" (install the 32-bit one if your Office is 32-bit; the script retries in 32-bit mode by itself).
- **Direct .accdb download**, only when the server is PHP on Windows (XAMPP): in `php.ini` remove the `;` before `extension=com_dotnet` and `extension=zip`, restart Apache, and have the Access Database Engine installed (the PHP and Access builds must both be 64-bit or both 32-bit).
- MySQL stays the main database. The backup is a read-only copy; if MySQL is off, only the usage log is exported.
- Files: `app/backup/access_backup.php` and the Backup tab in the settings screen. Note: this backup is written **readable** (decrypted) because you asked for a copy you can open in Access, so store the file somewhere private.

## Output toolbar (right column)
The right column shows one view at a time so the display never scrolls. The toolbar under it switches between **Preview** (the live page), **Pipeline** (what each AI is doing; the button pulses while steps are being written), **Package** (available after a build) and **Inspector** (step output, trace, handoff). Press the active button again to go back to the Preview. The preview strips any stray code fence (for example a visible ```html) and still shows a page when the AI reply was cut off before the closing fence.

## Hosting a generated package on Hostinger / cPanel

For the Native PHP + MySQL stack, Build package now adds an `index.php` and an `.htaccess` at the package root. Upload the whole package into `public_html` (File Manager or FTP): the host finds `index.php`, which serves `public/index.html`, and `.htaccess` blocks `database/`, `docs/`, `.sql`, `.md` and the config files from being downloaded.
