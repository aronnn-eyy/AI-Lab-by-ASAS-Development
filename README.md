# AI Lab by ASAS Development

A multi-agent AI workspace that runs on your own computer (or phone). You describe what you want in a chat; a team of AI agents analyses the request, builds it, reviews it for security, and shows the result live. It can build whole websites, make images, logos, banners and short videos, and write documents. You bring the API keys; nothing goes through anyone else's server.

* **Runs locally:** PHP + MySQL (XAMPP, or PHP's built-in server, or Termux on Android).
* **Your keys, your data:** saved prompts, AI replies and generated pictures are **encrypted at rest** (AES-256-GCM). See [Security](#security).
* **Many AI providers, one chat:** ChatGPT, Gemini, Claude, Grok, Groq, GitHub Models, OpenRouter, Cerebras, Mistral, Ollama (local) and more, with automatic failover.

> Step-by-step setup for every provider: [docs/SETUP.md](docs/SETUP.md) · Security design: [docs/SECURITY.md](docs/SECURITY.md) · Code map: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md)

---

## Contents

1. [How the AI works](#how-the-ai-works)
2. [Feature highlights](#feature-highlights)
3. [Quick start](#quick-start)
4. [Configuration](#configuration)
5. [Security](#security)
6. [Project structure](#project-structure)
7. [Command-line tool](#command-line-tool)
8. [Troubleshooting](#troubleshooting)
9. [License](#license)

---

## How the AI works

AI Lab is not one model answering one question. Each message goes through a small **pipeline of specialised agents**. Every agent has its own instructions (and, where useful, its own model), so each does one job well.

```
 your message ──► Request Analyst ──► Frontend ──► Backend ──► Security review ──► result
                  (what do they       (page /      (API,       (finds problems,    (live preview,
                   really want?)       UI code)     database)   suggests fixes)     files, handoff)
                         │
                         └── Creative path: Creative Director ──► Image Generator / Vector Designer / Video / Writer
```

| Step | What happens |
|---|---|
| **1. Analyse** | The Request Analyst reads your message (and any pasted images or attached files) and decides whether it is a question, a website, an image, a logo, a video or a document. |
| **2. Build** | For websites, the **Frontend** agent writes the interface (one or two models can work in parallel, for example ChatGPT and Gemini) and the **Backend** agent writes the server code and database schema for the stack you chose (PHP/MySQL, Node, React, and more). |
| **3. Review** | The **Security** agent audits the generated code and lists findings. |
| **4. Show** | The page appears in a live preview (desktop, tablet and mobile frames). You can download a ZIP or save the files to a folder. |
| **Creative** | For images, logos, banners and video, a **Creative Director** writes the generation prompt, then an image model, a vector designer (editable SVG) or a video model produces the file. |

**Failover.** Every agent can be assigned to any provider. If a provider is busy, out of quota or unreachable, AI Lab retries (0 to 2 times with backoff), then switches to a backup model such as Groq (free) and records it in the timeline. You can simulate an outage to see it work.

**Skills.** Reusable instruction files in `skills/*.md` give the agents house rules (for example the assistant's voice or a support-writer style). Add a file to teach it something new.

**Resumable chat.** Chat replies are generated on the server and written to MySQL as they arrive. If you refresh, lock your phone or lose the connection, the reply keeps going and the page picks it up again. The *Stop* button is the only thing that cancels it.

**Where the AI "lives".** AI Lab calls the providers' own APIs with the keys you give it. It does not train anything and has no cloud of its own.

---

## Feature highlights

**Build**
* Websites from a sentence: frontend + backend + database schema + security report + starter files + README, packaged as a ZIP or saved to a folder.
* Choose the **stack** (PHP/MySQL, Node/Express, React, Laravel-style and more) and the **language and server** target (local or online hosting).
* Live preview with desktop / tablet / mobile frames and full-screen view. Previews run in a **sandbox with no network**.

**Create**
* **Images, logos, banners, video and writing** from one chat. Logos and banners can be editable SVG.
* Free image option (Pollinations) plus Gemini and ChatGPT image models, and Veo video.

**Chat**
* Paste screenshots, drag images, attach text/CSV/JSON/code files (vision works with Gemini, ChatGPT, Claude and GitHub Models).
* **Pause, Stop, Queue and Edit-and-resend** while the AI works.
* Conversations saved in your browser; search, reopen and delete them from the sidebar.
* Phone-friendly layout: the keyboard never covers the last message, pinch-zoom is off, and the menu is a drawer.

**Control**
* **Models tab:** switch each AI on or off and decide which functions it may do (Frontend, Backend, Security, Analyzer, Creative, Failover). "Free only" turns every paid AI off.
* **API keys:** several named **profiles** (personal, work, client-A), a universal account, per-AI switching, show/hide, save and remove per key. Only the last four characters of a key ever return to the browser.
* **Usage monitor:** live tokens, calls, errors, rate limits, estimated cost per provider, a chart for 24 h / 7 days / 30 days, daily budgets and pop-up alerts.
* **Access backup:** copy your run history into a Microsoft Access file or a portable kit.

**Security** (details below)
* Encrypted storage for documents and pictures, private data folder outside the web folder, CSP and security headers, CSRF and origin checks, rate limiting, optional password lock, audit log, sandboxed previews, validated uploads.

---

## Quick start

You need **PHP 8.0+** with the `openssl`, `curl`, `mbstring`, `pdo_mysql` and `zip` extensions (and `gd` if you want camera data stripped from photos), plus **MySQL/MariaDB**.

### Option A: XAMPP (Windows / macOS)

1. Copy this folder to `C:\xampp\htdocs\ai-lab`. Start **Apache** and **MySQL** in the XAMPP panel.
2. Open phpMyAdmin, **Import** `database/schema.sql`.
3. In `php.ini` remove the `;` before `extension=curl`, `extension=openssl`, `extension=zip`, then restart Apache.
4. Open <http://localhost/ai-lab/>.
5. Open **Settings > API keys**, add at least one key (Groq and Gemini both have free keys), press **Test connection**.

### Option B: PHP built-in server (Linux, macOS, Windows, Termux on Android)

```bash
mysql -u root < database/schema.sql          # once
php -S localhost:8000 router.php             # always start with router.php
```

Then open <http://localhost:8000>. **Use `router.php`**: the built-in server ignores `.htaccess`, and `router.php` is what keeps your code, config and database files from being downloadable.

### First-run check

```bash
php bin/ailab.php check      # PHP extensions, folders, database, encryption key
php bin/ailab.php status     # how much of your data is encrypted
```

The encryption key is created automatically the first time you use the app. **Back it up** (`php bin/ailab.php export-key`): without it, encrypted data cannot be opened.

### Upgrading from an older copy (unencrypted)

```bash
php bin/ailab.php migrate --from=/path/to/old/ai-lab
```

This encrypts the prompts, replies and chats already in MySQL and imports the old `media/` pictures and usage log into the private folder, encrypted. Then delete the old `media/` folder.

---

## Configuration

| Where | What |
|---|---|
| `config/config.php` | Providers, default model names, prices, media and usage settings, database login. Keys can be set here, in the environment, or in the app (saved encrypted in MySQL). |
| `config/security.php` | Encryption switch, allowed host names, optional unlock password hash, session timeout, rate limit. |
| `config/stacks.json`, `config/targets.json` | The build stacks and language/server targets. Copy an entry to add your own. |
| Environment variables | `AI_LAB_DATA` (private folder), `AI_LAB_MASTER_KEY`, `AI_LAB_ACCESS_HASH`, `AI_LAB_ALLOWED_HOSTS`, `AI_LAB_DB_DSN`, `AI_LAB_DB_USER`, `AI_LAB_DB_PASS`, and each provider's key (for example `GROQ_API_KEY`). |

Key lookup order (first match wins): the account you pick in the app → `API_KEYS` in `config/config.php` → environment variable.

**Database user.** XAMPP's `root` with no password is fine on your own laptop. For anything else run `database/create-user.sql` to create a limited `ailab` user and set `AI_LAB_DB_USER` / `AI_LAB_DB_PASS`.

---

## Security

The goal: if someone gets a copy of your project folder, your database, a backup, or a stray session file, they should not be able to read your documents or pictures.

| Layer | What it does |
|---|---|
| **Encryption at rest** | Prompts, AI replies, chat messages and run traces are stored in MySQL as AES-256-GCM ciphertext (`enc1:...`). Pictures and video are stored as AES-256-GCM encrypted files (chunked, so large videos stream and seek). Each value is bound to its column, so ciphertext copied elsewhere will not open. |
| **Key management** | One master key, split with HKDF into separate keys for database, files and sessions. It lives **outside the project** in `~/.ai-lab/keys/master.key` (mode 0600) or in `AI_LAB_MASTER_KEY`. Never in the database, a backup or this folder. `bin/ailab.php rotate-key` changes it and re-encrypts everything. |
| **Private data folder** | Pictures, exports, usage log, sessions, logs and keys live in `~/.ai-lab` (Windows: `C:\Users\you\.ai-lab`), outside the web folder. Pictures are only reachable through `?api=media`, which decrypts them for your signed-in session. |
| **Encrypted sessions** | The session file (it holds API keys you type into the app) is encrypted and kept in the private folder. Cookies are `HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS; sessions expire after 8 idle hours. |
| **Web hardening** | Content-Security-Policy (no inline scripts, nonce only), `X-Frame-Options`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, COOP/CORP, HSTS on HTTPS. Host-header allow-list (DNS-rebinding guard). |
| **Request checks** | CSRF token **and** same-origin check on every state-changing call, per-address rate limiting, 16 MB body cap, strict file-name validation (no path traversal), prepared SQL everywhere. |
| **Uploads and media** | Images must really be images of the declared type; JPEGs are re-encoded to strip camera/location data; a renamed script or HTML file is rejected. |
| **Sandboxed preview** | Generated pages are shown from `?api=preview` with `sandbox` + `connect-src 'none'`: they cannot read AI Lab, your cookies or storage, and cannot call out to the network. |
| **Exports** | "Save to folder" writes outside the web folder, so generated PHP can never execute inside AI Lab. ZIP paths are validated against zip-slip. |
| **Optional lock** | Set an access password (`php bin/ailab.php hash-password`, stored as an **Argon2id** hash) to put an unlock page in front of everything. Recommended whenever other devices can reach the app. |
| **Audit log** | `~/.ai-lab/logs/security.log` records blocked requests, logins, key reveals and exports (never message text or keys). |
| **Algorithms** | AES-256-GCM for data, Argon2id for passwords, HKDF-SHA256 for key derivation, HMAC-SHA256 for lookups, SHA-256 for file fingerprints. No MD5, SHA-1, DES or ECB anywhere (a test enforces it). |
| **File integrity** | `php bin/ailab.php integrity` compares every program file to a SHA-256 baseline and reports anything changed, added or missing. |
| **Fail closed** | If the encryption key or cipher is unavailable, the app refuses to store documents rather than saving them as plain text. |

**What this does not protect against.** Someone who can run code as your user on the same machine can read the key file. An exported Access backup is written readable on purpose. Anything you send to an AI provider is handled under that provider's own terms. Read [docs/SECURITY.md](docs/SECURITY.md) for the full picture and a hardening checklist for hosting online.

---

## Project structure

```
ai-lab/
├── index.php                 Front controller (page, API, unlock screen)
├── router.php                Start script for `php -S` (blocks private paths)
├── .htaccess                 Apache rules (blocks private paths and file types)
├── README.md  LICENSE
├── config/                   Settings you edit
│   ├── config.php            Providers, models, prices, database
│   ├── security.php          Security switches
│   ├── stacks.json           Build stacks
│   └── targets.json          Language and server targets
├── app/                      All PHP code (never served)
│   ├── bootstrap.php         Start-up for every web request
│   ├── bootstrap_cli.php     Start-up for bin/ and tests/
│   ├── assets.php            Serves the script bundle
│   ├── security/             paths, crypto, filestore, http, session, access
│   ├── lib/                  accounts, models, stacks, db, usage, providers,
│   │                         pipeline, agents, media, profile_store
│   ├── chat/chatstream.php   Resumable chat (MySQL + server-sent events)
│   ├── backup/               Access backup
│   └── api/                  router.php + one file per area (keys, usage,
│                             pipeline, media, chat, export, plugins)
├── views/                    HTML: app.php, unlock.php, partials/
├── assets/
│   ├── css/                  12 small stylesheets, loaded in order
│   ├── js/                   13 small scripts, bundled in order at serve time
│   ├── img/  vendor/         Icons, Bootstrap, Bootstrap Icons
├── skills/                   Instruction files for the agents
├── database/                 schema.sql, upgrade-encryption.sql, create-user.sql
├── bin/ailab.php             Command-line tool
├── tests/                    Self-tests (php tests/run.php)
└── docs/                     SETUP.md, SECURITY.md, ARCHITECTURE.md
```

No file is a monolith: the old 3,000-line `index.php` is now a 12-line front controller, and the code is split by job into small files (the biggest is about 30 KB).

---

## Command-line tool

```text
php bin/ailab.php status          Encryption, key and folder health; how much data is encrypted
php bin/ailab.php check           Setup doctor (extensions, permissions, database)
php bin/ailab.php migrate         Encrypt older data; add --from=DIR to import pictures from an older copy
php bin/ailab.php rotate-key      New master key, everything re-encrypted (safe to re-run)
php bin/ailab.php export-key      Print the key so you can store a copy
php bin/ailab.php hash-password   Make the Argon2id hash for the optional unlock page
php bin/ailab.php integrity       Check program files against a SHA-256 baseline (add --write to save one)
php tests/run.php                 Run the self-tests
```

---

## Troubleshooting

| Problem | Fix |
|---|---|
| "The AI model is busy or unreachable" | Open Settings > API keys, check one AI, press **Test connection**. Gemini and Groq both have free keys. |
| Chat says encryption key is not available | Run `php bin/ailab.php check`. Make `~/.ai-lab` writable, or set `AI_LAB_DATA` to a writable folder. |
| "Host not allowed" | You opened the app by a domain name. Add it to `SECURITY_ALLOWED_HOSTS` in `config/security.php`. |
| Old pictures show as missing after upgrading | Run `php bin/ailab.php migrate --from=/path/to/old/ai-lab`. |
| Encrypted data will not open after moving to a new computer | Copy `~/.ai-lab/keys/master.key` (or set `AI_LAB_MASTER_KEY` to the same value). |
| SSL certificate error on Windows | Download `cacert.pem` and set `curl.cainfo` in `php.ini` (see docs/SETUP.md). |
| ZIP download fails | Enable `extension=zip` in `php.ini`. |

---

## License

See [LICENSE](LICENSE). © ASAS Development.
