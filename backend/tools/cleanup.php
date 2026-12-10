<?php
/**
 * backend/tools/cleanup.php
 *
 * Scheduled retention cleanup. Run from cron (command line), NOT over HTTP:
 *
 *   php /home/<ACCOUNT>/domains/<DOMAIN>/public_html/staging/ai-consultant/tools/cleanup.php
 *
 * Deletes, per config['retention']:
 *   - stored conversations (and their messages) older than conversation_days (default 90)
 *   - audit_logs rows older than audit_days (default 30)
 * It does NOT touch leads.
 *
 * Output is one line of counts, no personal data. Exit code 0 on success,
 * 1 if configuration, database or a delete failed (so cron can report it).
 */

// Refuse anything but the PHP command-line binary. A web request (including
// PHP's built-in test server, which reports 'cli-server') gets a bare 404.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../lib/Config.php';
require __DIR__ . '/../lib/ConversationManager.php';
require __DIR__ . '/../lib/AuditLog.php';
require __DIR__ . '/../lib/Retention.php';

try {
    $config = Config::load();
} catch (Config_Exception $e) {
    error_log("cleanup.php config error: " . $e->getMessage());
    fwrite(STDERR, "cleanup: configuration error (see error_log)\n");
    exit(1);
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config['mysql']['host'],
            $config['mysql']['port'],
            $config['mysql']['database']
        ),
        $config['mysql']['username'],
        $config['mysql']['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    error_log("cleanup.php MySQL error: " . $e->getMessage());
    fwrite(STDERR, "cleanup: database connection failed (see error_log)\n");
    exit(1);
}

$result = Retention::run_all($pdo, $config);
$ok = ($result['conversations'] !== false && $result['audit_logs'] !== false);

echo sprintf(
    "cleanup %s: conversations deleted=%s, audit_logs deleted=%s\n",
    $ok ? 'ok' : 'FAILED',
    var_export($result['conversations'], true),
    var_export($result['audit_logs'], true)
);
exit($ok ? 0 : 1);
?>
