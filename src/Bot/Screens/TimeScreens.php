<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;
use App\Bot\Reply;
use App\Bot\Store;

/**
 * "+1 day" moves the demo clock: past bookings become visits, tomorrow's bookings get a reminder,
 * vaccinations due within a week get a reminder too. In the product these run on a schedule.
 */
trait TimeScreens
{
    /** @return list<Reply> */
    private function travel(): array
    {
        ++$this->session->shift;
        $events = [...$this->visitsHappened(), ...$this->appointmentReminders(), ...$this->vaccinationReminders()];
        $text = '⏩ **Прошёл день.** В демо сейчас вечер, '.$this->dayLabel($this->today()).'.';
        if ([] !== $events) {
            $text .= ' Вот что бот отправил клиенту за день:';
        } elseif (null !== ($next = $this->nextBooking())) {
            $text .= "\n\nЗа день событий не было. Ближайшая запись — ".$this->slotLabel((string) $next['starts_at'])
                .': напоминание придёт накануне, а после приёма бот попросит оценить визит.';
        } else {
            $text .= "\n\nЗа день событий не было. Запишитесь на приём и перемотайте время: накануне придёт напоминание, а после приёма — просьба оценить визит.";
        }

        return [new Reply($text), ...$events, $this->menu()];
    }

    /** @return list<Reply> */
    private function visitsHappened(): array
    {
        $replies = [];
        foreach ($this->store->bookings($this->session->userId) as $booking) {
            if (!in_array($booking['status'], Store::ACTIVE, true) || $booking['starts_at'] > $this->nowSlot()) {
                continue;
            }
            $this->completeVisit($booking, 'автоматически');
            $pet = $this->store->pet($this->session->userId, (int) $booking['pet_id']);
            $replies[] = new Reply('🏥 **Приём состоялся:** '.$this->serviceTitle($booking['service']).', '.$this->petName($pet).', '.$this->doctorName($booking['doctor'])
                .', '.$this->dateTime((string) $booking['starts_at'])."\n\nЗапись о визите добавлена в медкарту. В роли «Врач» приём можно провести вручную: с заключением и анализами.");
            $replies[] = $this->reviewRequest($booking);
        }

        return $replies;
    }

    /**
     * Closes the booking as a visit and writes it into the medical record; a vaccination also sets the next date.
     *
     * @param array<string, mixed> $booking
     */
    private function completeVisit(array $booking, string $by): bool
    {
        $id = (int) $booking['id'];
        if (!$this->store->changeStatus($id, 'done', Store::ACTIVE, $by, $this->now()->getTimestamp())) {
            return false;
        }
        $service = Demo::SERVICES[$booking['service']];
        $day = substr((string) $booking['starts_at'], 0, 10);
        if (isset($service['revaccinate_days'])) {
            $next = (new \DateTimeImmutable($day, $this->zone))->modify('+'.$service['revaccinate_days'].' days')->format('Y-m-d');
            $this->store->addRecord($this->session->userId, (int) $booking['pet_id'], $day, 'vaccine', $service['title'], 'Проведена, без реакций.', $booking['doctor'], $next, $id);
        } elseif (!$this->store->hasRecordFor($id, 'visit')) {
            $this->store->addRecord($this->session->userId, (int) $booking['pet_id'], $day, 'visit', $service['title'], 'Приём проведён. Жалоба: '.$booking['text'], $booking['doctor'], null, $id);
        }

        return true;
    }

    /** @return ?array<string, mixed> the visitor's nearest active booking */
    private function nextBooking(): ?array
    {
        foreach ($this->store->bookings($this->session->userId) as $booking) {
            if (in_array($booking['status'], Store::ACTIVE, true) && $booking['starts_at'] > $this->nowSlot()) {
                return $booking;
            }
        }

        return null;
    }

    /** @return list<Reply> reminders of tomorrow's bookings, sent the evening before */
    private function appointmentReminders(): array
    {
        $tomorrow = $this->now()->modify('+1 day')->format('Y-m-d');
        $replies = [];
        foreach ($this->store->bookings($this->session->userId) as $booking) {
            if (!in_array($booking['status'], Store::ACTIVE, true) || 1 === (int) $booking['reminded'] || substr((string) $booking['starts_at'], 0, 10) > $tomorrow) {
                continue;
            }
            $this->store->markReminded((int) $booking['id']);
            $pet = $this->store->pet($this->session->userId, (int) $booking['pet_id']);
            $clinic = Demo::CLINICS[$booking['clinic']];
            $id = $booking['id'];
            $replies[] = new Reply('🔔 **Напоминание о приёме**'."\n\n".$this->slotLabel((string) $booking['starts_at']).' — '.$this->serviceTitle($booking['service'])
                ."\nПациент: ".$this->petName($pet)."\nВрач: ".$this->doctorName($booking['doctor'])."\n".$clinic['name'].', '.$clinic['address']
                ."\n\nПожалуйста, подтвердите визит:", [
                    [Reply::button('✅ Приду', 'remind|ok|'.$id), Reply::button('🔁 Перенести', 'remind|move|'.$id), Reply::button('❌ Отменить', 'remind|cancel|'.$id)],
                ]);
        }

        return $replies;
    }

    /** @return list<Reply> */
    private function vaccinationReminders(): array
    {
        $byPet = [];
        foreach ($this->store->dueVaccinations($this->session->userId, $this->now()->modify('+7 days')->format('Y-m-d')) as $record) {
            $this->store->markRecordReminded((int) $record['id']);
            $byPet[(int) $record['pet_id']][] = $record;
        }
        $replies = [];
        foreach ($byPet as $petId => $records) {
            $pet = $this->store->pet($this->session->userId, $petId);
            [$lines, $rows] = [[], []];
            foreach ($records as $record) {
                $lines[] = '• '.$record['title'].' — до '.$this->date((string) $record['next_due']);
                $service = str_contains((string) $record['title'], 'бешенств') ? 'rabies' : 'vaccination';
                $rows[$service] = [Reply::button('📅 '.$this->serviceTitle($service), 'svc|'.$service)];
            }
            $replies[] = new Reply('💉 **Пора на прививку: '.$this->petName($pet)."**\n\n".implode("\n", $lines)
                ."\n\nЗапишитесь заранее — бот покажет свободное время.", array_values($rows));
        }

        return $replies;
    }
}
