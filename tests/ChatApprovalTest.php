<?php

declare(strict_types=1);

namespace Bia\Tests;

use Bia\Agent\Agent;
use Bia\Config\Config;
use Bia\Contracts\Model;
use Bia\Contracts\ModelRequest;
use Bia\Contracts\ModelResult;
use Bia\Contracts\Tool;
use Bia\Contracts\ToolCall;
use Bia\Contracts\ToolContext;
use Bia\Contracts\ToolDefinition;
use Bia\Contracts\ToolResult;
use Bia\Model\ModelCatalog;
use Bia\Session\SqliteStore;
use Bia\Terminal\Chat;
use Bia\Terminal\Files;
use Bia\Terminal\History;
use Bia\Terminal\TuiRenderer;
use Bia\Tool\ProcessRunner;
use Bia\Tool\Registry;
use Bia\Tui\Key;
use Bia\Tui\Screen;
use Bia\Tui\Style;
use Bia\Tui\Terminal;
use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\EventLoop;
use Crab\Engine\EventLoop\StreamSelectEventLoop;
use Crab\HttpClient\Client;
use PHPUnit\Framework\TestCase;

/**
 * Tools whose permission is "ask", called several at once in a terminal.
 */
final class ChatApprovalTest extends TestCase
{
    private string $home;
    private Chat $chat;
    private SqliteStore $store;
    private string $session;

    protected function setUp(): void
    {
        EventLoop::install(new StreamSelectEventLoop());
        Style::enable(false);
        $this->home = sys_get_temp_dir() . '/bia-approval-' . bin2hex(random_bytes(6));
        mkdir($this->home, 0700);
        $terminal = new Terminal(STDIN, fopen('php://memory', 'w+'), [100, 32]);
        $screen = new Screen($terminal);
        $renderer = new TuiRenderer($screen);
        $this->store = new SqliteStore($this->home . '/session.sqlite');
        $this->session = $this->store->create($this->home, 'fixture');
        $model = new class implements Model {
            public function stream(ModelRequest $request, callable $emit, ?Cancellation $cancellation = null): ModelResult
            {
                return $request->messages[array_key_last($request->messages)]->role === 'tool'
                    ? new ModelResult('Done')
                    : new ModelResult('', 'tool_calls', toolCalls: array_map(static fn (int $n): ToolCall => new ToolCall("call-{$n}", 'echo', ['value' => (string) $n]), [1, 2, 3]));
            }
        };
        $tools = (new Registry(fn ($definition, array $arguments): bool => $this->chat->confirm("Allow {$arguments['value']}?")))->add(new class implements Tool {
            public function definition(): ToolDefinition
            {
                return new ToolDefinition('echo', 'Echo a value.', ['type' => 'object']);
            }

            public function execute(array $arguments, ToolContext $context, ?Cancellation $cancellation = null): ToolResult
            {
                return new ToolResult("echoed {$arguments['value']}");
            }
        });
        $agent = new Agent($model, 'fixture', $tools, $this->store, $renderer, $this->home);
        $config = Config::load($this->home, overrides: ['model' => ['api_key' => 'fixture', 'name' => 'fixture'], 'recap' => ['auto' => false]]);
        $this->chat = new Chat($terminal, $screen, $renderer, $config, static fn () => $agent, $this->store, $this->session, '', $this->home,
            new Files(new ProcessRunner(), $this->home), new ModelCatalog(new Client()), new History($this->home . '/history'), 'test', $agent);
    }

    protected function tearDown(): void
    {
        EventLoop::install(new StreamSelectEventLoop());
        foreach (glob($this->home . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->home);
    }

    public function testQuestionsAskedAtOnceAreAskedInTurn(): void
    {
        $this->ask('go');
        $asked = [];
        foreach (['y', 'n', 'y'] as $answer) {
            $asked[] = $this->question();
            $this->press($answer);
        }

        self::assertSame(['Allow 1?', 'Allow 2?', 'Allow 3?'], $asked);
        self::assertNull($this->property('turn'), 'Every question answered, the turn ends.');
        self::assertSame(['echoed 1', 'The user declined this tool call.', 'echoed 3', 'Done'], array_slice($this->texts(), -4), 'Each answer goes to its own question.');
    }

    public function testStoppingTheTurnLeavesNoQuestionWaiting(): void
    {
        $this->ask('go');
        self::assertSame('Allow 1?', $this->question());

        $this->property('turn')->cancel();
        $this->settle();

        self::assertNull($this->property('turn'));
        self::assertSame('', $this->question(), 'None of the questions after it is asked.');

        $this->ask('again');
        self::assertSame('Allow 1?', $this->question(), 'The next turn can ask.');
        foreach (['y', 'y', 'y'] as $answer) {
            $this->press($answer);
        }
        self::assertSame('Done', array_slice($this->texts(), -1)[0]);
    }

    private function ask(string $text): void
    {
        (new \ReflectionMethod($this->chat, 'ask'))->invoke($this->chat, $text);
        $this->settle();
    }

    private function press(string $key): void
    {
        (new \ReflectionMethod($this->chat, 'handle'))->invoke($this->chat, new Key('char', $key));
        $this->settle();
    }

    private function question(): string
    {
        return $this->property('menuKind') === 'confirm' ? $this->property('menuTitle') : '';
    }

    /** Lets everything that can go on do so. */
    private function settle(): void
    {
        Async::sleep(EventLoop::current(), 0.02);
    }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->chat, $name))->getValue($this->chat);
    }

    /**
     * @return list<string>
     */
    private function texts(): array
    {
        return array_values(array_map(static fn ($entry): string => $entry->message()?->text ?? '', $this->store->path($this->session)));
    }
}
