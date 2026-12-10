# Architecture

## Request flow

```
browser ──► index.php ──► app/bootstrap.php ──┬─ page   ──► views/app.php (+ partials)
                                              ├─ ?asset ──► app/assets.php   (script bundle)
                                              └─ ?api=X ──► app/api/router.php ──► api_X() in app/api/*.php
```

`bootstrap.php` loads the config, the security libraries and the code libraries, checks the Host header, sends the security headers, starts the encrypted session, and creates the CSRF token. `api_dispatch()` then checks unlock state, the rate limit, method, Origin and CSRF, reads the JSON body (16 MB max), and calls the handler for that endpoint.

## Folders

| Folder | Contents |
|---|---|
| `config/` | Everything you edit: `config.php`, `security.php`, `stacks.json`, `targets.json` |
| `app/security/` | `paths` (private folder), `crypto` (keys, seal/unseal), `filestore` (encrypted files), `http` (headers, CSRF, rate limit, audit), `session`, `access` (unlock) |
| `app/lib/` | Core logic: `accounts`, `profile_store`, `models`, `stacks`, `db`, `usage`, `providers`, `pipeline`, `agents`, `media` |
| `app/chat/` | Resumable chat |
| `app/backup/` | Access backup |
| `app/api/` | `router.php` (route table and checks) and one file per area |
| `views/` | `app.php` (page shell), `unlock.php`, `partials/` (header, sidebar, chat, output, dialogs, footer) |
| `assets/css/` | Twelve stylesheets, loaded in file-name order |
| `assets/js/` | Thirteen scripts. Files `01`-`12` are served as one bundle (`?asset=app`) because the code calls functions defined further down; `13` runs after the footer (`?asset=extras`) |
| `database/` | `schema.sql`, `upgrade-encryption.sql`, `create-user.sql` |
| `bin/`, `tests/` | Command-line tool and self-tests |

## Adding an API endpoint

1. Write `function api_hello(array $in): void { echo json_encode(['ok' => true]); }` in the matching file in `app/api/`.
2. Add `'hello' => 'api_hello'` to `API_ROUTES` in `app/api/router.php` (and to `API_RAW` if it does not reply with JSON).
3. Call it from the browser with `api('hello', {...})`. CSRF, origin, rate-limit and unlock checks are already applied.

## Storing something sensitive

* Database text: `db_seal($value, 'table.column')` on the way in, `db_open($value, 'table.column')` on the way out, and add the column to `DB_SEALED` in `app/security/crypto.php` so the CLI migrates and rotates it.
* A file: `fs_put($path, $bytes)` and `fs_read($path)`. Keep it in `data_path('something')`.

## Adding a script or stylesheet

Drop a file named `NN-topic.js` into `assets/js/` (or `.css` into `assets/css/` and add a `<link>` in `views/app.php`). The script bundle picks it up by name and its URL changes automatically when any file changes.

## Data flow for a stored picture

`gen_image()` → bytes → `media_save()` (type check, strip camera data) → `fs_put()` (encrypt, write `NAME.enc`) → returns `?api=media&f=NAME` → the browser requests it → `media_serve()` checks the session, decrypts the needed chunks, supports `Range`, and sends it with `nosniff`.

## Pipeline stages and the security checklist

* `config/pipeline.json` lists the stages (UI/UX, Frontend, Backend, Security, QA), their order, default on/off and presets (Quick, Standard, Full). The server sends it to the page as `PIPE`; Settings > Pipeline and the Pipeline panel are drawn from it.
* `config/security-checklist.json` lists the checklist items (id, category, severity, what to verify). Items switched on in Settings > Pipeline are sent as `checks` with each step; the Security Agent must answer every one with pass / fail / partial / na in a JSON block.
* `app/lib/pipeline_config.php` builds those prompts, parses the answer (`sec_parse`), scores it (`sec_score`) and runs the code scan (`sec_scan`: fixed regex rules, no AI). A scan finding overrides an AI "pass" for the same item (`sec_merge`). `api_step` attaches the result to the Security step as `checks` and `scan`.
* To add a stage: add it to `pipeline.json`, add a prompt in `app/lib/agents.php`, a select for its AI in `views/partials/dialogs-settings.php`, and its role in `ROLES` / `RSEL` in `assets/js/01-core.js`.
* The Office view (`assets/js/20-office.js`, `21-office-life.js`) gives every AI model its own chair. The AI you pick for a stage in Settings gets that stage's desk first; the others get open desks. An AI works from its chair whatever stage it is given, and only walks over to a colleague to fail over, to improve another AI's draft or to look at an error. Afterwards it walks back and sits down.
* To add a checklist item or scan rule: edit the JSON, or add a row to `sec_rules()`.

## Skills (advanced)

A skill is `skills/<id>.md`, or a folder `skills/<id>/SKILL.md` with `references/*.md` beside it. Front matter:

| key | meaning |
| --- | --- |
| `stages` | where it applies (`frontend`, `backend`, `security`, `analyst`, `writer`, `chat`, ... or `all`) |
| `auto: true` + `triggers` | Smart skills may add it when the request contains a trigger word or phrase. A leading `!` blocks the skill for that word. |
| `priority` | 1 to 9, default 5. Higher goes first in the merged prompt and survives the size budget. |
| `requires` / `conflicts` | skill ids that come along, or that never run together (a skill the user switched on beats an automatic one) |
| `references` | files in `skills/<id>/references/`, merged in only while the skill is active |
| `version` | shown in the Skills panel |

Per request, `skills_plan()` builds the final list: switched-on skills, then up to 3 Smart picks (never one the user switched off by hand), then required skills, conflicts removed, sorted by priority. The same list drives the merged prompt (`skills_system`) and the allowed actions (`skills_tools`). Each `step` reply carries `skills` (what was used) and the Skills panel shows it. `?api=skills_match` returns the plan for a prompt without calling any AI. Run `php tests/run.php` after adding a skill: it checks triggers, `requires`, `conflicts` and size limits.
