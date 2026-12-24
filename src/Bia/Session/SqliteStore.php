<?php

declare(strict_types=1);

namespace Bia\Session;

use Bia\Contracts\Compaction;
use Bia\Contracts\ExecutionStore;
use Bia\Contracts\Pruning;
use Bia\Contracts\Entry;
use Bia\Contracts\Message;
use Bia\Contracts\SessionLeases;
use Bia\Contracts\SessionStore;
use Bia\Contracts\SystemPrompts;
use Bia\Contracts\ToolCall;
use Bia\Contracts\ToolExecution;
use Bia\Contracts\ToolResult;

/**
 * The local SQLite conversation store: an append-only log of entries, each
 * pointing at its parent, and a head per session. It opens and migrates
 * lazily, so commands such as `bia --help` never touch the database.
 */
final class SqliteStore implements SessionStore, ExecutionStore, SessionLeases, SystemPrompts
{
    /** Executions an earlier Bia kept after recording them, removed with each one recorded now. */
    private const RECORDED_AT_ONCE = 50;

    private ?\PDO $pdo = null;
    private ?\PDOStatement $recordStatement = null;
    private bool $prunedRequests = false;
    /** @var array<string, int> The sessions this process holds, and how many times over. */
    private array $leased = [];

    /**
     * @param (\Closure(int, int): bool)|null $alive Whether the process holding a lease since a time
     *        still runs; the system is asked when none is given.
     */
    public function __construct(
        private readonly string $path,
        private readonly ?\Closure $alive = null,
    ) {}

    public function create(string $workspace, string $model, ?string $id = null, ?int $fromEntry = null): string
    {
        $pdo = $this->open();
        $id ??= self::id();
        $now = gmdate('c');
        $pdo->prepare(
            'INSERT INTO sessions (id, workspace, model, head, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
        )->execute([$id, $workspace, $model, $fromEntry, $now, $now]);
        return $id;
    }

    public function append(string $sessionId, Message|Compaction|Pruning $payload): Entry
    {
        $pdo = $this->open();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $head = $pdo->prepare('SELECT head FROM sessions WHERE id = ?');
            $head->execute([$sessionId]);
            $row = $head->fetch();
            if ($row === false) {
                throw new \RuntimeException("Session {$sessionId} does not exist.");
            }
            $parent = $row['head'] === null ? null : (int) $row['head'];
            $now = gmdate('c');
            $pdo->prepare(
                'INSERT INTO entries (session_id, parent_id, type, data, created_at) VALUES (?, ?, ?, ?, ?)',
            )->execute([
                $sessionId,
                $parent,
                match (true) {
                    $payload instanceof Message => 'message',
                    $payload instanceof Pruning => 'pruning',
                    default => 'compaction',
                },
                json_encode($payload->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $now,
            ]);
            $id = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE sessions SET head = ?, updated_at = ? WHERE id = ?')->execute([$id, $now, $sessionId]);
            $pdo->exec('COMMIT');
            return new Entry($id, $parent, $payload, $now);
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    public function path(string $sessionId): array
    {
        $pdo = $this->open();
        // Walk from the head to the root; a forked session's path runs into the session it came from.
        $statement = $pdo->prepare(<<<'SQL'
            WITH RECURSIVE path(id, parent_id, type, data, created_at, depth) AS (
                SELECT e.id, e.parent_id, e.type, e.data, e.created_at, 0
                FROM entries e JOIN sessions s ON e.id = s.head WHERE s.id = ?
                UNION ALL
                SELECT e.id, e.parent_id, e.type, e.data, e.created_at, path.depth + 1
                FROM entries e JOIN path ON e.id = path.parent_id
            )
            SELECT id, parent_id, type, data, created_at FROM path ORDER BY depth DESC
            SQL);
        $statement->execute([$sessionId]);
        return self::entries($statement, $sessionId);
    }

    public function recent(string $sessionId): array
    {
        $pdo = $this->open();
        // Back from the head to the latest compaction, its entries' ids alone read.
        $statement = $pdo->prepare(<<<'SQL'
            WITH RECURSIVE path(id, parent_id, type) AS (
                SELECT e.id, e.parent_id, e.type
                FROM entries e JOIN sessions s ON e.id = s.head WHERE s.id = ?
                UNION ALL
                SELECT e.id, e.parent_id, e.type
                FROM entries e JOIN path ON e.id = path.parent_id WHERE path.type <> 'compaction'
            )
            SELECT id FROM path WHERE type = 'compaction'
            SQL);
        $statement->execute([$sessionId]);
        $compaction = $statement->fetchColumn();
        $statement->closeCursor();
        if ($compaction === false) {
            return $this->path($sessionId);
        }
        $statement = $pdo->prepare('SELECT data FROM entries WHERE id = ?');
        $statement->execute([$compaction]);
        $kept = Compaction::fromArray((array) json_decode((string) $statement->fetchColumn(), true))->firstKeptId;
        $statement->closeCursor();
        if ($kept === null) {
            return $this->path($sessionId);
        }
        // An entry's id is always higher than its parent's: past the one kept first, all are older.
        $statement = $pdo->prepare(<<<SQL
            WITH RECURSIVE path(id, parent_id, type, data, created_at, depth) AS (
                SELECT e.id, e.parent_id, e.type, e.data, e.created_at, 0
                FROM entries e JOIN sessions s ON e.id = s.head WHERE s.id = ?
                UNION ALL
                SELECT e.id, e.parent_id, e.type, e.data, e.created_at, path.depth + 1
                FROM entries e JOIN path ON e.id = path.parent_id WHERE path.id > {$kept}
            )
            SELECT id, parent_id, type, data, created_at FROM path ORDER BY depth DESC
            SQL);
        $statement->execute([$sessionId]);
        $entries = self::entries($statement, $sessionId);
        foreach ($entries as $entry) {
            $message = $entry->message();
            if ($message !== null && $message->role === 'user' && ($message->images !== [] || ($message->meta['inherit_images'] ?? true) === false)) {
                return $entries; // images attached before it no longer apply
            }
        }
        $attached = $entries === [] || $entries[0]->parentId === null ? null : $this->attached($entries[0]->parentId, $sessionId);
        return $attached === null ? $entries : [$attached, ...$entries];
    }

    /**
     * The latest user message, from an entry back, that carries images or
     * says earlier ones no longer apply; null when there is none.
     */
    private function attached(int $from, string $sessionId): ?Entry
    {
        // CROSS JOIN keeps SQLite to this order: from the newest back, stopping at the first found.
        $statement = $this->open()->prepare(<<<'SQL'
            WITH RECURSIVE path(id, parent_id) AS (
                SELECT id, parent_id FROM entries WHERE id = ?
                UNION ALL
                SELECT e.id, e.parent_id FROM entries e JOIN path ON e.id = path.parent_id
            )
            SELECT e.id, e.parent_id, e.type, e.data, e.created_at
            FROM path CROSS JOIN entries e ON e.id = path.id
            WHERE e.type = 'message' AND e.data LIKE '{"role":"user"%'
                AND (json_extract(e.data, '$.images') IS NOT NULL OR json_extract(e.data, '$.meta.inherit_images') = 0)
            LIMIT 1
            SQL);
        $statement->execute([$from]);
        return self::entries($statement, $sessionId)[0] ?? null;
    }

    /**
     * @return list<Entry>
     */
    private static function entries(\PDOStatement $statement, string $sessionId): array
    {
        $entries = [];
        while ($row = $statement->fetch()) {
            $data = json_decode((string) $row['data'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new \RuntimeException("Session {$sessionId} has an unreadable entry {$row['id']}.");
            }
            $entries[] = new Entry(
                (int) $row['id'],
                $row['parent_id'] === null ? null : (int) $row['parent_id'],
                match ($row['type']) {
                    'compaction' => Compaction::fromArray($data),
                    'pruning' => Pruning::fromArray($data),
                    default => Message::fromArray($data),
                },
                (string) $row['created_at'],
            );
        }
        return $entries;
    }

    public function head(string $sessionId): ?int
    {
        $statement = $this->open()->prepare('SELECT head FROM sessions WHERE id = ?');
        $statement->execute([$sessionId]);
        $head = $statement->fetchColumn();
        return $head === false || $head === null ? null : (int) $head;
    }

    /**
     * The session's last recap, and the head it was written at.
     *
     * @return array{summary: string, next: ?string, head: ?int}|null
     */
    public function recap(string $sessionId): ?array
    {
        $statement = $this->open()->prepare('SELECT recap, recap_head FROM sessions WHERE id = ?');
        $statement->execute([$sessionId]);
        $row = $statement->fetch();
        $recap = is_array($row) && is_string($row['recap']) ? json_decode($row['recap'], true) : null;
        if (!is_array($recap) || !is_string($recap['summary'] ?? null)) {
            return null;
        }
        return ['summary' => $recap['summary'], 'next' => is_string($recap['next'] ?? null) ? $recap['next'] : null, 'head' => $row['recap_head'] === null ? null : (int) $row['recap_head']];
    }

    /**
     * Keeps a recap with its session, as of the session's head now.
     *
     * @param array{summary: string, next: ?string} $recap
     */
    public function saveRecap(string $sessionId, array $recap): void
    {
        $this->open()->prepare('UPDATE sessions SET recap = ?, recap_head = head WHERE id = ?')->execute([
            json_encode(['summary' => $recap['summary'], 'next' => $recap['next']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            $sessionId,
        ]);
    }

    public function prompt(string $sessionId): ?array
    {
        $statement = $this->open()->prepare('SELECT system, told FROM sessions WHERE id = ?');
        $statement->execute([$sessionId]);
        $row = $statement->fetch();
        if (!is_array($row) || !is_string($row['system'])) {
            return null;
        }
        return ['sent' => $row['system'], 'told' => is_string($row['told']) ? $row['told'] : $row['system']];
    }

    public function savePrompt(string $sessionId, string $sent, string $told): void
    {
        // The same text is kept once.
        $this->open()->prepare('UPDATE sessions SET system = ?, told = ? WHERE id = ?')->execute([$sent, $told === $sent ? null : $told, $sessionId]);
    }

    public function forgetPrompt(string $sessionId): void
    {
        $this->open()->prepare('UPDATE sessions SET system = NULL, told = NULL WHERE id = ?')->execute([$sessionId]);
    }

    /** The generated name, or null until the conversation has a topic. */
    public function title(string $sessionId): ?string
    {
        $statement = $this->open()->prepare('SELECT title FROM sessions WHERE id = ?');
        $statement->execute([$sessionId]);
        $title = $statement->fetchColumn();
        return is_string($title) ? $title : null;
    }

    /** Names a session once, only while it is still at the head that was read. */
    public function saveTitle(string $sessionId, string $title, int $head): bool
    {
        if (trim($title) === '') {
            return false;
        }
        $statement = $this->open()->prepare('UPDATE sessions SET title = ? WHERE id = ? AND head = ? AND title IS NULL');
        $statement->execute([$title, $sessionId, $head]);
        return $statement->rowCount() === 1;
    }

    public function exists(string $sessionId): bool
    {
        $statement = $this->open()->prepare('SELECT 1 FROM sessions WHERE id = ? LIMIT 1');
        $statement->execute([$sessionId]);
        return $statement->fetchColumn() !== false;
    }

    public function list(int $limit = 50, ?string $workspace = null): array
    {
        $limit = max(1, min(500, $limit));
        // Walk from each session's head to the root, so a fork counts its shared history; ids alone,
        // as an entry's data carried along would be read for every entry of every session listed.
        $where = $workspace !== null ? ' WHERE s.workspace = ?' : '';
        $statement = $this->open()->prepare(<<<SQL
            WITH RECURSIVE
            listed AS (
                SELECT id, workspace, model, head, title, created_at, updated_at
                FROM sessions s{$where} ORDER BY updated_at DESC LIMIT {$limit}
            ),
            path(session_id, parent_id) AS (
                SELECT l.id, e.parent_id FROM listed l JOIN entries e ON e.id = l.head
                UNION ALL
                SELECT path.session_id, e.parent_id FROM entries e JOIN path ON e.id = path.parent_id
            ),
            counted AS (SELECT session_id, COUNT(*) AS entry_count FROM path GROUP BY session_id)
            SELECT l.id, l.workspace, l.model, l.created_at, l.updated_at,
                COALESCE(c.entry_count, 0) AS entry_count,
                l.title
            FROM listed l LEFT JOIN counted c ON c.session_id = l.id ORDER BY l.updated_at DESC
            SQL);
        $statement->execute($workspace !== null ? [$workspace] : []);
        return array_map(static function (array $row): array {
            $row['entry_count'] = (int) $row['entry_count'];
            return $row;
        }, $statement->fetchAll());
    }

    public function resolve(string $id): ?string
    {
        if ($id === '') {
            return null;
        }
        if ($this->exists($id)) {
            return $id;
        }
        $statement = $this->open()->prepare("SELECT id FROM sessions WHERE id LIKE ? ESCAPE '\\' LIMIT 2");
        $statement->execute([addcslashes($id, '%_\\') . '%']);
        $found = $statement->fetchAll(\PDO::FETCH_COLUMN);
        return count($found) === 1 ? (string) $found[0] : null;
    }

    public function start(string $sessionId, ToolCall $call): string
    {
        $id = bin2hex(random_bytes(12));
        $this->open()->prepare(<<<'SQL'
            INSERT INTO tool_executions (id, session_id, call_id, name, arguments, status, started_at, recorded)
            VALUES (?, ?, ?, ?, ?, 'running', ?, 0)
            SQL)->execute([
                $id,
                $sessionId,
                $call->id,
                $call->name,
                json_encode($call->arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                gmdate('c'),
            ]);
        return $id;
    }

    public function finish(string $executionId, ToolResult $result): void
    {
        $statement = $this->open()->prepare(<<<'SQL'
            UPDATE tool_executions
            SET status = ?, finished_at = ?, ok = ?, result = ?, result_data = ?
            WHERE id = ?
            SQL);
        $statement->execute([
            $result->ok ? 'completed' : 'failed',
            gmdate('c'),
            $result->ok ? 1 : 0,
            $result->text,
            json_encode($result->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $executionId,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException("Tool execution {$executionId} does not exist.");
        }
    }

    public function recover(string $sessionId): array
    {
        $statement = $this->open()->prepare(<<<'SQL'
            SELECT id, session_id, call_id, name, arguments, status, started_at, finished_at, ok, result, result_data
            FROM tool_executions
            WHERE session_id = ? AND recorded = 0
            ORDER BY started_at, id
            SQL);
        $statement->execute([$sessionId]);
        $found = [];
        foreach ($statement->fetchAll() as $row) {
            $status = (string) $row['status'];
            $ok = $row['ok'] === null ? null : (bool) $row['ok'];
            if ($status === 'running') {
                $this->open()->prepare("UPDATE tool_executions SET status = 'unknown', finished_at = ?, ok = 0 WHERE id = ?")->execute([gmdate('c'), $row['id']]);
                $status = 'unknown';
                $ok = false;
            }
            $arguments = json_decode((string) $row['arguments'], true, 512, JSON_THROW_ON_ERROR);
            $data = json_decode((string) ($row['result_data'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $found[] = new ToolExecution(
                (string) $row['id'],
                (string) $row['session_id'],
                (string) $row['call_id'],
                (string) $row['name'],
                is_array($arguments) ? $arguments : [],
                $status,
                (string) $row['started_at'],
                $row['finished_at'] === null ? null : (string) $row['finished_at'],
                $ok,
                (string) ($row['result'] ?? ''),
                is_array($data) ? $data : [],
            );
        }
        return $found;
    }

    public function recordExecution(string $executionId): void
    {
        // Its result is in the conversation now, whole: a second copy here would only be kept, never read.
        $pdo = $this->open();
        $pdo->prepare('DELETE FROM tool_executions WHERE id = ?')->execute([$executionId]);
        // Those a Bia before 0.1.17 kept go a few at a time: all at once, tens of thousands
        // would hold the database for seconds, from this Bia's screen and from every other's turn.
        $pdo->exec('DELETE FROM tool_executions WHERE rowid IN (SELECT rowid FROM tool_executions WHERE recorded = 1 LIMIT ' . self::RECORDED_AT_ONCE . ')');
    }

    public function lease(string $sessionId): void
    {
        if (isset($this->leased[$sessionId])) {
            $this->leased[$sessionId]++;
            return;
        }
        $pdo = $this->open();
        $pid = (int) getmypid();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $held = $pdo->prepare('SELECT pid, at FROM session_leases WHERE session_id = ?');
            $held->execute([$sessionId]);
            $row = $held->fetch();
            $holder = is_array($row) ? (int) $row['pid'] : null;
            if ($holder !== null && $holder !== $pid && $this->running($holder, (int) $row['at'])) {
                throw new SessionBusy($holder);
            }
            $pdo->prepare('INSERT OR REPLACE INTO session_leases (session_id, pid, at) VALUES (?, ?, ?)')->execute([$sessionId, $pid, time()]);
            $pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
        $this->leased[$sessionId] = 1;
    }

    public function release(string $sessionId): void
    {
        if (!isset($this->leased[$sessionId])) {
            return;
        }
        if (--$this->leased[$sessionId] > 0) {
            return;
        }
        unset($this->leased[$sessionId]);
        $this->open()->prepare('DELETE FROM session_leases WHERE session_id = ? AND pid = ?')->execute([$sessionId, (int) getmypid()]);
    }

    /**
     * Whether the process holding a lease still runs. A crashed Bia leaves
     * its lease behind: on Linux it is a process whose command no longer
     * names Bia (its number may have been given to another); elsewhere one
     * that no longer exists, or, with no way to tell, a lease six hours old.
     */
    private function running(int $pid, int $at): bool
    {
        if ($this->alive !== null) {
            return ($this->alive)($pid, $at);
        }
        if (is_dir('/proc/self')) {
            $command = @file_get_contents("/proc/{$pid}/cmdline");
            if (!is_string($command) || $command === '') {
                return false;
            }
            foreach (array_slice(explode("\0", $command), 0, 3) as $arg) {
                if ($arg === '') {
                    continue;
                }
                $base = basename($arg);
                if ($base === 'bia' || $base === 'bia.phar' || str_starts_with($base, 'bia-')) {
                    return true;
                }
            }
            return false;
        }
        if (function_exists('posix_kill')) {
            return posix_kill($pid, 0) || posix_get_last_error() === 1; // EPERM: it runs, as another user
        }
        return time() - $at < 6 * 3600;
    }

    public function close(): void
    {
        if ($this->pdo !== null && $this->leased !== []) {
            $pid = (int) getmypid();
            $statement = $this->pdo->prepare('DELETE FROM session_leases WHERE session_id = ? AND pid = ?');
            foreach (array_keys($this->leased) as $sessionId) {
                try {
                    $statement->execute([$sessionId, $pid]);
                } catch (\Throwable) {
                }
            }
        }
        $this->leased = [];
        $this->recordStatement = null;
        $this->prunedRequests = false;
        $this->pdo = null;
    }

    private function open(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create Bia state directory {$directory}.");
        }
        $pdo = new \PDO('sqlite:' . $this->path, options: [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        if ($this->path !== ':memory:') {
            @chmod($this->path, 0600);
        }
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA busy_timeout = 2500');
        $this->migrate($pdo);
        $this->migrateRequests($pdo);
        $this->migrateRecap($pdo);
        $this->migrateExecutions($pdo);
        $this->migrateTitle($pdo);
        $this->migrateLeases($pdo);
        $this->migratePrompt($pdo);
        return $this->pdo = $pdo;
    }

    /**
     * Version 4: a session keeps its last recap, and the head it was written
     * at, to show it again on resume while nothing has happened since.
     */
    private function migrateRecap(\PDO $pdo): void
    {
        if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 4) {
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 4) {
                $pdo->exec('COMMIT');
                return;
            }
            $pdo->exec('ALTER TABLE sessions ADD COLUMN recap TEXT');
            $pdo->exec('ALTER TABLE sessions ADD COLUMN recap_head INTEGER');
            $pdo->exec('PRAGMA user_version = 4');
            $pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    /**
     * Version 5: durable tool execution boundaries. A result is recorded
     * separately from the execution so a crash between the two can be healed
     * without running the tool a second time.
     */
    private function migrateExecutions(\PDO $pdo): void
    {
        if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 5) {
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 5) {
                $pdo->exec('COMMIT');
                return;
            }
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS tool_executions (
                    id TEXT PRIMARY KEY,
                    session_id TEXT NOT NULL,
                    call_id TEXT NOT NULL,
                    name TEXT NOT NULL,
                    arguments TEXT NOT NULL,
                    status TEXT NOT NULL,
                    started_at TEXT NOT NULL,
                    finished_at TEXT,
                    ok INTEGER,
                    result TEXT NOT NULL DEFAULT '',
                    result_data TEXT NOT NULL DEFAULT '{}',
                    recorded INTEGER NOT NULL DEFAULT 0
                )
                SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS tool_executions_session ON tool_executions(session_id, recorded, started_at)');
            $pdo->exec('PRAGMA user_version = 5');
            $pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    /** Version 6: a generated name, separate from the conversation and its recency. */
    private function migrateTitle(\PDO $pdo): void
    {
        if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 6) {
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            // Another Bia may have upgraded it while this process waited for the write lock.
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() < 6) {
                $pdo->exec('ALTER TABLE sessions ADD COLUMN title TEXT');
                $pdo->exec('PRAGMA user_version = 6');
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    /** Version 7: which process works on a session now. */
    private function migrateLeases(\PDO $pdo): void
    {
        if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 7) {
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() < 7) {
                $pdo->exec('CREATE TABLE IF NOT EXISTS session_leases (session_id TEXT PRIMARY KEY, pid INTEGER NOT NULL, at INTEGER NOT NULL)');
                $pdo->exec('PRAGMA user_version = 7');
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    /** Version 8: the system prompt a session was begun with, and the one its model was last told of. */
    private function migratePrompt(\PDO $pdo): void
    {
        if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 8) {
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() < 8) {
                $pdo->exec('ALTER TABLE sessions ADD COLUMN system TEXT');
                $pdo->exec('ALTER TABLE sessions ADD COLUMN told TEXT');
                $pdo->exec('PRAGMA user_version = 8');
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    /** Days of usage kept; older rows go as the store opens. */
    public const USAGE_DAYS = 90;

    /**
     * Version 3: a row for each answer from a model, for usage. The replies
     * kept before it are counted in, as best they can be: their tokens and
     * model, not their times.
     */
    private function migrateRequests(\PDO $pdo): void
    {
        if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 3) {
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 3) {
                $pdo->exec('COMMIT');
                return;
            }
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS requests (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    at REAL NOT NULL,
                    model TEXT NOT NULL,
                    input INTEGER NOT NULL,
                    cached INTEGER NOT NULL,
                    output INTEGER NOT NULL,
                    first_ms INTEGER,
                    total_ms INTEGER
                )
                SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS requests_at ON requests(at)');
            $pdo->exec(<<<'SQL'
                INSERT INTO requests (at, model, input, cached, output, first_ms, total_ms)
                SELECT CAST(strftime('%s', e.created_at) AS REAL),
                    CASE WHEN json_extract(e.data, '$.meta.model') LIKE '%/%' THEN json_extract(e.data, '$.meta.model') ELSE s.model END,
                    COALESCE(json_extract(e.data, '$.meta.usage.input'), 0),
                    COALESCE(json_extract(e.data, '$.meta.usage.cache_read'), 0),
                    COALESCE(json_extract(e.data, '$.meta.usage.output'), 0),
                    NULL, NULL
                FROM entries e JOIN sessions s ON s.id = e.session_id
                WHERE e.type = 'message' AND json_extract(e.data, '$.role') = 'assistant'
                    AND json_extract(e.data, '$.meta.usage') IS NOT NULL
                SQL);
            $pdo->exec('PRAGMA user_version = 3');
            $pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    /**
     * Records one answer from a model.
     *
     * @param array{at: float, model: string, input: int, cached: int, output: int, first_ms: ?int, total_ms: int} $request
     */
    public function record(array $request): void
    {
        $pdo = $this->open();
        if (!$this->prunedRequests) {
            $this->prunedRequests = true;
            $pdo->prepare('DELETE FROM requests WHERE at < ?')->execute([time() - self::USAGE_DAYS * 86400]);
        }
        ($this->recordStatement ??= $pdo->prepare(
            'INSERT INTO requests (at, model, input, cached, output, first_ms, total_ms) VALUES (?, ?, ?, ?, ?, ?, ?)',
        ))->execute([
            $request['at'], $request['model'], $request['input'], $request['cached'], $request['output'], $request['first_ms'], $request['total_ms'],
        ]);
    }

    /**
     * Requests answered since a time, summed by day (local time), by model
     * or by provider: their count,
     * tokens, the mean first-token time, and output tokens a second while
     * streaming.
     *
     * @return list<array{key: string, requests: int, input: int, cached: int, output: int, first_ms: ?int, tps: ?float}>
     */
    public function usage(float $since, string $by, ?string $model = null): array
    {
        $key = match ($by) {
            'day' => "strftime('%Y-%m-%d', at, 'unixepoch', 'localtime')",
            'model' => 'model',
            'provider' => "CASE WHEN instr(model, '/') > 0 THEN substr(model, 1, instr(model, '/') - 1) ELSE model END",
            default => throw new \InvalidArgumentException("Usage is by day, model or provider, not {$by}."),
        };
        // Timed from its first token to its end: the speed of the stream, not of the wait before it.
        $streamed = 'first_ms IS NOT NULL AND total_ms > first_ms AND output > 0';
        $statement = $this->open()->prepare(<<<SQL
            SELECT {$key} AS key, COUNT(*) AS requests,
                SUM(input) AS input, SUM(cached) AS cached, SUM(output) AS output,
                CAST(AVG(first_ms) AS INTEGER) AS first_ms,
                SUM(CASE WHEN {$streamed} THEN output END) * 1000.0 / SUM(CASE WHEN {$streamed} THEN total_ms - first_ms END) AS tps
            FROM requests WHERE at >= ? AND (? IS NULL OR model = ?)
            GROUP BY key ORDER BY {$this->order($by)}
            SQL);
        $statement->execute([$since, $model, $model]);
        return array_map(static fn (array $row): array => [
            'key' => (string) $row['key'],
            'requests' => (int) $row['requests'],
            'input' => (int) $row['input'],
            'cached' => (int) $row['cached'],
            'output' => (int) $row['output'],
            'first_ms' => $row['first_ms'] === null ? null : (int) $row['first_ms'],
            'tps' => $row['tps'] === null ? null : (float) $row['tps'],
        ], $statement->fetchAll());
    }

    /**
     * The day a time falls on, in local time, as usage groups days: the
     * system's, which PHP's own zone may not be.
     */
    public function localDate(float $at): string
    {
        $statement = $this->open()->prepare("SELECT strftime('%Y-%m-%d', ?, 'unixepoch', 'localtime')");
        $statement->execute([$at]);
        return (string) $statement->fetchColumn();
    }

    private function order(string $by): string
    {
        return in_array($by, ['model', 'provider'], true) ? 'requests DESC' : 'key';
    }

    private function migrate(\PDO $pdo): void
    {
        $version = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version >= 2) {
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 2) {
                $pdo->exec('COMMIT');
                return;
            }
            $hadMessages = (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'messages'")->fetchColumn();
            $hadSessions = (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'sessions'")->fetchColumn();
            if ($hadSessions) {
                $pdo->exec('ALTER TABLE sessions RENAME TO sessions_v1');
            }
            $pdo->exec(<<<'SQL'
                CREATE TABLE sessions (
                    id TEXT PRIMARY KEY,
                    workspace TEXT NOT NULL,
                    model TEXT NOT NULL,
                    head INTEGER,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )
                SQL);
            $pdo->exec(<<<'SQL'
                CREATE TABLE entries (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    session_id TEXT NOT NULL,
                    parent_id INTEGER,
                    type TEXT NOT NULL,
                    data TEXT NOT NULL,
                    created_at TEXT NOT NULL
                )
                SQL);
            $pdo->exec('CREATE INDEX entries_session ON entries(session_id)');
            if ($hadSessions) {
                $pdo->exec('INSERT INTO sessions (id, workspace, model, head, created_at, updated_at) SELECT id, workspace, model, NULL, created_at, updated_at FROM sessions_v1');
                if ($hadMessages) {
                    $this->migrateMessages($pdo);
                    $pdo->exec('DROP TABLE messages');
                }
                $pdo->exec('DROP TABLE sessions_v1');
            }
            $pdo->exec('PRAGMA user_version = 2');
            $pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    /**
     * Turns the first schema's OpenAI-shaped messages into entries.
     */
    private function migrateMessages(\PDO $pdo): void
    {
        $rows = $pdo->query('SELECT session_id, role, content, metadata, created_at FROM messages ORDER BY session_id, sequence');
        $insert = $pdo->prepare('INSERT INTO entries (session_id, parent_id, type, data, created_at) VALUES (?, ?, ?, ?, ?)');
        $head = $pdo->prepare('UPDATE sessions SET head = ? WHERE id = ?');
        $parents = [];
        foreach ($rows->fetchAll() as $row) {
            $content = json_decode((string) $row['content'], true);
            $metadata = json_decode((string) $row['metadata'], true) ?: [];
            $calls = [];
            foreach ($metadata['tool_calls'] ?? [] as $call) {
                $arguments = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
                $calls[] = new ToolCall((string) ($call['id'] ?? ''), (string) ($call['function']['name'] ?? ''), is_array($arguments) ? $arguments : []);
            }
            $message = new Message(
                (string) $row['role'],
                is_string($content) ? $content : json_encode($content),
                $calls,
                toolCallId: isset($metadata['tool_call_id']) ? (string) $metadata['tool_call_id'] : null,
                toolName: isset($metadata['name']) ? (string) $metadata['name'] : null,
                ok: (bool) ($metadata['ok'] ?? true),
                meta: array_filter(['usage' => $metadata['usage'] ?? null, 'finish_reason' => $metadata['finish_reason'] ?? null]),
            );
            $session = (string) $row['session_id'];
            $insert->execute([$session, $parents[$session] ?? null, 'message', json_encode($message->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $row['created_at']]);
            $parents[$session] = (int) $pdo->lastInsertId();
            $head->execute([$parents[$session], $session]);
        }
    }

    private static function id(): string
    {
        return bin2hex(random_bytes(12));
    }
}
