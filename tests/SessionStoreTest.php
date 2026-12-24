<?php

declare(strict_types=1);

namespace Bia\Tests;

use Bia\Contracts\Compaction;
use Bia\Contracts\Entry;
use Bia\Contracts\Message;
use Bia\Contracts\ToolCall;
use Bia\Contracts\ToolResult;
use Bia\Session\SqliteStore;
use PHPUnit\Framework\TestCase;

final class SessionStoreTest extends TestCase
{
    public function testUnrecordedToolResultSurvivesAStoreRestart(): void
    {
        $path = $this->path();
        $store = new SqliteStore($path);
        $session = $store->create('/workspace', 'test-model');
        $call = new ToolCall('call-1', 'write_file', ['path' => 'a.txt']);
        $execution = $store->start($session, $call);
        $store->finish($execution, new ToolResult('created a.txt', true, ['path' => 'a.txt']));
        $store->close();

        $reopened = new SqliteStore($path);
        $found = $reopened->recover($session);

        self::assertCount(1, $found);
        self::assertSame($execution, $found[0]->id);
        self::assertSame('completed', $found[0]->status);
        self::assertSame('created a.txt', $found[0]->result);
        self::assertSame(['path' => 'a.txt'], $found[0]->data);

        $reopened->recordExecution($execution);
        self::assertSame([], $reopened->recover($session));
    }

    public function testAnExecutionGoesOnceItsResultIsInTheConversation(): void
    {
        $path = $this->path();
        $store = new SqliteStore($path);
        $session = $store->create('/workspace', 'test-model');
        $kept = $store->start($session, new ToolCall('call-1', 'shell', ['command' => 'deploy']));
        $done = $store->start($session, new ToolCall('call-2', 'read_file', ['path' => 'a.txt']));
        $store->finish($done, new ToolResult(str_repeat('a line of it', 1000)));
        $store->recordExecution($done);

        $ids = (new \PDO('sqlite:' . $path))->query('SELECT id FROM tool_executions')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame([$kept], $ids, 'No second copy of a result is kept.');
    }

    public function testExecutionsRecordedByAnEarlierBiaGoAFewAtATime(): void
    {
        $path = $this->path();
        $store = new SqliteStore($path);
        $session = $store->create('/workspace', 'test-model');
        $pdo = new \PDO('sqlite:' . $path);
        foreach (range(1, 120) as $n) {
            $store->finish($store->start($session, new ToolCall("old-{$n}", 'read_file', [])), new ToolResult('its text'));
        }
        $pdo->exec('UPDATE tool_executions SET recorded = 1');
        $waiting = $store->start($session, new ToolCall('waiting', 'shell', ['command' => 'deploy']));

        $left = [];
        foreach (range(1, 4) as $n) {
            $store->recordExecution($store->start($session, new ToolCall("new-{$n}", 'read_file', [])));
            $left[] = (int) $pdo->query('SELECT COUNT(*) FROM tool_executions')->fetchColumn();
        }

        self::assertSame([71, 21, 1, 1], $left, 'None of it holds the database for long.');
        self::assertSame([$waiting], array_column($store->recover($session), 'id'), 'One still to be recorded is kept.');
    }

    public function testASessionKeepsThePromptItWasBegunWith(): void
    {
        $path = $this->path();
        $store = new SqliteStore($path);
        $id = $store->create('/workspace', 'm');
        self::assertNull($store->prompt($id));
        $store->savePrompt($id, 'first', 'first');
        $store->close();

        self::assertSame(['sent' => 'first', 'told' => 'first'], $store->prompt($id));
        $store->savePrompt($id, 'first', 'second');
        self::assertSame(['sent' => 'first', 'told' => 'second'], $store->prompt($id));
        $store->forgetPrompt($id);
        self::assertNull($store->prompt($id));
        self::assertSame([], array_intersect(['system', 'told'], array_keys($store->list()[0])), 'Not read for a list of sessions.');
    }

    public function testRunningToolIsMarkedUnknownOnRecovery(): void
    {
        $store = new SqliteStore($this->path());
        $session = $store->create('/workspace', 'test-model');
        $call = new ToolCall('call-2', 'shell', ['command' => 'deploy']);
        $execution = $store->start($session, $call);

        $found = $store->recover($session);

        self::assertCount(1, $found);
        self::assertSame($execution, $found[0]->id);
        self::assertSame('unknown', $found[0]->status);
        self::assertFalse($found[0]->ok);
    }

    public function testEntriesAreDurableAndOrdered(): void
    {
        $path = $this->path();
        $store = new SqliteStore($path);
        $id = $store->create('/workspace', 'test-model');
        $store->append($id, Message::user('hello'));
        $store->append($id, new Message('assistant', 'hi', [new ToolCall('c1', 'read_file', ['path' => 'a'])], meta: ['finish_reason' => 'stop']));
        $store->append($id, new Compaction('summary', 1, 100, 10));
        $store->close();

        $path = (new SqliteStore($path))->path($id);

        self::assertCount(3, $path);
        self::assertSame('hello', $path[0]->message()?->text);
        self::assertSame('read_file', $path[1]->message()?->toolCalls[0]->name);
        self::assertSame(['finish_reason' => 'stop'], $path[1]->message()?->meta);
        self::assertInstanceOf(Compaction::class, $path[2]->payload);
        self::assertSame([null, $path[0]->id, $path[1]->id], array_map(static fn (Entry $e): ?int => $e->parentId, $path));
    }

    public function testRecentIsAllOfASessionNeverCompacted(): void
    {
        $store = new SqliteStore($this->path());
        $id = $store->create('/workspace', 'm');
        self::assertSame([], $store->recent($id));
        $store->append($id, Message::user('one'));
        $store->append($id, new Message('assistant', 'two'));

        self::assertEquals($store->path($id), $store->recent($id));
    }

    public function testRecentLeavesOutWhatWasCompactedAwayAndTheModelIsSentTheSame(): void
    {
        $store = new SqliteStore($this->path());
        $id = $store->create('/workspace', 'm');
        $ids = [];
        foreach (range(1, 10) as $n) {
            $ids[$n] = $store->append($id, $n % 2 === 1 ? Message::user("question {$n}") : new Message('assistant', "answer {$n}"))->id;
        }
        $store->append($id, new Compaction('the first five', $ids[5], 100, 10));
        $ids[11] = $store->append($id, Message::user('question 11'))->id;
        $store->append($id, new \Bia\Contracts\Pruning([$ids[9] => null], 100, 50));
        $this->assertSentTheSame($store, $id, $ids[5]);

        $store->append($id, new Compaction('all but the last', $ids[9], 100, 10));
        $store->append($id, new Message('assistant', 'answer 12'));
        $this->assertSentTheSame($store, $id, $ids[9]);
        self::assertCount(7, $store->recent($id), 'Two messages kept, and everything the log has after them.');

        $fork = $store->create('/workspace', 'm', fromEntry: $store->head($id));
        $store->append($fork, Message::user('the other way'));
        $this->assertSentTheSame($store, $fork, $ids[9]);
        self::assertSame('the other way', array_slice($store->recent($fork), -1)[0]->message()?->text);
    }

    public function testRecentBringsTheMessageWhoseImagesStillApply(): void
    {
        $image = new \Bia\Contracts\Image('/kept/photo.png', 'image/png');
        $build = function (Message ...$older): array {
            $store = new SqliteStore($this->path());
            $id = $store->create('/workspace', 'm');
            foreach ($older as $message) {
                $store->append($id, $message);
            }
            $kept = $store->append($id, Message::user('do it'));
            $store->append($id, new Compaction('summary', $kept->id, 100, 10));
            $this->assertSentTheSame($store, $id, null);
            return array_map(static fn (Entry $entry): ?string => $entry->message()?->text, $store->recent($id));
        };

        self::assertSame(['a photo', 'do it', null], $build(Message::user('an old photo', [$image]), Message::user('a photo', [$image]), new Message('assistant', 'nice'), Message::user('and now')), 'The latest one with images, though compacted away.');
        self::assertSame(['do it', null], $build(Message::user('words alone'), new Message('assistant', 'fine')));
        self::assertSame(
            ['a guest wrote', 'do it', null],
            $build(Message::user('a photo', [$image]), new Message('user', 'a guest wrote', meta: ['inherit_images' => false])),
            'One that says earlier images no longer apply still says so.',
        );
    }

    /**
     * The context built from recent() is the one built from the whole path.
     */
    private function assertSentTheSame(SqliteStore $store, string $id, ?int $first): void
    {
        $recent = $store->recent($id);
        self::assertEquals(\Bia\Agent\Context::build($store->path($id)), \Bia\Agent\Context::build($recent));
        if ($first !== null) {
            self::assertSame($first, $recent[0]->id, 'Nothing older is read.');
        }
        $images = new \ReflectionMethod(\Bia\Agent\Agent::class, 'lastImages');
        self::assertEquals($images->invoke(null, $store->path($id)), $images->invoke(null, $recent));
    }

    public function testAForkSharesHistoryAndThenGoesItsOwnWay(): void
    {
        $store = new SqliteStore($this->path());
        $original = $store->create('/workspace', 'm');
        $store->append($original, Message::user('shared'));
        $store->saveTitle($original, 'Original topic', (int) $store->head($original));
        $fork = $store->create('/workspace', 'm', fromEntry: $store->head($original));

        $store->append($fork, Message::user('only in fork'));
        $store->append($original, Message::user('only in original'));

        $texts = static fn (string $id): array => array_map(static fn (Entry $e): string => (string) $e->message()?->text, $store->path($id));
        self::assertSame(['shared', 'only in fork'], $texts($fork));
        self::assertSame(['shared', 'only in original'], $texts($original));

        $byId = array_column($store->list(), null, 'id');
        self::assertNull($byId[$fork]['title'], 'A fork gets its own name, not its original prompt or title.');
        self::assertSame('Original topic', $byId[$original]['title']);
        self::assertSame(2, $byId[$fork]['entry_count']);
    }

    public function testTheFirstSchemaIsMigrated(): void
    {
        $path = $this->path();
        $pdo = new \PDO('sqlite:' . $path);
        $pdo->exec('CREATE TABLE sessions (id TEXT PRIMARY KEY, workspace TEXT NOT NULL, model TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id TEXT NOT NULL REFERENCES sessions(id) ON DELETE CASCADE, sequence INTEGER NOT NULL, role TEXT NOT NULL, content TEXT NOT NULL, metadata TEXT NOT NULL, created_at TEXT NOT NULL)');
        $pdo->exec("INSERT INTO sessions VALUES ('old', '/w', 'm', 'now', 'now')");
        $insert = $pdo->prepare('INSERT INTO messages (session_id, sequence, role, content, metadata, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $insert->execute(['old', 1, 'user', '"hi"', '[]', 'now']);
        $insert->execute(['old', 2, 'assistant', '""', json_encode(['tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'git_diff', 'arguments' => '{}']]]]), 'now']);
        $insert->execute(['old', 3, 'tool', '"diff"', json_encode(['tool_call_id' => 'c1', 'name' => 'git_diff', 'ok' => true]), 'now']);
        $pdo = null;

        $path = (new SqliteStore($path))->path('old');

        self::assertSame(['user', 'assistant', 'tool'], array_map(static fn (Entry $e): string => (string) $e->message()?->role, $path));
        self::assertSame('git_diff', $path[1]->message()?->toolCalls[0]->name);
        self::assertSame('c1', $path[2]->message()?->toolCallId);
    }

    public function testSessionsAreListedWithTitlesAndFoundByIdPrefix(): void
    {
        $store = new SqliteStore(sys_get_temp_dir() . '/bia-list-' . bin2hex(random_bytes(4)) . '/bia.sqlite');
        $here = $store->create('/work/here', 'tda/astra', 'abc123');
        $store->append($here, \Bia\Contracts\Message::user('fix the failing test'));
        $store->append($here, new \Bia\Contracts\Message('assistant', 'done'));
        $store->create('/work/other', 'tda/astra', 'abd456');

        $listed = $store->list(workspace: '/work/here');
        self::assertCount(1, $listed);
        self::assertNull($listed[0]['title'], 'The first prompt is not a session name.');
        self::assertTrue($store->saveTitle($here, 'Fix failing login test', (int) $store->head($here)));
        self::assertSame('Fix failing login test', $store->list(workspace: '/work/here')[0]['title']);
        self::assertSame(2, $listed[0]['entry_count']);
        self::assertCount(2, $store->list());

        self::assertSame('abc123', $store->resolve('abc'));
        self::assertSame('abc123', $store->resolve('abc123'));
        self::assertNull($store->resolve('ab'), 'Two sessions start with it.');
        self::assertNull($store->resolve('a%'), 'A LIKE wildcard is taken literally.');
        self::assertNull($store->resolve(''));
    }

    public function testNamesAreDurableStableAndDoNotChangeTheConversationOrItsRecency(): void
    {
        $path = $this->path();
        $store = new SqliteStore($path);
        $id = $store->create('/workspace', 'm');
        $entry = $store->append($id, Message::user('hi'));
        self::assertNull($store->title($id));
        self::assertFalse($store->saveTitle($id, '   ', $entry->id));
        self::assertFalse($store->saveTitle($id, 'Stale title', $entry->id + 1));
        $before = $store->list()[0];
        self::assertTrue($store->saveTitle($id, 'Automatic session naming', $entry->id));
        self::assertFalse($store->saveTitle($id, 'Replacement name', $entry->id));
        self::assertSame($entry->id, $store->head($id));
        self::assertSame($before['updated_at'], $store->list()[0]['updated_at']);
        self::assertCount(1, $store->path($id));
        $store->close();
        $reopened = new SqliteStore($path);
        self::assertSame('Automatic session naming', $reopened->title($id));
        self::assertSame('Automatic session naming', $reopened->list()[0]['title']);
    }

    public function testTheExistingSchemaGainsNamesWithoutChangingMessages(): void
    {
        $path = $this->path();
        $store = new SqliteStore($path);
        $id = $store->create('/workspace', 'm');
        $entry = $store->append($id, Message::user('old conversation'));
        $store->close();
        $pdo = new \PDO('sqlite:' . $path);
        foreach (['title', 'system', 'told'] as $later) {
            $pdo->exec("ALTER TABLE sessions DROP COLUMN {$later}");
        }
        $pdo->exec('PRAGMA user_version = 5');
        $pdo = null;

        $store = new SqliteStore($path);
        self::assertNull($store->title($id));
        self::assertSame('old conversation', $store->path($id)[0]->message()?->text);
        self::assertTrue($store->saveTitle($id, 'Name an existing session', $entry->id));
    }

    public function testOneProcessAtATimeHoldsASession(): void
    {
        $path = $this->path();
        $store = new SqliteStore($path, static fn (int $pid, int $at): bool => true);
        $id = $store->create('/workspace', 'fake');
        $store->lease($id);
        $store->lease($id); // the same process again: counted, not refused
        $store->release($id);
        $other = new \PDO('sqlite:' . $path);
        self::assertSame(1, (int) $other->query('SELECT COUNT(*) FROM session_leases')->fetchColumn(), 'Still held after one of two releases.');
        $store->release($id);
        self::assertSame(0, (int) $other->query('SELECT COUNT(*) FROM session_leases')->fetchColumn());

        // Another process holds it.
        $other->prepare('INSERT INTO session_leases (session_id, pid, at) VALUES (?, ?, ?)')->execute([$id, 999_999, time()]);
        try {
            $store->lease($id);
            self::fail('A session another Bia works on is refused.');
        } catch (\Bia\Session\SessionBusy $busy) {
            self::assertSame(999_999, $busy->pid);
        }
        $store->release($id); // not ours: nothing changes
        self::assertSame(1, (int) $other->query('SELECT COUNT(*) FROM session_leases')->fetchColumn());

        // That process is gone, as after a crash: its lease is taken over.
        $free = new SqliteStore($path, static fn (int $pid, int $at): bool => false);
        $free->lease($id);
        self::assertSame((int) getmypid(), (int) $other->query('SELECT pid FROM session_leases')->fetchColumn());
        $free->release($id);
    }

    public function testAnAgentHoldsTheSessionWhileItWorksAndLetsGoAfter(): void
    {
        $path = $this->path();
        $store = new SqliteStore($path, static fn (int $pid, int $at): bool => true);
        $id = $store->create('/workspace', 'fake');
        $agent = new \Bia\Agent\Agent(new LeaseCheckingModel($path), 'fake', new \Bia\Tool\Registry(), $store, new \Bia\Terminal\Quiet(), '/workspace', leases: $store);
        self::assertSame('held', $agent->run($id, 'hello')->text, 'The lease is held while the model answers.');
        $other = new \PDO('sqlite:' . $path);
        self::assertSame(0, (int) $other->query('SELECT COUNT(*) FROM session_leases')->fetchColumn(), 'And given up once the turn is done.');

        $other->prepare('INSERT INTO session_leases (session_id, pid, at) VALUES (?, ?, ?)')->execute([$id, 999_999, time()]);
        $before = count($store->path($id));
        try {
            $agent->run($id, 'again');
            self::fail('A busy session is not run.');
        } catch (\Bia\Session\SessionBusy) {
            self::assertCount($before, $store->path($id), 'Nothing is written to a session another Bia holds.');
        }
    }

    private function path(): string
    {
        return sys_get_temp_dir() . '/bia-session-' . bin2hex(random_bytes(4)) . '.sqlite';
    }

    public function testUsageIsCountedByPeriodModelAndProviderWithItsSpeed(): void
    {
        $store = new SqliteStore(sys_get_temp_dir() . '/bia-usage-' . bin2hex(random_bytes(4)) . '.sqlite');
        $now = (float) strtotime('2026-11-04 10:30:00');
        $store->record(['at' => $now, 'model' => 'a/fast', 'input' => 1000, 'cached' => 800, 'output' => 200, 'first_ms' => 500, 'total_ms' => 1500]);
        $store->record(['at' => $now + 60, 'model' => 'a/fast', 'input' => 1000, 'cached' => 0, 'output' => 100, 'first_ms' => 300, 'total_ms' => 1300]);
        $store->record(['at' => $now + 3600, 'model' => 'b/slow', 'input' => 500, 'cached' => 0, 'output' => 50, 'first_ms' => null, 'total_ms' => 900]);
        $store->record(['at' => $now - 200 * 86400, 'model' => 'a/fast', 'input' => 9, 'cached' => 0, 'output' => 9, 'first_ms' => 1, 'total_ms' => 2]);

        $models = array_column($store->usage($now - 86400, 'model'), null, 'key');
        self::assertSame(2, $models['a/fast']['requests'], 'Only those since the time asked.');
        self::assertSame(2000, $models['a/fast']['input']);
        self::assertSame(800, $models['a/fast']['cached']);
        self::assertSame(400, $models['a/fast']['first_ms']);
        self::assertEqualsWithDelta(150.0, $models['a/fast']['tps'], 0.01, '300 tokens over 2 seconds of streaming.');
        self::assertNull($models['b/slow']['tps'], 'No first token, no speed.');

        self::assertSame(['a', 'b'], array_column($store->usage($now - 86400, 'provider'), 'key'));
        self::assertSame([3], array_column($store->usage($now - 86400, 'day'), 'requests'), 'One day.');
    }

    public function testTheHeatMapShadesEachDayByHowBusyItWas(): void
    {
        $store = new SqliteStore(sys_get_temp_dir() . '/bia-heat-' . bin2hex(random_bytes(4)) . '.sqlite');
        $now = microtime(true);
        $row = static fn (float $at): array => ['at' => $at, 'model' => 'a/m', 'input' => 1, 'cached' => 0, 'output' => 1, 'first_ms' => null, 'total_ms' => 1];
        for ($i = 0; $i < 8; $i++) {
            $store->record($row($now - 86400));
        }
        $store->record($row($now));

        $map = array_map(\Bia\Tui\Style::strip(...), \Bia\Terminal\UsageReport::heatmap($store, $now));

        self::assertCount(9, $map, 'Months, seven weekdays, the key.');
        $days = implode('', array_slice($map, 1, 7));
        self::assertSame(1, substr_count($days, '█'), 'The busiest day, darkest.');
        self::assertSame(1, substr_count($days, '░'), 'One request against eight, lightest.');
    }
}

/**
 * Answers "held" when its own process holds a lease on the session it is asked about.
 */
final class LeaseCheckingModel implements \Bia\Contracts\Model
{
    public function __construct(private readonly string $path) {}

    public function stream(\Bia\Contracts\ModelRequest $request, callable $emit, ?\Crab\Engine\Async\Cancellation $cancellation = null): \Bia\Contracts\ModelResult
    {
        $pid = (new \PDO('sqlite:' . $this->path))->query('SELECT pid FROM session_leases')->fetchColumn();
        return new \Bia\Contracts\ModelResult((int) $pid === (int) getmypid() ? 'held' : 'free');
    }
}
