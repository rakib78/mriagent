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

Upload exactly this, preserving structure, into `/public_html/staging/`:

```text
public_html/staging/
└── ai-consultant/
    ├── widget.js
    ├── widget.css
    ├── widget-voice.js          (dormant — not referenced by widget.js; left in place, not deleted)
    ├── widget-voice.css         (dormant, same reason)
    └── api/
        ├── chat.php             → POST https://staging.mrakibulislam.com/ai-consultant/api/chat.php
        ├── capture-lead.php     → POST https://staging.mrakibulislam.com/ai-consultant/api/capture-lead.php
        ├── health.php           → GET  https://staging.mrakibulislam.com/ai-consultant/api/health.php
        ├── voice-token.php      (dormant — returns 403 while voice.enabled=false)
        ├── lib/
        │   ├── Config.php              (NEW — single config loader, all endpoints use this)
        │   ├── Cors.php                (NEW — single CORS allowlist handler, all endpoints use this)
        │   ├── OpenAIClient.php
        │   ├── ConversationManager.php
        │   ├── KnowledgeLoader.php
        │   ├── LeadStore.php
        │   ├── EmailNotifier.php
        │   ├── RateLimiter.php
        │   └── AuditLog.php
        └── config/
            └── config-path.php         (NOT a secret — a path string; see section 3)
```

`knowledge/` (facts.json, system-instructions.md) and `migrations/`
(001-schema.sql) are not web-servable and don't need to be under
`public_html` at all — see section 2 and 4. If you prefer to keep them
alongside the code for simplicity, `ai-consultant/knowledge/` and
`ai-consultant/migrations/` work too; `KnowledgeLoader.php` resolves its
own path relative to itself either way (`__DIR__ . '/../../knowledge'`).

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
→ deployed as `ai-consultant/api/lib/Config.php`). This replaced four
endpoints that had drifted onto two different, incompatible config paths
(`chat.php`/`capture-lead.php` used one, `health.php`/`voice-token.php`
used another) — see `DEPLOYMENT-AUDIT-ROUND3.md` for the full finding.

**How resolution works**, in order:
1. The `MRI_CONFIG_PATH` environment variable, if your PHP-FPM setup on
   Hostinger supports setting one (check hPanel → Advanced → PHP
   Configuration). Preferred if available — no tracked file to edit.
2. Otherwise, the absolute path returned by `ai-consultant/api/config/config-path.php`.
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

3. **Edit `ai-consultant/api/config/config-path.php`** (after uploading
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
5. Inside `api/`, create `lib/` and upload this repo's `backend/lib/*.php`
   files into it.
6. Inside `api/`, create `config/` and upload `backend/config/config-path.php`
   (and optionally `example-secrets.php` for reference — never the real
   secrets file, which doesn't exist in git).
7. **Navigate ABOVE `public_html`** (to your account root) and create
   `config/mri-staging-secrets.php` there directly in File Manager — do
   not upload it from git, since it doesn't exist in git. Paste in the
   filled-out contents of `example-secrets.php`.
8. Edit `ai-consultant/api/config/config-path.php` to point at the file
   from step 7 (see section 3, step 3).
9. Create the staging MySQL database and run the migration (section 4).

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
`SELECT 1` against MySQL. `"status":"degraded"` means MySQL is
unreachable or the OpenAI key is empty in config — check `error_log` for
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
2. Open chat, ask "What services do you offer?" — expect a grounded reply
   referencing Shopify/Zendesk/HubSpot/AI automation, no vendor branding.
3. Follow up "What's the pricing?" — expect the assistant to recall this
   is a continuation of the same conversation (multi-turn context).
4. Ask something timeline-related (e.g. "how long would a Shopify build
   take?") — expect it to defer to a discovery call, NOT cite "3 to 10
   weeks" (that figure is explicitly marked not-approved-for-AI-use in
   `knowledge/facts.json`; `KnowledgeLoader.php` filters it out).
5. Submit a test lead through whatever lead-capture UI exists; confirm a
   row appears in the staging `leads` table (`email.enabled=false` means
   no real email gets sent while testing).

Delete `test.html` once done (see section 17, Cleanup).

## 13. Security testing

```bash
# Oversized request → expect 413
curl -s -o /dev/null -w "%{http_code}\n" -X POST \
  -d "$(python3 -c "print('x'*6000)")" \
  https://staging.mrakibulislam.com/ai-consultant/api/chat.php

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

## 16. Testing — what's actually been run vs not

**Honest limitation:** this development environment has no `php` binary
and no running Docker daemon, so **no automated test below has actually
been executed by any tool in this conversation.** Everything marked
"implemented" was verified by manual, line-by-line source review only —
not by running it. Run these for real on the staging server (or any box
with PHP 8.3) before trusting this package:

```bash
# PHP syntax check — every file
find backend -name "*.php" -exec php -l {} \;

# Structural test suite (checks code presence/shape, not live behavior)
php tests/test-executable.php
```

| Area | Status |
|---|---|
| PHP syntax (`php -l`) | **NOT RUN** — no PHP available here; run on staging/any PHP 8.3 box |
| `tests/test-executable.php` structural checks | **NOT RUN** — written and manually reviewed, not executed |
| Config loading via `Config::load()` | **NOT RUN** — requires real PHP + a real/fake secrets file |
| Knowledge base loads (facts.json + system-instructions.md) | **NOT RUN** (behaviorally) — JSON validity checked with Python, PHP loading path not executed |
| Multi-turn conversation via live OpenAI | **NOT RUN** — requires a real API key |
| Pricing / timeline-approval responses | **NOT RUN** — requires a live OpenAI call |
| Lead storage + email gate | **NOT RUN** — requires MySQL |
| Rate limiting under concurrent requests | **NOT RUN** — requires a live PHP server; also see section 18 limitation |
| CORS allowlist behavior | **NOT RUN** — requires a live PHP server |
| Health endpoint (no live OpenAI call) | **NOT RUN** (live) — confirmed by reading the code that no OpenAI call is made |

Do not report any of the above as "passed" until you've actually run it.

## 17. Cleanup of temporary diagnostic files

Before considering staging "done": delete `test.html` (section 12) and
any ad-hoc debug scripts you created directly on the server (not tracked
in git) once testing is complete. Do not leave diagnostic endpoints that
expose config state, phpinfo(), or verbose errors reachable publicly.

## 18. Known limitation — rate limiting on shared hosting

`RateLimiter.php` uses PHP sessions plus a file-based per-IP fallback in
`sys_get_temp_dir()`. This works for a single-visitor MVP load but has
two shared-hosting caveats, documented rather than silently assumed away:
- The temp directory can be cleared by the host at any time, resetting
  counters early (fails open, not closed — acceptable for an MVP).
- No file locking is used, so under genuinely concurrent requests from
  the same IP there's a small race window where the count could
  under-count by one or two requests. Not a security-critical gap for a
  rate limiter whose purpose is abuse-dampening, not a hard quota, but
  don't rely on it as an exact limit.

## Knowledge Approval Status (read before enabling pricing/timeline answers)

`knowledge/facts.json` marks itself:
```json
"_meta": { "status": "DRAFT - pending owner approval before any production use" }
```
- **Pricing:** marked `"...Approved for AI disclosure by owner 2026-11-20..."` → AI may disclose ranges with caveats.
- **Timelines:** marked `"PUBLISHED ON SITE BUT NOT YET APPROVED FOR AI USE..."` → `KnowledgeLoader.php` excludes these from the system prompt; the AI defers timeline questions to a discovery call instead.
- **Case-study figures** (e.g. "85% average sales lift"): may be cited only as "published on the site for a specific engagement," never as a guarantee.

Resolve `facts.json`'s `owner_confirmations_needed` list before promoting
any of this to production use; `KnowledgeLoader.php` reads the status
strings at runtime, so updating the JSON after sign-off needs no code
change.

## Future Enhancements (explicitly out of scope here)

- Voice mode (Phase 4) — code exists, fully dormant, not touched this round
- Integrating the widget into production `mri/index.html` — separate, owner-approved task
- Advanced analytics, A/B testing, custom knowledge-base UI

---

**Last updated:** Nov 29, 2026 — Round 3 (staging architecture + config/CORS consolidation)
**MVP version:** Text-only (voice disabled)
