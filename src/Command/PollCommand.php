<?php

declare(strict_types=1);

namespace App\Command;

use App\Bot\DemoBot;
use App\Bot\Reply;
use App\Bot\Store;
use App\Max\MaxApi;
use App\Max\MaxApiException;
use App\Max\Update;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Long-polls the demo bot and answers clients. The marker is saved after each batch,
 * and handled updates are remembered, so a restart neither loses nor repeats anything.
 */
#[AsCommand(name: 'app:poll', description: 'Receive MAX updates by long polling and answer clients.')]
final class PollCommand extends Command
{
    private const int POLL_SECONDS = 30;
    private const string FAILURE_REPLY = 'Не удалось обработать сообщение. Пожалуйста, попробуйте ещё раз.';

    public function __construct(private readonly MaxApi $max, private readonly DemoBot $bot, private readonly Store $store)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Run a single polling round and exit.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $me = $this->max->me();
        } catch (MaxApiException $error) {
            $this->log($output, 'cannot start: '.$error->getMessage());
            sleep(10); // Docker restarts the container; the pause keeps the restart loop slow

            return Command::FAILURE;
        }
        $this->log($output, sprintf('bot @%s started', is_scalar($me['username'] ?? null) ? $me['username'] : '?'));
        do {
            try {
                $batch = $this->max->updates($this->store->marker(), self::POLL_SECONDS);
            } catch (MaxApiException $error) {
                $this->log($output, $error->getMessage());
                sleep(5);
                continue;
            }
            foreach ($batch['updates'] as $raw) {
                $update = Update::fromMax($raw);
                if (null !== $update) {
                    $this->handle($update, $output);
                }
            }
            $this->store->saveMarker($batch['marker']);
        } while (!$input->getOption('once'));

        return Command::SUCCESS;
    }

    private function handle(Update $update, OutputInterface $output): void
    {
        try {
            $replies = $this->bot->handle($update);
        } catch (\Throwable $error) {
            $this->log($output, sprintf('update %s failed: %s', $update->key, $error->getMessage()));
            $replies = [new Reply(self::FAILURE_REPLY)];
        }
        foreach ($replies as $index => $reply) {
            try {
                if (0 === $index && null !== $update->callbackId) {
                    try {
                        $this->max->answerCallback($update->callbackId, $reply->text, $reply->keyboard());
                        continue;
                    } catch (MaxApiException $error) {
                        $this->log($output, 'cannot replace the pressed message, sending a new one: '.$error->getMessage());
                    }
                }
                $this->max->sendToUser($update->userId, $reply->text, $reply->keyboard());
            } catch (MaxApiException $error) {
                $this->log($output, sprintf('cannot answer %s: %s', $update->key, $error->getMessage()));
            }
        }
    }

    private function log(OutputInterface $output, string $message): void
    {
        $output->writeln(sprintf('[%s] %s', date('c'), $message));
    }
}
