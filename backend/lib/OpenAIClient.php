<?php
/**
 * OpenAIClient.php
 *
 * Calls the OpenAI Responses API (text chat).
 * Returns sanitised responses; never exposes API errors to the visitor.
 */

class OpenAIClient {
    private $api_key;
    private $model;
    private $max_tokens;
    private $temperature;
    private $system_prompt;

    /**
     * $system_prompt must come from KnowledgeLoader::build_system_prompt().
     * The client no longer loads knowledge itself: that path used to fall
     * back to a hardcoded prompt when the knowledge files were missing,
     * which let the assistant answer without the approved facts.
     */
    public function __construct($config, $system_prompt) {
        if (!is_string($system_prompt) || trim($system_prompt) === '') {
            throw new InvalidArgumentException('OpenAIClient requires a non-empty system prompt');
        }
        $this->api_key = $config['openai']['api_key'] ?? null;
        $this->model = $config['openai']['model'] ?? 'gpt-4o-mini';
        $this->max_tokens = $config['openai']['max_tokens'] ?? 500;
        $this->temperature = $config['openai']['temperature'] ?? 0.7;
        $this->system_prompt = $system_prompt;
    }

    /**
     * Chat with history: includes prior messages for context
     */
    public function chat_with_history($message, $history = []) {
        if (!$this->api_key) {
            return ['success' => false, 'error' => 'OpenAI not configured'];
        }

        // Build messages: history + new message
        $messages = array_merge($history, [
            ['role' => 'user', 'content' => $message],
        ]);

        $payload = $this->build_payload($messages);

        $response = $this->call_api('https://api.openai.com/v1/chat/completions', $payload);

        if (!$response || !isset($response['choices'][0]['message']['content'])) {
            return ['success' => false, 'error' => 'No response from OpenAI'];
        }

        return [
            'success' => true,
            'reply' => $response['choices'][0]['message']['content'],
        ];
    }

    /**
     * Request body for the Chat Completions API.
     * - Uses max_completion_tokens: current models reject the older
     *   max_tokens parameter with HTTP 400 "unsupported_parameter" (the config
     *   key stays openai.max_tokens).
     * - Does not send temperature: those models only accept their default and
     *   answer a custom value with HTTP 400 "unsupported_value". The
     *   openai.temperature config key is accepted but ignored.
     */
    private function build_payload($messages) {
        return [
            'model' => $this->model,
            'max_completion_tokens' => $this->max_tokens,
            'messages' => array_merge(
                [['role' => 'system', 'content' => $this->system_prompt]],
                $messages
            ),
        ];
    }

    /**
     * Chat: single message, no streaming for now.
     */
    public function chat($message) {
        if (!$this->api_key) {
            return ['success' => false, 'error' => 'OpenAI not configured'];
        }

        $payload = $this->build_payload([
            ['role' => 'user', 'content' => $message],
        ]);

        $response = $this->call_api('https://api.openai.com/v1/chat/completions', $payload);

        if (!$response || !isset($response['choices'][0]['message']['content'])) {
            return ['success' => false, 'error' => 'No response from OpenAI'];
        }

        return [
            'success' => true,
            'reply' => $response['choices'][0]['message']['content'],
        ];
    }

    /**
     * Check if OpenAI is reachable.
     */
    public function health_check() {
        if (!$this->api_key) {
            return false;
        }

        $response = $this->call_api('https://api.openai.com/v1/models/gpt-4o-mini', null, 'GET');
        return $response !== null;
    }

    private function call_api($url, $payload = null, $method = 'POST') {
        $opts = [
            'http' => [
                'method' => $method,
                'header' => [
                    'Authorization: Bearer ' . $this->api_key,
                    'Content-Type: application/json',
                ],
                'timeout' => 15,
                'ignore_errors' => true,
            ],
        ];

        if ($payload) {
            $opts['http']['content'] = json_encode($payload);
        }

        $ctx = stream_context_create($opts);

        try {
            $response = @file_get_contents($url, false, $ctx);
            // $http_response_header is populated by the http wrapper above.
            $headers = isset($http_response_header) ? $http_response_header : [];
            if ($response === false) {
                error_log(self::describe_upstream_failure(self::status_from_headers($headers), null));
                return null;
            }
            $decoded = json_decode($response, true);
            $status = self::status_from_headers($headers);
            if ($status !== 200 || !is_array($decoded)) {
                error_log(self::describe_upstream_failure($status, $decoded));
            }
            return $decoded;
        } catch (Exception $e) {
            error_log("OpenAIClient: exception during upstream request");
            return null;
        }
    }

    /** HTTP status from the first response line, or null if unavailable. */
    public static function status_from_headers($headers) {
        if (is_array($headers) && isset($headers[0]) && is_string($headers[0])
            && preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0], $m)) {
            return (int)$m[1];
        }
        return null;
    }

    /**
     * One safe log line for a failed upstream call. Only the HTTP status and
     * OpenAI's error type/code are included, each restricted to a short
     * [A-Za-z0-9_.-] token. Never the key, request, reply or the error
     * message (OpenAI's 401 message can echo part of the key).
     */
    public static function describe_upstream_failure($status, $decoded) {
        $token = function ($v) {
            return (is_string($v) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $v)) ? $v : 'n/a';
        };
        $type = 'n/a';
        $code = 'n/a';
        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            $type = $token($decoded['error']['type'] ?? null);
            $code = $token($decoded['error']['code'] ?? null);
        }
        if ($status === null) {
            return "OpenAIClient: no HTTP response from upstream (network/TLS/DNS or allow_url_fopen); type=$type code=$code";
        }
        return "OpenAIClient: upstream HTTP $status; type=$type code=$code";
    }
}
?>
