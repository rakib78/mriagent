<?php
/**
 * RateLimiter.php
 *
 * Two independent sliding 60-second windows, BOTH always enforced:
 *   1. per PHP session  ($_SESSION)          limit = rate_limit[<action>]
 *   2. per client IP    (locked file on disk) limit = rate_limit[<action>_ip]
 *                                             (default: 3 x the session limit,
 *                                              so a shared office NAT isn't
 *                                              locked out by one busy user)
 *
 * Previous bug: the IP check only ran AFTER the session limit was hit. A
 * client that drops cookies gets a new, empty session on every request,
 * so the session limit was never reached and the IP limit never ran.
 *
 * Client IP comes ONLY from $_SERVER['REMOTE_ADDR']. X-Forwarded-For and
 * similar headers are never read: they are set by the client and can be
 * forged. If Hostinger's CDN/proxy is enabled in front of the site,
 * REMOTE_ADDR may be the proxy's address and every visitor would share one
 * IP bucket - see the deployment guide's rate-limiting section.
 *
 * Storage: one small JSON file per (IP, action) under rate_limit[storage_dir]
 * (default: <system temp>/mri-ratelimit). Read-modify-write is done under
 * flock(LOCK_EX), so concurrent PHP workers can't both read the same count
 * and both slip under the limit.
 */

class RateLimiter {
    private $limits;
    private $storage_dir;
    private $ip;
    private $session;

    /**
     * @param array $limits  config['rate_limit']
     * @param array $options test hooks: 'ip' (string), 'storage_dir' (string)
     */
    public function __construct($limits, $options = []) {
        $this->limits = is_array($limits) ? $limits : [];
        // Empty or missing -> default folder (an empty string used to make
        // mkdir() fail, which silently switched IP limiting off).
        $dir = $options['storage_dir'] ?? ($this->limits['storage_dir'] ?? '');
        $this->storage_dir = (is_string($dir) && $dir !== '')
            ? $dir
            : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mri-ratelimit';
        $this->ip = $options['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

        // Web requests: use the PHP session (endpoints normally start it
        // already). CLI (tests): never start one; tests inject a store via
        // use_session_store().
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->session = &$_SESSION;
        } else {
            $this->session = [];
        }
    }

    /** Tests: replace the session store (simulates a different or cookieless visitor). */
    public function use_session_store(array &$store) {
        $this->session = &$store;
    }

    /** Returns true if allowed (and records the request), false if limited. */
    public function check($action) {
        $limit = (int)($this->limits[$action] ?? 0);
        if ($limit <= 0) {
            return true; // no limit configured for this action
        }
        $ip_limit = (int)($this->limits[$action . '_ip'] ?? ($limit * 3));
        $now = time();

        // 1. Session window (checked, not yet recorded)
        $key = 'rl_' . $action;
        $times = isset($this->session[$key]) && is_array($this->session[$key]) ? $this->session[$key] : [];
        $times = array_values(array_filter($times, fn($t) => ($now - $t) < 60));
        if (count($times) >= $limit) {
            $this->session[$key] = $times;
            return false;
        }

        // 2. IP window - always checked, atomically recorded if allowed
        if (!$this->check_and_record_ip($action, $ip_limit, $now)) {
            $this->session[$key] = $times;
            return false;
        }

        $times[] = $now;
        $this->session[$key] = $times;
        return true;
    }

    private function check_and_record_ip($action, $ip_limit, $now) {
        if (!is_dir($this->storage_dir) && !@mkdir($this->storage_dir, 0700, true) && !is_dir($this->storage_dir)) {
            // Fail open on storage problems so the site keeps working, but log it.
            error_log("RateLimiter: cannot create storage dir; IP limiting disabled for this request");
            return true;
        }

        $file = $this->storage_dir . DIRECTORY_SEPARATOR . hash('sha256', $this->ip . '|' . $action) . '.json';
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            error_log("RateLimiter: cannot open IP bucket file; IP limiting disabled for this request");
            return true;
        }

        try {
            if (!flock($fh, LOCK_EX)) {
                error_log("RateLimiter: flock failed; IP limiting disabled for this request");
                return true;
            }
            $raw = stream_get_contents($fh);
            $times = json_decode($raw === false ? '' : $raw, true);
            $times = is_array($times) ? $times : [];
            $times = array_values(array_filter($times, fn($t) => is_int($t) && ($now - $t) < 60));

            if (count($times) >= $ip_limit) {
                return false;
            }

            $times[] = $now;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($times));
            fflush($fh);
            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
?>
