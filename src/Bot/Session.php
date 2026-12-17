<?php

declare(strict_types=1);

namespace App\Bot;

/** One visitor's place in the demo: role, clinic, the screen waiting for text and how far time was moved. */
final class Session
{
    public const string CLIENT = 'client';
    public const string DOCTOR = 'doctor';
    public const string MANAGER = 'manager';

    /** @param array<string, string> $data */
    public function __construct(
        public readonly string $userId,
        public ?string $clinic = null,
        public ?string $screen = null,
        public array $data = [],
        public int $updatedAt = 0,
        public string $role = self::CLIENT,
        public ?string $doctor = null,
        /** Days the demo clock is moved forward. */
        public int $shift = 0,
    ) {
    }

    /** @param array<string, string> $data */
    public function go(?string $screen, array $data = []): void
    {
        $this->screen = $screen;
        $this->data = $data;
    }
}
