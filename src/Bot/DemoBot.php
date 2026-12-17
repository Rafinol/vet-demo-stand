<?php

declare(strict_types=1);

namespace App\Bot;

use App\Ai\Ai;
use App\Bot\Screens\BookingScreens;
use App\Bot\Screens\ClientScreens;
use App\Bot\Screens\DoctorScreens;
use App\Bot\Screens\Formatting;
use App\Bot\Screens\ManagerScreens;
use App\Bot\Screens\PetScreens;
use App\Bot\Screens\ReviewScreens;
use App\Bot\Screens\Scheduling;
use App\Bot\Screens\SoonScreens;
use App\Bot\Screens\TimeScreens;
use App\Max\Update;

/**
 * The whole demo dialog. Button payloads are "<screen>|<argument>|..."; the screens live in the traits by area.
 * The first reply to a button press replaces the message that held the button.
 */
final class DemoBot
{
    use BookingScreens;
    use ClientScreens;
    use DoctorScreens;
    use Formatting;
    use ManagerScreens;
    use PetScreens;
    use ReviewScreens;
    use Scheduling;
    use SoonScreens;
    use TimeScreens;

    public const int STALE_SECONDS = 86400;
    public const int MAX_TEXT_LENGTH = 4000;
    private const string CHOOSE_BUTTON = 'Пожалуйста, выберите вариант кнопкой.';
    private const string TEXT_ONLY = 'Пожалуйста, напишите ответ текстовым сообщением.';
    private const string TOO_LONG = 'Сообщение слишком длинное. Пожалуйста, сократите его до 4000 символов.';

    private readonly \DateTimeZone $zone;
    private Session $session;
    private Update $update;

    /** @param ?\Closure(): \DateTimeImmutable $clock real time; replaceable in tests */
    public function __construct(private readonly Store $store, private readonly Ai $ai, string $timezone = 'Europe/Moscow', private readonly ?\Closure $clock = null)
    {
        $this->zone = new \DateTimeZone($timezone);
    }

    /** @return list<Reply> nothing if the update was already handled */
    public function handle(Update $update): array
    {
        return $this->store->transactional(function () use ($update): array {
            $real = (null === $this->clock ? new \DateTimeImmutable() : ($this->clock)())->getTimestamp();
            if (!$this->store->markProcessed($update->key, $real)) {
                return [];
            }
            $this->update = $update;
            $session = $this->store->session($update->userId);
            $this->session = $session ?? new Session($update->userId);
            if (null === $session) {
                $this->seed();
            } elseif (null !== $session->screen && $session->updatedAt < $real - self::STALE_SECONDS) {
                $session->go(null);
            }
            $replies = match ($update->kind) {
                Update::START => $this->welcome(),
                Update::BUTTON => $this->press([...explode('|', $update->payload), '', '', '', '']),
                Update::TEXT => $this->text(trim($update->text)),
                default => [new Reply(self::TEXT_ONLY)],
            };
            $this->store->saveSession($this->session, $real);

            return $replies;
        });
    }

    /**
     * @param list<string> $p payload parts, padded
     *
     * @return list<Reply>
     */
    private function press(array $p): array
    {
        $anywhere = match ($p[0]) {
            'clinics' => [$this->clinicChoice()],
            'clinic' => [$this->chooseClinic($p[1])],
            'reset' => $this->reset(),
            'roles' => [$this->roleChoice()],
            'soon' => [$this->soonMenu()],
            'mock' => [$this->mockup($p[1])],
            'pay' => [$this->pay()],
            default => null,
        };
        if (null !== $anywhere) {
            return $anywhere;
        }
        if (null === $this->session->clinic) {
            return [$this->clinicChoice()];
        }

        return match ($p[0]) {
            'role' => $this->chooseRole($p[1]),
            'travel' => $this->travel(),
            // client
            'info' => [$this->info($p[1])],
            'docs' => [$this->docs()],
            'form' => [$this->openForm($p[1])],
            'book' => [$this->services()],
            'svc' => [$this->serviceDoctors($p[1])],
            'doc' => [$this->days($p[1], $p[2])],
            'day' => [$this->times($p[1], $p[2], $p[3])],
            'time' => [$this->pickTime($p[1], $p[2], $p[3], $p[4])],
            'bpet' => [$this->pickPet((int) $p[1])],
            'my' => [$this->myBookings()],
            'mybk' => [$this->myBooking((int) $p[1])],
            'remind' => $this->reminderAction($p[1], (int) $p[2]),
            'staff' => $this->decide($p[1], (int) $p[2]),
            'pets' => [$this->pets()],
            'pet' => [$this->petCard((int) $p[1])],
            'hist' => [$this->history((int) $p[1])],
            'petadd' => [$this->petAdd()],
            'species' => [$this->petSpecies($p[1])],
            'rateask' => [$this->askRating()],
            'rate' => [$this->rate((int) $p[1], (int) $p[2])],
            'revskip' => $this->skipReview((int) $p[1]),
            // doctor
            'doctors' => [$this->doctorChoice()],
            'doctor' => [$this->chooseDoctor($p[1])],
            'sched' => [$this->schedule($p[1])],
            'appt' => [$this->appointment((int) $p[1])],
            'concl' => [$this->askConclusion((int) $p[1])],
            'labs' => [$this->labChoice((int) $p[1])],
            'lab' => $this->addLab((int) $p[1], $p[2]),
            'finish' => $this->finish((int) $p[1]),
            'noshow' => $this->noShow((int) $p[1]),
            'crm' => [$this->askClient()],
            // manager
            'report' => [$this->report()],
            'load' => [$this->load()],
            'reviews' => [$this->reviewList()],
            'compare' => [$this->compare()],
            default => [$this->menu()],
        };
    }

    /** @return list<Reply> */
    private function text(string $text): array
    {
        if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            return [new Reply(self::TOO_LONG)];
        }
        if (null === $this->session->clinic) {
            return [$this->clinicChoice(self::CHOOSE_BUTTON."\n\n")];
        }
        [$screen, $argument] = [...explode('|', (string) $this->session->screen, 2), ''];

        return match ($screen) {
            'form' => $this->submitForm($argument, $text),
            'book' => $this->submitBooking($text),
            'petadd' => [$this->petNamed($text)],
            'review' => $this->submitReview((int) $argument, $text),
            'concl' => $this->saveConclusion((int) $argument, $text),
            'crm' => [$this->findClient($text)],
            default => $this->freeText($text),
        };
    }

    /** @return list<Reply> */
    private function reset(): array
    {
        $this->store->reset($this->session->userId);
        $this->session = new Session($this->session->userId);
        $this->seed();

        return $this->welcome("🔄 Демо сброшено: записи, медкарты и отзывы вернулись к началу.\n\n");
    }
}
