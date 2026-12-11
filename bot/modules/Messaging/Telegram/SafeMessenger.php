<?php
// modules/Messaging/Telegram/SafeMessenger.php
declare(strict_types=1);

final class SafeMessenger
{
    public function __construct(
        private MessageHandler $handler,
        private Logger         $logger
    ) {}

    public function sendMessage(int $chatId, string $text, array $opts = []): array
    {
        $res = $this->handler->sendMessage($chatId, $text, $opts);

        if (empty($res['ok'])) {
            $this->logger->error('sendMessage_failed', [
                'chat_id' => $chatId,
                'error'   => $res['description'] ?? ($res['error'] ?? 'unknown'),
                'res'     => $res,
            ]);
        }

        return $res;
    }

    public function editMessageText(int $chatId, int $messageId, string $text, array $opts = []): array
    {
        $res = $this->handler->editMessageText($chatId, $messageId, $text, $opts);

        if (empty($res['ok'])) {
            $this->logger->error('editMessageText_failed', [
                'chat_id'    => $chatId,
                'message_id' => $messageId,
                'error'      => $res['description'] ?? ($res['error'] ?? 'unknown'),
                'res'        => $res,
            ]);
        }

        return $res;
    }

    /** Best-effort, short-timeout edit used for download progress updates. */
    public function editProgressMessage(int $chatId, int $messageId, string $text, array $replyMarkup = []): array
    {
        $res = $this->handler->editMessageTextQuick($chatId, $messageId, $text, [
            'disable_web_page_preview' => true,
            'reply_markup' => $replyMarkup,
        ]);
        if (empty($res['ok']) && !str_contains((string)($res['description'] ?? ''), 'message is not modified')) {
            $this->logger->warning('progress_message_edit_failed', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'error' => $res['description'] ?? ($res['error'] ?? 'unknown'),
            ]);
        }
        return $res;
    }

    public function editMessageReplyMarkup(int $chatId, int $messageId, array $replyMarkup): array
    {
        $res = $this->handler->editMessageReplyMarkupQuick($chatId, $messageId, $replyMarkup);
        if (empty($res['ok']) && !str_contains((string)($res['description'] ?? ''), 'message is not modified')) {
            $this->logger->warning('edit_message_reply_markup_failed', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'error' => $res['description'] ?? ($res['error'] ?? 'unknown'),
            ]);
        }
        return $res;
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = ''): array
    {
        $res = $this->handler->answerCallbackQuery($callbackQueryId, $text);

        if (empty($res['ok'])) {
            $this->logger->error('answerCallbackQuery_failed', [
                'cb_id' => $callbackQueryId,
                'error' => $res['description'] ?? ($res['error'] ?? 'unknown'),
                'res'   => $res,
            ]);
        }

        return $res;
    }

    /**
     * ✅ Forward message (برای ارسال فایل‌های بزرگ به یوزر MTProto)
     */
    public function forwardMessage(int $toChatId, int $fromChatId, int $messageId, array $opts = []): array
    {
        $res = $this->handler->forwardMessage($toChatId, $fromChatId, $messageId, $opts);

        if (empty($res['ok'])) {
            $this->logger->error('forwardMessage_failed', [
                'to_chat_id'   => $toChatId,
                'from_chat_id' => $fromChatId,
                'message_id'   => $messageId,
                'error'        => $res['description'] ?? ($res['error'] ?? 'unknown'),
                'res'          => $res,
            ]);
        }

        return $res;
    }
}
