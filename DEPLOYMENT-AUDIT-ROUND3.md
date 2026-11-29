# Deployment Audit — Round 3 (Staging Readiness)

Date: 2026-11-29 · Repo: `rakib78/mriagent` · Branch: `feature/text-only-mvp-staging`
Scope: find every mismatch between actual code/paths and what the docs or
other code assumed, before producing a staging package for
`https://staging.mrakibulislam.com` (document root `/public_html/staging`).

This is a companion to `FIXES-REQUIRED.md` (which logs Round 1/2 history).
This file covers only what Round 3 found and fixed.

## Mismatches found

| # | Where | Mismatch | Fix |
|---|---|---|---|
| 1 | `chat.php`, `capture-lead.php` vs `health.php`, `voice-token.php` | Two different config paths in active use at once: `./config/secrets.php` (Round 2) vs the original `../../../config/secrets.php` (never updated in health.php/voice-token.php) | Single `Config::load()` (`backend/lib/Config.php`) used by all four endpoints; actual path controlled by one non-secret file, `backend/config/config-path.php` |
| 2 | `example-secrets.php` | Listed `smtp_host`/`smtp_port`/`smtp_user`/`smtp_pass` keys that `EmailNotifier.php` never reads (it uses PHP `mail()`, not SMTP) | Rewrote to only list keys the code actually consumes; added `email.enabled` staging safety gate |
| 3 | `chat.php`/`capture-lead.php`/`voice-token.php` | Each hardcoded `Access-Control-Allow-Origin: https://mrakibulislam.com` — staging origin was never trusted, and adding it meant editing 3 files by hand | New `backend/lib/Cors.php`, allowlist-driven from `config['cors']['allowed_origins']`, used identically by all four endpoints |
| 4 | `health.php` | Called `OpenAIClient::health_check()` (a real `api.openai.com` request) on every call — and `widget.js` calls `/health.php` on every page load, so every visitor triggered a live OpenAI API call for free | Rewrote `health.php`: checks config presence + a cheap `SELECT 1` against MySQL only; no outbound OpenAI call |
| 5 | `RateLimiter.php` | Called `session_start()` unconditionally; every caller already calls it first — double-start emits a PHP notice under PHP 8.3 | Guarded with `session_status() === PHP_SESSION_NONE` |
| 6 | `chat.php` (found during Round 2, still relevant to staging) | Was ignoring the widget's client-generated `session_id`, using PHP's native session cookie instead | Already fixed in Round 2 — re-verified still correct in Round 3; now also validated under the Config/Cors refactor |
| 7 | `ai-consultant/INTEGRATION.md` | Said "lead capture: not in this phase" and "conversations: lost on reload" — both now false, and the doc tells the reader to edit the live `mri/index.html` directly, which this task explicitly forbids for staging | Corrected the stale claims; added an explicit staging-only note redirecting integration-into-production to a separate approved task |
| 8 | `DEPLOYMENT.md` vs `DEPLOYMENT-HOSTINGER.md` | Two deployment guides existed with contradictory instructions (`DEPLOYMENT.md` references "65 tests" and a since-resolved SMTP blocker from the unrelated `mri` repo) | `DEPLOYMENT.md` now carries a one-line pointer marking `DEPLOYMENT-HOSTINGER.md` as the sole authoritative guide; not deleted (historical record) |
| 9 | `backend/migrations/001-schema.sql` vs PHP queries | Checked every column `LeadStore.php`, `ConversationManager.php`, `AuditLog.php` read/write against the schema | No mismatch found — `leads`, `conversations`, `conversation_messages`, `audit_logs` columns match their respective PHP queries exactly. `conversations.session_id` is `UNIQUE`, which MySQL requires for it to be an FK target from `conversation_messages` — correctly declared. |
| 10 | `widget.js` | `CONFIG.domain` was defined but never read anywhere (dead code); `apiBase` is relative (not hardcoded to production — this part was already correct) | Removed dead `domain` key; added an explicit, documented `window.MRI_WIDGET_CONFIG` override point for a test harness that needs a different API host than the page origin |
| 11 | `voice-token.php`, `widget-voice.js` | Confirmed voice stays fully dormant: `widget.js` has zero references to voice/microphone/Realtime; `voice-token.php` refuses to issue a token whenever `config['voice']['enabled']` is false, checked before any Realtime API call or rate-limit/session bookkeeping | No change needed beyond the config-loading fix; documented explicitly in this audit so it's verified, not assumed |
| 12 | Lead notification on staging | Risk of emailing a real/misconfigured address while testing lead capture | Added `config['email']['enabled']` gate (default `false` in the example) — `capture-lead.php` skips the `mail()` call entirely when it's false; the lead still saves to MySQL either way |

## What was NOT changed and why

- **`backend/migrations/001-schema.sql`** — no changes; already consistent with the PHP that reads/writes it (see #9). `audit_logs.details JSON` requires MySQL 5.7.8+; flagged as a check item in the deployment guide rather than assumed.
- **`PHASE*-*.md`, `AUDIT.md`, `STAGING-DEPLOYMENT-REPORT.md`** — left untouched. `AUDIT.md` is a *different* audit, of the `rakib78/mri` website repo (an exposed SMTP password finding) — unrelated to this repo's deployment paths; overwriting it would destroy a real, separate finding. The `PHASE*` files are historical phase sign-offs, not deployment instructions; not in scope for correction, not deleted per the "don't delete without a clear technical reason" rule.
- **A separate admin-only detailed health/diagnostic endpoint** — the task suggested this as optional ("if necessary"). Not built in this round: the minimal public `health.php` fix (removing the live OpenAI call) addresses the actual problem found; a second authenticated endpoint adds its own auth-security surface that would need its own review, better scoped as a deliberate follow-up if actually needed.

## Honest limitation (carried forward from Round 2)

No `php` binary and no running Docker daemon are available in this dev
environment (confirmed again this round). `php -l` has not been run on any
file in this audit. All verification is manual line-by-line review plus a
basic brace/paren balance script (which has no understanding of PHP string
or regex escaping, so it only catches gross structural errors). **Run `php
-l` on every file in `backend/` before trusting this on a real server** —
see the Testing section of `DEPLOYMENT-HOSTINGER.md` for the exact command.
