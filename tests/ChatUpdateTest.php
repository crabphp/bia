<?php

declare(strict_types=1);

namespace Bia\Tests;

use Bia\Config\Config;
use Bia\Model\ModelCatalog;
use Bia\Session\SqliteStore;
use Bia\Terminal\Chat;
use Bia\Terminal\Files;
use Bia\Terminal\History;
use Bia\Terminal\TuiRenderer;
use Bia\Tool\ProcessRunner;
use Bia\Tui\Screen;
use Bia\Tui\Style;
use Bia\Tui\Terminal;
use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;
use Crab\Engine\EventLoop\StreamSelectEventLoop;
use Crab\HttpClient\Client;
use PHPUnit\Framework\TestCase;

/**
 * A conversation left open saying a newer Bia is out.
 */
final class ChatUpdateTest extends TestCase
{
    private string $home;
    private Screen $screen;
    private Chat $chat;
    private Task $checking;
    private int $looks = 0;
    /** @var \Closure(int): ?string What each look finds, by its number. */
    private \Closure $found;

    protected function setUp(): void
    {
        EventLoop::install(new StreamSelectEventLoop());
        Style::enable(false);
        $this->home = sys_get_temp_dir() . '/bia-chat-update-' . bin2hex(random_bytes(6));
        mkdir($this->home, 0700);
        $terminal = new Terminal(STDIN, fopen('php://memory', 'w+'), [100, 32]);
        $this->screen = new Screen($terminal);
        $this->chat = new Chat($terminal, $this->screen, new TuiRenderer($this->screen), Config::load($this->home), static fn () => null,
            new SqliteStore($this->home . '/session.sqlite'), null, '', $this->home, new Files(new ProcessRunner(), $this->home),
            new ModelCatalog(new Client()), new History($this->home . '/history'), 'test', update: fn (): ?string => ($this->found)(++$this->looks));
        $this->set('updateEvery', 0.01);
    }

    protected function tearDown(): void
    {
        EventLoop::install(new StreamSelectEventLoop());
        foreach (glob($this->home . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->home);
    }

    public function testEachNewVersionIsSaidOnceWhileBiaStaysOpen(): void
    {
        $this->check(static fn (int $look): ?string => match (true) {
            $look < 3 => null,
            $look === 3 => throw new \RuntimeException('offline'),
            $look < 7 => '0.2.0',
            default => '0.2.1',
        });
        $this->pass(0.25);

        self::assertGreaterThan(8, $this->looks);
        self::assertSame(['0.2.0', '0.2.1'], $this->said());

        $this->checking->cancel();
        $this->pass(0.03);
        $looks = $this->looks;
        $this->pass(0.05);
        self::assertSame($looks, $this->looks, 'It ends with the conversation.');
        self::assertTrue($this->checking->isComplete());
    }

    public function testItWaitsForTheTurnToEnd(): void
    {
        $this->set('turn', new Cancellation());
        $this->check(static fn (): string => '0.2.0');
        $this->pass(0.05);
        self::assertSame([], $this->said(), 'An answer being written is not cut into.');

        $this->set('turn', null);
        $this->pass(1.05);
        self::assertSame(['0.2.0'], $this->said());
        $this->checking->cancel();
        $this->pass(0.02);
    }

    private function check(\Closure $found): void
    {
        $this->found = $found;
        $this->checking = Task::spawn(EventLoop::current(), (new \ReflectionMethod($this->chat, 'checkUpdate'))->getClosure($this->chat));
    }

    private function pass(float $seconds): void
    {
        Async::sleep(EventLoop::current(), $seconds);
    }

    private function set(string $property, mixed $value): void
    {
        (new \ReflectionProperty($this->chat, $property))->setValue($this->chat, $value);
    }

    /**
     * @return list<string> The versions said to be out, in order.
     */
    private function said(): array
    {
        preg_match_all('/Bia (\S+) is out · bia update/', implode("\n", (new \ReflectionProperty($this->screen, 'done'))->getValue($this->screen)), $match);
        return $match[1];
    }
}
