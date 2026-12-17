<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;
use App\Bot\Reply;
use App\Bot\Store;

/** Booking: service → doctor → day → time → pet → comment; the client's bookings, reminders and staff decisions. */
trait BookingScreens
{
    private const string SLOT_TAKEN = 'К сожалению, это время уже недоступно. Выберите другое.';

    private function services(): Reply
    {
        $this->session->go(null);
        $rows = [];
        foreach (Demo::SERVICES as $id => $service) {
            if ([] !== $this->doctorsFor($id)) {
                $rows[] = [Reply::button($service['title'], 'svc|'.$id)];
            }
        }

        return new Reply("**Запись на приём**\n\nВыберите услугу. Бот покажет только свободное время.", [...$rows, ...self::nav('menu')]);
    }

    private function serviceDoctors(string $service): Reply
    {
        $doctors = $this->doctorsFor($service);
        if ([] === $doctors) {
            return $this->services();
        }
        if (1 === count($doctors)) {
            return $this->days($service, $doctors[0]);
        }
        $this->session->go(null);
        $rows = array_map(static fn (string $id): array => [Reply::button('👩‍⚕️ '.Demo::DOCTORS[$id]['short'].' — '.Demo::DOCTORS[$id]['title'], 'doc|'.$service.'|'.$id)], $doctors);
        $info = Demo::SERVICES[$service];

        return new Reply('**'.$info['title']."**\n".$info['note']."\n\nВыберите врача:", [...$rows, ...self::nav('book')]);
    }

    private function days(string $service, string $doctor, string $prefix = ''): Reply
    {
        if (!$this->provides($doctor, $service)) {
            return $this->services();
        }
        $this->session->go('book', ['svc' => $service, 'doc' => $doctor]);
        $back = count($this->doctorsFor($service)) > 1 ? 'svc|'.$service : 'book';
        $free = $this->free($service, $doctor);
        if ([] === $free) {
            return new Reply($prefix.'Сейчас нет свободного времени у этого врача. Выберите другого врача или позвоните нам.', self::nav($back));
        }
        $buttons = array_map(fn (string $day): array => Reply::button($this->dayLabel($day), 'day|'.$service.'|'.$doctor.'|'.$day), array_keys($free));
        $info = Demo::SERVICES[$service];

        return new Reply($prefix.'**'.$info['title'].'** · '.$this->doctorName($doctor)."\n".$info['note']."\n\nВыберите день:", [...array_chunk($buttons, 3), ...self::nav($back)]);
    }

    private function times(string $service, string $doctor, string $day): Reply
    {
        $free = $this->free($service, $doctor);
        if (!isset($free[$day])) {
            return $this->days($service, $doctor, self::SLOT_TAKEN."\n\n");
        }
        $this->session->go('book', ['svc' => $service, 'doc' => $doctor]);
        $buttons = array_map(static fn (string $time): array => Reply::button($time, 'time|'.$service.'|'.$doctor.'|'.$day.'|'.$time), $free[$day]);

        return new Reply('**'.$this->serviceTitle($service).'** · '.$this->doctorName($doctor)."\n\nВыберите время на ".$this->dayLabel($day).':', [
            ...array_chunk($buttons, 4),
            [Reply::button('← Другой день', 'doc|'.$service.'|'.$doctor)],
            [Reply::button('🏠 В главное меню', 'menu')],
        ]);
    }

    private function pickTime(string $service, string $doctor, string $day, string $time): Reply
    {
        if (!in_array($time, $this->free($service, $doctor)[$day] ?? [], true)) {
            return $this->days($service, $doctor, self::SLOT_TAKEN."\n\n");
        }
        $this->session->go('book', ['svc' => $service, 'doc' => $doctor, 'slot' => $day.' '.$time]);
        $rows = array_map(fn (array $pet): array => [Reply::button($this->petName($pet), 'bpet|'.$pet['id'])], $this->store->pets($this->session->userId));

        return new Reply('**'.$this->serviceTitle($service).'**, '.$this->slotLabel($day.' '.$time)."\nВрач: ".$this->doctorName($doctor)."\n\nДля кого запись?", [
            ...$rows,
            [Reply::button('← Другое время', 'day|'.$service.'|'.$doctor.'|'.$day)],
            [Reply::button('🏠 В главное меню', 'menu')],
        ]);
    }

    private function pickPet(int $petId): Reply
    {
        $data = $this->session->data;
        $pet = $this->store->pet($this->session->userId, $petId);
        if ('book' !== $this->session->screen || !isset($data['slot'], $data['svc'], $data['doc']) || null === $pet) {
            return $this->services();
        }
        $this->session->go('book', [...$data, 'pet' => (string) $petId]);
        [$day] = explode(' ', $data['slot']);

        return new Reply('**'.$this->serviceTitle($data['svc']).'**, '.$this->slotLabel($data['slot'])."\nВрач: ".$this->doctorName($data['doc'])."\nПациент: ".$this->petLine($pet)."\n\n".Demo::SERVICES[$data['svc']]['prompt'], [
            [Reply::button('← Другое время', 'day|'.$data['svc'].'|'.$data['doc'].'|'.$day)],
            [Reply::button('🏠 В главное меню', 'menu')],
        ]);
    }

    /** @return list<Reply> */
    private function submitBooking(string $text): array
    {
        $data = $this->session->data;
        if (!isset($data['slot'], $data['svc'], $data['doc'], $data['pet'])) {
            return [$this->menu(self::CHOOSE_BUTTON."\n\n")];
        }
        [$day, $time] = explode(' ', $data['slot']);
        if (!in_array($time, $this->free($data['svc'], $data['doc'])[$day] ?? [], true)) {
            return [$this->days($data['svc'], $data['doc'], self::SLOT_TAKEN."\n\n")];
        }
        $id = $this->store->addBooking($this->session->userId, $this->update->userName, (string) $this->session->clinic, $data['svc'], $data['doc'], (int) $data['pet'], $data['slot'], $text, $this->now()->getTimestamp());
        if (null === $id) {
            return [$this->days($data['svc'], $data['doc'], self::SLOT_TAKEN."\n\n")];
        }
        $this->session->go(null);

        return [
            new Reply('✅ Спасибо! Заявка на '.$this->dateTime($data['slot']).' принята. С вами свяжутся, чтобы подтвердить время.'),
            new Reply(
                self::framed(
                    '👩‍⚕️ **Так заявку увидит сотрудник клиники** — в рабочем чате MAX и на почте:',
                    $this->staffText((array) $this->store->inquiry($id))."\n\nСтатус: бронь. После звонка клиенту нажмите «Подтвердить» или «Отменить».",
                    '👇 Нажмите кнопку за сотрудника — и увидите, что получит клиент.',
                ),
                [[Reply::button('✅ Подтвердить', 'staff|confirm|'.$id), Reply::button('❌ Отменить', 'staff|cancel|'.$id)]],
            ),
        ];
    }

    /**
     * A clinic employee confirmed or cancelled the booking in the staff chat.
     *
     * @return list<Reply>
     */
    private function decide(string $action, int $id): array
    {
        $booking = $this->ownBooking($id);
        if (null === $booking || !in_array($action, ['confirm', 'cancel'], true)) {
            return [new Reply('Заявка не найдена: возможно, демо было сброшено.'), $this->menu()];
        }
        $by = '' === trim($this->update->userName) ? 'сотрудник' : $this->update->userName;
        $changed = $this->store->changeStatus($id, 'confirm' === $action ? 'confirmed' : 'cancelled', ['held'], $by, $this->now()->getTimestamp());
        $booking = (array) $this->store->inquiry($id);
        $status = match ($booking['status']) {
            'confirmed' => '✅ Подтверждено: '.$booking['decided_by'].', '.$this->format((int) $booking['decided_at']),
            'cancelled' => '❌ Отменено: '.$booking['decided_by'].', '.$this->format((int) $booking['decided_at']),
            default => 'Статус: '.self::status($booking['status']),
        };
        $card = new Reply(self::framed('👩‍⚕️ **Так заявку увидит сотрудник клиники** — в рабочем чате MAX и на почте:', $this->staffText($booking)."\n\n".$status));
        if (!$changed) {
            return [$card];
        }
        $place = $this->serviceTitle($booking['service']).', '.Demo::CLINICS[$booking['clinic']]['name'];
        $when = $this->dateTime((string) $booking['starts_at']);
        $client = 'confirmed' === $booking['status']
            ? "Ваша запись подтверждена.\n\n".$place."\nВрач: ".$this->doctorName($booking['doctor'])."\n".$when."\n\nЗа день до приёма пришлём напоминание. Ждём вас!"
            : 'К сожалению, ваша заявка на '.$when.' ('.$place.") отменена.\n\nВы можете выбрать другое время в меню бота.";
        $after = 'confirmed' === $booking['status'] ? 'Время закреплено за клиентом.' : 'Время снова свободно — его можно выбрать при записи.';

        return [$card, new Reply(self::framed('📱 **Так ответ увидит клиент:**', $client, $after)), $this->menu()];
    }

    private function myBookings(): Reply
    {
        $this->session->go(null);
        $now = $this->nowSlot();
        [$upcoming, $past, $rows] = [[], [], []];
        foreach ($this->store->bookings($this->session->userId) as $booking) {
            $pet = $this->store->pet($this->session->userId, (int) $booking['pet_id']);
            $line = '• '.$this->slotLabel((string) $booking['starts_at']).' — '.$this->serviceTitle($booking['service']).', '.$this->petName($pet)
                .' ('.$this->doctorName($booking['doctor']).') — '.self::status($booking['status']);
            if (in_array($booking['status'], Store::ACTIVE, true) && $booking['starts_at'] > $now) {
                $upcoming[] = $line;
                $rows[] = [Reply::button($this->slotLabel((string) $booking['starts_at']).' · '.$pet['name'], 'mybk|'.$booking['id'])];
            } else {
                $past[] = $line;
            }
        }
        $requests = count($this->store->requests($this->session->userId));
        $text = "📋 **Мои записи**\n\n**Предстоящие:**\n".([] === $upcoming ? 'нет' : implode("\n", $upcoming));
        if ([] !== $past) {
            $text .= "\n\n**Прошедшие и отменённые:**\n".implode("\n", array_slice($past, -5));
        }
        if ($requests > 0) {
            $text .= "\n\nОбращений в клинику: ".$requests.'.';
        }
        if ([] !== $rows) {
            $text .= "\n\nЗапись можно перенести или отменить — откройте её кнопкой.";
        }

        return new Reply($text, [...$rows, [Reply::button('📅 Записаться на приём', 'book')], ...self::nav('menu')]);
    }

    private function myBooking(int $id): Reply
    {
        $booking = $this->ownBooking($id);
        if (null === $booking) {
            return $this->myBookings();
        }
        $this->session->go(null);
        $pet = $this->store->pet($this->session->userId, (int) $booking['pet_id']);
        $text = '**'.$this->serviceTitle($booking['service'])."**\n".$this->slotLabel((string) $booking['starts_at'])
            ."\nПациент: ".$this->petName($pet)."\nВрач: ".$this->doctorName($booking['doctor'])
            ."\n".Demo::CLINICS[$booking['clinic']]['name'].', '.Demo::CLINICS[$booking['clinic']]['address']
            ."\n\nСтатус: ".self::status($booking['status']);
        $rows = in_array($booking['status'], Store::ACTIVE, true)
            ? [[Reply::button('🔁 Перенести', 'remind|move|'.$id), Reply::button('❌ Отменить', 'remind|cancel|'.$id)]]
            : [];

        return new Reply($text, [...$rows, ...self::nav('my')]);
    }

    /**
     * The client answered a reminder or changed a booking: come, move or cancel.
     *
     * @return list<Reply>
     */
    private function reminderAction(string $action, int $id): array
    {
        $booking = $this->ownBooking($id);
        if (null === $booking || !in_array($booking['status'], Store::ACTIVE, true)) {
            return [new Reply('Эта запись уже неактуальна.'), $this->menu()];
        }
        $when = $this->dateTime((string) $booking['starts_at']);
        if ('ok' === $action) {
            return [new Reply('✅ Спасибо! Ждём вас '.$when.".\n\n👩‍⚕️ В чате клиники отметится, что клиент подтвердил визит."), $this->menu()];
        }
        $this->store->changeStatus($id, 'cancelled', Store::ACTIVE, 'клиент', $this->now()->getTimestamp());
        if ('move' === $action) {
            return [$this->days((string) $booking['service'], (string) $booking['doctor'], '🔁 Прежняя запись на '.$when." отменена, время освобождено.\n\n")];
        }
        $staff = self::framed('👩‍⚕️ **Сотрудники увидят в чате клиники:**', 'Клиент отменил запись: '.$this->serviceTitle($booking['service']).', '.$when.', врач '.$this->doctorName($booking['doctor']));

        return [new Reply('❌ Запись на '.$when." отменена. Время освобождено для других клиентов.\n\n".$staff), $this->menu()];
    }

    /** @return ?array<string, mixed> */
    private function ownBooking(int $id): ?array
    {
        $booking = $this->store->inquiry($id);

        return null !== $booking && $booking['user_id'] === $this->session->userId && 'appointment' === $booking['kind'] ? $booking : null;
    }
}
