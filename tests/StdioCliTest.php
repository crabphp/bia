<?php

declare(strict_types=1);

namespace Bia\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `bia --stdio` as a gateway runs it: the real CLI, as a process, against a
 * scripted model server, so what the CLI wires (not a test's own) is checked.
 */
final class StdioCliTest extends TestCase
{
    /** @var resource|null */
    private mixed $server = null;
    private int $port = 0;
    private string $home = '';

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/bia-stdio-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/bia', 0700, true);
        mkdir($this->home . '/work', 0700, true);
        file_put_contents($this->home . '/work/note.txt', 'the note');
        $this->port = random_int(20000, 40000);
        $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", __DIR__ . '/Fixtures/model-server.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $this->port) === false; $i++) {
            usleep(100_000);
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    public function testTheModelsQuestionReachesTheGatewayAndItsAnswerTheModel(): void
    {
        $events = $this->converse([], 'pick a drink', static fn (array $event): ?array => $event['type'] === 'question' ? ['type' => 'answer', 'text' => 'Coffee'] : null);

        $question = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'question'))[0] ?? null;
        self::assertNotNull($question, 'The question is told, not skipped.');
        self::assertSame(['Tea', 'Coffee'], array_column($question['choices'], 'label'));
        self::assertStringContainsString('Coffee', $this->answerText($events));
    }

    public function testAToolThatAsksPermissionAsksTheGateway(): void
    {
        $events = $this->converse(['permissions' => ['read' => 'ask']], 'read the note', static fn (array $event): ?array => $event['type'] === 'question' ? ['type' => 'answer', 'text' => 'Yes'] : null);

        self::assertContains('question', array_column($events, 'type'), 'Asked, not declined unseen.');
        self::assertStringContainsString('the note', $this->answerText($events));
    }

    /**
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): ?array<string, mixed> $reply What to write back on an event.
     * @return list<array<string, mixed>>
     */
    private function converse(array $config, string $message, \Closure $reply): array
    {
        $config = ['model' => ['name' => 'fake', 'base_url' => "http://127.0.0.1:{$this->port}/v1", 'api_key' => 'key'], 'memory' => ['enabled' => false], ...$config];
        file_put_contents($this->home . '/bia/config.php', '<?php return ' . var_export($config, true) . ';');
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/bia', '--stdio'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            $this->home . '/work',
            [...getenv(), 'BIA_HOME' => $this->home . '/bia', 'HOME' => $this->home],
        );
        fwrite($pipes[0], json_encode(['type' => 'message', 'text' => $message]) . "\n");
        $events = [];
        $end = microtime(true) + 20;
        while (microtime(true) < $end && ($line = fgets($pipes[1])) !== false) {
            $event = json_decode($line, true);
            if (!is_array($event)) {
                continue;
            }
            $events[] = $event;
            if (($answer = $reply($event)) !== null) {
                fwrite($pipes[0], json_encode($answer) . "\n");
            }
            if ($event['type'] === 'idle') {
                break;
            }
        }
        fclose($pipes[0]);
        proc_close($process);
        return $events;
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function answerText(array $events): string
    {
        return implode("\n", array_column(array_filter($events, static fn (array $event): bool => $event['type'] === 'result'), 'text'));
    }
}
