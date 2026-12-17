<?php

declare(strict_types=1);

namespace App\Ai;

use Anthropic\Lib\Attributes\Constrained;
use Anthropic\Lib\Concerns\StructuredOutputModelTrait;
use Anthropic\Lib\Contracts\StructuredOutputModel;

/** What Claude returns about one client review. */
final class ReviewVerdict implements StructuredOutputModel
{
    use StructuredOutputModelTrait;

    #[Constrained(description: 'Тональность одним словом: позитивный, нейтральный или негативный')]
    public string $sentiment;

    #[Constrained(description: 'Одна-три темы отзыва через запятую, строчными буквами, например: ожидание, врач, цены')]
    public string $topics;

    #[Constrained(description: 'Суть отзыва одним коротким предложением для руководителя')]
    public string $summary;

    #[Constrained(description: 'true, если руководителю нужно связаться с клиентом сегодня')]
    public bool $urgent;

    #[Constrained(description: 'Черновик ответа клиенту от имени клиники: 2–3 вежливых предложения, без обещаний скидок')]
    public string $reply;
}
