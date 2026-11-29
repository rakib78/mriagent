<?php
/**
 * AuditLog.php
 *
 * Security/abuse log. Never stores message text, API responses or
 * credentials. Emails are hashed. Each row holds: action, optional email
 * hash, client IP (REMOTE_ADDR), PHP session id, small JSON details
 * (e.g. message length, consent flag) and a timestamp.
 *
 * Retention: rows older than config['retention']['audit_days'] are deleted
 * by Retention::run_if_due() (at most once an hour, triggered by chat
 * requests). See DEPLOYMENT-HOSTINGER.md "Privacy and consent".
 */

class AuditLog {
    private $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function log($action, $details = []) {
        $email_hash = $details['email'] ?? null;
        if ($email_hash) {
            $email_hash = hash('sha256', $email_hash . 'audit');
            unset($details['email']); // never keep the raw address in details
        }

        try {
            // created_at comes from PHP so cleanup_expired() compares on one clock.
            $stmt = $this->pdo->prepare(
                "INSERT INTO audit_logs (action, email_hash, ip, session_id, details, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $action,
                $email_hash,
                $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                session_id() ?: 'none',
                json_encode($details),
                date('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $e) {
            error_log("Audit log error: " . $e->getMessage());
        }
    }

    /** Delete audit rows older than $days. Returns rows deleted, or false on error. */
    public static function cleanup_expired($pdo, $days) {
        $days = max(1, (int)$days);
        $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);
        try {
            $stmt = $pdo->prepare("DELETE FROM audit_logs WHERE created_at < ?");
            $stmt->execute([$cutoff]);
            return $stmt->rowCount();
        } catch (PDOException $e) {
            error_log("Audit cleanup error: " . $e->getMessage());
            return false;
        }
    }
}
?>
