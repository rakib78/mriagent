<?php
/**
 * ChatService.php
 *
 * The consent model, in one place so it can be unit-tested without a
 * web server (see tests/unit-tests.php).
 *
 * consent = false (the default; the widget's checkbox starts unticked):
 *   - No conversation row or message is read from or written to MySQL.
 *   - Multi-turn context comes from the browser: the widget keeps the
 *     current page's transcript in memory and sends its last 10 user /
 *     assistant turns as `history`. The server validates it (roles,
 *     types, lengths, count) and passes it to OpenAI for this one
 *     request only, then forgets it.
 *
 * consent = true (visitor ticked "Remember this conversation"):
 *   - The last 10 messages are read from MySQL (ConversationManager),
 *     keyed on a server-generated conversation ID held in the PHP
 *     session. Browser-supplied `history` is ignored.
 *   - The new user message and the assistant reply are stored after a
 *     successful reply.
 */

class ChatService {
    const MAX_HISTORY = 10;
    const MAX_HISTORY_CONTENT = 4000; // chars per history item

    private $ai;

    /** $ai: any object with chat_with_history($message, $history) */
    public function __construct($ai) {
        $this->ai = $ai;
    }

    /**
     * Validate browser-supplied history for the no-consent path.
     * Drops anything that isn't a well-formed user/assistant turn; never
     * accepts a 'system' role. Returns at most the last MAX_HISTORY items.
     */
    public static function sanitize_client_history($history) {
        if (!is_array($history)) {
            return [];
        }
        $clean = [];
        foreach ($history as $item) {
            if (!is_array($item)) continue;
            $role = $item['role'] ?? null;
            $content = $item['content'] ?? null;
            if (!in_array($role, ['user', 'assistant'], true)) continue;
            if (!is_string($content) || trim($content) === '') continue;
            if (strlen($content) > self::MAX_HISTORY_CONTENT) {
                $content = substr($content, 0, self::MAX_HISTORY_CONTENT);
            }
            $clean[] = ['role' => $role, 'content' => $content];
        }
        return array_slice($clean, -self::MAX_HISTORY);
    }

    /**
     * @param string $message        validated visitor message
     * @param bool   $consent        consent_to_store from the request
     * @param array  $client_history browser-supplied history (used only without consent)
     * @param ConversationManager|null $conv  required when $consent is true, must be null otherwise
     * @return array ['success' => bool, 'reply' => string|null, 'stored' => bool]
     */
    public function reply($message, $consent, $client_history, $conv) {
        if ($consent) {
            if (!$conv) {
                throw new InvalidArgumentException('Consent path requires a ConversationManager');
            }
            $history = $conv->get_history();
        } else {
            if ($conv !== null) {
                throw new InvalidArgumentException('No-consent path must not receive a ConversationManager');
            }
            $history = self::sanitize_client_history($client_history);
        }

        $result = $this->ai->chat_with_history($message, $history);
        $stored = false;

        if ($consent && !empty($result['success'])) {
            $stored = $conv->add_message('user', $message)
                && $conv->add_message('assistant', $result['reply']);
            if (!$stored) {
                error_log("ChatService: reply sent but conversation could not be stored");
            }
        }

        return [
            'success' => !empty($result['success']),
            'reply' => $result['reply'] ?? null,
            'stored' => $stored,
        ];
    }
}
?>
