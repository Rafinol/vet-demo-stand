<?php

declare(strict_types=1);

namespace App\Bot;

/**
 * SQLite storage of the demo. Everything belongs to one visitor (user_id), so visitors never see each other.
 * The schema is created on first use, so there are no migrations.
 */
final class Store
{
    public const array ACTIVE = ['held', 'confirmed'];
    private const int KEEP_PROCESSED_SECONDS = 7 * 86400;

    private ?\PDO $pdo = null;

    public function __construct(private readonly string $path, private readonly string $projectDir = '')
    {
    }

    /**
     * @template T
     *
     * @param callable(): T $action
     *
     * @return T
     */
    public function transactional(callable $action): mixed
    {
        $db = $this->db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $result = $action();
            $db->exec('COMMIT');

            return $result;
        } catch (\Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }

    /** False if this update was already handled. */
    public function markProcessed(string $key, int $now): bool
    {
        if (1 === random_int(1, 200)) {
            $this->run('DELETE FROM processed WHERE at < ?', [$now - self::KEEP_PROCESSED_SECONDS]);
        }

        return 1 === $this->run('INSERT OR IGNORE INTO processed (key, at) VALUES (?, ?)', [$key, $now])->rowCount();
    }

    // ---- Session ---------------------------------------------------------------------------

    public function session(string $userId): ?Session
    {
        $row = $this->row('SELECT * FROM session WHERE user_id = ?', [$userId]);
        if (null === $row) {
            return null;
        }
        $data = json_decode((string) $row['data'], true);

        return new Session($userId, $row['clinic'], $row['screen'], is_array($data) ? $data : [], (int) $row['updated_at'], (string) $row['role'], $row['doctor'], (int) $row['shift']);
    }

    public function saveSession(Session $session, int $now): void
    {
        $this->run(
            'INSERT INTO session (user_id, clinic, screen, data, updated_at, role, doctor, shift) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (user_id) DO UPDATE SET clinic = excluded.clinic, screen = excluded.screen, data = excluded.data,
                 updated_at = excluded.updated_at, role = excluded.role, doctor = excluded.doctor, shift = excluded.shift',
            [$session->userId, $session->clinic, $session->screen, json_encode($session->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $now, $session->role, $session->doctor, $session->shift],
        );
        $session->updatedAt = $now;
    }

    /** Forgets everything the visitor did in the demo. */
    public function reset(string $userId): void
    {
        foreach (['inquiry', 'record', 'pet', 'review', 'session'] as $table) {
            $this->run(sprintf('DELETE FROM %s WHERE user_id = ?', $table), [$userId]);
        }
    }

    // ---- Pets and medical records ----------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function pets(string $userId): array
    {
        return $this->rows('SELECT * FROM pet WHERE user_id = ? ORDER BY id', [$userId]);
    }

    /** @return ?array<string, mixed> */
    public function pet(string $userId, int $id): ?array
    {
        return $this->row('SELECT * FROM pet WHERE user_id = ? AND id = ?', [$userId, $id]);
    }

    public function addPet(string $userId, string $name, string $species, string $breed, ?string $birth, string $chip): int
    {
        $this->run('INSERT INTO pet (user_id, name, species, breed, birth, chip) VALUES (?, ?, ?, ?, ?, ?)', [$userId, $name, $species, $breed, $birth, $chip]);

        return (int) $this->db()->lastInsertId();
    }

    /** @return list<array<string, mixed>> newest first */
    public function records(string $userId, int $petId): array
    {
        return $this->rows('SELECT * FROM record WHERE user_id = ? AND pet_id = ? ORDER BY day DESC, id DESC', [$userId, $petId]);
    }

    public function addRecord(string $userId, int $petId, string $day, string $kind, string $title, string $text, ?string $doctor, ?string $nextDue = null, ?int $bookingId = null): int
    {
        $this->run(
            'INSERT INTO record (user_id, pet_id, day, kind, title, text, doctor, next_due, booking_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$userId, $petId, $day, $kind, $title, $text, $doctor, $nextDue, $bookingId],
        );

        return (int) $this->db()->lastInsertId();
    }

    public function hasRecordFor(int $bookingId, string $kind): bool
    {
        return null !== $this->row('SELECT id FROM record WHERE booking_id = ? AND kind = ?', [$bookingId, $kind]);
    }

    /** @return list<array<string, mixed>> vaccinations due by the day that were not reminded of yet */
    public function dueVaccinations(string $userId, string $until): array
    {
        return $this->rows('SELECT * FROM record WHERE user_id = ? AND next_due IS NOT NULL AND next_due <= ? AND reminded = 0 ORDER BY pet_id, next_due', [$userId, $until]);
    }

    public function markRecordReminded(int $id): void
    {
        $this->run('UPDATE record SET reminded = 1 WHERE id = ?', [$id]);
    }

    // ---- Bookings and requests -------------------------------------------------------------

    /** @return list<string> starts "Y-m-d H:i" of this visitor's active bookings with the doctor */
    public function takenStarts(string $userId, string $doctor): array
    {
        $statement = $this->run("SELECT starts_at FROM inquiry WHERE user_id = ? AND doctor = ? AND status IN ('held', 'confirmed', 'done')", [$userId, $doctor]);

        return array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return ?int null if the time is already taken */
    public function addBooking(string $userId, string $author, string $clinic, string $service, string $doctor, int $petId, string $startsAt, string $text, int $now): ?int
    {
        try {
            $this->run(
                "INSERT INTO inquiry (user_id, author, clinic, kind, text, created_at, service, doctor, pet_id, starts_at, status) VALUES (?, ?, ?, 'appointment', ?, ?, ?, ?, ?, ?, 'held')",
                [$userId, $author, $clinic, $text, $now, $service, $doctor, $petId, $startsAt],
            );
        } catch (\PDOException $error) {
            if ('23000' === $error->getCode()) {
                return null;
            }
            throw $error;
        }

        return (int) $this->db()->lastInsertId();
    }

    public function addInquiry(string $userId, string $author, string $clinic, string $form, string $text, int $now): int
    {
        $this->run('INSERT INTO inquiry (user_id, author, clinic, kind, text, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$userId, $author, $clinic, $form, $text, $now]);

        return (int) $this->db()->lastInsertId();
    }

    /** @return ?array<string, mixed> */
    public function inquiry(int $id): ?array
    {
        return $this->row('SELECT * FROM inquiry WHERE id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> the visitor's bookings by start time */
    public function bookings(string $userId): array
    {
        return $this->rows("SELECT * FROM inquiry WHERE user_id = ? AND kind = 'appointment' ORDER BY starts_at, id", [$userId]);
    }

    /** @return list<array<string, mixed>> the visitor's requests that are not bookings */
    public function requests(string $userId): array
    {
        return $this->rows("SELECT * FROM inquiry WHERE user_id = ? AND kind <> 'appointment' ORDER BY id", [$userId]);
    }

    /**
     * Moves a booking to a new status only from one of the given ones, so a second press changes nothing.
     *
     * @param list<string> $from
     */
    public function changeStatus(int $id, string $status, array $from, string $by, int $now): bool
    {
        $marks = implode(', ', array_fill(0, count($from), '?'));

        return 1 === $this->run(sprintf('UPDATE inquiry SET status = ?, decided_by = ?, decided_at = ? WHERE id = ? AND status IN (%s)', $marks), [$status, $by, $now, $id, ...$from])->rowCount();
    }

    public function markReminded(int $id): void
    {
        $this->run('UPDATE inquiry SET reminded = 1 WHERE id = ?', [$id]);
    }

    // ---- Reviews ---------------------------------------------------------------------------

    public function addReview(string $userId, string $author, string $clinic, ?int $bookingId, int $rating, int $now): int
    {
        $this->run('INSERT INTO review (user_id, author, clinic, booking_id, rating, text, created_at) VALUES (?, ?, ?, ?, ?, \'\', ?)', [$userId, $author, $clinic, $bookingId, $rating, $now]);

        return (int) $this->db()->lastInsertId();
    }

    public function hasReviewFor(int $bookingId): bool
    {
        return null !== $this->row('SELECT id FROM review WHERE booking_id = ?', [$bookingId]);
    }

    /** @param array<string, mixed>|null $analysis */
    public function completeReview(int $id, string $text, ?array $analysis): void
    {
        $this->run('UPDATE review SET text = ?, analysis = ? WHERE id = ?', [$text, null === $analysis ? null : json_encode($analysis, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]);
    }

    /** @return ?array<string, mixed> */
    public function review(string $userId, int $id): ?array
    {
        return $this->row('SELECT * FROM review WHERE user_id = ? AND id = ?', [$userId, $id]);
    }

    /** @return list<array<string, mixed>> newest first */
    public function reviews(string $userId): array
    {
        return $this->rows('SELECT * FROM review WHERE user_id = ? ORDER BY id DESC', [$userId]);
    }

    // ---- Polling marker --------------------------------------------------------------------

    public function marker(): ?int
    {
        $value = $this->row("SELECT value FROM meta WHERE name = 'marker'", [])['value'] ?? null;

        return null === $value ? null : (int) $value;
    }

    public function saveMarker(?int $marker): void
    {
        if (null !== $marker) {
            $this->run("INSERT INTO meta (name, value) VALUES ('marker', ?) ON CONFLICT (name) DO UPDATE SET value = excluded.value", [(string) $marker]);
        }
    }

    // ---- Plumbing --------------------------------------------------------------------------

    /**
     * @param list<mixed> $parameters
     *
     * @return ?array<string, mixed>
     */
    private function row(string $sql, array $parameters): ?array
    {
        $row = $this->run($sql, $parameters)->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param list<mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $parameters): array
    {
        return array_values($this->run($sql, $parameters)->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @param list<mixed> $parameters */
    private function run(string $sql, array $parameters): \PDOStatement
    {
        $statement = $this->db()->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }

    private function db(): \PDO
    {
        if (null !== $this->pdo) {
            return $this->pdo;
        }
        $file = $this->path;
        if (':memory:' !== $file && !str_starts_with($file, '/') && 1 !== preg_match('/^[A-Za-z]:[\\\\\/]/', $file)) {
            $file = rtrim($this->projectDir, '/\\').'/'.$file;
        }
        if (':memory:' !== $file && !is_dir(dirname($file))) {
            mkdir(dirname($file), 0o775, true);
        }
        $pdo = new \PDO('sqlite:'.$file, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;');
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS session (
                user_id TEXT PRIMARY KEY,
                clinic TEXT,
                screen TEXT,
                data TEXT NOT NULL DEFAULT '{}',
                updated_at INTEGER NOT NULL,
                role TEXT NOT NULL DEFAULT 'client',
                doctor TEXT,
                shift INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS inquiry (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id TEXT NOT NULL,
                author TEXT NOT NULL,
                clinic TEXT NOT NULL,
                kind TEXT NOT NULL,
                text TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                service TEXT,
                doctor TEXT,
                pet_id INTEGER,
                starts_at TEXT,
                status TEXT,
                decided_by TEXT,
                decided_at INTEGER,
                reminded INTEGER NOT NULL DEFAULT 0
            );
            CREATE UNIQUE INDEX IF NOT EXISTS inquiry_slot ON inquiry (user_id, doctor, starts_at)
                WHERE starts_at IS NOT NULL AND status IN ('held', 'confirmed', 'done');
            CREATE TABLE IF NOT EXISTS pet (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id TEXT NOT NULL,
                name TEXT NOT NULL,
                species TEXT NOT NULL,
                breed TEXT NOT NULL DEFAULT '',
                birth TEXT,
                chip TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE IF NOT EXISTS record (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id TEXT NOT NULL,
                pet_id INTEGER NOT NULL,
                day TEXT NOT NULL,
                kind TEXT NOT NULL,
                title TEXT NOT NULL,
                text TEXT NOT NULL,
                doctor TEXT,
                next_due TEXT,
                reminded INTEGER NOT NULL DEFAULT 0,
                booking_id INTEGER
            );
            CREATE TABLE IF NOT EXISTS review (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id TEXT NOT NULL,
                author TEXT NOT NULL,
                clinic TEXT NOT NULL,
                booking_id INTEGER,
                rating INTEGER NOT NULL,
                text TEXT NOT NULL DEFAULT '',
                analysis TEXT,
                created_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS processed (key TEXT PRIMARY KEY, at INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS meta (name TEXT PRIMARY KEY, value TEXT NOT NULL);
            SQL);

        return $this->pdo = $pdo;
    }
}
