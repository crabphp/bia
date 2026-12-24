<?php

declare(strict_types=1);

namespace Bia\Terminal;

use Bia\Agent\Agent;
use Bia\Agent\Subagents;
use Bia\Config\Config;
use Bia\Contracts\Image;
use Bia\Contracts\Message;
use Bia\Contracts\SessionStore;
use Bia\Plugin\Plugins;
use Bia\Session\Naming;
use Bia\Session\SqliteStore;
use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\CancelledException;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;

/**
 * A conversation without a screen, for another program to drive, as a chat
 * gateway or an editor: the conversation of a terminal, its plugins, MCP
 * servers, memory, naming and steering, with JSON lines for keys and screen.
 *
 * In, a JSON object a line:
 *   {"type":"message","text":"…","images":["/path/photo.jpg"]}
 *                                    a turn; while one runs, it steers it
 *   {"type":"answer","text":"…"}    the answer to the question waiting
 *   {"type":"cancel"}                stops the running turn
 *
 * Out, beside the agent's events as `--json` writes them: `ready`,
 * `session` once there is one, `turn` as each starts, `question` and
 * `answered`, `note` from a plugin, `stopped`, `error`, `idle` when a turn
 * or a command is over and nothing waits, and `title` when the session is
 * named. The end of the input ends
 * it, after the turn running then.
 */
final class Headless
{
    private ?Agent $agent = null;
    private ?Cancellation $turn = null;
    private ?Cancellation $command = null;
    /** @var list<Message> What was written while Bia worked, for its next step. */
    private array $steering = [];
    /** @var list<Message> What was written after a stop was asked, for the turn after it. */
    private array $next = [];
    /** @var (\Closure(mixed=): void)|null Gives the waiting question its answer. */
    private ?\Closure $answering = null;
    /** @var (\Closure(mixed=): void)|null Told when no turn runs any more, once the input has ended. */
    private ?\Closure $settled = null;
    private int $questions = 0;
    /** Calls of one step run together: their questions are asked in turn. */
    private readonly OneAtATime $asking;
    /** Whether the MCP servers were waited for, before the first turn. */
    private bool $serversReady = false;
    private readonly ?Naming $naming;
    /** @var resource */
    private readonly mixed $input;
    /** @var resource */
    private readonly mixed $output;

    /**
     * @param \Closure(Config): Agent $makeAgent
     * @param array{manager?: ?\Bia\Mcp\Manager, untrusted?: ?string, errors?: list<string>} $mcp
     * @param resource|null $input Standard input when none is given.
     * @param resource|null $output Standard output when none is given.
     */
    public function __construct(
        private readonly Config $config,
        private readonly \Closure $makeAgent,
        private readonly SessionStore $sessions,
        private ?string $sessionId,
        private readonly string $system,
        private readonly string $workspace,
        private readonly array $mcp = [],
        private readonly ?Plugins $plugins = null,
        private readonly ?Subagents $subagents = null,
        mixed $input = null,
        mixed $output = null,
    ) {
        $this->naming = $sessions instanceof SqliteStore ? new Naming($sessions) : null;
        $this->asking = new OneAtATime();
        $this->input = $input ?? STDIN;
        $this->output = $output ?? STDOUT;
    }

    public function run(Cancellation $cancellation): int
    {
        $this->emit([
            'type' => 'ready',
            'session' => $this->sessionId,
            'model' => $this->config->modelLabel(),
            'effort' => $this->config->effort(),
            'workspace' => $this->workspace,
            'version' => \Bia\Cli\Application::VERSION,
        ]);
        $this->plugins?->attach(
            // A plugin's note is for the user: `note`, which a gateway shows, not Bia's own `notice`.
            fn (string $text) => $this->emit(['type' => 'note', 'text' => $text]),
            fn (string $text) => $this->message($text),
            fn (string $plugin, string $message) => $this->emit(['type' => 'notice', 'text' => "Plugin {$plugin} failed: {$message}"]),
            fn (): ?Cancellation => $this->turn ?? $this->command,
        );
        $this->startServers();
        try {
            $this->read($cancellation);
            if ($this->turn !== null || $this->command !== null) {
                Async::await(EventLoop::current(), function (\Closure $resume): void {
                    $this->settled = $resume;
                }, $cancellation);
            }
            return 0;
        } catch (CancelledException) {
            $this->turn?->cancel();
            $this->command?->cancel();
            return 130;
        } finally {
            $this->naming?->cancel();
            ($this->mcp['manager'] ?? null)?->close(); // the servers Bia started end with it
        }
    }

    /**
     * Asks the user to pick one of a few answers, or write their own, for
     * the `ask` tool: the question goes out, and the turn waits for the
     * answer, up to `tools.ask_timeout` seconds. A message written meanwhile
     * is the answer.
     *
     * @param list<array{label: string, detail: string}> $options
     * @return string|false|null The answer; false when none came in time; null when there was no one to ask.
     */
    public function choose(string $question, array $options): string|false|null
    {
        $cancellation = $this->turn ?? $this->command;
        return $this->asking->run(fn (): string|false|null => $this->question($question, $options, $cancellation), $cancellation);
    }

    /**
     * @param list<array{label: string, detail: string}> $options
     */
    private function question(string $question, array $options, ?Cancellation $cancellation): string|false|null
    {
        $loop = EventLoop::current();
        $timeout = (float) $this->config->get('tools.ask_timeout', 120);
        $id = ++$this->questions;
        $timer = null;
        $this->emit([
            'type' => 'question',
            'id' => $id,
            'text' => $question,
            'choices' => array_map(static fn (array $option): array => ['label' => $option['label'], 'detail' => $option['detail']], $options),
        ]);
        try {
            $answer = Async::await($loop, function (\Closure $resume) use ($loop, $timeout, &$timer): void {
                $this->answering = $resume;
                if ($timeout > 0) {
                    $timer = $loop->delay($timeout, static fn () => $resume(false));
                }
            }, $cancellation);
            return is_string($answer) || $answer === false ? $answer : null;
        } finally {
            $this->answering = null;
            if ($timer !== null) {
                $loop->cancel($timer);
            }
            $this->emit(['type' => 'answered', 'id' => $id]);
        }
    }

    /**
     * A yes/no question, for a tool whose permission is "ask".
     */
    public function confirm(string $question): bool
    {
        $answer = $this->choose($question, [['label' => 'Yes', 'detail' => ''], ['label' => 'No', 'detail' => '']]);
        return is_string($answer) && in_array(strtolower(trim($answer)), ['yes', 'y'], true);
    }

    /**
     * Reads the input a line at a time, on the event loop, till it ends.
     */
    private function read(Cancellation $cancellation): void
    {
        $loop = EventLoop::current();
        stream_set_blocking($this->input, false);
        $buffer = '';
        while (true) {
            $chunk = @fread($this->input, 65536);
            if ($chunk === false || ($chunk === '' && feof($this->input))) {
                break;
            }
            if ($chunk !== '') {
                $buffer .= $chunk;
                while (($end = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $end);
                    $buffer = substr($buffer, $end + 1);
                    $this->line($line);
                }
                continue;
            }
            $suspension = $loop->getSuspension();
            $watcher = $loop->onReadable($this->input, static fn () => $suspension->resume());
            $unsubscribe = $cancellation->subscribe(static fn (\Throwable $error) => $suspension->throw($error));
            try {
                $suspension->suspend();
            } finally {
                $loop->cancel($watcher);
                $unsubscribe();
            }
        }
        if (trim($buffer) !== '') {
            $this->line($buffer);
        }
    }

    private function line(string $line): void
    {
        if (trim($line) === '') {
            return;
        }
        try {
            $input = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $input = null;
        }
        if (!is_array($input) || !is_string($input['type'] ?? null)) {
            $this->emit(['type' => 'error', 'message' => 'Each line must be a JSON object with a type.']);
            return;
        }
        $text = is_string($input['text'] ?? null) ? $input['text'] : '';
        match ($input['type']) {
            'message' => $this->message($text, $this->images($input['images'] ?? [])),
            'answer' => $this->answer($text),
            'cancel' => $this->cancel(),
            default => $this->emit(['type' => 'error', 'message' => "Unknown input type {$input['type']}."]),
        };
    }

    /**
     * @param list<Image> $images
     */
    private function message(string $text, array $images = []): void
    {
        $text = trim($text);
        if ($text === '' && $images === []) {
            return;
        }
        if ($this->answering !== null && $text !== '') {
            ($this->answering)($text); // a message while a question waits is its answer
            return;
        }
        if ($this->turn !== null) {
            if ($this->turn->isCancelled()) {
                $this->next[] = Message::user($text, $images); // written after the stop: for the turn after this one
            } else {
                $this->steering[] = Message::user($text, $images);
            }
            return;
        }
        if ($images === [] && str_starts_with($text, '/') && $this->command($text)) {
            return;
        }
        $this->ask($text, $images);
    }

    /**
     * The images a message names, as files Bia can send a model; one that
     * is not an image it can read is told and left out.
     *
     * @return list<Image>
     */
    private function images(mixed $paths): array
    {
        $images = [];
        foreach (is_array($paths) ? $paths : [] as $path) {
            $path = is_string($path) ? $path : '';
            $head = $path !== '' && is_file($path) ? (string) file_get_contents($path, length: 16) : '';
            $mime = Image::sniff($head);
            if ($mime === null) {
                $this->emit(['type' => 'notice', 'text' => "Not an image Bia can read: {$path}"]);
                continue;
            }
            $images[] = new Image($path, $mime);
        }
        return $images;
    }

    private function answer(string $text): void
    {
        if ($this->answering === null) {
            $this->emit(['type' => 'error', 'message' => 'No question is waiting for an answer.']);
            return;
        }
        ($this->answering)($text);
    }

    private function cancel(): void
    {
        $this->turn?->cancel();
        $this->command?->cancel();
    }

    /**
     * `/compact`, and the plugins' commands; anything else starting with a
     * slash is a message like any other.
     */
    private function command(string $text): bool
    {
        [$name, $arguments] = array_pad(preg_split('/\s+/', substr($text, 1), 2) ?: [], 2, '');
        $name = strtolower((string) $name);
        if ($name === 'compact') {
            $sessionId = $this->sessionId;
            if ($sessionId === null || ($agent = $this->agent()) === null) {
                $this->emit(['type' => 'notice', 'text' => 'Nothing to compact.']);
                $this->emit(['type' => 'idle']);
                return true;
            }
            $this->work(static function (Cancellation $cancellation) use ($agent, $sessionId): void {
                $agent->compact($sessionId, $cancellation);
            });
            return true;
        }
        $plugins = $this->plugins;
        if ($plugins === null) {
            return false;
        }
        if (!isset($plugins->commands()[$name])) {
            $this->refreshPlugins(); // one just written
        }
        if (!isset($plugins->commands()[$name])) {
            return false;
        }
        $cancellation = $this->command = new Cancellation();
        Task::spawn(EventLoop::current(), function () use ($plugins, $name, $arguments, $cancellation): void {
            try {
                $plugins->run($name, trim((string) $arguments));
            } catch (CancelledException) {
                $this->emit(['type' => 'stopped']);
            } catch (\Throwable $error) {
                $this->emit(['type' => 'error', 'message' => $error->getMessage()]);
            } finally {
                if ($this->command === $cancellation) {
                    $this->command = null;
                }
                if ($this->turn === null && $this->command === null) {
                    $this->emit(['type' => 'idle']); // the command was all there was to do
                }
                $this->settle();
            }
        });
        return true;
    }

    /**
     * @param list<Image> $images
     */
    private function ask(string $text, array $images = []): void
    {
        $agent = $this->agent();
        if ($agent === null) {
            $this->emit(['type' => 'error', 'message' => $this->config->keyHelp()]);
            $this->emit(['type' => 'idle']);
            return;
        }
        // A session is made by its first message, so a gateway that starts Bia leaves no empty ones.
        if ($this->sessionId === null) {
            $this->sessionId = $this->sessions->create($this->workspace, $this->config->modelLabel());
            $this->emit(['type' => 'session', 'id' => $this->sessionId]);
        }
        $sessionId = $this->sessionId;
        $this->subagents?->forget(); // a new message starts something new
        $this->emit(['type' => 'turn']);
        $this->work(function (Cancellation $cancellation) use ($agent, $sessionId, $text, $images): void {
            if (!$this->serversReady) {
                // A gateway writes as soon as Bia starts: the first turn gives the MCP servers a moment to bring their tools.
                $this->serversReady = true;
                ($this->mcp['manager'] ?? null)?->ready(min(5.0, (float) $this->config->get('mcp.startup_timeout', 5.0)), $cancellation);
            }
            $this->plugins?->emit('turn.start', ['text' => $text]);
            $result = $agent->run(
                $sessionId,
                $text,
                $this->system,
                $cancellation,
                $this->steer(...),
                $images,
                steered: fn (): ?float => $this->steering !== [] ? \Bia\Tool\Shells::GRACE : null,
            );
            $this->plugins?->emit('turn.done', ['text' => $result->text]);
        }, named: true);
    }

    private function agent(): ?Agent
    {
        if ($this->agent === null && (string) $this->config->get('model.api_key', '') !== '') {
            $this->agent = ($this->makeAgent)($this->config);
        }
        return $this->agent;
    }

    /**
     * Runs a turn in a task of its own, so the input is read while it works.
     * What was written for it and not taken by its end is sent next; after
     * a stop, only what came after the stop.
     *
     * @param \Closure(Cancellation): void $work
     */
    private function work(\Closure $work, bool $named = false): void
    {
        $cancellation = $this->turn = new Cancellation();
        $this->naming?->cancel(); // a turn comes before housekeeping
        Task::spawn(EventLoop::current(), function () use ($work, $cancellation, $named): void {
            $finished = false;
            try {
                $work($cancellation);
                $finished = true;
            } catch (CancelledException) {
                $this->emit(['type' => 'stopped']);
            } catch (\Throwable $error) {
                // One failed turn (a 429, a dropped connection) does not end the conversation.
                $this->emit(['type' => 'error', 'message' => $error->getMessage()]);
            } finally {
                $this->turn = null;
                $this->refreshPlugins(); // a plugin Bia wrote in this turn works from here on
                $left = [...($cancellation->isCancelled() ? [] : $this->steering), ...$this->next];
                $this->steering = [];
                $this->next = [];
                if ($left !== []) {
                    $this->message(
                        implode("\n\n", array_filter(array_map(static fn (Message $message): string => $message->text, $left))),
                        array_merge(...array_map(static fn (Message $message): array => $message->images, $left)),
                    );
                }
                if ($this->turn === null) {
                    $this->emit(['type' => 'idle']);
                    if ($finished && $named && $this->sessionId !== null && $this->agent !== null) {
                        $this->naming?->start($this->sessionId, $this->agent->title(...), function (string $id, string $title): void {
                            $this->emit(['type' => 'title', 'session' => $id, 'title' => $title]);
                        });
                    }
                    $this->settle();
                }
            }
        });
    }

    /**
     * What was written while Bia worked, handed to the agent at its next step.
     *
     * @return list<Message>
     */
    private function steer(): array
    {
        $messages = $this->steering;
        $this->steering = [];
        return $messages;
    }

    /** Once the input has ended, the last turn or command done ends the conversation. */
    private function settle(): void
    {
        if ($this->settled !== null && $this->turn === null && $this->command === null) {
            ($this->settled)();
        }
    }

    private function refreshPlugins(): void
    {
        if ($this->plugins?->changed() !== null) {
            $this->plugins->refresh();
        }
    }

    private function startServers(): void
    {
        foreach ($this->mcp['errors'] ?? [] as $error) {
            $this->emit(['type' => 'notice', 'text' => "mcp.json: {$error}"]);
        }
        if (($this->mcp['untrusted'] ?? null) !== null) {
            $this->emit(['type' => 'notice', 'text' => "This project's .mcp.json is not trusted yet; open bia here once to allow it."]);
        }
        $manager = $this->mcp['manager'] ?? null;
        $manager?->start(function (string $name, string $status) use ($manager): void {
            $error = array_column($manager->status(), 'error', 'name')[$name] ?? '';
            if ($status === 'failed') {
                $this->emit(['type' => 'notice', 'text' => "mcp {$name} failed: {$error}"]);
            } elseif ($status === 'login') {
                $this->emit(['type' => 'notice', 'text' => "mcp {$name} needs login: open bia in a terminal and run /mcp login {$name}"]);
            }
        });
    }

    /**
     * @param array<string, mixed> $event
     */
    private function emit(array $event): void
    {
        fwrite($this->output, json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
        fflush($this->output);
    }
}
