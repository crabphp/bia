<?php

declare(strict_types=1);

namespace Bia\Tests;

use Bia\Agent\Agent;
use Bia\Config\Config;
use Bia\Contracts\Message;
use Bia\Contracts\Model;
use Bia\Contracts\ModelEvent;
use Bia\Contracts\ModelRequest;
use Bia\Contracts\ModelResult;
use Bia\Contracts\ToolCall;
use Bia\Session\SqliteStore;
use Bia\Terminal\AnsiRenderer;
use Bia\Terminal\Headless;
use Bia\Terminal\Loop;
use Bia\Tool\AskTool;
use Bia\Tool\Registry;
use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;
use PHPUnit\Framework\TestCase;

final class HeadlessTest extends TestCase
{
    public function testAMessageIsAnsweredAndTheEndOfInputEndsIt(): void
    {
        $model = new HeadlessModel(static fn (ModelRequest $request): ModelResult => new ModelResult('pong'));
        [$events, $status, $store] = $this->converse($model, [[0.0, ['type' => 'message', 'text' => 'ping']]]);

        self::assertSame(0, $status);
        self::assertSame(['ready', 'session', 'turn', 'result', 'idle'], array_column($events, 'type'));
        self::assertNull($events[0]['session']);
        self::assertSame('pong', $events[3]['text']);
        $messages = array_map(static fn ($entry) => $entry->message()?->text, $store->path($events[1]['id']));
        self::assertSame(['ping', 'pong'], $messages);
    }

    public function testAMessageWrittenWhileBiaWorksSteersIt(): void
    {
        $model = new HeadlessModel(static function (ModelRequest $request, ?Cancellation $cancellation): ModelResult {
            $users = array_values(array_filter($request->messages, static fn (Message $message): bool => $message->role === 'user'));
            if (count($users) === 1 && !self::answered($request)) {
                return new ModelResult('', 'tool_calls', toolCalls: [new ToolCall('call-1', 'wait', [])]);
            }
            return new ModelResult(implode(' + ', array_map(static fn (Message $message): string => $message->text, $users)));
        });
        $tools = (new Registry())->add(new WaitTool(0.2));
        [$events] = $this->converse($model, [
            [0.0, ['type' => 'message', 'text' => 'first']],
            [0.05, ['type' => 'message', 'text' => 'and this']],
        ], $tools);

        $results = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'result'));
        self::assertCount(1, $results, 'One turn, steered, not two.');
        self::assertSame('first + and this', $results[0]['text']);
    }

    public function testTheModelsQuestionWaitsForItsAnswer(): void
    {
        $model = new HeadlessModel(static function (ModelRequest $request): ModelResult {
            if (!self::answered($request)) {
                return new ModelResult('', 'tool_calls', toolCalls: [new ToolCall('call-1', 'ask', ['question' => 'Tea or coffee?', 'options' => [['label' => 'Tea'], ['label' => 'Coffee']]])]);
            }
            $last = $request->messages[array_key_last($request->messages)];
            return new ModelResult('Got: ' . $last->text);
        });
        $headless = null;
        $tools = (new Registry())->add(new AskTool(static function (string $question, array $options) use (&$headless): string|false|null {
            return $headless->choose($question, $options);
        }));
        [$events] = $this->converse($model, [
            [0.0, ['type' => 'message', 'text' => 'pick one for me']],
            [0.1, ['type' => 'answer', 'text' => 'Coffee']],
        ], $tools, $headless);

        $question = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'question'))[0] ?? null;
        self::assertNotNull($question);
        self::assertSame('Tea or coffee?', $question['text']);
        self::assertSame(['Tea', 'Coffee'], array_column($question['choices'], 'label'));
        self::assertContains('answered', array_column($events, 'type'));
        $result = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'result'))[0];
        self::assertStringContainsString('Coffee', $result['text']);
    }

    public function testQuestionsAskedAtOnceAreAskedInTurn(): void
    {
        $model = new HeadlessModel(static function (ModelRequest $request): ModelResult {
            if (!self::answered($request)) {
                return new ModelResult('', 'tool_calls', toolCalls: [new ToolCall('call-1', 'wait', ['n' => 1]), new ToolCall('call-2', 'wait', ['n' => 2])]);
            }
            return new ModelResult(implode(' + ', array_map(static fn (Message $message): string => $message->text, array_slice($request->messages, -2))));
        });
        $headless = null;
        $tools = (new Registry(static function ($definition, array $arguments) use (&$headless): bool {
            return $headless->confirm("Allow {$arguments['n']}?");
        }))->add(new WaitTool(0.01));
        [$events] = $this->converse($model, [
            [0.0, ['type' => 'message', 'text' => 'go']],
            [0.1, ['type' => 'answer', 'text' => 'Yes']],
            [0.1, ['type' => 'answer', 'text' => 'No']],
        ], $tools, $headless);

        self::assertSame(['ready', 'session', 'turn', 'question', 'answered', 'question', 'answered', 'result', 'idle'], array_column($events, 'type'));
        self::assertSame(['Allow 1?', 'Allow 2?'], [$events[3]['text'], $events[5]['text']]);
        self::assertSame('waited + The user declined this tool call.', $events[7]['text'], 'Each answer goes to its own question.');
    }

    public function testCancelStopsTheTurnAndWhatComesAfterRunsNext(): void
    {
        $model = new HeadlessModel(static function (ModelRequest $request, ?Cancellation $cancellation): ModelResult {
            $last = $request->messages[array_key_last($request->messages)];
            if ($last->text === 'slow') {
                Async::sleep(EventLoop::current(), 5.0, $cancellation);
            }
            return new ModelResult('answered ' . $last->text);
        });
        [$events, $status] = $this->converse($model, [
            [0.0, ['type' => 'message', 'text' => 'slow']],
            [0.1, ['type' => 'cancel']],
            [0.0, ['type' => 'message', 'text' => 'quick']],
        ]);

        self::assertSame(0, $status);
        $types = array_column($events, 'type');
        self::assertContains('stopped', $types);
        $results = array_column(array_filter($events, static fn (array $event): bool => $event['type'] === 'result'), 'text');
        self::assertSame(['answered quick'], array_values($results), 'The message after the stop is its own turn.');
    }

    public function testAMessageCarriesItsImagesToTheModel(): void
    {
        $photo = sys_get_temp_dir() . '/bia-headless-photo-' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents($photo, "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32));
        $model = new HeadlessModel(static function (ModelRequest $request): ModelResult {
            $last = $request->messages[array_key_last($request->messages)];
            return new ModelResult(count($last->images) . ' image ' . ($last->images[0]->mime ?? 'none') . ' · ' . $last->text);
        });
        [$events] = $this->converse($model, [
            [0.0, ['type' => 'message', 'text' => 'what is this?', 'images' => [$photo, '/no/such/file.png']]],
            [0.2, ['type' => 'message', 'text' => '', 'images' => [$photo]]],
        ]);

        $results = array_column(array_filter($events, static fn (array $event): bool => $event['type'] === 'result'), 'text');
        self::assertSame(['1 image image/png · what is this?', '1 image image/png · '], array_values($results), 'A photo with no words is a message too.');
    }

    public function testAPluginsCommandSaysItsNoteAndEnds(): void
    {
        $directory = sys_get_temp_dir() . '/bia-headless-plugins-' . bin2hex(random_bytes(4));
        mkdir($directory . '/standup', 0700, true);
        file_put_contents($directory . '/standup/plugin.php', "<?php\nreturn function (Bia\\Plugin\\Host \$bia): void {\n    \$bia->command('standup', 'A note', fn (string \$rest) => \$bia->note('Nothing new today'));\n};\n");
        $plugins = (new \Bia\Plugin\Plugins($directory))->load();
        $model = new HeadlessModel(static fn (ModelRequest $request): ModelResult => new ModelResult('unused'));
        [$events] = $this->converse($model, [[0.0, ['type' => 'message', 'text' => '/standup']]], plugins: $plugins);

        self::assertSame(['ready', 'note', 'idle'], array_column($events, 'type'), 'A note the gateway shows, then idle: nothing is left running.');
        self::assertSame('Nothing new today', $events[1]['text']);
    }

    public function testALineThatIsNotJsonIsAnErrorAndTheConversationGoesOn(): void
    {
        $model = new HeadlessModel(static fn (ModelRequest $request): ModelResult => new ModelResult('fine'));
        [$events] = $this->converse($model, [[0.0, 'not json'], [0.0, ['type' => 'message', 'text' => 'hi']]]);

        self::assertSame(['ready', 'error', 'session', 'turn', 'result', 'idle'], array_column($events, 'type'));
    }

    private static function answered(ModelRequest $request): bool
    {
        return array_filter($request->messages, static fn (Message $message): bool => $message->role === 'tool') !== [];
    }

    /**
     * Runs a conversation, writing each line after its delay, then ending the input.
     *
     * @param list<array{float, array<string, mixed>|string}> $lines
     * @return array{list<array<string, mixed>>, int, SqliteStore}
     */
    private function converse(Model $model, array $lines, ?Registry $tools = null, ?Headless &$headless = null, ?\Bia\Plugin\Plugins $plugins = null): array
    {
        $store = new SqliteStore(sys_get_temp_dir() . '/bia-headless-' . bin2hex(random_bytes(4)) . '.sqlite');
        [$input, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $output = fopen('php://temp', 'w+');
        $config = Config::load(sys_get_temp_dir() . '/bia-headless-config-' . bin2hex(random_bytes(4)), ['model' => ['name' => 'fake', 'api_key' => 'key']]);
        $renderer = new AnsiRenderer(true, $output);
        $headless = new Headless(
            $config,
            static fn (Config $config): Agent => new Agent($model, 'fake', $tools ?? new Registry(), $store, $renderer, '/workspace', leases: $store),
            $store,
            null,
            '',
            '/workspace',
            plugins: $plugins,
            input: $input,
            output: $output,
        );
        $running = $headless;
        $status = Loop::run(static function (Cancellation $cancellation) use ($running, $writer, $lines): int {
            Task::spawn(EventLoop::current(), static function () use ($writer, $lines): void {
                foreach ($lines as [$delay, $line]) {
                    Async::sleep(EventLoop::current(), max(0.01, $delay));
                    fwrite($writer, (is_string($line) ? $line : json_encode($line)) . "\n");
                }
                Async::sleep(EventLoop::current(), 0.05);
                fclose($writer);
            });
            return $running->run($cancellation);
        });
        rewind($output);
        $events = [];
        foreach (explode("\n", trim((string) stream_get_contents($output))) as $line) {
            $event = json_decode($line, true);
            // The agent's own streaming events are --json's; these tests read the conversation's.
            if (is_array($event) && !in_array($event['type'], ['text_delta', 'tool_call', 'tool_result', 'usage', 'completed', 'notice'], true)) {
                $events[] = $event;
            }
        }
        return [$events, $status, $store];
    }
}

final class HeadlessModel implements Model
{
    public function __construct(private readonly \Closure $answer) {}

    public function stream(ModelRequest $request, callable $emit, ?Cancellation $cancellation = null): ModelResult
    {
        $result = ($this->answer)($request, $cancellation);
        foreach ($result->toolCalls as $call) {
            $emit(ModelEvent::toolCall($call->toArray()));
        }
        return $result;
    }
}

final readonly class WaitTool implements \Bia\Contracts\Tool
{
    public function __construct(private float $seconds) {}

    public function definition(): \Bia\Contracts\ToolDefinition
    {
        return new \Bia\Contracts\ToolDefinition('wait', 'Waits a moment.', ['type' => 'object', 'properties' => new \stdClass()], 'read');
    }

    public function execute(array $arguments, \Bia\Contracts\ToolContext $context, ?Cancellation $cancellation = null): \Bia\Contracts\ToolResult
    {
        Async::sleep(EventLoop::current(), $this->seconds, $cancellation);
        return new \Bia\Contracts\ToolResult('waited');
    }
}
