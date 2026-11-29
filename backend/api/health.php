<?php
/**
 * ai-consultant/api/health.php
 *
 * GET /ai-consultant/api/health.php
 *
 * Minimal public health check. Deliberately does NOT call the OpenAI API
 * on every request - the widget calls this on every page load
 * (widget.js init() -> checkHealth()), and a live OpenAI call there would
 * burn API quota/cost per visitor for no benefit. It only checks things
 * that are free: config loaded + required keys present, and a cheap
 * "SELECT 1" against MySQL.
 *
 * Response: { "status": "ok"|"degraded"|"error", "timestamp": "..." }
 * Never includes file paths, stack traces, or credentials.
 */

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

require(__DIR__ . '/../lib/Config.php');
require(__DIR__ . '/../lib/Cors.php');
require(__DIR__ . '/../lib/KnowledgeLoader.php');

try {
    $config = Config::load();
} catch (Config_Exception $e) {
    error_log("health.php config error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'timestamp' => date('c')]);
    exit;
}

// GET-only health check; still allow OPTIONS for CORS preflight consistency.
Cors::handle($config, 'GET, OPTIONS');

$status = 'ok';

// Cheap MySQL connectivity check only - no OpenAI call here (see note above).
try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s',
            $config['mysql']['host'],
            $config['mysql']['port'],
            $config['mysql']['database']
        ),
        $config['mysql']['username'],
        $config['mysql']['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
    );
    $pdo->query("SELECT 1");
} catch (Exception $e) {
    error_log("health.php MySQL check failed: " . $e->getMessage());
    $status = 'degraded';
}

// Knowledge files must exist, be readable, be valid, and sit outside the
// web root - otherwise chat.php refuses to answer. Local file reads only.
try {
    (new KnowledgeLoader($config['knowledge']['dir']))->build_system_prompt();
} catch (Knowledge_Exception $e) {
    error_log("health.php knowledge check failed: " . $e->getMessage());
    $status = 'degraded';
}

// Confirm OpenAI key is PRESENT (string, non-empty) without calling the API.
if (empty($config['openai']['api_key'])) {
    $status = 'degraded';
}

echo json_encode([
    'status' => $status,
    'timestamp' => date('c'),
]);
?>
