<?php

declare(strict_types=1);

namespace App\Max;

/** One client action in the personal dialog with the bot. Group chats and other bots are ignored. */
final readonly class Update
{
    public const string START = 'start';
    public const string TEXT = 'text';
    public const string BUTTON = 'button';
    /** A photo, a sticker or another message without text. */
    public const string OTHER = 'other';

    private const array START_WORDS = ['/start', 'start', 'старт', 'начать', 'меню', '/menu'];

    public function __construct(
        public string $key,
        public string $kind,
        public string $userId,
        public string $userName = '',
        public string $text = '',
        public string $payload = '',
        public ?string $callbackId = null,
    ) {
    }

    /** @param array<mixed> $update */
    public static function fromMax(array $update): ?self
    {
        return match ($update['update_type'] ?? null) {
            'bot_started' => self::started($update),
            'message_created' => self::message($update),
            'message_callback' => self::callback($update),
            default => null,
        };
    }

    /** @param array<mixed> $update */
    private static function started(array $update): ?self
    {
        $user = self::array($update['user'] ?? null);
        $userId = self::id($user['user_id'] ?? null);
        if (null === $userId || true === ($user['is_bot'] ?? false)) {
            return null;
        }

        return new self('started:'.$userId.':'.self::scalar($update['timestamp'] ?? ''), self::START, $userId, self::name($user));
    }

    /** @param array<mixed> $update */
    private static function message(array $update): ?self
    {
        $message = self::array($update['message'] ?? null);
        $sender = self::array($message['sender'] ?? null);
        $recipient = self::array($message['recipient'] ?? null);
        $body = self::array($message['body'] ?? null);
        $userId = self::id($sender['user_id'] ?? null);
        $messageId = $body['mid'] ?? null;
        if (null === $userId || true === ($sender['is_bot'] ?? false) || !is_string($messageId) || '' === $messageId
            || 'dialog' !== ($recipient['chat_type'] ?? null)) {
            return null;
        }
        $text = is_string($body['text'] ?? null) ? trim($body['text']) : '';
        $kind = match (true) {
            '' === $text => self::OTHER,
            in_array(mb_strtolower($text), self::START_WORDS, true) => self::START,
            default => self::TEXT,
        };

        return new self('message:'.$messageId, $kind, $userId, self::name($sender), $text);
    }

    /** @param array<mixed> $update */
    private static function callback(array $update): ?self
    {
        $callback = self::array($update['callback'] ?? null);
        $user = self::array($callback['user'] ?? null);
        $userId = self::id($user['user_id'] ?? null);
        $callbackId = $callback['callback_id'] ?? null;
        $recipient = self::array(self::array($update['message'] ?? null)['recipient'] ?? null);
        if (null === $userId || !is_string($callbackId) || '' === $callbackId || 'chat' === ($recipient['chat_type'] ?? null)) {
            return null;
        }
        $payload = is_string($callback['payload'] ?? null) ? $callback['payload'] : '';

        return new self('callback:'.$callbackId, self::BUTTON, $userId, self::name($user), payload: $payload, callbackId: $callbackId);
    }

    /** @param array<mixed> $user */
    private static function name(array $user): string
    {
        $name = trim(self::scalar($user['first_name'] ?? '').' '.self::scalar($user['last_name'] ?? ''));
        $username = self::scalar($user['username'] ?? '');

        return '' === $username ? $name : trim($name.' (@'.$username.')');
    }

    private static function id(mixed $value): ?string
    {
        return is_int($value) || (is_string($value) && 1 === preg_match('/^\d{1,19}$/D', $value)) ? (string) $value : null;
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
