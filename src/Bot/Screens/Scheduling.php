<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;

/**
 * Doctors' schedules. Part of the times look taken by other clients, the same for every visitor,
 * so the schedule looks real; the visitor's own bookings take times on top of that.
 */
trait Scheduling
{
    /** @return list<string> doctors of the current clinic who provide the service */
    private function doctorsFor(string $service): array
    {
        $ids = [];
        foreach (Demo::DOCTORS as $id => $doctor) {
            if ($doctor['clinic'] === $this->session->clinic && in_array($service, $doctor['services'], true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function provides(string $doctor, string $service): bool
    {
        return in_array($doctor, $this->doctorsFor($service), true);
    }

    /** @return list<string> "H:i" */
    private static function starts(string $from, string $to, int $step): array
    {
        $minutes = static fn (string $time): int => 60 * (int) substr($time, 0, 2) + (int) substr($time, 3, 2);
        $starts = [];
        for ($minute = $minutes($from); $minute + $step <= $minutes($to); $minute += $step) {
            $starts[] = sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
        }

        return $starts;
    }

    private function works(string $doctor, string $service, string $day): bool
    {
        $weekday = (int) (new \DateTimeImmutable($day, $this->zone))->format('N');
        $info = Demo::DOCTORS[$doctor];

        return in_array($weekday, $info['days'], true)
            && in_array($weekday, Demo::SERVICES[$service]['weekdays'], true)
            && in_array($weekday, Demo::CLINICS[$info['clinic']]['days'], true);
    }

    private static function busy(string $doctor, string $slot): bool
    {
        return crc32($doctor.'|'.$slot) % 100 < Demo::BUSY_PERCENT;
    }

    private static function otherPatient(string $doctor, string $slot): string
    {
        return Demo::OTHER_PATIENTS[crc32('patient|'.$doctor.'|'.$slot) % count(Demo::OTHER_PATIENTS)];
    }

    /** @return array<string, list<string>> free start times "H:i" by day "Y-m-d" */
    private function free(string $service, string $doctor): array
    {
        $info = Demo::SERVICES[$service] ?? null;
        if (null === $info || !$this->provides($doctor, $service)) {
            return [];
        }
        $now = $this->nowSlot();
        $taken = array_flip($this->store->takenStarts($this->session->userId, $doctor));
        $free = [];
        for ($offset = 0; $offset < Demo::DAYS_AHEAD; ++$offset) {
            $day = $this->now()->modify('+'.$offset.' days')->format('Y-m-d');
            if (!$this->works($doctor, $service, $day)) {
                continue;
            }
            foreach (self::starts($info['from'], $info['to'], $info['step']) as $time) {
                $slot = $day.' '.$time;
                if ($slot > $now && !isset($taken[$slot]) && !self::busy($doctor, $slot)) {
                    $free[$day][] = $time;
                }
            }
        }

        return $free;
    }

    /**
     * The doctor's day: every start time of the services they provide.
     *
     * @return list<array{time: string, booking: ?array<string, mixed>, other: ?string}>
     */
    private function doctorDay(string $doctor, string $day): array
    {
        $times = [];
        foreach (Demo::DOCTORS[$doctor]['services'] as $service) {
            if ($this->works($doctor, $service, $day)) {
                $info = Demo::SERVICES[$service];
                $times = [...$times, ...self::starts($info['from'], $info['to'], $info['step'])];
            }
        }
        $times = array_values(array_unique($times));
        sort($times);
        $own = [];
        foreach ($this->store->bookings($this->session->userId) as $booking) {
            if ($booking['doctor'] === $doctor && str_starts_with((string) $booking['starts_at'], $day) && 'cancelled' !== $booking['status']) {
                $own[substr((string) $booking['starts_at'], 11)] = $booking;
            }
        }
        $slots = [];
        foreach ($times as $time) {
            $slot = $day.' '.$time;
            $slots[] = [
                'time' => $time,
                'booking' => $own[$time] ?? null,
                'other' => isset($own[$time]) || !self::busy($doctor, $slot) ? null : self::otherPatient($doctor, $slot),
            ];
        }

        return $slots;
    }

    /** @return array{0: int, 1: int} taken and total times of the doctor over the next working days */
    private function workload(string $doctor, int $days = 5): array
    {
        [$taken, $total, $counted] = [0, 0, 0];
        for ($offset = 1; $offset <= 14 && $counted < $days; ++$offset) {
            $day = $this->now()->modify('+'.$offset.' days')->format('Y-m-d');
            $slots = $this->doctorDay($doctor, $day);
            if ([] === $slots) {
                continue;
            }
            ++$counted;
            foreach ($slots as $slot) {
                ++$total;
                if (null !== $slot['booking'] || null !== $slot['other']) {
                    ++$taken;
                }
            }
        }

        return [$taken, $total];
    }
}
