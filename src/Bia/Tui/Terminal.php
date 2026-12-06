<?php

declare(strict_types=1);

namespace Bia\Tui;

use Crab\Engine\Async\Cancellation;
use Crab\Engine\EventLoop;

/**
 * The controlling terminal: its size, raw mode and keys.
 *
 * Raw mode is entered with `stty` on /dev/tty, synchronously: it is two short
 * commands at the start and end of a session, not tool work, so it does not
 * go through the event loop. Whatever happens, the terminal is given back as
 * it was found, on exit too.
 */
final class Terminal
{
    private ?string $saved = null;
    private string $buffer = '';
    private ?int $columns = null;
    private ?int $rows = null;
    private bool $alternate = false;
    private ?string $title = null;

    /**
     * @param resource $input
     * @param resource $output
     * @param array{0: int, 1: int}|null $size Columns and rows, fixed; null to measure the terminal.
     */
    public function __construct(
        private readonly mixed $input = STDIN,
        private readonly mixed $output = STDOUT,
        private readonly ?array $size = null,
    ) {}

    public static function interactive(): bool
    {
        return function_exists('stream_isatty') && stream_isatty(STDIN) && stream_isatty(STDOUT) && stream_isatty(STDERR)
            && getenv('TERM') !== 'dumb';
    }

    public function write(string $bytes): void
    {
        $length = strlen($bytes);
        // Raw mode leaves the input non-blocking, and on a tty the output is
        // the same open file: a frame larger than the tty's buffer (small on
        // macOS) is written in part, the rest refused until it drains. Wait
        // for it; only a terminal that takes nothing for 2s has gone away.
        for ($written = 0, $waits = 0; $written < $length;) {
            $count = @fwrite($this->output, $written === 0 ? $bytes : substr($bytes, $written));
            if ($count === false || $count === 0) {
                $read = $except = null;
                $write = [$this->output];
                if (++$waits > 40 || @stream_select($read, $write, $except, 0, 50_000) === false) {
                    return; // The terminal went away; there is no one to show it to.
                }
                continue;
            }
            $written += $count;
            $waits = 0;
        }
    }

    public function columns(): int
    {
        $this->measure();
        return $this->columns;
    }

    public function rows(): int
    {
        $this->measure();
        return $this->rows;
    }

    /**
     * Forgets the size, to be measured again on next use, as after a resize.
     */
    public function resized(): void
    {
        $this->columns = $this->rows = null;
    }

    /**
     * Raw mode: every key comes as it is pressed, with no echo, and Ctrl-C
     * and Ctrl-Z come as keys instead of signals. Pastes come bracketed.
     */
    public function enter(): void
    {
        if ($this->saved !== null) {
            return;
        }
        $saved = trim((string) shell_exec('stty -g < /dev/tty 2>/dev/null'));
        if ($saved === '') {
            throw new \RuntimeException('Bia could not take over the terminal.');
        }
        $this->saved = $saved;
        shell_exec('stty -icanon -echo -isig -iexten -icrnl -ixon min 1 time 0 < /dev/tty 2>/dev/null');
        stream_set_blocking($this->input, false);
        Style::light($this->lightBackground());
        // Pasting bracketed; the window's focus told, as focus-in and focus-out keys; and
        // modifyOtherKeys 1, which tells Ctrl-Enter and Shift-Enter from Enter and changes
        // no key that has a code of its own, where the terminal knows it.
        $this->write("\e[?2004h\e[?1004h\e[>4;1m");
        register_shutdown_function($this->leave(...));
    }

    /**
     * The alternate screen, with the mouse reported as keys (the wheel, and
     * presses, drags and releases for selecting): the whole terminal for the
     * program, given back as it was on leaving.
     */
    public function alternate(bool $on): void
    {
        if ($on === $this->alternate) {
            return;
        }
        $this->alternate = $on;
        $this->write($on ? "\e[?1049h\e[H\e[2J\e[?1002h\e[?1006h" : "\e[?1006l\e[?1002l\e[?1000l\e[?1049l");
    }

    /**
     * Puts text on the clipboard through the terminal itself (OSC 52), which
     * works over SSH too, where the terminal allows it.
     */
    public function copy(string $text): void
    {
        // Ended by ST, the standard end, which a multiplexer in between passes on more surely than BEL.
        $this->write("\e]52;c;" . base64_encode($text) . "\e\\");
    }

    /** Sets the window title; null restores the previous one where title stacks are supported. */
    public function title(?string $text): void
    {
        if ($text === null) {
            if ($this->title !== null) {
                $this->write("\e[23;2t");
                $this->title = null;
            }
            return;
        }
        // Titles can come from saved data: no control may end the OSC or start another one.
        $text = mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Z}]+/u', ' ', $text)), 0, 160);
        if ($this->title === $text) {
            return;
        }
        if ($this->title === null) {
            $this->write("\e[22;2t");
        }
        $this->title = $text;
        $this->write("\e]2;{$text}\e\\");
    }

    /**
     * Tells the terminal what the program is doing (OSC 7501, the Program
     * Status Protocol): idle, working, done, blocked or error. Terminals that
     * do not know it ignore it.
     *
     * @param array<string, string> $fields More, as app or kind.
     */
    public function status(string $state, array $fields = []): void
    {
        $record = 'state=' . $state;
        foreach ($fields as $key => $value) {
            // A field ends at a colon; nothing in it may end the sequence.
            $record .= ':' . $key . '=' . preg_replace('/[\x00-\x1f\x7f:]/', ' ', $value);
        }
        $this->write("\e]7501;{$record}\e\\");
    }

    public function leave(): void
    {
        if ($this->saved === null) {
            $this->title(null);
            return;
        }
        $this->alternate(false);
        $this->title(null);
        $this->write("\e[>4;0m\e[?1004l\e[?2004l\e[?25h");
        shell_exec('stty ' . escapeshellarg($this->saved) . ' < /dev/tty 2>/dev/null');
        stream_set_blocking($this->input, true);
        $this->saved = null;
    }

    /**
     * Waits on the event loop for the next key.
     *
     * @return Key|null Null when the input has closed.
     */
    public function key(?Cancellation $cancellation = null): ?Key
    {
        $loop = EventLoop::current();
        while (true) {
            if (($key = Keys::take($this->buffer)) !== null) {
                return $key;
            }
            $chunk = @fread($this->input, 8192);
            if ($chunk !== false && $chunk !== '') {
                $this->buffer .= Keys::burst($this->rest($chunk));
                continue;
            }
            if (feof($this->input)) {
                return null;
            }
            // Nothing yet, or the start of a character or a paste: wait for more.
            $suspension = $loop->getSuspension();
            $watcher = $loop->onReadable($this->input, static fn () => $suspension->resume());
            $unsubscribe = $cancellation?->subscribe(static fn (\Throwable $error) => $suspension->throw($error));
            try {
                $suspension->suspend();
            } finally {
                $loop->cancel($watcher);
                if ($unsubscribe !== null) {
                    $unsubscribe();
                }
            }
        }
    }

    /**
     * A read of text ending in an Enter, with what follows within a few
     * milliseconds: a paste the terminal split there goes on at once, where
     * a hand's next key is far slower. Only text read with its Enter waits.
     */
    private function rest(string $chunk): string
    {
        while (Keys::bursting($chunk)) {
            $read = [$this->input];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 15_000) < 1) {
                break;
            }
            $more = @fread($this->input, 8192);
            if ($more === false || $more === '') {
                break;
            }
            $chunk .= $more;
        }
        return $chunk;
    }

    /**
     * Whether the terminal's background is light, as it answers OSC 11.
     * Asked with the device attributes (DA1) after it, which every terminal
     * answers, and in order: one that knows no OSC 11 costs a round trip,
     * not a timeout. Keys typed meanwhile are kept. Without an answer,
     * COLORFGBG, else dark.
     */
    private function lightBackground(): bool
    {
        $this->write("\e]11;?\e\\\e[c");
        $reply = '';
        $deadline = microtime(true) + 0.5;
        while (preg_match('/\e\[\?[\d;]*c/', $reply) !== 1 && ($left = $deadline - microtime(true)) > 0) {
            $read = [$this->input];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, (int) ($left * 1_000_000)) < 1) {
                break;
            }
            $chunk = @fread($this->input, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $reply .= $chunk;
        }
        $light = null;
        $reply = (string) preg_replace_callback(
            '/\e\]11;rgb:([0-9a-f]+)\/([0-9a-f]+)\/([0-9a-f]+)[^\e\x07]*(?:\e\\\\|\x07)/i',
            function (array $m) use (&$light): string {
                [$r, $g, $b] = array_map(static fn (string $hex): float => hexdec($hex) / (16 ** strlen($hex) - 1), [$m[1], $m[2], $m[3]]);
                $light = 0.299 * $r + 0.587 * $g + 0.114 * $b > 0.5;
                return '';
            },
            $reply,
        );
        $this->buffer .= (string) preg_replace('/\e\[\?[\d;]*c/', '', $reply, 1);
        if ($light !== null) {
            return $light;
        }
        // "foreground;background", as rxvt and iTerm set it: 7 and 15 are white, 9 to 14 light too.
        $colors = explode(';', (string) getenv('COLORFGBG'));
        return in_array(end($colors), ['7', '9', '10', '11', '12', '13', '14', '15'], true);
    }

    private function measure(): void
    {
        if ($this->columns !== null) {
            return;
        }
        if ($this->size !== null) {
            [$this->columns, $this->rows] = $this->size;
            return;
        }
        $size = trim((string) shell_exec('stty size < /dev/tty 2>/dev/null'));
        [$rows, $columns] = array_map('intval', explode(' ', $size . ' 0'));
        $this->columns = $columns > 0 ? $columns : max(20, (int) (getenv('COLUMNS') ?: 80));
        $this->rows = $rows > 0 ? $rows : max(10, (int) (getenv('LINES') ?: 24));
    }

    /**
     * Runs a read with the terminal's echo off, as for a key typed in:
     * what is typed is not shown. Echo comes back however the read ends.
     *
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    public static function unechoed(\Closure $read): mixed
    {
        $saved = trim((string) shell_exec('stty -g < /dev/tty 2>/dev/null'));
        if ($saved !== '') {
            shell_exec('stty -echo < /dev/tty 2>/dev/null');
        }
        try {
            return $read();
        } finally {
            if ($saved !== '') {
                shell_exec('stty ' . escapeshellarg($saved) . ' < /dev/tty 2>/dev/null');
            }
        }
    }
}
