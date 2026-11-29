<?php
/**
 * config-path.php
 *
 * NOT a secret. This file holds only a PATH STRING, never credentials.
 * It is safe to commit to git.
 *
 * It tells Config::load() (backend/lib/Config.php) where to find the
 * real secrets.php on THIS specific server. Every API endpoint reads
 * config through Config::load(), so this is the ONLY file you need to
 * edit after uploading to a new environment - fixing this once keeps
 * every endpoint consistent (this repeated inconsistency was the root
 * cause of the config-path bugs found in earlier review rounds).
 *
 * ── Local development ──
 * The default below ('../secrets.php', i.e. backend/config/secrets.php)
 * works for local testing. backend/.gitignore excludes that file.
 *
 * ── Hostinger staging/production ──
 * Change the return value to an ABSOLUTE path OUTSIDE public_html, e.g.:
 *   return '/home/u123456789/config/mri-staging-secrets.php';
 * Get the '/home/u123456789/' part from Hostinger hPanel > Advanced >
 * SSH Access (it shows your account's home directory), or from File
 * Manager's address bar when you navigate above public_html.
 *
 * Prefer the MRI_CONFIG_PATH environment variable instead if your
 * hosting plan supports setting PHP env vars (Config::load() checks
 * that first and ignores this file if it's set) - that way you never
 * need to edit a tracked file per environment.
 */

return __DIR__ . '/secrets.php';
?>
