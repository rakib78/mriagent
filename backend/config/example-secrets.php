<?php
/**
 * example-secrets.php
 *
 * EXAMPLE ONLY - placeholders, not real values. Never track the real
 * secrets.php in git (backend/.gitignore already excludes it).
 *
 * Setup:
 * 1. Copy this file to the path returned by backend/config/config-path.php
 *    (by default, backend/config/secrets.php for local dev; on Hostinger,
 *    edit config-path.php to point somewhere OUTSIDE public_html first).
 * 2. Fill in real values.
 * 3. chmod 600 on the real file once uploaded.
 *
 * Every key below is actually read by the application - this list is
 * kept in sync with backend/lib/Config.php's $required validation and
 * with what each class (OpenAIClient, EmailNotifier, RateLimiter,
 * Cors, chat.php/capture-lead.php) actually consumes. Do not add keys
 * here that nothing reads.
 *
 * NOTE: email delivery uses PHP's built-in mail(), not SMTP - there is
 * no smtp_host/smtp_port/etc because EmailNotifier.php never implemented
 * SMTP. An earlier version of this file listed SMTP keys that no code
 * ever read; that mismatch is why this file was rewritten.
 */

return [
    'openai' => [
        'api_key' => 'sk-REPLACE-WITH-REAL-KEY',
        'model' => 'gpt-4o-mini',
        'max_tokens' => 500,
        'temperature' => 0.7,
    ],
    'mysql' => [
        'host' => 'localhost',
        'port' => 3306,
        'database' => 'REPLACE-WITH-DB-NAME',
        'username' => 'REPLACE-WITH-DB-USER',
        'password' => 'REPLACE-WITH-DB-PASSWORD',
    ],
    'email' => [
        // SAFETY GATE for staging: set to false while testing lead capture
        // so no mail() call is ever attempted, regardless of from/to below.
        // Leads still save to the database either way - only the
        // notification/confirmation emails are skipped. Flip to true only
        // once 'to' below is a real address you intend to receive at.
        'enabled' => false,
        // Used by EmailNotifier.php via PHP mail(). On staging, point
        // 'to' at a staging/test inbox - NOT a real customer-facing one -
        // until you deliberately promote this config to production.
        'from' => 'noreply@mrakibulislam.com',
        'to' => 'REPLACE-WITH-STAGING-TEST-INBOX@example.com',
    ],
    'rate_limit' => [
        // Per PHP session, per 60 seconds:
        'chat_per_minute' => 10,
        'lead_per_minute' => 2,
        // Per client IP (REMOTE_ADDR only), per 60 seconds. Optional;
        // defaults to 3x the session limit if omitted.
        'chat_per_minute_ip' => 30,
        'lead_per_minute_ip' => 5,
        // Optional: where IP counters are kept. Must be writable by PHP and
        // OUTSIDE public_html. Defaults to the system temp dir if omitted.
        // 'storage_dir' => '/home/REPLACE-ACCOUNT/mri-staging-data/ratelimit',
    ],
    'knowledge' => [
        // REQUIRED. Absolute path to the folder holding facts.json and
        // system-instructions.md. Must be OUTSIDE public_html: chat.php
        // refuses to answer if it's missing, unreadable, relative, or
        // inside the web root.
        'dir' => '/home/REPLACE-ACCOUNT/mri-staging-data/knowledge',
    ],
    'retention' => [
        'lead_months' => 12,
        // Stored conversations (consent given) are deleted this many days
        // after their last message. Must match the 90 days the widget's
        // consent text states.
        'conversation_days' => 90,
        // Audit-log rows (IP, time, action, message length - no message
        // text) are deleted after this many days. Must match the 30 days
        // the widget's consent text states.
        'audit_days' => 30,
    ],
    'widget' => [
        'enabled' => true,
    ],
    'voice' => [
        // Text-only MVP: must stay false. voice-token.php refuses to
        // issue tokens when this is false, regardless of anything else.
        'enabled' => false,
        'max_session_minutes' => 30,
        'max_concurrent_sessions' => 10,
        'budget_per_day_cents' => 10000,
        'warn_at_minutes' => 20,
        'model' => 'gpt-4o-realtime-preview',
    ],
    'cors' => [
        // Exact origins only - no wildcards, no partial matches.
        // Add BOTH during the staging period if you need to test from
        // both; remove the one you're not using once settled.
        'allowed_origins' => [
            'https://staging.mrakibulislam.com',
            // 'https://mrakibulislam.com', // uncomment only for production config
        ],
    ],
];
?>
