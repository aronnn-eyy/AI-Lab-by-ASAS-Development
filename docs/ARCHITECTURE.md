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
