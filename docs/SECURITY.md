# AI Lab security design

This page explains what is protected, how, what is **not** protected, and how to run AI Lab safely if it is reachable by anyone other than you.

## 1. What is encrypted

| Data | Where it is stored | Protection |
|---|---|---|
| Your prompts | MySQL `pipeline_runs.prompt` | AES-256-GCM, `enc1:` text |
| AI replies and run traces | MySQL `agent_trace_logs.output`, `error_message` | AES-256-GCM |
| Chat messages (text, metadata, errors) | MySQL `chat_messages.content`, `meta`, `error` | AES-256-GCM. While a reply streams in, each piece is encrypted on its own and joined when read |
| Pictures, logos, banners, video | `~/.ai-lab/media/NAME.enc` | AES-256-GCM in 1 MiB chunks (streams and seeks without decrypting the whole file) |
| Preview pages | `~/.ai-lab/tmp/preview/ID.enc` | Same file format, deleted after an hour |
| PHP sessions (they hold API keys typed into the app) | `~/.ai-lab/sessions/` | Whole session encrypted |
| Saved profiles and their API keys | MySQL `saved_profiles.api_keys` | AES-256-GCM, `enc1:` text, same master key as the rest. Profile name, colour, icon and note are plain labels. Never deleted automatically |

Not encrypted on purpose: table structure, timestamps, provider names, numeric counters, the usage log (`~/.ai-lab/usage/usage.json`: model names, token counts, status codes), and the exports you ask for (a generated site has to be readable to run).

## 2. How it works

* **Cipher.** AES-256-GCM (authenticated): a changed byte makes decryption fail instead of returning garbage.
* **Keys.** One 32-byte master key. HKDF-SHA256 turns it into separate keys for `db`, `file` and `session` use. Files get an extra random salt, so every file has its own key.
* **Context binding.** Each database value is authenticated together with its column name (for example `chat_messages.content`). Moving ciphertext from one column to another makes it unreadable.
* **File integrity.** Every chunk is authenticated with the file header and its position, and the header carries the plain length, so chunks cannot be reordered, dropped or cut off.
* **Fresh randomness.** A new random IV for each value, a new salt for each file.
* **Key id.** Ciphertext records a 4-byte id of the key that made it, so a wrong or outdated key gives a clear "cannot be opened" instead of a crash, and key rotation can resume after an interruption.
* **Fail closed.** If OpenSSL or the key is unavailable, the app does not store documents or pictures (and says why). The only way to store plain text is to set `SECURITY_ENCRYPT = false` yourself.

## 2a. Algorithm choices

| Job | Used | Why |
|---|---|---|
| Access password | **Argon2id** (64 MiB, 4 passes); bcrypt only if PHP has no Argon2 | Deliberately slow and memory-hungry, so guessing is expensive |
| Encrypting your data and API keys | **AES-256-GCM** (documents, files, sessions, saved key profiles) | Hides the data and detects any change to it. ChaCha20-Poly1305 is an equally good choice; AES-GCM is used because every PHP build has it |
| Deriving separate keys | **HKDF-SHA256** | One master key, a different sub-key for each job |
| Looking up a secret value (rate-limit records) | **HMAC-SHA256** with a private sub-key | Fast, one-way, and the stored names cannot be reversed to addresses |
| Program-file fingerprints and script cache names | **SHA-256** (`php bin/ailab.php integrity`) | Fast check that a file was not altered |
| Random values (tokens, IVs, salts, ids) | `random_bytes()` | Cryptographically secure |
| Never used | MD5, SHA-1, DES, AES-ECB/CBC, `mt_rand` | Broken or leak patterns. `php tests/run.php` fails if any appears in `app/` |

Passwords are never stored or encrypted: only their Argon2id hash is kept, in `config/security.php` or `AI_LAB_ACCESS_HASH`.

## 3. The key

* Created automatically on first use at `<private folder>/keys/master.key`, mode 0600. Or set the `AI_LAB_MASTER_KEY` environment variable (base64 or 64 hex characters) and no file is written.
* It is **never** inside the project folder, the database, ZIP exports or the Access backup, so sharing the project or a database dump does not share the key.
* **Back it up.** `php bin/ailab.php export-key` prints it. Store it in a password manager. If you lose the key, encrypted data cannot be recovered. That is the point of encryption.
* **Moving computers.** Copy `master.key` to the same path on the new machine (or set `AI_LAB_MASTER_KEY`), copy the database and the `media` folder.
* **Rotate.** `php bin/ailab.php rotate-key` creates a new key, re-encrypts every database value and every file, and keeps the old key as `master.key.old-<time>` until you delete it. If it stops half way, run it again and it carries on.

## 4. The private data folder

Default `~/.ai-lab` (Windows `C:\Users\<you>\.ai-lab`); override with `AI_LAB_DATA`. Subfolders: `keys`, `media`, `exports`, `usage`, `sessions`, `logs`, `tmp`. It is created with mode 0700. If you place it inside the web folder anyway, the app writes a deny-all `.htaccess` there and `bin/ailab.php check` warns you.

## 5. Web layer

* **Content-Security-Policy:** scripts only from this site or carrying the page's one-time nonce; no inline event handlers; `connect-src 'self'`; `frame-ancestors 'self'`; `object-src 'none'`; `base-uri 'none'`.
* **Other headers:** `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: no-referrer`, `Permissions-Policy`, `Cross-Origin-Opener-Policy`, `Cross-Origin-Resource-Policy`, and HSTS on HTTPS.
* **Host allow-list:** requests for an unknown host name are refused (stops DNS-rebinding attacks against local apps). `localhost`, IP addresses and `*.local` always work; add your own in `SECURITY_ALLOWED_HOSTS`.
* **CSRF:** every POST needs the session's token in `X-CSRF` **and** must pass a same-origin check (`Origin` / `Sec-Fetch-Site`).
* **Rate limits:** a per-address limit on all API calls, plus the existing per-session limits on runs, images and chat.
* **Input:** JSON bodies are capped at 16 MB; file names are matched against strict patterns; image uploads are decoded and checked against their declared type; all SQL uses prepared statements.
* **Errors:** PHP errors go to `~/.ai-lab/logs/php-errors.log`, not to the browser.
* **Sandboxed preview:** generated pages are served by `?api=preview&id=...` with `Content-Security-Policy: sandbox allow-scripts ...; connect-src 'none'; default-src 'none'`. They run in an opaque origin, cannot read AI Lab's DOM, cookies or storage, and cannot make network requests. Remote images and fonts are blocked too, so previews are fully self-contained.
* **Optional password lock:** set `SECURITY_ACCESS_PASSWORD_HASH` (create one with `php bin/ailab.php hash-password`). Uses `password_verify`, throttles attempts (8 per 10 minutes per address), regenerates the session on success.
* **Audit log:** `~/.ai-lab/logs/security.log`, one JSON line per event: blocked CSRF/host, rate limits, unlock results, key reveals, exports, backup downloads, API errors. No message text and no keys.

## 6. What this does **not** protect against

* **Code running as your user on the same computer.** It can read the key file and the process memory. Use OS-level disk encryption (BitLocker, FileVault, LUKS) for a stolen laptop.
* **Anyone with both the key and the data.** That is by design: keep them apart (the key is outside the project and outside backups).
* **What you send to AI providers.** Prompts, images and attachments go to the provider you choose, under that provider's terms. Local Ollama keeps them on your machine. Pollinations (free images) receives your image prompt.
* **The Access backup and ZIP/folder exports.** They are written readable because you asked for a copy you can open. Treat them like any other private document.
* **Browser storage.** Chat history and settings kept in your browser's localStorage are not encrypted by AI Lab.
* **A compromised browser or extension.**

## 7. Hosting AI Lab online

AI Lab is built as a single-user tool for your own machine. If you must expose it:

1. Serve it over **HTTPS only** (HSTS and `Secure` cookies switch on automatically).
2. Set an **access password** and add your domain to `SECURITY_ALLOWED_HOSTS`.
3. Put `AI_LAB_DATA` on a path outside the web root and set `AI_LAB_MASTER_KEY` from your host's secret store.
4. Use a **limited MySQL user** (`database/create-user.sql`).
5. Keep `config/`, `app/`, `views/`, `database/`, `docs/`, `bin/`, `tests/` unreachable (the shipped `.htaccess` does this on Apache; on nginx add `location ~ ^/(app|config|views|database|docs|bin|tests|skills)/ { deny all; }`).
6. Restrict by IP or add a reverse-proxy login as well. A single shared password is not a user system.
7. Saved API keys are encrypted in MySQL and copied into the (encrypted) session while you use the app: use a private browser profile, and keep the master key (`php bin/ailab.php export-key`) somewhere safe, because without it saved keys cannot be opened.

## 8. Checklist

- [ ] `php bin/ailab.php check` shows no FAIL
- [ ] `php bin/ailab.php integrity --write` run once on known-good code, then `integrity` after updates or if anything looks odd
- [ ] `php bin/ailab.php status` shows 0 plain-text values
- [ ] Key backed up (`export-key`) and stored away from the data
- [ ] Started with `php -S localhost:8000 router.php` (not plain `php -S`)
- [ ] Old unencrypted `media/`, `usage/`, `exports/`, `access_log` and `*.sql` dumps deleted after `migrate`
- [ ] Database user is not `root` if anything besides you can reach MySQL
- [ ] Access password set if other devices can reach the app

## 9. Reporting a problem

Open an issue with steps to reproduce, but **do not** include keys, `master.key` or real prompts. Run `php tests/run.php` to confirm the self-tests pass on your setup.
