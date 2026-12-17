<?php

declare(strict_types=1);

namespace App\Max;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Thin client for the MAX Bot API (https://dev.max.ru/docs-api).
 * Temporary failures (network errors, HTTP 429 and 5xx) are retried a few times with a growing pause.
 */
class MaxApi
{
    public const int MAX_TEXT_LENGTH = 4000;
    public const array UPDATE_TYPES = ['bot_started', 'message_created', 'message_callback'];
    private const int ATTEMPTS = 3;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $token,
        private readonly string $baseUrl,
        private readonly string $caFile = '',
    ) {
    }

    /**
     * Long polling. Returns the raw update objects and the marker to pass to the next call.
     *
     * @return array{updates: list<array<mixed>>, marker: ?int}
     */
    public function updates(?int $marker, int $timeoutSeconds): array
    {
        $query = ['timeout' => $timeoutSeconds, 'limit' => 100, 'types' => implode(',', self::UPDATE_TYPES)];
        if (null !== $marker) {
            $query['marker'] = $marker;
        }
        $body = $this->request('GET', '/updates', ['query' => $query, 'timeout' => $timeoutSeconds + 15]);
        $updates = array_values(array_filter(is_array($body['updates'] ?? null) ? $body['updates'] : [], is_array(...)));
        $next = $body['marker'] ?? null;

        return ['updates' => $updates, 'marker' => is_int($next) ? $next : $marker];
    }

    /** @param list<list<array<string, string>>> $keyboard rows of buttons */
    public function sendToUser(string $userId, string $text, array $keyboard = []): void
    {
        $this->request('POST', '/messages', ['query' => ['user_id' => $userId], 'json' => self::message($text, $keyboard)]);
    }

    /**
     * Answers a button press by replacing the message that held the buttons.
     *
     * @param list<list<array<string, string>>> $keyboard
     */
    public function answerCallback(string $callbackId, string $text, array $keyboard = []): void
    {
        $this->request('POST', '/answers', ['query' => ['callback_id' => $callbackId], 'json' => ['message' => self::message($text, $keyboard) + ['attachments' => []]]]);
    }

    /** @return array<mixed> */
    public function me(): array
    {
        return $this->request('GET', '/me', []);
    }

    /**
     * @param list<list<array<string, string>>> $keyboard
     *
     * @return array<string, mixed>
     */
    private static function message(string $text, array $keyboard): array
    {
        $message = ['text' => mb_substr($text, 0, self::MAX_TEXT_LENGTH), 'format' => 'markdown'];
        if ([] !== $keyboard) {
            $message['attachments'] = [['type' => 'inline_keyboard', 'payload' => ['buttons' => $keyboard]]];
        }

        return $message;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $options): array
    {
        if ('' === trim($this->token)) {
            throw new MaxApiException('MAX_BOT_TOKEN is not set in .env.');
        }
        $options['headers'] = ['Authorization' => $this->token, 'Accept' => 'application/json'];
        if ('' !== $this->caFile) {
            // MAX uses a certificate of the Russian Trusted Root CA; it is trusted for MAX requests only.
            $options['cafile'] = $this->caFile;
        }
        $lastError = new MaxApiException('MAX API was not called.');
        for ($attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt) {
            try {
                $response = $this->http->request($method, rtrim($this->baseUrl, '/').$path, $options);
                $status = $response->getStatusCode();
                $content = $response->getContent(false);
                if (429 === $status || $status >= 500) {
                    $lastError = new MaxApiException(sprintf('MAX API %s %s returned HTTP %d.', $method, $path, $status));
                } else {
                    $body = '' === $content ? [] : json_decode($content, true, flags: JSON_THROW_ON_ERROR);
                    $body = is_array($body) ? $body : [];
                    if ($status >= 400 || false === ($body['success'] ?? true)) {
                        $code = is_string($body['code'] ?? null) ? $body['code'] : 'unknown';
                        throw new MaxApiException(sprintf('MAX API %s %s failed: HTTP %d, code %s.', $method, $path, $status, $code));
                    }

                    return $body;
                }
            } catch (ExceptionInterface|\JsonException $exception) {
                $lastError = new MaxApiException(sprintf('MAX API %s %s is unavailable: %s', $method, $path, $exception->getMessage()), previous: $exception);
            }
            if ($attempt < self::ATTEMPTS) {
                usleep(1_000_000 * $attempt);
            }
        }

        throw $lastError;
    }
}
