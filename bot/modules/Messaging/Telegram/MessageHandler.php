<?php
// modules/Messaging/Telegram/MessageHandler.php
declare(strict_types=1);

final class MessageHandler
{
    public function __construct(
        private string $apiKey,
        private Logger $logger
    ) {}

    private function apiUrl(string $method): string
    {
        return 'https://api.telegram.org/bot' . $this->apiKey . '/' . $method;
    }

    /**
     * Telegram expects some fields as JSON-encoded strings even when we build
     * the request as application/x-www-form-urlencoded.
     *
     * If we pass arrays directly, PHP/cURL may convert them to "Array" which breaks Telegram parsing.
     */
    private function normalizeParams(array $params): array
    {
        // Common JSON fields in Telegram Bot API (most frequent ones)
        $jsonFields = [
            'reply_markup',
            'allowed_updates',
            'entities',
            'caption_entities',
            'permissions',
            'menu_button',
            'scope',
            'prices',
        ];

        foreach ($jsonFields as $key) {
            if (array_key_exists($key, $params) && is_array($params[$key])) {
                $params[$key] = json_encode($params[$key], JSON_UNESCAPED_UNICODE);
            }
        }

        // Convert booleans to 0/1 (safe for form encoding)
        foreach ($params as $k => $v) {
            if (is_bool($v)) {
                $params[$k] = $v ? 1 : 0;
            }
        }

        return $params;
    }

    private function request(string $method, array $params, int $timeout = 60): array
    {
        $params = $this->normalizeParams($params);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $this->apiUrl($method),
            CURLOPT_POST           => true,

            // ✅ IMPORTANT: send as x-www-form-urlencoded so nested arrays never reach cURL
            CURLOPT_POSTFIELDS     => http_build_query($params),

            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(4, max(1, $timeout)),
            CURLOPT_TIMEOUT        => max(1, $timeout),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
            ],
        ]);

        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        $errno = curl_errno($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($err) {
            $this->logger->error('tg_api_error', [
                'method' => $method,
                'http'   => $code,
                'errno'  => $errno,
            ]);
            return ['ok' => false, 'error' => $err];
        }

        $decoded = json_decode((string)$resp, true);
        if (!is_array($decoded)) {
            $this->logger->error('tg_api_bad_json', [
                'method' => $method,
                'http'   => $code,
                'resp'   => $resp,
            ]);
            return ['ok' => false, 'error' => 'bad_json', 'http' => $code];
        }

        // Optional: log Telegram-side errors with some context
        if (empty($decoded['ok'])) {
            $this->logger->warning('tg_api_not_ok', [
                'method'      => $method,
                'http'        => $code,
                'error_code' => $decoded['error_code'] ?? null,
                'retry_seconds' => $decoded['parameters']['retry_after'] ?? null,
                // Don't dump all params in production if sensitive; reply_markup is okay.
                'params_keys' => array_keys($params),
            ]);
        }

        return $decoded;
    }

    public function sendMessage(int $chatId, string $text, array $opts = []): array
    {
        $params = array_merge([
            'chat_id' => $chatId,
            'text'    => $text,
        ], $opts);

        return $this->request('sendMessage', $params);
    }

    public function editMessageText(int $chatId, int $messageId, string $text, array $opts = []): array
    {
        $params = array_merge([
            'chat_id'    => $chatId,
            'message_id' => $messageId,
            'text'       => $text,
        ], $opts);

        return $this->request('editMessageText', $params);
    }

    public function editMessageTextQuick(int $chatId, int $messageId, string $text, array $opts = []): array
    {
        $params = array_merge([
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
        ], $opts);
        return $this->request('editMessageText', $params, 2);
    }

    public function editMessageReplyMarkupQuick(int $chatId, int $messageId, array $replyMarkup): array
    {
        return $this->request('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => $replyMarkup,
        ], 2);
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = '', array $opts = []): array
    {
        $params = array_merge([
            'callback_query_id' => $callbackQueryId,
        ], $opts);

        if ($text !== '') {
            $params['text'] = $text;
        }

        return $this->request('answerCallbackQuery', $params);
    }

    /**
     * Forward message (برای سناریوی MTProto)
     */
    public function forwardMessage(int $toChatId, int $fromChatId, int $messageId, array $opts = []): array
    {
        $params = array_merge([
            'chat_id'      => $toChatId,
            'from_chat_id' => $fromChatId,
            'message_id'   => $messageId,
        ], $opts);

        return $this->request('forwardMessage', $params);
    }
}
