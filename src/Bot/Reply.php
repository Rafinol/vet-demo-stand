<?php

declare(strict_types=1);

namespace App\Bot;

/** One bot message: markdown text and rows of buttons. */
final readonly class Reply
{
    /** @param list<list<array{text: string, payload?: string, url?: string}>> $rows */
    public function __construct(public string $text, public array $rows = [])
    {
    }

    /** @return array{text: string, payload: string} */
    public static function button(string $text, string $payload): array
    {
        return ['text' => $text, 'payload' => $payload];
    }

    /** @return array{text: string, url: string} */
    public static function link(string $text, string $url): array
    {
        return ['text' => $text, 'url' => $url];
    }

    /** @return list<list<array<string, string>>> buttons in the MAX API format */
    public function keyboard(): array
    {
        return array_map(static fn (array $row): array => array_map(
            static fn (array $button): array => isset($button['url'])
                ? ['type' => 'link', 'text' => $button['text'], 'url' => $button['url']]
                : ['type' => 'callback', 'text' => $button['text'], 'payload' => (string) ($button['payload'] ?? '')],
            $row,
        ), $this->rows);
    }
}
