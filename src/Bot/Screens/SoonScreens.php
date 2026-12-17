<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;
use App\Bot\Reply;

/** Features in development, shown as mockups. */
trait SoonScreens
{
    private function soonMenu(): Reply
    {
        $this->session->go(null);
        $buttons = [];
        foreach (Demo::SOON as $id => [$title]) {
            $buttons[] = Reply::button($title, 'mock|'.$id);
        }

        return new Reply("🔜 **Скоро в продукте**\n\nЭти функции в разработке. Нажмите, чтобы посмотреть, как они будут выглядеть.", [
            ...array_map(static fn (array $button): array => [$button], $buttons),
            [Reply::button('🏠 В главное меню', 'menu')],
        ]);
    }

    private function mockup(string $id): Reply
    {
        if (!isset(Demo::SOON[$id])) {
            return $this->soonMenu();
        }
        [$title, $text] = Demo::SOON[$id];
        $rows = 'payments' === $id ? [[Reply::button('💳 Оплатить по СБП', 'pay')]] : [];

        return new Reply('**'.$title."**\n\n".$text."\n\n🔜 Функция в разработке.", [...$rows, ...self::nav('soon')]);
    }

    private function pay(): Reply
    {
        return new Reply('💳 В демо оплата не проводится. В рабочей версии откроется страница оплаты СБП, а чек придёт в этот чат.', self::nav('soon'));
    }
}
