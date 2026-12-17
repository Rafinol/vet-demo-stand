<?php

declare(strict_types=1);

namespace App\Bot;

use App\Max\Update;

/**
 * The whole demo dialog. Button payloads are "<screen>|<argument>|...".
 * After every inquiry the client also sees the message clinic staff get, and can confirm a booking for them.
 * The first reply to a button press replaces the message that held the button.
 */
final class DemoBot
{
    public const int STALE_SECONDS = 86400;
    public const int MAX_TEXT_LENGTH = 4000;

    private const array WEEKDAYS = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
    private const string CHOOSE_BUTTON = 'Пожалуйста, выберите вариант кнопкой.';
    private const string TEXT_ONLY = 'Пожалуйста, напишите ответ текстовым сообщением.';
    private const string TOO_LONG = 'Сообщение слишком длинное. Пожалуйста, сократите его до 4000 символов.';
    private const string SLOT_TAKEN = 'К сожалению, это время уже недоступно. Выберите другое.';
    private const string STAFF_BOOKING = '👩‍⚕️ **Так заявку увидит сотрудник клиники** — в рабочем чате MAX и на почте:';
    private const string STAFF_INQUIRY = '👩‍⚕️ **Так обращение увидит сотрудник клиники** — в рабочем чате MAX и на почте:';
    private const string LINE = '────────────';

    private readonly \DateTimeZone $zone;

    /** @param ?\Closure(): \DateTimeImmutable $now replaceable in tests */
    public function __construct(private readonly Store $store, string $timezone = 'Europe/Moscow', private readonly ?\Closure $now = null)
    {
        $this->zone = new \DateTimeZone($timezone);
    }

    /** @return list<Reply> nothing if the update was already handled */
    public function handle(Update $update): array
    {
        return $this->store->transactional(function () use ($update): array {
            $now = $this->now()->getTimestamp();
            if (!$this->store->markProcessed($update->key, $now)) {
                return [];
            }
            $session = $this->store->session($update->userId);
            if (null !== $session->screen && $session->updatedAt < $now - self::STALE_SECONDS) {
                $session->go(null);
            }
            $replies = match ($update->kind) {
                Update::START => $this->welcome($session),
                Update::BUTTON => $this->press($update, $session),
                Update::TEXT => $this->text($update, $session),
                default => [new Reply(self::TEXT_ONLY)],
            };
            $this->store->saveSession($session, $now);

            return $replies;
        });
    }

    /** @return list<Reply> */
    private function press(Update $update, Session $session): array
    {
        $parts = [...explode('|', $update->payload), '', '', ''];

        return match (true) {
            'clinics' === $parts[0] => [$this->clinicChoice($session)],
            'clinic' === $parts[0] => [$this->chooseClinic($parts[1], $session)],
            'reset' === $parts[0] => $this->reset($session),
            'staff' === $parts[0] => $this->decide($parts[1], (int) $parts[2], $update, $session),
            null === $session->clinic => [$this->clinicChoice($session)],
            default => [$this->screen($parts, $session)],
        };
    }

    /** @param list<string> $parts */
    private function screen(array $parts, Session $session): Reply
    {
        return match ($parts[0]) {
            'info' => $this->info($parts[1], $session),
            'docs' => $this->docs($session),
            'book' => $this->services($session),
            'svc' => $this->days($parts[1], $session),
            'day' => $this->times($parts[1], $parts[2], $session),
            'time' => $this->pickTime($parts[1], $parts[2], $parts[3], $session),
            'form' => $this->openForm($parts[1], $session),
            default => $this->menu($session),
        };
    }

    /** @return list<Reply> */
    private function text(Update $update, Session $session): array
    {
        $text = trim($update->text);
        if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            return [new Reply(self::TOO_LONG)];
        }
        if (null === $session->clinic) {
            return [$this->clinicChoice($session, self::CHOOSE_BUTTON."\n\n")];
        }
        $screen = (string) $session->screen;
        if (str_starts_with($screen, 'form|')) {
            return $this->submitForm(substr($screen, 5), $text, $update, $session);
        }
        if (str_starts_with($screen, 'book|') && isset($session->data['slot'])) {
            return $this->submitBooking(substr($screen, 5), $session->data['slot'], $text, $update, $session);
        }

        return [$this->menu($session, self::CHOOSE_BUTTON."\n\n")];
    }

    // ---- Start, clinics, menu -------------------------------------------------------------

    /** @return list<Reply> */
    private function welcome(Session $session, string $prefix = ''): array
    {
        if (null === $session->clinic) {
            return [$this->clinicChoice($session, $prefix.Demo::WELCOME."\n\n")];
        }

        return [new Reply($prefix.Demo::WELCOME), $this->menu($session)];
    }

    private function clinicChoice(Session $session, string $prefix = ''): Reply
    {
        $session->go(null);
        $rows = [];
        foreach (Demo::CLINICS as $id => $clinic) {
            $rows[] = [Reply::button('🏥 '.$clinic['name'], 'clinic|'.$id)];
        }

        return new Reply($prefix.'В городе две клиники. Выберите, в какую хотите обратиться:', $rows);
    }

    private function chooseClinic(string $id, Session $session): Reply
    {
        if (!isset(Demo::CLINICS[$id])) {
            return $this->clinicChoice($session);
        }
        $session->clinic = $id;

        return $this->menu($session);
    }

    private function menu(Session $session, string $prefix = ''): Reply
    {
        $session->go(null);
        $clinic = Demo::CLINICS[(string) $session->clinic];

        return new Reply($prefix.'**'.$clinic['name']."**\n".$clinic['address']."\n\nЗдравствуйте! С чем вам помочь?", [
            [Reply::button('📅 Записаться на приём', 'book')],
            [Reply::button('📍 Адрес, телефон, режим работы', 'info|contacts')],
            [Reply::button('💰 Услуги и цены', 'info|prices')],
            [Reply::button('📄 Документы и учёт', 'docs')],
            [Reply::button('💬 Вопрос врачу', 'form|question'), Reply::button('⭐ Отзыв', 'form|review')],
            [Reply::button('🏥 Сменить клинику', 'clinics'), Reply::button('🔄 Сбросить демо', 'reset')],
        ]);
    }

    /** @return list<Reply> */
    private function reset(Session $session): array
    {
        $this->store->reset($session->userId);
        $session->clinic = null;

        return $this->welcome($session, "🔄 Демо сброшено: записи и заявки удалены.\n\n");
    }

    // ---- Information -----------------------------------------------------------------------

    private function info(string $id, Session $session): Reply
    {
        $session->go(null);
        $clinic = Demo::CLINICS[(string) $session->clinic];

        return match ($id) {
            'contacts' => new Reply(
                '**'.$clinic['name']."**\n\n**Адрес:** ".$clinic['address']."\n\n**Телефон:** ".$clinic['phone']
                ."\n\n**Эл. почта:** ".$clinic['email']."\n\n**Режим работы:**\n".$clinic['hours']."\n\nКонтакты приведены для примера.",
                [[Reply::link('🗺 Открыть карту', 'https://yandex.ru/maps/?text='.rawurlencode('ветеринарная клиника'))], ...self::nav('menu')],
            ),
            'prices' => new Reply(Demo::PRICES, [[Reply::button('📅 Записаться на приём', 'book')], ...self::nav('menu')]),
            'chip' => new Reply(Demo::CHIP, [[Reply::button('📝 Оставить заявку на регистрацию', 'form|registration')], ...self::nav('docs')]),
            default => $this->menu($session),
        };
    }

    private function docs(Session $session): Reply
    {
        $session->go(null);

        return new Reply("**Документы и учёт животных**\n\nВыберите вопрос:", [
            [Reply::button('🔖 Чипирование: документы и цены', 'info|chip')],
            [Reply::button(Demo::FORMS['registration']['title'], 'form|registration')],
            [Reply::button(Demo::FORMS['deregistration']['title'], 'form|deregistration')],
            ...self::nav('menu'),
        ]);
    }

    // ---- Booking ---------------------------------------------------------------------------

    private function services(Session $session): Reply
    {
        $session->go(null);
        $rows = [];
        foreach (Demo::SERVICES as $id => $service) {
            $rows[] = [Reply::button($service['title'], 'svc|'.$id)];
        }

        return new Reply("**Запись на приём**\n\nВыберите услугу. Бот покажет только свободное время.", [...$rows, ...self::nav('menu')]);
    }

    private function days(string $serviceId, Session $session, string $prefix = ''): Reply
    {
        $service = Demo::SERVICES[$serviceId] ?? null;
        if (null === $service) {
            return $this->services($session);
        }
        $session->go('book|'.$serviceId);
        $free = $this->free($serviceId, $session);
        if ([] === $free) {
            return new Reply($prefix.'Сейчас нет свободного времени для записи. Пожалуйста, позвоните нам.', self::nav('book'));
        }
        $buttons = array_map(fn (string $day): array => Reply::button($this->dayLabel($day), 'day|'.$serviceId.'|'.$day), array_keys($free));

        return new Reply($prefix.'**'.$service['title']."**\n".$service['note']."\n\nВыберите день:", [...array_chunk($buttons, 3), ...self::nav('book')]);
    }

    private function times(string $serviceId, string $day, Session $session): Reply
    {
        $free = $this->free($serviceId, $session);
        if (!isset($free[$day])) {
            return $this->days($serviceId, $session, self::SLOT_TAKEN."\n\n");
        }
        $session->go('book|'.$serviceId);
        $buttons = array_map(static fn (string $time): array => Reply::button($time, 'time|'.$serviceId.'|'.$day.'|'.$time), $free[$day]);

        return new Reply('**'.Demo::SERVICES[$serviceId]['title']."**\n\nВыберите время на ".$this->dayLabel($day).':', [
            ...array_chunk($buttons, 4),
            [Reply::button('← Другой день', 'svc|'.$serviceId)],
            [Reply::button('🏠 В главное меню', 'menu')],
        ]);
    }

    private function pickTime(string $serviceId, string $day, string $time, Session $session): Reply
    {
        if (!in_array($time, $this->free($serviceId, $session)[$day] ?? [], true)) {
            return $this->days($serviceId, $session, self::SLOT_TAKEN."\n\n");
        }
        $session->go('book|'.$serviceId, ['slot' => $day.' '.$time]);
        $service = Demo::SERVICES[$serviceId];

        return new Reply('**'.$service['title'].'**, '.$this->dayLabel($day).' в '.$time."\n\n".$service['prompt'], [
            [Reply::button('← Другое время', 'day|'.$serviceId.'|'.$day)],
            [Reply::button('🏠 В главное меню', 'menu')],
        ]);
    }

    /** @return list<Reply> */
    private function submitBooking(string $serviceId, string $slot, string $text, Update $update, Session $session): array
    {
        $service = Demo::SERVICES[$serviceId] ?? null;
        [$day, $time] = [...explode(' ', $slot, 2), ''];
        if (null === $service || !in_array($time, $this->free($serviceId, $session)[$day] ?? [], true)) {
            return [$this->days($serviceId, $session, self::SLOT_TAKEN."\n\n")];
        }
        $id = $this->store->addBooking($session->userId, $update->userName, (string) $session->clinic, $serviceId, $service['resource'], $slot, $text, $this->now()->getTimestamp());
        if (null === $id) {
            return [$this->days($serviceId, $session, self::SLOT_TAKEN."\n\n")];
        }
        $session->go(null);
        $booking = (array) $this->store->inquiry($id);

        return [
            new Reply('✅ Спасибо! Заявка на '.$this->dateTime($slot).' принята. С вами свяжутся, чтобы подтвердить время.'),
            new Reply(
                self::STAFF_BOOKING."\n".self::LINE."\n".$this->staffText($booking)."\n\nСтатус: бронь. После звонка клиенту нажмите «Подтвердить» или «Отменить».\n".self::LINE
                ."\n\n👇 Нажмите кнопку за сотрудника — и увидите, что получит клиент.",
                [[Reply::button('✅ Подтвердить', 'staff|confirm|'.$id), Reply::button('❌ Отменить', 'staff|cancel|'.$id)]],
            ),
        ];
    }

    /** @return list<Reply> */
    private function decide(string $action, int $id, Update $update, Session $session): array
    {
        $booking = $this->store->inquiry($id);
        if (null === $booking || $booking['user_id'] !== $update->userId || null === $booking['starts_at'] || !in_array($action, ['confirm', 'cancel'], true)) {
            return [new Reply('Заявка не найдена: возможно, демо было сброшено.'), ...$this->menuOrChoice($session)];
        }
        $by = '' === trim($update->userName) ? 'сотрудник' : $update->userName;
        $changed = $this->store->decide($id, 'confirm' === $action ? 'confirmed' : 'cancelled', $by, $this->now()->getTimestamp());
        $booking = (array) $this->store->inquiry($id);
        $decided = $this->format((int) $booking['decided_at']);
        $status = 'confirmed' === $booking['status'] ? '✅ Подтверждено: '.$booking['decided_by'].', '.$decided : '❌ Отменено: '.$booking['decided_by'].', '.$decided;
        $card = new Reply(self::STAFF_BOOKING."\n".self::LINE."\n".$this->staffText($booking)."\n\n".$status."\n".self::LINE);
        if (!$changed) {
            return [$card];
        }
        $place = Demo::SERVICES[$booking['service']]['title'].', '.Demo::CLINICS[$booking['clinic']]['name'];
        $when = $this->dateTime((string) $booking['starts_at']);
        $client = 'confirmed' === $booking['status']
            ? "Ваша запись подтверждена.\n\n".$place."\n".$when."\n\nЖдём вас!"
            : 'К сожалению, ваша заявка на '.$when.' ('.$place.") отменена.\n\nВы можете выбрать другое время в меню бота.";
        $after = 'confirmed' === $booking['status']
            ? 'Время закреплено за клиентом.'
            : 'Время снова свободно — его можно выбрать при записи.';

        return [$card, new Reply("📱 **Так ответ увидит клиент:**\n".self::LINE."\n".$client."\n".self::LINE."\n\n".$after), ...$this->menuOrChoice($session)];
    }

    /** @return list<Reply> */
    private function menuOrChoice(Session $session): array
    {
        return [null === $session->clinic ? $this->clinicChoice($session) : $this->menu($session)];
    }

    /** @return array<string, list<string>> free start times "H:i" by day "Y-m-d" */
    private function free(string $serviceId, Session $session): array
    {
        $service = Demo::SERVICES[$serviceId] ?? null;
        $clinic = Demo::CLINICS[(string) $session->clinic] ?? null;
        if (null === $service || null === $clinic) {
            return [];
        }
        $now = $this->now();
        $today = $now->setTimezone($this->zone)->setTime(0, 0);
        $taken = array_flip($this->store->takenStarts($session->userId, (string) $session->clinic, $service['resource']));
        $free = [];
        for ($offset = 0; $offset < Demo::DAYS_AHEAD; ++$offset) {
            $date = $today->modify('+'.$offset.' days');
            $weekday = (int) $date->format('N');
            if (!in_array($weekday, $service['weekdays'], true) || !in_array($weekday, $clinic['days'], true)) {
                continue;
            }
            foreach (self::starts($service['from'], $service['to'], $service['step']) as $time) {
                $slot = $date->format('Y-m-d').' '.$time;
                if ($date->modify($time) > $now && !isset($taken[$slot]) && !self::busy((string) $session->clinic, $service['resource'], $slot)) {
                    $free[$date->format('Y-m-d')][] = $time;
                }
            }
        }

        return $free;
    }

    /** @return list<string> */
    private static function starts(string $from, string $to, int $step): array
    {
        $minutes = static fn (string $time): int => 60 * (int) substr($time, 0, 2) + (int) substr($time, 3, 2);
        $starts = [];
        for ($minute = $minutes($from); $minute + $step <= $minutes($to); $minute += $step) {
            $starts[] = sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
        }

        return $starts;
    }

    /** Some times look taken by other clients, the same for every visitor, so the schedule looks real. */
    private static function busy(string $clinic, string $resource, string $slot): bool
    {
        return crc32($clinic.'|'.$resource.'|'.$slot) % 100 < Demo::BUSY_PERCENT;
    }

    // ---- Forms -----------------------------------------------------------------------------

    private function openForm(string $id, Session $session): Reply
    {
        $form = Demo::FORMS[$id] ?? null;
        if (null === $form) {
            return $this->menu($session);
        }
        $session->go('form|'.$id);

        return new Reply('**'.$form['title']."**\n\n".$form['prompt'], self::nav($form['parent']));
    }

    /** @return list<Reply> */
    private function submitForm(string $id, string $text, Update $update, Session $session): array
    {
        $form = Demo::FORMS[$id] ?? null;
        if (null === $form) {
            return [$this->menu($session)];
        }
        $inquiryId = $this->store->addInquiry($session->userId, $update->userName, (string) $session->clinic, $id, $text, $this->now()->getTimestamp());
        $inquiry = (array) $this->store->inquiry($inquiryId);

        return [
            new Reply($form['thanks']),
            new Reply(self::STAFF_INQUIRY."\n".self::LINE."\n".$this->staffText($inquiry)."\n".self::LINE),
            $this->menu($session),
        ];
    }

    // ---- Texts -----------------------------------------------------------------------------

    /** @param array<string, mixed> $inquiry */
    private function staffText(array $inquiry): string
    {
        $place = Demo::CITY.', '.Demo::CLINICS[$inquiry['clinic']]['name'];
        $booking = null !== $inquiry['starts_at'];
        $lines = $booking
            ? ['Заявка на запись — '.$place, 'Записаться на приём → '.Demo::SERVICES[$inquiry['service']]['title']]
            : [Demo::FORMS[$inquiry['kind']]['kind'].' — '.$place, Demo::FORMS[$inquiry['kind']]['path']];
        $lines[] = '';
        $lines[] = (string) $inquiry['text'];
        if ($booking) {
            $lines[] = '';
            $lines[] = 'Дата и время: '.$this->dateTime((string) $inquiry['starts_at']);
        }
        $lines[] = '';
        $lines[] = 'Клиент: '.('' === trim((string) $inquiry['author']) ? 'имя не указано' : $inquiry['author']);
        $lines[] = 'Источник: MAX';
        $lines[] = 'Получено: '.$this->format((int) $inquiry['created_at']);
        $lines[] = 'Номер обращения: '.$inquiry['id'];

        return implode("\n", $lines);
    }

    /** @return list<list<array{text: string, payload: string}>> */
    private static function nav(string $back): array
    {
        return 'menu' === $back
            ? [[Reply::button('← В главное меню', 'menu')]]
            : [[Reply::button('← Назад', $back)], [Reply::button('🏠 В главное меню', 'menu')]];
    }

    private function dayLabel(string $day): string
    {
        $date = new \DateTimeImmutable($day, $this->zone);

        return self::WEEKDAYS[(int) $date->format('N')].' '.$date->format('d.m');
    }

    private function dateTime(string $slot): string
    {
        return (new \DateTimeImmutable($slot, $this->zone))->format('d.m.Y H:i');
    }

    private function format(int $timestamp): string
    {
        return (new \DateTimeImmutable('@'.$timestamp))->setTimezone($this->zone)->format('d.m.Y H:i');
    }

    private function now(): \DateTimeImmutable
    {
        return null === $this->now ? new \DateTimeImmutable() : ($this->now)();
    }
}
