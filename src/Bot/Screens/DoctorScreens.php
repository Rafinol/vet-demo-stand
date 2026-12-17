<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;
use App\Bot\Reply;
use App\Bot\Session;
use App\Bot\Store;

/** The doctor's side: the day's schedule, the appointment, conclusion and tests into the medical record, client search. */
trait DoctorScreens
{
    private function doctorChoice(): Reply
    {
        $this->session->go(null);
        $rows = [];
        foreach (Demo::DOCTORS as $id => $doctor) {
            if ($doctor['clinic'] === $this->session->clinic) {
                $rows[] = [Reply::button('👩‍⚕️ '.$doctor['short'].' — '.$doctor['title'], 'doctor|'.$id)];
            }
        }

        return new Reply('👩‍⚕️ **Режим врача** — '.$this->clinic()['name']."\n\nЗа кого из врачей посмотреть?", [...$rows, [Reply::button('🎭 Сменить роль', 'roles')]]);
    }

    private function chooseDoctor(string $id): Reply
    {
        if ((Demo::DOCTORS[$id]['clinic'] ?? null) !== $this->session->clinic) {
            return $this->doctorChoice();
        }
        $this->session->doctor = $id;
        $this->session->role = Session::DOCTOR;

        return $this->menu();
    }

    private function doctorMenu(string $prefix): Reply
    {
        $doctor = $this->session->doctor;
        if (null === $doctor || (Demo::DOCTORS[$doctor]['clinic'] ?? null) !== $this->session->clinic) {
            return $this->doctorChoice();
        }
        $info = Demo::DOCTORS[$doctor];
        $today = $this->today();
        $slots = $this->doctorDay($doctor, $today);
        $text = $prefix.'👩‍⚕️ **'.$info['name'].'**, '.$info['title']."\n".$this->clinic()['name'].' · 📆 '.$this->dayLabel($today)."\n\n";
        if ([] === $slots) {
            $text .= 'Сегодня не приёмный день.';
        } else {
            $patients = count(array_filter($slots, static fn (array $slot): bool => null !== $slot['booking'] || null !== $slot['other']));
            $own = count(array_filter($slots, static fn (array $slot): bool => null !== $slot['booking']));
            $text .= 'Сегодня пациентов: '.$patients.', из них ваших демо-записей: '.$own.'.';
        }
        $text .= "\n\nЗаписи, которые вы сделали в роли клиента, появляются в расписании этого врача — откройте их и проведите приём.";
        $tomorrow = $this->now()->modify('+1 day')->format('Y-m-d');

        return new Reply($text, [
            [Reply::button('📅 Сегодня', 'sched|'.$today), Reply::button('📅 Завтра', 'sched|'.$tomorrow)],
            [Reply::button('🔎 Найти клиента', 'crm')],
            [Reply::button('⏩ +1 день', 'travel'), Reply::button('🎭 Сменить роль', 'roles')],
            [Reply::button('👤 Другой врач', 'doctors'), Reply::button('🔄 Сброс', 'reset')],
        ]);
    }

    private function schedule(string $day): Reply
    {
        $doctor = $this->session->doctor;
        if (null === $doctor || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) {
            return $this->menu();
        }
        $this->session->go(null);
        $lines = $rows = [];
        foreach ($this->doctorDay($doctor, $day) as $slot) {
            $booking = $slot['booking'];
            if (null !== $booking) {
                $pet = $this->store->pet($this->session->userId, (int) $booking['pet_id']);
                $lines[] = $slot['time'].' — 🟢 **'.$this->petName($pet).'** · ваша запись, '.self::status($booking['status']);
                $rows[] = [Reply::button($slot['time'].' · '.$pet['name'], 'appt|'.$booking['id'])];
            } else {
                $lines[] = $slot['time'].' — '.($slot['other'] ?? 'свободно');
            }
        }
        $text = '📅 **Расписание: '.$this->dayLabel($day).'** — '.$this->doctorName($doctor)."\n\n";
        $text .= [] === $lines ? 'Не приёмный день.' : implode("\n", $lines);
        if ([] !== $lines && [] === $rows) {
            $text .= "\n\nВаших записей на этот день нет. Запишитесь к этому врачу в роли клиента — запись появится здесь.";
        }
        $date = new \DateTimeImmutable($day, $this->zone);
        $nav = [];
        if ($day > $this->today()) {
            $nav[] = Reply::button('← '.$this->dayLabel($date->modify('-1 day')->format('Y-m-d')), 'sched|'.$date->modify('-1 day')->format('Y-m-d'));
        }
        $nav[] = Reply::button($this->dayLabel($date->modify('+1 day')->format('Y-m-d')).' →', 'sched|'.$date->modify('+1 day')->format('Y-m-d'));

        return new Reply($text, [...$rows, $nav, [Reply::button('← Меню врача', 'menu')]]);
    }

    private function appointment(int $id): Reply
    {
        $booking = $this->ownBooking($id);
        if (null === $booking) {
            return $this->menu();
        }
        $this->session->go(null);
        $pet = $this->store->pet($this->session->userId, (int) $booking['pet_id']);
        $records = null === $pet ? [] : $this->store->records($this->session->userId, (int) $pet['id']);
        $lastVisit = current(array_filter($records, static fn (array $record): bool => 'visit' === $record['kind']));
        $text = '🩺 **Приём '.$this->slotLabel((string) $booking['starts_at']).'** — '.$this->serviceTitle($booking['service'])
            ."\n\nПациент: ".(null === $pet ? 'не указан' : $this->petLine($pet))
            ."\nВладелец: ".('' === trim((string) $booking['author']) ? 'имя не указано' : $booking['author'])
            ."\nЖалоба и контакты: ".$booking['text']
            ."\nСтатус: ".self::status($booking['status']);
        if (false !== $lastVisit) {
            $text .= "\n\n📋 Из медкарты: ".$this->date((string) $lastVisit['day']).' — '.$lastVisit['title'].'. '.$lastVisit['text'];
        }
        $active = in_array($booking['status'], Store::ACTIVE, true);
        $rows = [[Reply::button('📝 Заключение', 'concl|'.$id), Reply::button('🧪 Анализы', 'labs|'.$id)]];
        if ($active) {
            $rows[] = [Reply::button('🏁 Завершить приём', 'finish|'.$id), Reply::button('🚫 Не пришёл', 'noshow|'.$id)];
        }
        if (null !== $pet) {
            $rows[] = [Reply::button('📋 Медкарта', 'hist|'.$pet['id'])];
        }
        $rows[] = [Reply::button('← К расписанию', 'sched|'.substr((string) $booking['starts_at'], 0, 10))];

        return new Reply($text, $rows);
    }

    private function askConclusion(int $id): Reply
    {
        if (null === $this->ownBooking($id)) {
            return $this->menu();
        }
        $this->session->go('concl|'.$id);

        return new Reply("📝 **Заключение**\n\nНапишите диагноз, назначения и рекомендации. Заключение попадёт в медкарту, а клиент получит итоги приёма.", [[Reply::button('← К приёму', 'appt|'.$id)]]);
    }

    /** @return list<Reply> */
    private function saveConclusion(int $id, string $text): array
    {
        $booking = $this->ownBooking($id);
        if (null === $booking) {
            return [$this->menu()];
        }
        $this->session->go(null);
        $day = substr((string) $booking['starts_at'], 0, 10);
        $this->store->addRecord($this->session->userId, (int) $booking['pet_id'], $day, 'visit', $this->serviceTitle($booking['service']), $text, $booking['doctor'], null, $id);
        $pet = $this->store->pet($this->session->userId, (int) $booking['pet_id']);
        $client = '📋 **Итоги приёма** '.$this->date($day).': '.$this->petName($pet)."\n".$this->serviceTitle($booking['service']).', врач '.$this->doctorName($booking['doctor'])
            ."\n\n".$text."\n\nВся история — в разделе «Питомцы и медкарта».";

        return [
            new Reply('✅ Заключение сохранено в медкарте.'),
            new Reply(self::framed('📱 **Так итоги приёма получит клиент:**', $client)),
            $this->appointment($id),
        ];
    }

    private function labChoice(int $id): Reply
    {
        if (null === $this->ownBooking($id)) {
            return $this->menu();
        }
        $this->session->go(null);
        $rows = [];
        foreach (Demo::ANALYSES as $code => $analysis) {
            $rows[] = [Reply::button('🧪 '.$analysis['title'], 'lab|'.$id.'|'.$code)];
        }

        return new Reply("🧪 **Результаты анализов**\n\nВыберите анализ — в демо подставятся примерные значения. В рабочей версии результат загружается из лаборатории или файлом.", [...$rows, [Reply::button('← К приёму', 'appt|'.$id)]]);
    }

    /** @return list<Reply> */
    private function addLab(int $id, string $code): array
    {
        $booking = $this->ownBooking($id);
        $analysis = Demo::ANALYSES[$code] ?? null;
        if (null === $booking || null === $analysis) {
            return [$this->menu()];
        }
        $this->store->addRecord($this->session->userId, (int) $booking['pet_id'], $this->today(), 'analysis', $analysis['title'], $analysis['result']."\n".$analysis['summary'], $booking['doctor'], null, $id);
        $pet = $this->store->pet($this->session->userId, (int) $booking['pet_id']);
        $client = '🧪 **Готовы анализы: '.$this->petName($pet)."**\n\n**".$analysis['title']."**\n".$analysis['result']."\n\nКомментарий врача: ".$analysis['summary'];

        return [
            new Reply('✅ Результат добавлен в медкарту.'),
            new Reply(self::framed('📱 **Так клиент получит результат:**', $client)),
            $this->appointment($id),
        ];
    }

    /** @return list<Reply> */
    private function finish(int $id): array
    {
        $booking = $this->ownBooking($id);
        if (null === $booking || !$this->completeVisit($booking, $this->doctorName($booking['doctor']))) {
            return [new Reply('Этот приём уже закрыт.'), $this->menu()];
        }

        return [
            new Reply("🏁 Приём завершён, запись о визите — в медкарте.\n\n📱 Через 2 часа клиент получит просьбу оценить приём:"),
            $this->reviewRequest($booking),
            $this->schedule(substr((string) $booking['starts_at'], 0, 10)),
        ];
    }

    /** @return list<Reply> */
    private function noShow(int $id): array
    {
        $booking = $this->ownBooking($id);
        if (null === $booking || !$this->store->changeStatus($id, 'no_show', Store::ACTIVE, $this->doctorName($booking['doctor']), $this->now()->getTimestamp())) {
            return [new Reply('Этот приём уже закрыт.'), $this->menu()];
        }
        $client = 'Вы пропустили приём '.$this->dateTime((string) $booking['starts_at']).' ('.$this->serviceTitle($booking['service']).'). Записаться на другое время?';

        return [
            new Reply(self::framed('🚫 Отмечено: пациент не пришёл. Неявка попадёт в отчёт руководителя.'."\n\n".'📱 **Клиенту придёт:**', $client)),
            $this->schedule(substr((string) $booking['starts_at'], 0, 10)),
        ];
    }

    private function askClient(): Reply
    {
        $this->session->go('crm');

        return new Reply("🔎 **Поиск клиента**\n\nНапишите телефон, имя клиента или кличку питомца.", [[Reply::button('← Меню врача', 'menu')]]);
    }

    /** In the demo the only real client is the visitor, so any search finds them. */
    private function findClient(string $query): Reply
    {
        $this->session->go(null);
        $userId = $this->session->userId;
        $bookings = $this->store->bookings($userId);
        $phone = 'не указан';
        foreach ($bookings as $booking) {
            if (1 === preg_match('/(\+7|8)[\s\-(]*\d{3}[\s\-)]*\d{3}[\s\-]*\d{2}[\s\-]*\d{2}/u', (string) $booking['text'], $match)) {
                $phone = $match[0];
            }
        }
        $pets = $this->store->pets($userId);
        $count = static fn (string $status): int => count(array_filter($bookings, static fn (array $booking): bool => $booking['status'] === $status));
        $upcoming = array_filter($bookings, fn (array $booking): bool => in_array($booking['status'], Store::ACTIVE, true) && $booking['starts_at'] > $this->nowSlot());
        $reviews = $this->store->reviews($userId);
        $average = [] === $reviews ? null : array_sum(array_column($reviews, 'rating')) / count($reviews);
        $text = '🔎 По запросу «'.mb_substr($query, 0, 40)."» найден 1 клиент (в демо это вы):\n\n"
            .'👤 **'.('' === trim($this->update->userName) ? 'Клиент' : $this->update->userName)."**\n"
            .'Телефон: '.$phone."\nКанал: MAX-бот\n\n"
            .'**Питомцы:** '.implode(', ', array_map(fn (array $pet): string => $this->petName($pet).' ('.(null === $pet['birth'] ? 'возраст не указан' : $this->age((string) $pet['birth'])).')', $pets))."\n"
            .'**Визиты:** '.$count('done').', неявок: '.$count('no_show').', отмен: '.$count('cancelled')."\n"
            .'**Предстоящие записи:** '.([] === $upcoming ? 'нет' : implode('; ', array_map(fn (array $booking): string => $this->slotLabel((string) $booking['starts_at']).', '.$this->serviceTitle($booking['service']), $upcoming)))."\n"
            .'**Обращения:** '.count($this->store->requests($userId))."\n"
            .'**Отзывы:** '.count($reviews).(null === $average ? '' : ', средняя оценка '.number_format($average, 1, ',', ''));
        $rows = array_map(fn (array $pet): array => [Reply::button('📋 Медкарта: '.$this->petName($pet), 'hist|'.$pet['id'])], $pets);

        return new Reply($text, [...$rows, [Reply::button('← Меню врача', 'menu')]]);
    }
}
