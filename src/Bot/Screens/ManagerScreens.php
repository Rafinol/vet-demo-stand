<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;
use App\Bot\Reply;
use App\Bot\Store;

/** The manager's side: week summary, doctors' workload, reviews with AI analysis, clinics compared. */
trait ManagerScreens
{
    private function managerMenu(string $prefix): Reply
    {
        return new Reply($prefix.'📊 **Кабинет руководителя** — '.$this->clinic()['name']."\n📆 ".$this->dayLabel($this->today())
            ."\n\nЦифры — демо-данные клиники плюс ваши действия в ролях клиента и врача. В рабочей версии сводка приходит сюда же каждый понедельник.", [
                [Reply::button('📊 Сводка за неделю', 'report'), Reply::button('👩‍⚕️ Загрузка врачей', 'load')],
                [Reply::button('⭐ Отзывы и ИИ-анализ', 'reviews'), Reply::button('🏥 Сравнение клиник', 'compare')],
                [Reply::button('⏩ +1 день', 'travel'), Reply::button('🎭 Сменить роль', 'roles')],
                [Reply::button('🔜 Скоро', 'soon'), Reply::button('🔄 Сброс', 'reset')],
            ]);
    }

    /** @return array<string, int|float> the clinic's week figures with the visitor's own actions added */
    private function figures(string $clinic): array
    {
        $figures = Demo::STATS[$clinic];
        $userId = $this->session->userId;
        foreach ($this->store->bookings($userId) as $booking) {
            if ($booking['clinic'] !== $clinic) {
                continue;
            }
            ++$figures['bookings'];
            match ($booking['status']) {
                'confirmed', 'done' => ++$figures['confirmed'],
                'cancelled' => ++$figures['cancelled'],
                'no_show' => ++$figures['no_show'],
                default => null,
            };
        }
        $figures['requests'] += count(array_filter($this->store->requests($userId), static fn (array $request): bool => $request['clinic'] === $clinic));
        $own = array_filter($this->store->reviews($userId), static fn (array $review): bool => $review['clinic'] === $clinic);
        $sum = $figures['rating'] * $figures['reviews'] + array_sum(array_column($own, 'rating'));
        $figures['reviews'] += count($own);
        $figures['rating'] = round($sum / $figures['reviews'], 1);

        return $figures;
    }

    private function report(): Reply
    {
        $f = $this->figures((string) $this->session->clinic);
        $noShow = number_format(100 * $f['no_show'] / max(1, $f['bookings']), 1, ',', '');
        $text = '📊 **Сводка за неделю** — '.$this->clinic()['name']."\n\n"
            .'**Записи через бота:** '.$f['bookings']."\n"
            .'• подтверждено и проведено — '.$f['confirmed']."\n"
            .'• отменено клиентами — '.$f['cancelled']."\n"
            .'• неявки — '.$f['no_show'].' ('.$noShow." %)\n\n"
            .'**Обращения в чат:** '.$f['requests']."\n"
            .'**Отзывы:** '.$f['reviews'].', средняя оценка '.number_format((float) $f['rating'], 1, ',', '')." ⭐\n"
            .'**Новые клиенты:** '.$f['new_clients']."\n\n"
            .'🔔 **Напоминания:** отправлено '.$f['reminders'].', после них перенесли или отменили '.$f['moved'].' записей — время заняли другие клиенты.'."\n\n"
            .'⏱ Регистратура сэкономила ≈ '.$f['hours_saved'].' ч на звонках.';

        return new Reply($text, self::nav('menu'));
    }

    private function load(): Reply
    {
        $lines = [];
        $free = [];
        foreach (Demo::DOCTORS as $id => $doctor) {
            if ($doctor['clinic'] !== $this->session->clinic) {
                continue;
            }
            [$taken, $total] = $this->workload($id);
            $percent = 0 === $total ? 0 : (int) round(100 * $taken / $total);
            $bar = str_repeat('▓', intdiv($percent + 5, 10)).str_repeat('░', 10 - intdiv($percent + 5, 10));
            $lines[] = '**'.$doctor['short'].'**, '.$doctor['title']."\n".$bar.' '.$percent.' % · свободных окон: '.($total - $taken);
            $free[$doctor['short']] = $total - $taken;
        }
        arsort($free);
        $text = '👩‍⚕️ **Загрузка врачей на 5 рабочих дней** — '.$this->clinic()['name']."\n\n".implode("\n\n", $lines)
            ."\n\n💡 Больше всего свободных окон: ".array_key_first($free).'. Их можно предложить клиентам в рассылке или при звонке.';

        return new Reply($text, self::nav('menu'));
    }

    private function reviewList(): Reply
    {
        $lines = [];
        foreach ($this->store->reviews($this->session->userId) as $review) {
            if ($review['clinic'] !== $this->session->clinic) {
                continue;
            }
            $analysis = null === $review['analysis'] ? null : json_decode((string) $review['analysis'], true);
            $lines[] = str_repeat('⭐', (int) $review['rating']).' «'.('' === trim((string) $review['text']) ? 'без комментария' : $review['text']).'» (ваш отзыв)'
                .(is_array($analysis) ? "\n🤖 ".$analysis['sentiment'].' · '.$analysis['topics'] : '');
        }
        foreach (Demo::OTHER_REVIEWS as $review) {
            $lines[] = str_repeat('⭐', $review['rating']).' «'.$review['text']."»\n🤖 ".$review['sentiment'].' · '.$review['topics'];
        }
        $text = '⭐ **Отзывы и ИИ-анализ** — '.$this->clinic()['name']."\n\n🤖 **ИИ-сводка недели:** ".Demo::REVIEWS_SUMMARY
            ."\n\n**Последние отзывы:**\n\n".implode("\n\n", array_slice($lines, 0, 6))
            ."\n\nОценки 1–3 приходят руководителю сразу, с черновиком ответа клиенту.";

        return new Reply($text, self::nav('menu'));
    }

    private function compare(): Reply
    {
        $blocks = [];
        foreach (array_keys(Demo::CLINICS) as $clinic) {
            $f = $this->figures($clinic);
            [$taken, $total] = [0, 0];
            foreach (Demo::DOCTORS as $id => $doctor) {
                if ($doctor['clinic'] === $clinic) {
                    [$t, $all] = $this->workload($id);
                    [$taken, $total] = [$taken + $t, $total + $all];
                }
            }
            $blocks[] = '**'.Demo::CLINICS[$clinic]['name']."**\n"
                .'записи '.$f['bookings'].' · неявки '.number_format(100 * $f['no_show'] / max(1, $f['bookings']), 1, ',', '').' %'
                .' · оценка '.number_format((float) $f['rating'], 1, ',', '').' ⭐ · загрузка '.(0 === $total ? 0 : (int) round(100 * $taken / $total)).' %';
        }

        return new Reply("🏥 **Сравнение клиник за неделю**\n\n".implode("\n\n", $blocks)
            ."\n\n🤖 **Вывод:** у ветпункта «Северный» выше доля неявок — стоит включить там напоминание за 2 часа до приёма. "
            .'В Центральной клинике по субботам не хватает окон у терапевтов.', self::nav('menu'));
    }
}
