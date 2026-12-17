<?php

declare(strict_types=1);

namespace App\Ai;

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Claude for the demo: analyses reviews for the manager and answers clients' free questions.
 * Without ANTHROPIC_API_KEY, or when the API fails, reviews get a simple keyword analysis and questions get no answer.
 */
class Ai
{
    public const string MODEL = 'claude-opus-5-5';
    private const int TIMEOUT_SECONDS = 25;

    private const string REVIEW_PROMPT = 'Ты помогаешь руководителю государственной ветеринарной клиники разбирать отзывы клиентов. '
        .'По отзыву и оценке определи тональность, темы и суть, реши, нужно ли связаться с клиентом сегодня '
        .'(да — при оценке 1–3 или жалобе на здоровье животного, грубость, ошибку), и напиши черновик ответа клиенту от имени клиники. '
        .'Пиши по-русски, коротко и по делу.';

    private const string ASSISTANT_PROMPT = 'Ты — ИИ-ассистент ветеринарной клиники в чат-боте мессенджера MAX. '
        .'Отвечай по-русски, коротко (до 600 знаков), дружелюбно и только по фактам о клинике ниже. '
        .'Если ответа в фактах нет, скажи, что это лучше уточнить по телефону клиники или через кнопку «Вопрос врачу». '
        .'Не ставь диагнозов и не назначай лечение. Если описано неотложное состояние (не дышит, кровотечение, судороги, отравление, '
        .'тяжёлая травма), первой фразой посоветуй немедленно позвонить в клинику или ехать в ближайшую дежурную ветклинику. '
        .'Можно выделять главное **жирным**. Не используй заголовки и таблицы. Клиника и данные вымышленные — это демонстрация продукта.';

    private ?Client $client = null;

    public function __construct(private readonly string $apiKey = '')
    {
    }

    public function enabled(): bool
    {
        return '' !== trim($this->apiKey);
    }

    /** @return array{ai: bool, sentiment: string, topics: string, summary: string, urgent: bool, reply: string} */
    public function analyzeReview(int $rating, string $text): array
    {
        if ($this->enabled()) {
            try {
                $message = $this->client()->messages->create(
                    model: self::MODEL,
                    maxTokens: 2000,
                    system: self::REVIEW_PROMPT,
                    messages: [['role' => 'user', 'content' => sprintf("Оценка: %d из 5\nОтзыв: %s", $rating, $text)]],
                    outputConfig: ['format' => ReviewVerdict::class, 'effort' => 'low'],
                );
                $verdict = 'refusal' === $message->stopReason ? null : $message->parsedOutput();
                if ($verdict instanceof ReviewVerdict) {
                    return ['ai' => true, 'sentiment' => mb_strtolower($verdict->sentiment), 'topics' => $verdict->topics, 'summary' => $verdict->summary, 'urgent' => $verdict->urgent, 'reply' => $verdict->reply];
                }
            } catch (\Throwable $error) {
                error_log('AI review analysis failed: '.$error->getMessage());
            }
        }

        return self::keywords($rating, $text);
    }

    /** Null when the assistant is off or could not answer. */
    public function answer(string $question, string $facts): ?string
    {
        if (!$this->enabled()) {
            return null;
        }
        try {
            $message = $this->client()->messages->create(
                model: self::MODEL,
                maxTokens: 2000,
                system: self::ASSISTANT_PROMPT."\n\nФакты о клинике:\n".$facts,
                messages: [['role' => 'user', 'content' => $question]],
                outputConfig: ['effort' => 'low'],
            );
            if ('refusal' === $message->stopReason) {
                return null;
            }
            $text = '';
            foreach ($message->content as $block) {
                if ('text' === $block->type) {
                    $text .= $block->text;
                }
            }

            return '' === trim($text) ? null : trim($text);
        } catch (\Throwable $error) {
            error_log('AI answer failed: '.$error->getMessage());

            return null;
        }
    }

    /** @return array{ai: bool, sentiment: string, topics: string, summary: string, urgent: bool, reply: string} */
    public static function keywords(int $rating, string $text): array
    {
        $lower = mb_strtolower($text);
        $topics = [];
        foreach ([
            'ожидание' => ['очеред', 'ждал', 'ждать', 'долго', 'опозд'],
            'цены' => ['дорог', 'цен', 'стоимост'],
            'персонал' => ['груб', 'хам', 'вежлив', 'внимател', 'добр'],
            'врач' => ['врач', 'доктор', 'хирург'],
            'запись' => ['запис', 'бот'],
            'лечение' => ['вылечи', 'помог', 'лечени', 'операци'],
            'чистота' => ['чист', 'грязн', 'запах'],
        ] as $topic => $words) {
            foreach ($words as $word) {
                if (str_contains($lower, $word)) {
                    $topics[] = $topic;
                    break;
                }
            }
        }
        $sentiment = match (true) {
            $rating >= 4 => 'позитивный',
            3 === $rating => 'нейтральный',
            default => 'негативный',
        };
        $reply = $rating >= 4
            ? 'Спасибо за тёплый отзыв! Передадим ваши слова команде клиники. Будем рады видеть вас и вашего питомца снова.'
            : 'Спасибо, что рассказали. Нам жаль, что визит прошёл не так, как вы ожидали. Руководитель клиники свяжется с вами, чтобы во всём разобраться.';

        return [
            'ai' => false,
            'sentiment' => $sentiment,
            'topics' => [] === $topics ? 'общее впечатление' : implode(', ', array_slice($topics, 0, 3)),
            'summary' => $rating >= 4 ? 'Клиент доволен визитом.' : 'Клиент недоволен визитом, нужна обратная связь.',
            'urgent' => $rating <= 3,
            'reply' => $reply,
        ];
    }

    private function client(): Client
    {
        return $this->client ??= new Client(apiKey: $this->apiKey, requestOptions: [
            'transporter' => new GuzzleClient(['timeout' => self::TIMEOUT_SECONDS]),
            'maxRetries' => 1,
        ]);
    }
}
