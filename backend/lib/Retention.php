<?php
/**
 * Retention.php
 *
 * Deletes expired stored conversations and audit-log rows. Triggered by
 * chat.php on any request, but runs at most once per hour (a timestamp
 * file in the rate-limit storage folder), so retention periods hold as
 * long as the site gets at least occasional traffic.
 *
 * Periods (config['retention']): conversation_days (default 90, counted
 * from the last message), audit_days (default 30). The widget's consent
 * text states both numbers - change them together.
 */

require_once __DIR__ . '/ConversationManager.php';
require_once __DIR__ . '/AuditLog.php';

class Retention {
    const INTERVAL_SECONDS = 3600;

    /**
     * @return bool true if cleanup ran now, false if skipped (ran recently, or stamp not writable)
     */
    public static function run_if_due($pdo, $config, $now = null) {
        $now = $now ?? time();
        $dir = $config['rate_limit']['storage_dir'] ?? '';
        if (!is_string($dir) || $dir === '') {
            $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mri-ratelimit';
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            error_log("Retention: cannot create $dir; cleanup skipped");
            return false;
        }
        $stamp = $dir . DIRECTORY_SEPARATOR . 'retention-last-run';

        $fh = @fopen($stamp, 'c+');
        if (!$fh) {
            error_log("Retention: cannot open stamp file; cleanup skipped");
            return false;
        }
        try {
            // Non-blocking: if another request is already cleaning up, skip.
            if (!flock($fh, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $last = (int)trim((string)stream_get_contents($fh));
            if ($last > 0 && ($now - $last) < self::INTERVAL_SECONDS) {
                return false;
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string)$now);
            fflush($fh);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }

        $retention = $config['retention'] ?? [];
        ConversationManager::cleanup_expired($pdo, $retention['conversation_days'] ?? 90);
        AuditLog::cleanup_expired($pdo, $retention['audit_days'] ?? 30);
        return true;
    }
}
?>
