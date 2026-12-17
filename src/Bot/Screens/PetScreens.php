<?php

declare(strict_types=1);

namespace App\Bot\Screens;

use App\Bot\Demo;
use App\Bot\Reply;

/** The client's pets and their medical records. */
trait PetScreens
{
    private const array RECORD_ICONS = ['visit' => '🩺', 'vaccine' => '💉', 'analysis' => '🧪'];

    /** Every visitor starts with two pets and their history, dated from the first visit. */
    private function seed(): void
    {
        foreach (Demo::PETS as $pet) {
            $birth = $this->now()->modify('-'.$pet['age_days'].' days')->format('Y-m-d');
            $petId = $this->store->addPet($this->session->userId, $pet['name'], $pet['species'], $pet['breed'], $birth, $pet['chip']);
            foreach ($pet['records'] as $record) {
                $this->store->addRecord(
                    $this->session->userId,
                    $petId,
                    $this->now()->modify(sprintf('%+d days', $record['day']))->format('Y-m-d'),
                    $record['kind'],
                    $record['title'],
                    $record['text'],
                    $record['doctor'],
                    isset($record['next_due']) ? $this->now()->modify(sprintf('%+d days', $record['next_due']))->format('Y-m-d') : null,
                );
            }
        }
    }

    private function pets(): Reply
    {
        $this->session->go(null);
        $rows = array_map(fn (array $pet): array => [Reply::button($this->petName($pet), 'pet|'.$pet['id'])], $this->store->pets($this->session->userId));

        return new Reply("🐾 **Мои питомцы**\n\nМедкарта ведётся сама: визиты, прививки и анализы попадают сюда после приёма. Бот напомнит о прививках заранее.", [
            ...$rows,
            [Reply::button('➕ Добавить питомца', 'petadd')],
            ...self::nav('menu'),
        ]);
    }

    private function petCard(int $id): Reply
    {
        $pet = $this->store->pet($this->session->userId, $id);
        if (null === $pet) {
            return $this->pets();
        }
        $this->session->go(null);
        $records = $this->store->records($this->session->userId, $id);
        $text = '**'.$this->petLine($pet).'**';
        if ('' !== (string) $pet['chip']) {
            $text .= "\nЧип: ".$pet['chip'];
        }
        $vaccines = $visits = $analyses = [];
        foreach ($records as $record) {
            match ($record['kind']) {
                'vaccine' => $vaccines[] = '• '.$record['title'].' — '.$this->date((string) $record['day'])
                    .(null === $record['next_due'] ? '' : ', следующая до '.$this->date((string) $record['next_due'])),
                'analysis' => $analyses[] = '• '.$this->date((string) $record['day']).' — '.$record['title'],
                default => $visits[] = '• '.$this->date((string) $record['day']).' — '.$record['title'].', '.$this->doctorName($record['doctor']),
            };
        }
        $text .= "\n\n💉 **Прививки**\n".([] === $vaccines ? 'нет данных' : implode("\n", array_slice($vaccines, 0, 4)));
        $text .= "\n\n🩺 **Последние визиты**\n".([] === $visits ? 'пока не было' : implode("\n", array_slice($visits, 0, 3)));
        $text .= "\n\n🧪 **Анализы**\n".([] === $analyses ? 'пока не было' : implode("\n", array_slice($analyses, 0, 3)));

        return new Reply($text, [
            [Reply::button('📋 Вся история', 'hist|'.$id), Reply::button('📅 Записать на приём', 'book')],
            ...self::nav('pets'),
        ]);
    }

    private function history(int $id): Reply
    {
        $pet = $this->store->pet($this->session->userId, $id);
        if (null === $pet) {
            return $this->pets();
        }
        $entries = [];
        foreach (array_slice($this->store->records($this->session->userId, $id), 0, 12) as $record) {
            $entries[] = (self::RECORD_ICONS[$record['kind']] ?? '•').' **'.$this->date((string) $record['day']).' — '.$record['title'].'**'
                .(null === $record['doctor'] ? '' : "\n".$this->doctorName($record['doctor']))
                ."\n".$record['text'];
        }

        return new Reply('📋 **Медкарта: '.$this->petName($pet)."**\n\n".([] === $entries ? 'Записей пока нет.' : implode("\n\n", $entries)), self::nav('pet|'.$id));
    }

    private function petAdd(): Reply
    {
        $this->session->go('petadd');

        return new Reply('Как зовут питомца? Напишите кличку.', self::nav('pets'));
    }

    private function petNamed(string $name): Reply
    {
        $name = mb_substr(trim($name), 0, 40);
        $this->session->go('petadd', ['name' => $name]);

        return new Reply('Кто такой '.$name.'?', [
            [Reply::button('🐱 Кошка', 'species|cat'), Reply::button('🐶 Собака', 'species|dog'), Reply::button('🐾 Другой', 'species|other')],
            ...self::nav('pets'),
        ]);
    }

    private function petSpecies(string $species): Reply
    {
        $name = $this->session->data['name'] ?? null;
        if ('petadd' !== $this->session->screen || null === $name || !isset(Demo::SPECIES[$species])) {
            return $this->pets();
        }
        $this->store->addPet($this->session->userId, $name, $species, '', null, '');
        $this->session->go(null);

        return new Reply('✅ '.$this->petName(['name' => $name, 'species' => $species])." добавлен(а). Медкарта начнётся с первого приёма.", [
            [Reply::button('📅 Записать на приём', 'book')],
            [Reply::button('🐾 Мои питомцы', 'pets')],
            ...self::nav('menu'),
        ]);
    }
}
