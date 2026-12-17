<?php

declare(strict_types=1);

namespace App\Tests;

use App\Bot\DemoBot;
use App\Bot\Reply;
use App\Bot\Store;
use App\Max\Update;
use PHPUnit\Framework\TestCase;

final class DemoBotTest extends TestCase
{
    private const string USER = '100';

    private DemoBot $bot;
    private int $step = 0;

    protected function setUp(): void
    {
        // Wednesday morning: every time of the day is still ahead.
        $now = new \DateTimeImmutable('2026-12-16 07:00', new \DateTimeZone('Europe/Moscow'));
        $this->bot = new DemoBot(new Store(':memory:'), 'Europe/Moscow', static fn (): \DateTimeImmutable => $now);
    }

    public function testFirstVisitAsksForClinic(): void
    {
        $replies = $this->start();

        self::assertCount(1, $replies);
        self::assertStringContainsString('Демо-бот', $replies[0]->text);
        self::assertSame(['clinic|central', 'clinic|north'], self::payloads($replies[0]));
    }

    public function testBookingIsShownToStaffAndConfirmedForTheClient(): void
    {
        $slot = $this->pickFirstTime();
        $replies = $this->text('Анна, +7 900 000-00-00, кошка Мурка, чихает');

        self::assertCount(2, $replies);
        self::assertStringContainsString('принята', $replies[0]->text);
        self::assertStringContainsString('Так заявку увидит сотрудник', $replies[1]->text);
        self::assertStringContainsString('кошка Мурка', $replies[1]->text);
        [$confirm, $cancel] = self::payloads($replies[1]);
        self::assertStringStartsWith('staff|confirm|', $confirm);
        self::assertStringStartsWith('staff|cancel|', $cancel);

        $taken = $this->press($slot);
        self::assertStringContainsString('уже недоступно', $taken[0]->text);

        $decided = $this->press($confirm);
        self::assertCount(3, $decided);
        self::assertStringContainsString('✅ Подтверждено', $decided[0]->text);
        self::assertSame([], $decided[0]->rows);
        self::assertStringContainsString('Ваша запись подтверждена', $decided[1]->text);
        self::assertContains('book', self::payloads($decided[2]));

        $again = $this->press($cancel);
        self::assertCount(1, $again);
        self::assertStringContainsString('✅ Подтверждено', $again[0]->text);
    }

    public function testCancelledBookingFreesTheTime(): void
    {
        $slot = $this->pickFirstTime();
        $replies = $this->text('Иван, +7 900 000-00-01, собака');
        $this->press(self::payloads($replies[1])[1]);

        $again = $this->press($slot);
        self::assertStringContainsString('Напишите одним сообщением', $again[0]->text);
    }

    public function testFormIsShownToStaff(): void
    {
        $this->start();
        $this->press('clinic|north');
        $this->press('form|review');
        $replies = $this->text('Всё понравилось, спасибо врачу!');

        self::assertCount(3, $replies);
        self::assertStringContainsString('Отзыв об услуге — г. Пример, Ветпункт «Северный»', $replies[1]->text);
        self::assertStringContainsString('Всё понравилось', $replies[1]->text);
        self::assertContains('book', self::payloads($replies[2]));
    }

    public function testRepeatedUpdateIsIgnored(): void
    {
        $update = new Update('message:1', Update::START, self::USER);

        self::assertNotSame([], $this->bot->handle($update));
        self::assertSame([], $this->bot->handle($update));
    }

    public function testResetForgetsClinicAndBookings(): void
    {
        $slot = $this->pickFirstTime();
        $this->text('Анна, телефон, кошка');

        $replies = $this->press('reset');
        self::assertStringContainsString('Демо сброшено', $replies[0]->text);
        self::assertSame(['clinic|central', 'clinic|north'], self::payloads($replies[0]));

        $this->press('clinic|central');
        self::assertStringContainsString('Напишите одним сообщением', $this->press($slot)[0]->text);
    }

    public function testTextWithoutQuestionShowsMenu(): void
    {
        $this->start();
        $this->press('clinic|central');

        $replies = $this->text('привет');
        self::assertStringStartsWith('Пожалуйста, выберите вариант кнопкой.', $replies[0]->text);
        self::assertContains('book', self::payloads($replies[0]));
    }

    /** @return string the payload of the chosen time */
    private function pickFirstTime(): string
    {
        $this->start();
        $this->press('clinic|central');
        $days = $this->press('svc|therapy');
        $times = $this->press(self::payloads($days[0])[0]);
        $slot = self::payloads($times[0])[0];
        self::assertStringStartsWith('time|therapy|', $slot);
        self::assertStringContainsString('Напишите одним сообщением', $this->press($slot)[0]->text);

        return $slot;
    }

    /** @return list<Reply> */
    private function start(): array
    {
        return $this->bot->handle(new Update('start:'.++$this->step, Update::START, self::USER, 'Анна'));
    }

    /** @return list<Reply> */
    private function press(string $payload): array
    {
        $key = 'callback:'.++$this->step;

        return $this->bot->handle(new Update($key, Update::BUTTON, self::USER, 'Сотрудник', payload: $payload, callbackId: $key));
    }

    /** @return list<Reply> */
    private function text(string $text): array
    {
        return $this->bot->handle(new Update('message:t'.++$this->step, Update::TEXT, self::USER, 'Анна', $text));
    }

    /** @return list<string> */
    private static function payloads(Reply $reply): array
    {
        $payloads = [];
        foreach ($reply->rows as $row) {
            foreach ($row as $button) {
                if (isset($button['payload'])) {
                    $payloads[] = $button['payload'];
                }
            }
        }

        return $payloads;
    }
}
