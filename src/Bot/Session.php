<?php

declare(strict_types=1);

namespace App\Bot;

/** Where one client is in the dialog: the chosen clinic, the screen waiting for text and its data. */
final class Session
{
    /** @param array<string, string> $data */
    public function __construct(
        public readonly string $userId,
        public ?string $clinic = null,
        public ?string $screen = null,
        public array $data = [],
        public int $updatedAt = 0,
    ) {
    }

    /** @param array<string, string> $data */
    public function go(?string $screen, array $data = []): void
    {
        $this->screen = $screen;
        $this->data = $data;
    }
}
