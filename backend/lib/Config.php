<?php
/**
 * Config.php
 *
 * SINGLE, AUTHORITATIVE config loader. Every API endpoint must use
 * Config::load() instead of its own require() of secrets.php.
 *
 * Why this exists: chat.php/capture-lead.php and health.php/voice-token.php
 * had DIVERGED on where secrets.php lives (one used a relative path one
 * level down, the other three levels up). A single loader removes that
 * class of bug permanently - fix the path once, here, and every endpoint
 * picks it up.
 *
 * Where secrets.php actually lives is controlled by ONE non-secret file:
 *   backend/config/config-path.php
 * which returns an absolute path string (not a secret - safe to commit).
 * On Hostinger, edit that one file after upload to point at your account's
 * real path, e.g. '/home/u123456789/config/mri-staging-secrets.php'
 * (a location OUTSIDE public_html, so it is never web-servable).
 *
 * Resolution order:
 *   1. Environment variable MRI_CONFIG_PATH (if your host supports it -
 *      e.g. via php.ini `env[MRI_CONFIG_PATH]` under PHP-FPM, or a
 *      platform dashboard setting). Takes priority so you never need to
 *      edit tracked files to point at a different secrets location.
 *   2. The path returned by backend/config/config-path.php.
 *
 * Fails SAFELY: if the resolved file doesn't exist, isn't readable, or is
 * missing a required key, load() throws Config_Exception. Callers must
 * catch it and return a generic error to the browser - never the
 * exception message, which may contain a filesystem path.
 */

class Config_Exception extends Exception {}

class Config {
    private static $cached = null;

    /**
     * Required top-level keys and, where useful, required sub-keys.
     * Keep this in sync with what the application actually reads -
     * do not add keys here that nothing uses.
     */
    private static $required = [
        'openai' => ['api_key', 'model'],
        'mysql' => ['host', 'port', 'database', 'username', 'password'],
        'email' => ['enabled', 'from', 'to'],
        'rate_limit' => [],
        'widget' => ['enabled'],
        'voice' => ['enabled'],
        'cors' => ['allowed_origins'],
        'knowledge' => ['dir'],
    ];

    /**
     * Load and validate config. Cached for the lifetime of the request.
     * Throws Config_Exception on any failure - callers must catch this
     * and show the browser a generic message (see api/chat.php for the
     * standard pattern).
     */
    public static function load() {
        if (self::$cached !== null) {
            return self::$cached;
        }

        $path = self::resolve_path();

        if (!$path) {
            throw new Config_Exception('No config path resolved (checked MRI_CONFIG_PATH env var and config-path.php)');
        }

        if (!file_exists($path)) {
            // Log the path server-side for diagnosis; never echo it to the browser.
            error_log("Config: secrets file not found at resolved path: $path");
            throw new Config_Exception('Config file not found');
        }

        if (!is_readable($path)) {
            error_log("Config: secrets file not readable at: $path");
            throw new Config_Exception('Config file not readable');
        }

        $config = @include($path);

        if (!is_array($config)) {
            error_log("Config: secrets file did not return an array: $path");
            throw new Config_Exception('Config file malformed');
        }

        self::validate($config);

        self::$cached = $config;
        return $config;
    }

    /**
     * Resolve the absolute path to secrets.php without ever hardcoding
     * a guessed Hostinger account path in tracked PHP code.
     */
    private static function resolve_path() {
        $env_path = getenv('MRI_CONFIG_PATH');
        if ($env_path) {
            return $env_path;
        }

        $path_file = __DIR__ . '/../config/config-path.php';
        if (!file_exists($path_file)) {
            error_log("Config: config-path.php missing at $path_file");
            return null;
        }

        $declared = @include($path_file);
        return is_string($declared) && $declared !== '' ? $declared : null;
    }

    /**
     * Validate required keys exist. Does not validate values are correct
     * (e.g. does not test the DB connection) - that happens where the
     * value is actually used, so the error is specific.
     */
    private static function validate($config) {
        $missing = [];

        foreach (self::$required as $section => $subkeys) {
            if (!isset($config[$section]) || !is_array($config[$section])) {
                $missing[] = $section;
                continue;
            }
            foreach ($subkeys as $subkey) {
                if (!array_key_exists($subkey, $config[$section])) {
                    $missing[] = "$section.$subkey";
                }
            }
        }

        if (!empty($missing)) {
            error_log("Config: missing required keys: " . implode(', ', $missing));
            throw new Config_Exception('Config missing required keys: ' . implode(', ', $missing));
        }
    }

    /** Reset the cache - only used by tests. */
    public static function reset_cache_for_tests() {
        self::$cached = null;
    }
}
?>
