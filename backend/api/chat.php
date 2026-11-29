<?php
/**
 * ai-consultant/api/chat.php
 *
 * POST /ai-consultant/api/chat.php
 *
 * Chat request:
 *   { "message": "...", "consent_to_store": false, "history": [ {"role":"user"|"assistant","content":"..."}, ... ] }
 *   - consent_to_store must be the JSON boolean true to enable storage;
 *     anything else (missing, false, "true", 1) means NO storage.
 *   - history is used only when consent_to_store is not true.
 * Forget request (visitor unticks the consent box):
 *   { "forget": true }  -> deletes any stored conversation for this PHP session.
 *
 * Response: { "success": true|false, "reply": "...", "stored": true|false, "error": "..." }
 *
 * See ChatService.php and DEPLOYMENT-HOSTINGER.md ("Privacy and consent")
 * for exactly what is stored, when, and for how long.
 */

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'OPTIONS') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

session_start();

require(__DIR__ . '/../lib/Config.php');
require(__DIR__ . '/../lib/Cors.php');
require(__DIR__ . '/../lib/KnowledgeLoader.php');
require(__DIR__ . '/../lib/OpenAIClient.php');
require(__DIR__ . '/../lib/RateLimiter.php');
require(__DIR__ . '/../lib/AuditLog.php');
require(__DIR__ . '/../lib/ConversationManager.php');
require(__DIR__ . '/../lib/ChatService.php');

try {
    $config = Config::load();
} catch (Config_Exception $e) {
    error_log("chat.php config error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Service not configured']);
    exit;
}

Cors::handle($config);

if (!($config['widget']['enabled'] ?? false)) {
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'Service unavailable']);
    exit;
}

// Request size limit. 48 KB allows the message plus up to 10 history
// turns (the widget caps each at 4000 chars) with JSON overhead.
const CHAT_MAX_BODY = 49152;
$content_length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($content_length > CHAT_MAX_BODY) {
    http_response_code(413);
    echo json_encode(['success' => false, 'error' => 'Request too large']);
    exit;
}
$raw = file_get_contents('php://input', false, null, 0, CHAT_MAX_BODY + 1);
if ($raw === false || strlen($raw) > CHAT_MAX_BODY) {
    http_response_code(413);
    echo json_encode(['success' => false, 'error' => 'Request too large']);
    exit;
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
    exit;
}

// Strict: only the JSON boolean true counts as consent.
$consent = (($data['consent_to_store'] ?? false) === true);

function chat_connect_db($config) {
    try {
        return new PDO(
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
        error_log("chat.php MySQL error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Database error. Please email hello@mrakibulislam.com']);
        exit;
    }
}

// ── Forget: visitor withdrew consent ─────────────────────────────────
if (($data['forget'] ?? false) === true) {
    $deleted = true;
    if (!empty($_SESSION['mri_conversation_id'])) {
        $pdo = chat_connect_db($config);
        $conv = new ConversationManager($pdo, $_SESSION['mri_conversation_id']);
        $deleted = $conv->delete_conversation();
    }
    unset($_SESSION['mri_conversation_id']);
    if (!$deleted) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Could not delete the stored conversation. Please email hello@mrakibulislam.com']);
        exit;
    }
    echo json_encode(['success' => true, 'forgotten' => true]);
    exit;
}

// ── Validate message ──────────────────────────────────────────────────
$message = $data['message'] ?? null;
if (!is_string($message) || trim($message) === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Message is required']);
    exit;
}
$message = trim($message);
if (strlen($message) > 1000) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Message is too long (max 1000 chars)']);
    exit;
}
if (strlen($message) < 2) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Message is too short']);
    exit;
}
$client_history = $data['history'] ?? [];
if (!is_array($client_history)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Invalid history']);
    exit;
}

// ── Rate limit (session AND client IP, see RateLimiter.php) ───────────
$limiter = new RateLimiter($config['rate_limit']);
if (!$limiter->check('chat_per_minute')) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'Please wait before sending another message']);
    exit;
}

$pdo = chat_connect_db($config);

// Metadata only (no message content). See privacy notes in the deployment guide.
$audit = new AuditLog($pdo);
$audit->log('chat_message', ['message_length' => strlen($message), 'consent_to_store' => $consent]);

// ── Knowledge must load, or we refuse rather than answer ungrounded ──
try {
    $loader = new KnowledgeLoader($config['knowledge']['dir']);
    $client = new OpenAIClient($config, $loader->build_system_prompt());
} catch (Knowledge_Exception $e) {
    error_log("chat.php knowledge error: " . $e->getMessage());
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'Service temporarily unavailable. Please email hello@mrakibulislam.com']);
    exit;
}

// ── Consent decides where history comes from and whether we store ────
$conv = null;
if ($consent) {
    if (empty($_SESSION['mri_conversation_id'])) {
        $_SESSION['mri_conversation_id'] = ConversationManager::new_conversation_id();
    }
    $conv = new ConversationManager($pdo, $_SESSION['mri_conversation_id']);

    // Opportunistic retention cleanup (~1 in 100 consented requests).
    if (random_int(1, 100) === 1) {
        ConversationManager::cleanup_expired($pdo, $config['retention']['conversation_days'] ?? 90);
    }
}

$service = new ChatService($client);
$result = $service->reply($message, $consent, $client_history, $conv);

if (!$result['success']) {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'error' => 'Service temporarily unavailable. Please email hello@mrakibulislam.com'
    ]);
    exit;
}

echo json_encode([
    'success' => true,
    'reply' => $result['reply'],
    'stored' => $result['stored'],
]);
?>
