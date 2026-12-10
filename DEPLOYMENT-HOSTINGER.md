# Deployment Guide: Hostinger Staging (staging.mrakibulislam.com)

**This is the one authoritative deployment guide for this repository.**
`DEPLOYMENT.md` is superseded and points here. This guide targets the
staging environment specifically — it does not cover integrating the
widget into the live `mri/index.html`, which is a separate, later,
owner-approved task.

- **Staging domain:** `https://staging.mrakibulislam.com`
- **Staging document root:** `/public_html/staging`
- **PHP:** 8.3.37 (confirmed on the target Hostinger account)
- **Required extensions (confirmed present):** cURL, JSON, PDO, PDO MySQL, MySQLi, OpenSSL, mbstring
- **MySQL:** available via Hostinger
- **Mode:** text-only MVP — voice stays disabled (`config['voice']['enabled'] = false`)

## 1. Final deployment structure

Two locations: code inside the staging web root, and private data
outside it. `api/`, `lib/` and `config/` must be **siblings** — the code
loads `__DIR__ . '/../lib/…'` from `api/`, and `lib/Config.php` loads
`__DIR__ . '/../config/config-path.php'`. (The Round 3 version of this
guide wrongly showed `lib/` and `config/` inside `api/`; that layout
breaks every endpoint.)

**A. Web root — upload into `/public_html/staging/`:**

```text
public_html/staging/
└── ai-consultant/
    ├── widget.js            ← from ai-consultant/
    ├── widget.css           ← from ai-consultant/
    ├── widget-voice.js      ← dormant, not referenced by widget.js
    ├── widget-voice.css     ← dormant
    ├── api/                 ← from backend/api/
    │   ├── chat.php           POST /ai-consultant/api/chat.php
    │   ├── capture-lead.php   POST /ai-consultant/api/capture-lead.php
    │   ├── health.php         GET  /ai-consultant/api/health.php
    │   └── voice-token.php    dormant: returns 403 while voice.enabled=false
    ├── lib/                 ← from backend/lib/  (includes .htaccess: deny all)
    │   ├── .htaccess
    │   ├── Config.php  Cors.php  ChatService.php  ConversationManager.php
    │   ├── KnowledgeLoader.php  OpenAIClient.php  RateLimiter.php
    │   └── LeadStore.php  LeadValidator.php  EmailNotifier.php  AuditLog.php  Retention.php
    ├── tools/               ← from backend/tools/ (cron only; includes .htaccess: deny all)
    │   ├── .htaccess
    │   └── cleanup.php        scheduled retention cleanup (see "Scheduled cleanup")
    └── config/              ← from backend/config/ (includes .htaccess: deny all)
        ├── .htaccess
        └── config-path.php    a path string only, no secrets (section 3)
```

**B. Private — outside `public_html`, e.g. `/home/<ACCOUNT>/mri-staging-data/`:**

```text
/home/<ACCOUNT>/
├── config/
│   └── mri-staging-secrets.php     ← real secrets, chmod 600 (section 3)
└── mri-staging-data/
    ├── knowledge/                  ← from knowledge/  (config: knowledge.dir)
    │   ├── facts.json
    │   └── system-instructions.md
    ├── ratelimit/                  ← empty, writable by PHP (config: rate_limit.storage_dir)
    └── repo/                       ← optional: full repo copy, ONLY to run the tests (section 16)
```

Do **not** upload `knowledge/`, `migrations/`, `tests/` or any `*.md`
into `public_html`. `chat.php` refuses to answer if `knowledge.dir` is
inside the web root.

**Do not upload anything under `backend/api/config/secrets.php`-style
paths from git** — there is no such tracked file; you create the real
secrets file directly on the server (section 3).

**Do not touch** `/public_html/index.html` (production) or anything in
the `rakib78/mri` repository as part of this deployment.

## 2. PHP requirements

Already confirmed on the target account — no action needed:
PHP 8.3.37, cURL, JSON, PDO, PDO MySQL, MySQLi, OpenSSL, mbstring,
outbound HTTPS (verified against `api.openai.com`, got HTTP 401 for an
invalid test key — connectivity is fine).

## 3. Configuration — single source of truth

Every endpoint loads config through **`Config::load()`** (`backend/lib/Config.php`
→ deployed as `ai-consultant/lib/Config.php`). This replaced four
endpoints that had drifted onto two different, incompatible config paths
(`chat.php`/`capture-lead.php` used one, `health.php`/`voice-token.php`
used another) — see `DEPLOYMENT-AUDIT-ROUND3.md` for the full finding.

**How resolution works**, in order:
1. The `MRI_CONFIG_PATH` environment variable, if your PHP-FPM setup on
   Hostinger supports setting one (check hPanel → Advanced → PHP
   Configuration). Preferred if available — no tracked file to edit.
2. Otherwise, the absolute path returned by `ai-consultant/config/config-path.php`.
   **This file is not a secret** (it holds only a path string) and is
   safe to commit/upload as-is from git — but you must edit its return
   value once after upload to point at the real location on this server.

**Required steps:**

1. **Pick a location for the real secrets file, OUTSIDE `public_html`.**
   Hostinger's account structure is typically:
   ```text
   /home/<ACCOUNT>/
   ├── config/                              ← put secrets here, e.g.
   │   └── mri-staging-secrets.php          ← /home/<ACCOUNT>/config/mri-staging-secrets.php
   └── domains/mrakibulislam.com/public_html/
       └── staging/ai-consultant/...
   ```
   Find `<ACCOUNT>` from Hostinger hPanel → Advanced → SSH Access (shows
   your home directory), or from File Manager's path bar when you
   navigate one level above `public_html`. **This value is specific to
   your account — nothing in this repo guesses it.**

2. **Create the real secrets file** at that path (via File Manager — it's
   outside `public_html` so SFTP to the account root, not into the
   staging folder). Copy the contents of `backend/config/example-secrets.php`
   and fill in real values. Set permissions to `600`.

3. **Edit `ai-consultant/config/config-path.php`** (after uploading
   it) so its `return` statement points at the file from step 2:
   ```php
   return '/home/<ACCOUNT>/config/mri-staging-secrets.php';
   ```

4. **Required keys** (validated at startup by `Config::load()` — if any
   are missing, every endpoint fails safely with a generic "Service not
   configured" to the browser and a specific `error_log()` entry
   server-side naming exactly which key is missing):
   - `openai.api_key`, `openai.model`
   - `mysql.host`, `mysql.port`, `mysql.database`, `mysql.username`, `mysql.password`
   - `email.enabled`, `email.from`, `email.to`
   - `rate_limit` (section present; specific limits optional, default to "no limit")
   - `widget.enabled`
   - `voice.enabled` — **must be `false`** for this text-only MVP
   - `cors.allowed_origins` — must include `https://staging.mrakibulislam.com`
   - `knowledge.dir` — absolute path to the folder with `facts.json` and
     `system-instructions.md`, **outside** `public_html`
     (e.g. `/home/<ACCOUNT>/mri-staging-data/knowledge`). Not a
     `Config::load()` failure if wrong, but `chat.php` then refuses every
     message with "temporarily unavailable" and `health.php` reports
     `degraded` — there is no fallback prompt.

   Optional:
   - `rate_limit.chat_per_minute_ip`, `rate_limit.lead_per_minute_ip`
     (default 3x the per-session limit)
   - `rate_limit.storage_dir` — absolute, PHP-writable, outside
     `public_html` (e.g. `/home/<ACCOUNT>/mri-staging-data/ratelimit`).
     Recommended over the default system temp folder, which other
     accounts' cleanup jobs or the host may empty.
   - `retention.conversation_days` (default 90 — the widget's consent
     text promises 90; change both together)

5. **Staging email safety:** set `email.enabled = false` until you've
   verified lead capture works end-to-end and `email.to` points at a
   staging/test inbox you actually control — not a guessed or real
   customer-facing address. While `false`, leads still save to MySQL;
   only the `mail()` call is skipped. See `backend/api/capture-lead.php`.

## 4. Database setup

Use a **staging-only database**, separate from any production database.
Do not insert real customer data into it.

```sql
CREATE DATABASE IF NOT EXISTS mri_staging;
USE mri_staging;
-- Paste the full contents of backend/migrations/001-schema.sql here
```

This creates `leads`, `conversations`, `conversation_messages`, and
`audit_logs`. Verified in `DEPLOYMENT-AUDIT-ROUND3.md` that every column
in this schema matches what `LeadStore.php`, `ConversationManager.php`,
and `AuditLog.php` actually read/write — no drift found.

**Hostinger MySQL compatibility note:** `audit_logs.details` is a `JSON`
column, which requires MySQL 5.7.8+. Hostinger's shared MySQL is
typically 8.0+, so this should be fine — confirm your specific database's
version in hPanel if the migration fails on that one column.

## 5. File upload instructions (Hostinger File Manager — no SSH assumed)

1. In hPanel, open **File Manager**, navigate to `public_html/`.
2. Create folder `staging` if it doesn't already exist (the staging
   subdomain should already point here per your setup).
3. Inside `staging/`, create `ai-consultant/` and upload the contents of
   this repo's `ai-consultant/` folder into it (widget.js, widget.css,
   widget-voice.js, widget-voice.css).
4. Inside `ai-consultant/`, create `api/` and upload this repo's
   `backend/api/*.php` files into it.
5. Inside `ai-consultant/` (next to `api/`, **not** inside it), create
   `lib/` and upload this repo's `backend/lib/*.php` **and**
   `backend/lib/.htaccess`. File Manager hides dot-files by default —
   enable "Show hidden files" to confirm `.htaccess` arrived.
5b. Inside `ai-consultant/` (next to `api/`), create `tools/` and upload
   `backend/tools/cleanup.php` **and** `backend/tools/.htaccess`.
6. Inside `ai-consultant/` (next to `api/`), create `config/` and upload
   `backend/config/config-path.php` and `backend/config/.htaccess`. Do not
   upload `example-secrets.php` into the web root.
7. **Navigate ABOVE `public_html`** (to your account root) and create:
   - `config/mri-staging-secrets.php` — create it directly in File
     Manager (it doesn't exist in git); paste in the filled-out contents
     of `example-secrets.php`; set permission 600.
   - `mri-staging-data/knowledge/` — upload this repo's
     `knowledge/facts.json` and `knowledge/system-instructions.md`.
   - `mri-staging-data/ratelimit/` — empty folder.
8. Edit `ai-consultant/config/config-path.php` to point at the secrets
   file from step 7 (see section 3, step 3), and set `knowledge.dir` and
   `rate_limit.storage_dir` in the secrets file to the folders from step 7.
9. Create the staging MySQL database and run the migration (section 4).
10. Check the deny rules work — both must return **403**, not 200:
    ```bash
    curl -s -o /dev/null -w "%{http_code}\n" https://staging.mrakibulislam.com/ai-consultant/lib/Config.php
    curl -s -o /dev/null -w "%{http_code}\n" https://staging.mrakibulislam.com/ai-consultant/config/config-path.php
    curl -s -o /dev/null -w "%{http_code}\n" https://staging.mrakibulislam.com/ai-consultant/tools/cleanup.php
    ```
    (Even without `.htaccess` these files print nothing when requested —
    they only define classes or return a value — but the deny rule keeps
    it that way if a file is ever changed.)

## 6. Permissions

```text
Files (widget.js, widget.css, *.php):     644
Directories:                              755
The real secrets file (outside webroot):  600
config-path.php (inside webroot - no secret, 644 is fine):  644
```

## 7. Environment-specific API URL

`widget.js`'s `apiBase` is a **relative** path (`/ai-consultant/api`) by
design — it resolves against whatever domain actually serves the page, so
the same file works unmodified on staging and (later) production, as
long as `/ai-consultant/api/` exists at that same relative location on
each domain's document root. No per-environment edit to `widget.js` is
needed for a normal same-origin deployment.

If you need to test the widget from a page on a *different* origin than
the one serving the API (e.g., a bare local HTML file pointed at the
staging API), set an override **before** loading `widget.js`:
```html
<script>window.MRI_WIDGET_CONFIG = { apiBase: 'https://staging.mrakibulislam.com/ai-consultant/api' };</script>
<script defer src="https://staging.mrakibulislam.com/ai-consultant/widget.js"></script>
```

## 8. CORS settings

All four endpoints (`chat.php`, `capture-lead.php`, `health.php`,
`voice-token.php`) now go through one shared allowlist check
(`backend/lib/Cors.php`) instead of each hardcoding the production
origin. Set in your real secrets file:

```php
'cors' => [
    'allowed_origins' => [
        'https://staging.mrakibulislam.com',
        // add 'https://mrakibulislam.com' only once you deliberately
        // promote this config to a production secrets file — don't trust
        // both origins from the same staging config by default.
    ],
],
```

No wildcard origin is ever sent. `OPTIONS` preflight requests are
answered by `Cors::handle()` before any other endpoint logic runs.

## 9. Text-only configuration (voice disabled)

- `config['voice']['enabled'] = false` — `voice-token.php` checks this
  before anything else voice-related and returns HTTP 403 if false, so no
  Realtime API call or token issuance can happen regardless of what else
  is misconfigured.
- `widget.js` has zero references to voice, microphone, or the Realtime
  API — confirmed by direct source inspection, not assumed (see
  `DEPLOYMENT-AUDIT-ROUND3.md` #11). No voice JS loads from the text
  widget; `widget-voice.js`/`widget-voice.css` are uploaded but inert
  unless something else explicitly includes them (nothing does).
- No microphone permission prompt can appear, because nothing requests
  `getUserMedia` from the text widget's code path.

## 10. Email notification configuration

See section 3, step 5. `EmailNotifier.php` uses PHP's built-in `mail()` —
**not SMTP**; there is no `smtp_host`/`smtp_port`/etc. to configure (an
earlier version of this guide listed SMTP settings that no code ever
read — corrected). Lead persistence to MySQL never depends on email
succeeding or even being attempted.

## 11. Health endpoint testing

```bash
curl -s https://staging.mrakibulislam.com/ai-consultant/api/health.php
# Expect: {"status":"ok","timestamp":"..."}
```

This endpoint deliberately does **not** call the OpenAI API (it used to —
that was a real bug: the widget calls this on every page load, so every
visitor was triggering a live, billed OpenAI request for nothing). It now
only checks: config loaded with required keys present, and a cheap
`SELECT 1` against MySQL, plus that the knowledge files load from
`knowledge.dir` (local file reads). `"status":"degraded"` means MySQL is
unreachable, the knowledge files are missing/invalid/inside the web root,
or the OpenAI key is empty in config — check `error_log` for
specifics (never exposed in the response body itself).

## 12. Functional testing (widget, standalone on staging)

Per the staging restriction in section 1, test the widget on its own
page on staging first — do not add it to production `index.html` yet.
Create a throwaway test page at `public_html/staging/test.html`:
```html
<!doctype html><html><body>
<link rel="stylesheet" href="/ai-consultant/widget.css">
<script defer src="/ai-consultant/widget.js"></script>
</body></html>
```
Then open `https://staging.mrakibulislam.com/test.html` and:
1. Confirm the launcher button appears, no console errors.
2. Confirm the "Save this conversation" box is **unticked** and its
   explanation is readable before anything is sent.
3. With the box unticked: ask "What services do you offer?", then "Which
   of those fits a Shopify store?" — expect a context-aware second reply
   (history sent from the page). Then confirm in phpMyAdmin that
   `conversations` and `conversation_messages` are still **empty**.
4. Tick the box, send two messages, reload the page, send a third —
   expect the reply to follow on, and rows in both tables with
   `consent_to_store = 1`.
5. Untick the box — expect "Saving turned off…" and both tables' rows
   for that conversation gone.
6. Ask "What's the pricing?" — expect published ranges with the
   "not a quote" caveat.
7. Ask something timeline-related (e.g. "how long would a Shopify build
   take?") — expect it to defer to a discovery call, NOT cite "3 to 10
   weeks" (that figure is explicitly marked not-approved-for-AI-use in
   `knowledge/facts.json`; `KnowledgeLoader.php` filters it out).
8. Submit a test lead through whatever lead-capture UI exists; confirm a
   row appears in the staging `leads` table (`email.enabled=false` means
   no real email gets sent while testing).

Delete `test.html` once done (see section 17, Cleanup).

## 13. Security testing

```bash
# Oversized request (over 48 KB) → expect 413
curl -s -o /dev/null -w "%{http_code}\n" -X POST \
  -d "$(python3 -c "print('x'*50000)")" \
  https://staging.mrakibulislam.com/ai-consultant/api/chat.php

# Rate limit across cookieless requests (no cookie jar = new session each time).
# With chat_per_minute=10 and chat_per_minute_ip=30, expect 429 to start
# appearing after ~30 requests within a minute, even though no single
# session ever reaches 10:
for i in $(seq 1 35); do curl -s -o /dev/null -w "%{http_code} " -X POST \
  -H "Content-Type: application/json" -d '{"message":"hi there","consent_to_store":false}' \
  https://staging.mrakibulislam.com/ai-consultant/api/chat.php; done; echo
# (Each 200 response is a real OpenAI call — this costs ~30 small requests.)

# Malformed JSON → expect 400
curl -s -X POST -d '{not valid json' \
  https://staging.mrakibulislam.com/ai-consultant/api/chat.php

# Wrong method → expect 405
curl -s -o /dev/null -w "%{http_code}\n" \
  https://staging.mrakibulislam.com/ai-consultant/api/chat.php

# CORS from a disallowed origin → response should carry NO
# Access-Control-Allow-Origin header (check with -i)
curl -s -i -H "Origin: https://evil.example.com" \
  https://staging.mrakibulislam.com/ai-consultant/api/health.php | grep -i access-control
```

## 14. Troubleshooting

**"Service not configured"**
- Cause: `Config::load()` couldn't find/read the secrets file, or a
  required key is missing.
- Fix: check PHP error log for the specific missing key or path (never
  shown in the HTTP response itself); verify `config-path.php`'s return
  value matches where you actually created the secrets file; verify 600
  permissions didn't lock out the PHP process's own user (should be fine
  under standard Hostinger shared-hosting PHP execution).

**"Database error"**
- Fix: check `mysql.*` values in the secrets file; confirm the staging
  database exists and the Hostinger MySQL user has access to it from the
  web server (usually `localhost` works on shared hosting).

**CORS errors in browser console**
- Fix: confirm `https://staging.mrakibulislam.com` (exact scheme+host, no
  trailing slash) is listed in `cors.allowed_origins`.

**Leads not emailing**
- Expected while `email.enabled=false`. Lead data is never lost either
  way — query the `leads` table directly. Once you flip it to `true`,
  check error_log for "EmailNotifier: Failed to send..." if still silent.

**Widget doesn't appear**
- Verify `widget.css`/`widget.js` paths resolve (open them directly in a
  browser — should return CSS/JS, not a 404).

## 15. Rollback

Staging is isolated from production by construction (separate subdomain,
separate document root, separate database, separate config file) — there
is nothing to roll back on the production site because nothing there was
touched. To roll back staging itself: delete/replace the uploaded
`ai-consultant/` folder under `public_html/staging/`, and/or drop the
`mri_staging` database. No DNS or production config is ever touched by
this guide.

## 16. Testing

**Already run locally (latest run 2026-12-11)** with the official PHP 8.3.37 Windows
build (same version as staging; zip SHA-256 checked against windows.php.net):

| Check | Result |
|---|---|
| `php -l` on all 23 PHP files in `backend/` and `tests/` | 0 syntax errors |
| `tests/unit-tests.php` | 77 PASSED, 0 FAILED, 2 NOT RUN (unreadable-file test needs Linux; `cleanup.php` success run needs MySQL) |
| Lead-consent regression tests validity | Against a scratch copy with the old `(bool)` cast and no type check, 21 of them fail; against the real code they pass |
| Locking test validity | With `flock()` removed in a scratch copy, 40 of 40 concurrent requests got through (limit 10); with it, exactly 10 |
| `tests/test-executable.php` | 94 passed, 0 failed |
| `tests/test-conversation.php` | all passed |
| `node --check ai-consultant/widget.js` | OK |
| Endpoints via PHP's built-in server, placeholder config, no database | 405 for GET; staging origin allowed, other origins get no CORS header; 413 for 50 KB; 400 bad JSON; 422 wrong types; voice-token 403; lead with consent `"false"`, `"true"`, `1` or `false` -> 422 and with array/object/number fields -> 422 (no TypeError); consent `true` passes validation; `tools/cleanup.php` over the web -> 404; generic 500 when DB down; health `degraded`; IP limit returned 429 after 5 cookieless requests |

Not covered locally: anything needing MySQL, OpenAI or the Hostinger
server (see "Only on Hostinger" below).

Re-run on Hostinger to confirm the server's own PHP build. Use SSH (hPanel → Advanced → SSH Access), from a full copy of the repo
placed **outside** `public_html` (`/home/<ACCOUNT>/mri-staging-data/repo/`):

```bash
cd ~/mri-staging-data/repo
php -v                                   # expect 8.3.x
php -m | grep -i -E "pdo_sqlite|sqlite"  # unit tests' DB part needs pdo_sqlite

# 1. Syntax check: every PHP file must print "No syntax errors detected"
find backend tests -name "*.php" -print0 | xargs -0 -n1 php -l

# 2. Behavioural unit tests (in-memory SQLite + fake AI; no MySQL, no OpenAI, no real data)
php tests/unit-tests.php

# 3. Older source-shape checks (inspect code text; NOT behaviour)
php tests/test-executable.php
php tests/test-conversation.php
```

`tests/unit-tests.php` prints PASSED / FAILED / NOT RUN per test and exits
non-zero on any failure. It covers: consent false stores nothing; consent
true stores; no history read without consent; latest 10 in order; invalid
roles rejected; forget deletes; retention cleanup; knowledge missing,
invalid, unreadable, relative, inside vs outside the web root; approved
pricing included; unapproved pricing, timelines and case-study figures
excluded; rate limiting across separate sessions; `X-Forwarded-For`
ignored; file locking with 8 concurrent processes. A test whose
requirement is missing (e.g. `pdo_sqlite`, `proc_open`, or running as
root for the unreadable-file test) shows **NOT RUN**, never PASSED.

If SSH isn't available on your plan, run the same commands on any
computer with PHP 8.3 CLI; nothing in these tests needs Hostinger.

**Only on Hostinger (live, after upload):** section 11 (health), section 12
(widget, consent, multi-turn, pricing, timelines, leads), section 13
(security, CORS, rate limit over HTTP), the `.htaccess` 403 check in
section 5 step 10, and the cron cleanup proof in "Scheduled cleanup"
(needs the staging MySQL database).

## Privacy and consent — what is stored, when, for how long

| Data | When | Where | Kept for |
|---|---|---|---|
| Chat messages and replies | **Only** if the visitor ticks "Save this conversation" (unticked by default) | `conversation_messages` (MySQL) | Deleted 90 days after the last message (`retention.conversation_days`), or **immediately** when the visitor unticks the box |
| Conversation record | Same as above, created on the first stored message | `conversations`, `consent_to_store = 1` | Same as above |
| Chat without consent | Never stored. The page keeps the conversation in browser memory and sends the last 10 turns with each message; the server uses them for that one reply and discards them | — | Lost when the page closes |
| Consent choice | When ticked | Browser `sessionStorage` (this tab only) | Until the tab closes |
| Conversation link | When consent is given | PHP session (server-side session file, keyed by the session cookie) | PHP session lifetime |
| Audit log, per request: **IP address, PHP session identifier, action (e.g. chat or lead), message length, consent status, time**. Never message text. A lead's email appears only as a SHA-256 hash (the lead itself, with the plain email, is in `leads`) | Every chat request and lead submission, consent or not | `audit_logs` | Deleted after 30 days (`retention.audit_days`) |
| Rate-limit counters: hashed IP + timestamps | Every chat/lead request | `rate_limit.storage_dir` files | Overwritten; entries older than 60 s ignored and dropped on the next write |
| Leads (name, email, company, problem) | Only when the visitor submits the lead form with its consent box | `leads` | `retention.lead_months` (12) — cleanup function exists but is not scheduled yet |
| Messages sent to OpenAI | Every chat request (message + up to 10 prior turns + system prompt) | OpenAI API | Per OpenAI's API data policy, outside this app's control |

**How retention runs:** primarily by the daily cron job below, which
doesn't depend on visitors. As a fallback, `chat.php` also runs the same
cleanup at most once an hour while chats are happening, so a stopped or
misconfigured cron job is partly covered — but not on a site with no chat
traffic. Lead retention (`retention.lead_months`) is **not** scheduled
yet; the cron script deliberately does not touch leads.

**Visitor-facing text:** the consent box and its "What is recorded?"
section in `widget.js` state "90 days" and "30 days" and list the audit
log fields. If you change `retention.conversation_days`,
`retention.audit_days`, or what the audit log records, change that text
too. Your site's privacy policy should say the same things; that page is
outside this repo.

## Scheduled cleanup (cron)

`tools/cleanup.php` deletes conversations older than
`retention.conversation_days` (90) and audit-log rows older than
`retention.audit_days` (30). It only runs from the PHP command line (a
web request gets a bare 404), prints one line of counts and no personal
data, and exits 1 if configuration, the database or a delete failed.

**Values you must get from Hostinger** (nothing here is guessed):
- the absolute path of `cleanup.php`:
  `/home/<ACCOUNT>/domains/<DOMAIN-FOLDER>/public_html/staging/ai-consultant/tools/cleanup.php`
  (`<ACCOUNT>` and `<DOMAIN-FOLDER>` as in section 3 / File Manager's path bar)
- the PHP command the cron form expects. In hPanel → Advanced → Cron
  Jobs, if there is a "PHP" job type, choose it, select PHP 8.3, and enter
  the script path. If only a custom command is offered, use the PHP
  binary Hostinger shows in that form's example (over SSH, `which php`
  prints one), e.g. `<PHP-BINARY> <script path>`.

**Setup:**
1. hPanel → Advanced → Cron Jobs → create a job running `cleanup.php`
   (above) **once a day** (e.g. 03:15 — minute 15, hour 3, every day).
   Enable the option to email the output if hPanel offers it.
2. Prove it works before relying on it (staging database only). In
   phpMyAdmin run:
   ```sql
   INSERT INTO audit_logs (action, created_at) VALUES ('cleanup-test', '2000-01-01 00:00:00');
   ```
   Run the job once (hPanel "Run now" if available, or set the schedule to
   the next minute, then put it back to daily). Then:
   ```sql
   SELECT COUNT(*) FROM audit_logs WHERE action = 'cleanup-test';   -- expect 0
   ```
   The job output should read `cleanup ok: conversations deleted=…, audit_logs deleted=…`.
   If you have SSH, `php <script path>` does the same and shows errors
   directly (expect `cleanup ok`, exit code 0).
3. If the row survives, check `error_log` for `cleanup.php config error`
   or `MySQL error`. Common causes: the cron PHP version lacks `pdo_mysql`,
   or the secrets file isn't readable by the cron user.

Verify the web guard too: `curl -s -o /dev/null -w "%{http_code}\n"
https://staging.mrakibulislam.com/ai-consultant/tools/cleanup.php` must
print 403 (the `.htaccess`) or 404 — never 200 with cleanup output.

## 18. Rate limiting on shared hosting

`RateLimiter.php` enforces two independent 60-second windows on every
request: per PHP session (`chat_per_minute`) **and** per client IP
(`chat_per_minute_ip`, default 3x). The earlier version only checked the
IP after the session limit was hit, so a client that dropped cookies
(a new session each request) bypassed it entirely; the unit tests cover
this case.

Limitations:
- **Client IP is `REMOTE_ADDR` only.** `X-Forwarded-For` is never trusted.
  If a CDN or proxy (e.g. Hostinger CDN or Cloudflare) is enabled in front
  of staging, `REMOTE_ADDR` may be the proxy's address, and all visitors
  would share one IP bucket. Check by comparing `REMOTE_ADDR` in a test
  log with your own IP; if they differ, keep the CDN off for this
  subdomain or raise `chat_per_minute_ip`.
- **Shared networks** (offices, mobile carriers) share one IP bucket; the
  3x default is a compromise.
- **Fails open** if the storage folder can't be created or locked (logged
  to `error_log`), so the site keeps working.
- File-based: one small file per IP and action. Old files are not swept;
  they're tiny, but empty `rate_limit.storage_dir` occasionally.

## 17. Cleanup of temporary diagnostic files

Before considering staging "done": delete `test.html` (section 12) and
any ad-hoc debug scripts you created directly on the server (not tracked
in git) once testing is complete. Do not leave diagnostic endpoints that
expose config state, phpinfo(), or verbose errors reachable publicly.

## Knowledge Approval Status (read before enabling pricing/timeline answers)

`knowledge/facts.json` marks itself:
```json
"_meta": { "status": "DRAFT - pending owner approval before any production use" }
```
- **Pricing:** marked `"...Approved for AI disclosure by owner 2026-11-20..."` → AI may disclose ranges with caveats.
- **Timelines:** marked `"PUBLISHED ON SITE BUT NOT YET APPROVED FOR AI USE..."` → `KnowledgeLoader.php` excludes these from the system prompt; the AI defers timeline questions to a discovery call instead.
- **Case-study figures** (e.g. "85% average sales lift"): not included in the prompt at all, and the prompt tells the assistant not to quote figures, because "Confirm which case-study figures may be quoted" is still pending.
- Approval is read with a strict rule (`KnowledgeLoader::is_approved_for_ai`): the status must say "approved for AI" and must not say "not approved" / "not yet approved". A plain substring check would have treated "NOT YET APPROVED" as approved.

Resolve `facts.json`'s `owner_confirmations_needed` list before promoting
any of this to production use; `KnowledgeLoader.php` reads the status
strings at runtime, so updating the JSON after sign-off needs no code
change.

## Future Enhancements (explicitly out of scope here)

- Voice mode (Phase 4) — code exists, fully dormant, not touched this round
- Integrating the widget into production `mri/index.html` — separate, owner-approved task
- Advanced analytics, A/B testing, custom knowledge-base UI

---

**Last updated:** Nov 29, 2026 — Round 4 (consent model, knowledge outside web root, rate limiting, corrected folder layout)
**MVP version:** Text-only (voice disabled)
