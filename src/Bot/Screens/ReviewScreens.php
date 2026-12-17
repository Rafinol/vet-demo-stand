<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;
use App\Bot\Reply;

/** Ratings after a visit, the review text, its AI analysis and the alert a manager gets about a low rating. */
trait ReviewScreens
{
    private function askRating(): Reply
    {
        $this->session->go(null);

        return new Reply("⭐ **Оцените клинику**\n\nНасколько вы довольны? Поставьте оценку от 1 до 5:", [self::stars(0), ...self::nav('menu')]);
    }

    /** @param array<string, mixed> $booking */
    private function reviewRequest(array $booking): Reply
    {
        $pet = $this->store->pet($this->session->userId, (int) $booking['pet_id']);

        return new Reply("⭐ **Как прошёл приём?**\n\n".$this->serviceTitle($booking['service']).', '.$this->petName($pet).', '.$this->doctorName($booking['doctor'])
            ."\n".$this->dateTime((string) $booking['starts_at'])."\n\nОцените от 1 до 5 — это займёт секунду:", [self::stars((int) $booking['id'])]);
    }

    private function rate(int $bookingId, int $rating): Reply
    {
        if ($rating < 1 || $rating > 5) {
            return $this->askRating();
        }
        if ($bookingId > 0) {
            if (null === $this->ownBooking($bookingId)) {
                return $this->askRating();
            }
            if ($this->store->hasReviewFor($bookingId)) {
                return new Reply('Этот приём вы уже оценили. Спасибо!', self::nav('menu'));
            }
        }
        $id = $this->store->addReview($this->session->userId, $this->update->userName, (string) $this->session->clinic, $bookingId > 0 ? $bookingId : null, $rating, $this->now()->getTimestamp());
        $this->session->go('review|'.$id);
        $text = $rating >= 4
            ? self::starLine($rating)."\n\nСпасибо! Напишите пару слов: что понравилось, что можно улучшить?"
            : self::starLine($rating)."\n\nНам жаль, что визит прошёл не идеально. Напишите, что случилось, — руководитель клиники разберётся лично.";

        return new Reply($text, [[Reply::button('Пропустить', 'revskip|'.$id)]]);
    }

    /** @return list<Reply> */
    private function submitReview(int $id, string $text): array
    {
        $review = $this->store->review($this->session->userId, $id);
        if (null === $review) {
            return [$this->menu()];
        }
        $analysis = $this->ai->analyzeReview((int) $review['rating'], $text);
        $this->store->completeReview($id, $text, $analysis);

        return $this->reviewDone((array) $this->store->review($this->session->userId, $id));
    }

    /** @return list<Reply> */
    private function skipReview(int $id): array
    {
        $review = $this->store->review($this->session->userId, $id);

        return null === $review ? [$this->menu()] : $this->reviewDone($review);
    }

    /**
     * @param array<string, mixed> $review
     *
     * @return list<Reply>
     */
    private function reviewDone(array $review): array
    {
        $this->session->go(null);
        $thanks = (int) $review['rating'] >= 4
            ? '🙏 Спасибо за отзыв! Нам важно ваше мнение.'
            : '🙏 Спасибо, что рассказали. Руководитель клиники свяжется с вами в течение дня.';

        return [new Reply($thanks), new Reply($this->managerCard($review)), $this->menu()];
    }

    /** @param array<string, mixed> $review What the clinic manager gets about a review. */
    private function managerCard(array $review): string
    {
        $rating = (int) $review['rating'];
        $header = $rating <= 3 ? '🚨 **Так руководитель получит сигнал о низкой оценке:**' : '📊 **Так отзыв увидит руководитель клиники:**';
        $about = Demo::CLINICS[$review['clinic']]['name'];
        $booking = null === $review['booking_id'] ? null : $this->store->inquiry((int) $review['booking_id']);
        if (null !== $booking) {
            $about .= ', '.$this->serviceTitle($booking['service']).', врач '.$this->doctorName($booking['doctor']);
        }
        $body = self::starLine($rating).' — '.$about."\nКлиент: ".('' === trim((string) $review['author']) ? 'имя не указано' : $review['author']);
        $body .= "\n\n".('' === trim((string) $review['text']) ? 'Без комментария.' : '«'.$review['text'].'»');
        $analysis = null === $review['analysis'] ? null : json_decode((string) $review['analysis'], true);
        if (is_array($analysis)) {
            $body .= "\n\n🤖 **".($analysis['ai'] ? 'ИИ-анализ' : 'Анализ (демо: ИИ не подключён, по ключевым словам)').':**'
                ."\nТональность: ".$analysis['sentiment']
                ."\nТемы: ".$analysis['topics']
                ."\nСуть: ".$analysis['summary']
                .($analysis['urgent'] ? "\n⚠️ Нужно связаться с клиентом сегодня" : '')
                ."\n\n✍️ **Черновик ответа клиенту:**\n".$analysis['reply'];
        }

        return self::framed($header, $body);
    }

    /** @return list<array{text: string, payload: string}> */
    private static function stars(int $bookingId): array
    {
        return array_map(static fn (int $rating): array => Reply::button($rating.' ⭐', 'rate|'.$bookingId.'|'.$rating), range(1, 5));
    }

    private static function starLine(int $rating): string
    {
        return str_repeat('⭐', $rating).' '.$rating.' из 5';
    }
}
