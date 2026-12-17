<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;
use App\Bot\Reply;
use App\Bot\Session;

/** Start, clinic and role choice, the client menu, information and free-form requests. */
trait ClientScreens
{
    /** @return list<Reply> */
    private function welcome(string $prefix = ''): array
    {
        if (null === $this->session->clinic) {
            return [$this->clinicChoice($prefix.Demo::WELCOME."\n\n")];
        }

        return [new Reply($prefix.Demo::WELCOME), $this->menu()];
    }

    private function clinicChoice(string $prefix = ''): Reply
    {
        $this->session->go(null);
        $rows = [];
        foreach (Demo::CLINICS as $id => $clinic) {
            $rows[] = [Reply::button('🏥 '.$clinic['name'], 'clinic|'.$id)];
        }

        return new Reply($prefix.'В городе две клиники. Выберите, в какую хотите обратиться:', $rows);
    }

    private function chooseClinic(string $id): Reply
    {
        if (!isset(Demo::CLINICS[$id])) {
            return $this->clinicChoice();
        }
        if ($this->session->clinic !== $id) {
            $this->session->doctor = null;
        }
        $this->session->clinic = $id;

        return $this->menu();
    }

    private function roleChoice(): Reply
    {
        $this->session->go(null);

        return new Reply("🎭 **Кем показать продукт?**\n\n"
            ."🙋 **Клиент** — запись к врачу, медкарта питомцев, напоминания, отзывы.\n\n"
            ."👩‍⚕️ **Врач** — расписание на день, приём пациента, заключение и анализы в медкарту, поиск клиента.\n\n"
            .'📊 **Руководитель** — сводка за неделю, загрузка врачей, отзывы с ИИ-анализом, сравнение клиник.', [
                [Reply::button('🙋 Клиент', 'role|'.Session::CLIENT)],
                [Reply::button('👩‍⚕️ Врач', 'role|'.Session::DOCTOR)],
                [Reply::button('📊 Руководитель', 'role|'.Session::MANAGER)],
            ]);
    }

    /** @return list<Reply> */
    private function chooseRole(string $role): array
    {
        if (!in_array($role, [Session::CLIENT, Session::DOCTOR, Session::MANAGER], true)) {
            return [$this->roleChoice()];
        }
        $this->session->role = $role;

        return [$this->menu()];
    }

    private function menu(string $prefix = ''): Reply
    {
        $this->session->go(null);

        return match ($this->session->role) {
            Session::DOCTOR => $this->doctorMenu($prefix),
            Session::MANAGER => $this->managerMenu($prefix),
            default => $this->clientMenu($prefix),
        };
    }

    private function clientMenu(string $prefix): Reply
    {
        $clinic = $this->clinic();
        $text = $prefix.'**'.$clinic['name']."**\n".$clinic['address'];
        if ($this->session->shift > 0) {
            $text .= "\n📆 В демо сейчас: ".$this->dayLabel($this->today());
        }
        $text .= "\n\nЗдравствуйте! С чем вам помочь?";
        if ($this->ai->enabled()) {
            $text .= "\n\n💡 Можно просто написать вопрос — ответит ИИ-ассистент клиники.";
        }

        return new Reply($text, [
            [Reply::button('📅 Записаться на приём', 'book')],
            [Reply::button('🐾 Питомцы и медкарта', 'pets'), Reply::button('📋 Мои записи', 'my')],
            [Reply::button('📍 Контакты', 'info|contacts'), Reply::button('💰 Цены', 'info|prices'), Reply::button('📄 Документы', 'docs')],
            [Reply::button('💬 Вопрос врачу', 'form|question'), Reply::button('⭐ Оставить отзыв', 'rateask')],
            [Reply::button('⏩ +1 день', 'travel'), Reply::button('🎭 Сменить роль', 'roles')],
            [Reply::button('🔜 Скоро', 'soon'), Reply::button('🏥 Клиника', 'clinics'), Reply::button('🔄 Сброс', 'reset')],
        ]);
    }

    private function info(string $id): Reply
    {
        $this->session->go(null);
        $clinic = $this->clinic();

        return match ($id) {
            'contacts' => new Reply(
                '**'.$clinic['name']."**\n\n**Адрес:** ".$clinic['address']."\n\n**Телефон:** ".$clinic['phone']
                ."\n\n**Эл. почта:** ".$clinic['email']."\n\n**Режим работы:**\n".$clinic['hours']."\n\nКонтакты приведены для примера.",
                [[Reply::link('🗺 Открыть карту', 'https://yandex.ru/maps/?text='.rawurlencode('ветеринарная клиника'))], ...self::nav('menu')],
            ),
            'prices' => new Reply(Demo::PRICES, [[Reply::button('📅 Записаться на приём', 'book')], ...self::nav('menu')]),
            'chip' => new Reply(Demo::CHIP, [[Reply::button('📝 Оставить заявку на регистрацию', 'form|registration')], ...self::nav('docs')]),
            default => $this->menu(),
        };
    }

    private function docs(): Reply
    {
        $this->session->go(null);

        return new Reply("**Документы и учёт животных**\n\nВыберите вопрос:", [
            [Reply::button('🔖 Чипирование: документы и цены', 'info|chip')],
            [Reply::button(Demo::FORMS['registration']['title'], 'form|registration')],
            [Reply::button(Demo::FORMS['deregistration']['title'], 'form|deregistration')],
            ...self::nav('menu'),
        ]);
    }

    private function openForm(string $id): Reply
    {
        $form = Demo::FORMS[$id] ?? null;
        if (null === $form) {
            return $this->menu();
        }
        $this->session->go('form|'.$id);

        return new Reply('**'.$form['title']."**\n\n".$form['prompt'], self::nav($form['parent']));
    }

    /** @return list<Reply> */
    private function submitForm(string $id, string $text): array
    {
        $form = Demo::FORMS[$id] ?? null;
        if (null === $form) {
            return [$this->menu()];
        }
        $inquiryId = $this->store->addInquiry($this->session->userId, $this->update->userName, (string) $this->session->clinic, $id, $text, $this->now()->getTimestamp());

        return [
            new Reply($form['thanks']),
            new Reply(self::framed('👩‍⚕️ **Так обращение увидит сотрудник клиники** — в рабочем чате MAX и на почте:', $this->staffText((array) $this->store->inquiry($inquiryId)))),
            $this->menu(),
        ];
    }

    /**
     * Text the bot did not ask for: the AI assistant answers it when it is connected.
     *
     * @return list<Reply>
     */
    private function freeText(string $text): array
    {
        if (Session::CLIENT === $this->session->role && $this->ai->enabled()) {
            $answer = $this->ai->answer($text, $this->facts());
            if (null !== $answer) {
                return [new Reply("🤖 **ИИ-ассистент клиники**\n\n".$answer, [
                    [Reply::button('📅 Записаться', 'book'), Reply::button('💬 Вопрос врачу', 'form|question')],
                    [Reply::button('🏠 В главное меню', 'menu')],
                ])];
            }
        }

        return [$this->menu(self::CHOOSE_BUTTON."\n\n")];
    }

    /** What the AI assistant knows about the clinic. */
    private function facts(): string
    {
        $clinic = $this->clinic();
        $doctors = [];
        foreach (Demo::DOCTORS as $doctor) {
            if ($doctor['clinic'] === $this->session->clinic) {
                $services = array_map(fn (string $id): string => $this->serviceTitle($id), $doctor['services']);
                $days = implode(', ', array_map(static fn (int $day): string => self::WEEKDAYS[$day], $doctor['days']));
                $doctors[] = sprintf('- %s (%s): %s; дни приёма: %s', $doctor['name'], $doctor['title'], implode(', ', $services), $days);
            }
        }

        return implode("\n", [
            'Клиника: '.$clinic['name'].', '.$clinic['address'],
            'Телефон: '.$clinic['phone'].', эл. почта: '.$clinic['email'],
            "Режим работы:\n".$clinic['hours'],
            "Врачи и услуги:\n".implode("\n", $doctors),
            str_replace('**', '', Demo::PRICES),
            str_replace('**', '', Demo::CHIP),
            'Запись — в этом боте, кнопка «Записаться на приём». Вопрос врачу — кнопка «Вопрос врачу».',
            'Сегодня: '.$this->dayLabel($this->today()).'.',
        ]);
    }
}
