<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;
use App\Bot\Reply;

/** Dates, names and the texts several screens share. */
trait Formatting
{
    private const array WEEKDAYS = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
    private const array STATUSES = [
        'held' => '⏳ ждёт подтверждения',
        'confirmed' => '✅ подтверждена',
        'cancelled' => '❌ отменена',
        'done' => '✔️ приём состоялся',
        'no_show' => '🚫 неявка',
    ];
    private const string LINE = '────────────';

    /**
     * The demo clock: real time, or the evening of a later day once the visitor moved time forward,
     * so the day that passed is over: its visits took place and tomorrow's reminders went out.
     */
    private function now(): \DateTimeImmutable
    {
        $real = (null === $this->clock ? new \DateTimeImmutable() : ($this->clock)())->setTimezone($this->zone);

        return 0 === $this->session->shift ? $real : $real->modify('+'.$this->session->shift.' days')->setTime(20, 0);
    }

    private function today(): string
    {
        return $this->now()->format('Y-m-d');
    }

    /** "Y-m-d H:i" of the demo clock, comparable with booking starts. */
    private function nowSlot(): string
    {
        return $this->now()->format('Y-m-d H:i');
    }

    private function dayLabel(string $day): string
    {
        $date = new \DateTimeImmutable($day, $this->zone);

        return self::WEEKDAYS[(int) $date->format('N')].' '.$date->format('d.m');
    }

    /** "Пт 18.12 в 09:30" */
    private function slotLabel(string $slot): string
    {
        [$day, $time] = [...explode(' ', $slot, 2), ''];

        return $this->dayLabel($day).' в '.$time;
    }

    private function dateTime(string $slot): string
    {
        return (new \DateTimeImmutable($slot, $this->zone))->format('d.m.Y H:i');
    }

    private function date(string $day): string
    {
        return (new \DateTimeImmutable($day, $this->zone))->format('d.m.Y');
    }

    private function format(int $timestamp): string
    {
        return (new \DateTimeImmutable('@'.$timestamp))->setTimezone($this->zone)->format('d.m.Y H:i');
    }

    /** @return array<string, mixed> */
    private function clinic(): array
    {
        return Demo::CLINICS[(string) $this->session->clinic];
    }

    private function doctorName(?string $id): string
    {
        return Demo::DOCTORS[(string) $id]['short'] ?? 'врач';
    }

    private function serviceTitle(?string $id): string
    {
        return Demo::SERVICES[(string) $id]['title'] ?? 'Приём';
    }

    /** @param array<string, mixed>|null $pet */
    private function petName(?array $pet): string
    {
        return null === $pet ? 'питомец' : (Demo::SPECIES[$pet['species']]['icon'] ?? '🐾').' '.$pet['name'];
    }

    /** @param array<string, mixed> $pet "🐱 Мурка, кошка, британская, 3 года" */
    private function petLine(array $pet): string
    {
        $parts = [$this->petName($pet), Demo::SPECIES[$pet['species']]['label'] ?? 'питомец'];
        if ('' !== (string) $pet['breed']) {
            $parts[] = (string) $pet['breed'];
        }
        if (null !== $pet['birth']) {
            $parts[] = $this->age((string) $pet['birth']);
        }

        return implode(', ', $parts);
    }

    private function age(string $birth): string
    {
        $diff = (new \DateTimeImmutable($birth, $this->zone))->diff($this->now());

        return $diff->y > 0 ? $diff->y.' '.self::plural($diff->y, 'год', 'года', 'лет') : max(1, $diff->m).' мес.';
    }

    private static function plural(int $number, string $one, string $few, string $many): string
    {
        $tens = $number % 100;
        $units = $number % 10;

        return match (true) {
            $tens >= 11 && $tens <= 14 => $many,
            1 === $units => $one,
            $units >= 2 && $units <= 4 => $few,
            default => $many,
        };
    }

    private static function status(?string $status): string
    {
        return self::STATUSES[(string) $status] ?? '';
    }

    /** @return list<list<array{text: string, payload: string}>> */
    private static function nav(string $back): array
    {
        return 'menu' === $back
            ? [[Reply::button('← В главное меню', 'menu')]]
            : [[Reply::button('← Назад', $back)], [Reply::button('🏠 В главное меню', 'menu')]];
    }

    /** A message framed as what someone else sees: a clinic employee or the client. */
    private static function framed(string $header, string $body, string $footer = ''): string
    {
        return $header."\n".self::LINE."\n".$body."\n".self::LINE.('' === $footer ? '' : "\n\n".$footer);
    }

    /** @param array<string, mixed> $inquiry The message clinic staff get about a booking or a request. */
    private function staffText(array $inquiry): string
    {
        $place = Demo::CITY.', '.Demo::CLINICS[$inquiry['clinic']]['name'];
        if ('appointment' === $inquiry['kind']) {
            $pet = $this->store->pet((string) $inquiry['user_id'], (int) $inquiry['pet_id']);
            $lines = [
                'Заявка на запись — '.$place,
                $this->serviceTitle($inquiry['service']).' · врач '.$this->doctorName($inquiry['doctor']),
                '',
                'Питомец: '.(null === $pet ? 'не указан' : $this->petLine($pet)),
                'Комментарий: '.$inquiry['text'],
                '',
                'Дата и время: '.$this->dateTime((string) $inquiry['starts_at']),
            ];
        } else {
            $form = Demo::FORMS[$inquiry['kind']];
            $lines = [$form['kind'].' — '.$place, $form['path'], '', (string) $inquiry['text']];
        }
        $lines[] = '';
        $lines[] = 'Клиент: '.('' === trim((string) $inquiry['author']) ? 'имя не указано' : $inquiry['author']);
        $lines[] = 'Источник: MAX';
        $lines[] = 'Получено: '.$this->format((int) $inquiry['created_at']);
        $lines[] = 'Номер обращения: '.$inquiry['id'];

        return implode("\n", $lines);
    }
}
