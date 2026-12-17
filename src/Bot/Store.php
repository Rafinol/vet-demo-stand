<?php

declare(strict_types=1);

namespace App\Bot;

/**
 * SQLite storage: client sessions, inquiries with booked times, handled updates and the polling marker.
 * The schema is created on first use, so there are no migrations.
 */
final class Store
{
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

    public function session(string $userId): Session
    {
        $row = $this->row('SELECT * FROM session WHERE user_id = ?', [$userId]);
        if (null === $row) {
            return new Session($userId);
        }
        $data = json_decode((string) $row['data'], true);

        return new Session($userId, $row['clinic'], $row['screen'], is_array($data) ? $data : [], (int) $row['updated_at']);
    }

    public function saveSession(Session $session, int $now): void
    {
        $this->run(
            'INSERT INTO session (user_id, clinic, screen, data, updated_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (user_id) DO UPDATE SET clinic = excluded.clinic, screen = excluded.screen, data = excluded.data, updated_at = excluded.updated_at',
            [$session->userId, $session->clinic, $session->screen, json_encode($session->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $now],
        );
        $session->updatedAt = $now;
    }

    /** @return list<string> starts "Y-m-d H:i" of this client's bookings that are not cancelled */
    public function takenStarts(string $userId, string $clinic, string $resource): array
    {
        $statement = $this->run("SELECT starts_at FROM inquiry WHERE user_id = ? AND clinic = ? AND resource = ? AND status <> 'cancelled'", [$userId, $clinic, $resource]);

        return array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return ?int null if the time is already taken */
    public function addBooking(string $userId, string $author, string $clinic, string $service, string $resource, string $startsAt, string $text, int $now): ?int
    {
        try {
            $this->run(
                "INSERT INTO inquiry (user_id, author, clinic, kind, text, created_at, service, resource, starts_at, status) VALUES (?, ?, ?, 'appointment', ?, ?, ?, ?, ?, 'held')",
                [$userId, $author, $clinic, $text, $now, $service, $resource, $startsAt],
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

    /** Only a held booking can be confirmed or cancelled; false if it was already decided. */
    public function decide(int $id, string $status, string $by, int $now): bool
    {
        return 1 === $this->run("UPDATE inquiry SET status = ?, decided_by = ?, decided_at = ? WHERE id = ? AND status = 'held'", [$status, $by, $now, $id])->rowCount();
    }

    /** Forgets everything the client did in the demo. */
    public function reset(string $userId): void
    {
        $this->run('DELETE FROM inquiry WHERE user_id = ?', [$userId]);
        $this->run('DELETE FROM session WHERE user_id = ?', [$userId]);
    }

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
        $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON;');
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS session (
                user_id TEXT PRIMARY KEY,
                clinic TEXT,
                screen TEXT,
                data TEXT NOT NULL DEFAULT '{}',
                updated_at INTEGER NOT NULL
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
                resource TEXT,
                starts_at TEXT,
                status TEXT,
                decided_by TEXT,
                decided_at INTEGER
            );
            CREATE UNIQUE INDEX IF NOT EXISTS inquiry_slot ON inquiry (user_id, clinic, resource, starts_at)
                WHERE starts_at IS NOT NULL AND status <> 'cancelled';
            CREATE TABLE IF NOT EXISTS processed (key TEXT PRIMARY KEY, at INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS meta (name TEXT PRIMARY KEY, value TEXT NOT NULL);
            SQL);

        return $this->pdo = $pdo;
    }
}
