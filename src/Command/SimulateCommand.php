<?php

declare(strict_types=1);

namespace App\Command;

use App\Bot\DemoBot;
use App\Bot\Reply;
use App\Max\Update;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Talks to the bot in the terminal, without MAX: a number presses a button, other text is a message. */
#[AsCommand(name: 'app:simulate', description: 'Talk to the demo bot in the terminal, without MAX.')]
final class SimulateCommand extends Command
{
    public function __construct(private readonly DemoBot $bot)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('user', null, InputOption::VALUE_REQUIRED, 'User id of the simulated client.', 'simulator');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $user = (string) $input->getOption('user');
        $output->writeln('Число — нажать кнопку, другой текст — сообщение, /start — начало, exit — выход. Время двигает кнопка «⏩ +1 день».');
        $step = 0;
        $buttons = $this->show($this->bot->handle(new Update('sim:'.$user.':'.microtime(true), Update::START, $user, 'Тестовый клиент')), $output);
        while (true) {
            $output->write('> ');
            $line = fgets(STDIN);
            if (false === $line || 'exit' === trim($line)) {
                return Command::SUCCESS;
            }
            $line = trim($line);
            $key = 'sim:'.$user.':'.microtime(true).':'.++$step;
            $update = match (true) {
                isset($buttons[$line]) => new Update($key, Update::BUTTON, $user, 'Тестовый клиент', payload: $buttons[$line], callbackId: $key),
                '/start' === $line => new Update($key, Update::START, $user, 'Тестовый клиент'),
                '' === $line => new Update($key, Update::OTHER, $user, 'Тестовый клиент'),
                default => new Update($key, Update::TEXT, $user, 'Тестовый клиент', $line),
            };
            $buttons = $this->show($this->bot->handle($update), $output);
        }
    }

    /**
     * @param list<Reply> $replies
     *
     * @return array<string, string> payloads by button number
     */
    private function show(array $replies, OutputInterface $output): array
    {
        $buttons = [];
        foreach ($replies as $reply) {
            $output->writeln(['', '<info>'.$reply->text.'</info>']);
            foreach ($reply->rows as $row) {
                $labels = [];
                foreach ($row as $button) {
                    if (isset($button['url'])) {
                        $labels[] = $button['text'].' ('.$button['url'].')';
                        continue;
                    }
                    $number = (string) (count($buttons) + 1);
                    $buttons[$number] = (string) ($button['payload'] ?? '');
                    $labels[] = '['.$number.'] '.$button['text'];
                }
                $output->writeln('  '.implode('   ', $labels));
            }
        }

        return $buttons;
    }
}
