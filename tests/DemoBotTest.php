<?php

declare(strict_types=1);

namespace App\Tests;

use App\Ai\Ai;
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
        $this->bot = self::bot(new Ai(''));
    }

    public function testFirstVisitAsksForClinic(): void
    {
        $replies = $this->start();

        self::assertCount(1, $replies);
        self::assertStringContainsString('Демо-бот', $replies[0]->text);
        self::assertSame(['clinic|central', 'clinic|north'], self::payloads($replies[0]));
    }

    public function testBookingGoesThroughDoctorAndPetAndIsConfirmedByStaff(): void
    {
        $id = $this->book();
        $taken = $this->press('time|therapy|ivanova|'.$this->bookedSlot());
        self::assertStringContainsString('уже недоступно', $taken[0]->text);

        $decided = $this->press('staff|confirm|'.$id);
        self::assertCount(3, $decided);
        self::assertStringContainsString('✅ Подтверждено', $decided[0]->text);
        self::assertSame([], $decided[0]->rows);
        self::assertStringContainsString('Ваша запись подтверждена', $decided[1]->text);
        self::assertContains('book', self::payloads($decided[2]));

        self::assertCount(1, $this->press('staff|cancel|'.$id));
    }

    public function testNextDayCompletesVisitAsksForRatingAndRemindsOfVaccination(): void
    {
        $id = $this->book();

        $text = self::texts($this->press('travel'));
        self::assertStringContainsString('Прошёл день', $text);
        self::assertStringContainsString('Приём состоялся', $text);
        self::assertStringContainsString('Как прошёл приём', $text);
        self::assertStringContainsString('Пора на прививку: 🐶 Рекс', $text);
        self::assertStringNotContainsString('Пора на прививку', self::texts($this->press('travel')));

        self::assertStringContainsString('разберётся лично', $this->press('rate|'.$id.'|2')[0]->text);
        $replies = $this->text('Долго ждали в очереди, почти час');
        self::assertCount(3, $replies);
        self::assertStringContainsString('сигнал о низкой оценке', $replies[1]->text);
        self::assertStringContainsString('ожидание', $replies[1]->text);
        self::assertStringContainsString('ИИ не подключён', $replies[1]->text);
        self::assertStringContainsString('уже оценили', $this->press('rate|'.$id.'|5')[0]->text);
    }

    public function testReminderTheDayBeforeLetsTheClientCancel(): void
    {
        $id = $this->book(dayIndex: 2);
        $found = false;
        for ($i = 0; $i < 10 && !$found; ++$i) {
            $found = str_contains(self::texts($this->press('travel')), 'Напоминание о приёме');
        }
        self::assertTrue($found);

        $replies = $this->press('remind|cancel|'.$id);
        self::assertStringContainsString('отменена', $replies[0]->text);
        self::assertStringContainsString('Эта запись уже неактуальна', $this->press('remind|ok|'.$id)[0]->text);
    }

    public function testDoctorSeesTheBookingWritesConclusionAndTests(): void
    {
        $id = $this->book();
        $this->press('role|doctor');
        self::assertStringContainsString('Иванова Анна Сергеевна', $this->press('doctor|ivanova')[0]->text);

        $schedule = $this->press('sched|'.substr($this->bookedSlot(), 0, 10))[0];
        self::assertStringContainsString('ваша запись', $schedule->text);
        self::assertContains('appt|'.$id, self::payloads($schedule));

        $this->press('concl|'.$id);
        $saved = $this->text('Ринит. Капли в нос 5 дней.');
        self::assertStringContainsString('Заключение сохранено', $saved[0]->text);
        self::assertStringContainsString('Итоги приёма', $saved[1]->text);

        self::assertStringContainsString('Готовы анализы', $this->press('lab|'.$id.'|cbc')[1]->text);
        $finished = $this->press('finish|'.$id);
        self::assertStringContainsString('Приём завершён', $finished[0]->text);
        self::assertStringContainsString('Как прошёл приём', $finished[1]->text);
        self::assertStringContainsString('Ринит', $this->press('hist|1')[0]->text);
        self::assertStringContainsString('уже закрыт', $this->press('noshow|'.$id)[0]->text);

        $this->press('crm');
        self::assertStringContainsString('Визиты:** 1', $this->text('+7 900')[0]->text);
    }

    public function testManagerReports(): void
    {
        $this->start();
        $this->press('clinic|central');
        $this->press('role|manager');

        self::assertStringContainsString('Записи через бота:** 146', $this->press('report')[0]->text);
        self::assertStringContainsString('Иванова А. С.', $this->press('load')[0]->text);
        self::assertStringContainsString('ИИ-сводка недели', $this->press('reviews')[0]->text);
        $compare = $this->press('compare')[0]->text;
        self::assertStringContainsString('Центральная ветклиника', $compare);
        self::assertStringContainsString('Ветпункт «Северный»', $compare);
    }

    public function testRepeatedUpdateIsIgnored(): void
    {
        $update = new Update('message:1', Update::START, self::USER);

        self::assertNotSame([], $this->bot->handle($update));
        self::assertSame([], $this->bot->handle($update));
    }

    public function testResetRestoresTheDemo(): void
    {
        $id = $this->book();
        $this->press('petadd');
        $this->text('Кеша');
        $this->press('species|other');

        $replies = $this->press('reset');
        self::assertStringContainsString('Демо сброшено', $replies[0]->text);
        self::assertSame(['clinic|central', 'clinic|north'], self::payloads($replies[0]));
        $this->press('clinic|central');
        self::assertCount(2, array_filter(self::payloads($this->press('pets')[0]), static fn (string $payload): bool => str_starts_with($payload, 'pet|')));
        self::assertStringContainsString('не найдена', $this->press('staff|confirm|'.$id)[0]->text);
    }

    public function testMockupsOfComingFeatures(): void
    {
        $this->start();
        $this->press('clinic|north');

        self::assertContains('mock|calls', self::payloads($this->press('soon')[0]));
        $payments = $this->press('mock|payments')[0];
        self::assertStringContainsString('Счёт', $payments->text);
        self::assertContains('pay', self::payloads($payments));
    }

    public function testFreeTextWithoutAiShowsMenu(): void
    {
        $this->start();
        $this->press('clinic|central');

        $replies = $this->text('привет');
        self::assertStringStartsWith('Пожалуйста, выберите вариант кнопкой.', $replies[0]->text);
        self::assertContains('book', self::payloads($replies[0]));
    }

    public function testFreeTextGoesToAiAssistant(): void
    {
        $this->bot = self::bot(new class('key') extends Ai {
            public function answer(string $question, string $facts): ?string
            {
                return str_contains($facts, 'Иванова Анна Сергеевна') ? 'Прививка для собак стоит 2200 ₽.' : null;
            }
        });
        $this->start();
        $this->press('clinic|central');

        $replies = $this->text('Сколько стоит прививка?');
        self::assertStringContainsString('ИИ-ассистент', $replies[0]->text);
        self::assertStringContainsString('2200 ₽', $replies[0]->text);
    }

    private static function bot(Ai $ai): DemoBot
    {
        // Wednesday morning: every time of the day is still ahead.
        $now = new \DateTimeImmutable('2026-12-16 07:00', new \DateTimeZone('Europe/Moscow'));

        return new DemoBot(new Store(':memory:'), $ai, 'Europe/Moscow', static fn (): \DateTimeImmutable => $now);
    }

    private string $slot = '';

    /** Books therapy with Ivanova for Murka; returns the booking id. */
    private function book(int $dayIndex = 0): int
    {
        $this->start();
        $this->press('clinic|central');
        self::assertSame(['doc|therapy|ivanova', 'doc|therapy|orlov'], array_slice(self::payloads($this->press('svc|therapy')[0]), 0, 2));
        $days = self::payloads($this->press('doc|therapy|ivanova')[0]);
        $times = self::payloads($this->press($days[$dayIndex])[0]);
        self::assertStringStartsWith('time|therapy|ivanova|', $times[0]);
        $this->slot = substr($times[0], strlen('time|therapy|ivanova|'));
        self::assertSame(['bpet|1', 'bpet|2'], array_slice(self::payloads($this->press($times[0])[0]), 0, 2));
        self::assertStringContainsString('Мурка', $this->press('bpet|1')[0]->text);

        $replies = $this->text('Чихает второй день, +7 900 000-00-00');
        self::assertCount(2, $replies);
        self::assertStringContainsString('принята', $replies[0]->text);
        self::assertStringContainsString('Так заявку увидит сотрудник', $replies[1]->text);
        self::assertStringContainsString('🐱 Мурка', $replies[1]->text);
        self::assertStringContainsString('Иванова А. С.', $replies[1]->text);
        [$confirm] = self::payloads($replies[1]);

        return (int) substr($confirm, strlen('staff|confirm|'));
    }

    /** "Y-m-d|H:i" of the last booking. */
    private function bookedSlot(): string
    {
        return $this->slot;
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

        return $this->bot->handle(new Update($key, Update::BUTTON, self::USER, 'Анна', payload: $payload, callbackId: $key));
    }

    /** @return list<Reply> */
    private function text(string $text): array
    {
        return $this->bot->handle(new Update('message:t'.++$this->step, Update::TEXT, self::USER, 'Анна', $text));
    }

    /** @param list<Reply> $replies */
    private static function texts(array $replies): string
    {
        return implode("\n\n", array_map(static fn (Reply $reply): string => $reply->text, $replies));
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
