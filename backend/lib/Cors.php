<?php
/**
 * Cors.php
 *
 * Shared CORS handling so every endpoint enforces the same allowlist
 * instead of each hardcoding 'Access-Control-Allow-Origin: https://mrakibulislam.com'
 * (which broke staging - the production origin was trusted automatically
 * but staging.mrakibulislam.com was not, and there was no path to add it
 * without editing every endpoint file).
 *
 * Never emits a wildcard ('*') origin. Only echoes back the request's
 * Origin header if it exactly matches an entry in $config['cors']['allowed_origins'].
 */

class Cors {
    /**
     * Call once at the top of every endpoint, right after headers that
     * don't depend on config (Content-Type, etc). Handles the OPTIONS
     * preflight response and exits for it; for other methods it just
     * sets headers and returns.
     */
    public static function handle($config, $allowed_methods = 'POST, OPTIONS') {
        $allowed = $config['cors']['allowed_origins'] ?? [];
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

        if ($origin !== '' && in_array($origin, $allowed, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
        }
        // If the origin isn't in the allowlist, we simply don't send an
        // Access-Control-Allow-Origin header - the browser will then
        // block the response from being read by that origin's script.
        // We still let the request complete (not a hard 403) so same-origin
        // requests (no Origin header, e.g. server-to-server health checks)
        // are not accidentally blocked.

        header('Access-Control-Allow-Methods: ' . $allowed_methods);
        header('Access-Control-Allow-Headers: Content-Type');

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(200);
            exit;
        }
    }
}
?>
