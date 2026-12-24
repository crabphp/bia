<?php

declare(strict_types=1);

namespace Bia\Model;

use Bia\Contracts\ModelEvent;
use Bia\Contracts\ToolCall;

/**
 * One reply of Anthropic's Messages API as it streams in: its blocks put
 * together from their pieces, and told as Bia's events.
 *
 * The blocks are kept as they came, objects as objects, since they are sent
 * back as they are: a thinking block counts only beside the very words and
 * calls it came with, and PHP's arrays cannot tell `{}` from `[]`.
 */
final class AnthropicReply
{
    /** What the API writes in place of a note it could not finish: nothing to show. */
    private const INTERRUPTED = 'This part of the response was interrupted before it finished.';

    public string $text = '';
    public string $reasoning = '';
    /** Why it ended, in the API's word; empty until it has. */
    public string $stop = '';
    /** Why it was refused: its kind, and the API's explanation. */
    public string $refusal = '';
    /** @var array{0: string, 1: string}|null The model that declined, and the one that answered in its place. */
    public ?array $fallback = null;
    public bool $ended = false;

    /** @var array<int, \stdClass> */
    private array $blocks = [];
    /** @var array<int, string> The JSON of each call's input so far. */
    private array $inputs = [];
    /** @var array<int, true> Blocks come to their end. */
    private array $closed = [];
    /** @var array<string, int> */
    private array $usage = [];
    /** The prompt's tokens as it began. */
    private ?int $prompt = null;
    /** How often it went on after the provider's own tools, each time reading all of the prompt again. */
    private int $rounds = 0;
    /** @var array<string, true> The provider's own tools at work. */
    private array $working = [];
    /** What was shown last, an answer's text or a note, to set them apart. */
    private string $shown = '';

    /**
     * @param bool $notes Whether a thinking block's text is a note on the work, to show, and not a summary of the reasoning.
     */
    public function __construct(private readonly bool $notes) {}

    /**
     * Takes one event of the stream.
     *
     * @return list<ModelEvent> What it tells.
     */
    public function take(\stdClass $event): array
    {
        $index = (int) ($event->index ?? 0);
        switch ($event->type ?? '') {
            case 'message_start':
                $this->count($event->message->usage ?? null);
                $this->prompt = $this->input();
                return [];
            case 'content_block_start':
                $block = $event->content_block ?? null;
                if (!$block instanceof \stdClass) {
                    return [];
                }
                $this->blocks[$index] = $block;
                $this->round($block);
                if (($block->type ?? '') === 'fallback') {
                    $this->fallback = [(string) ($block->from->model ?? ''), (string) ($block->to->model ?? '')];
                }
                return ($block->type ?? '') === 'text' && ($block->text ?? '') !== '' ? $this->say('text', $block->text) : [];
            case 'content_block_delta':
                return $this->piece($index, $event->delta ?? new \stdClass());
            case 'content_block_stop':
                $this->closed[$index] = true;
                return $this->close($index);
            case 'message_delta':
                $this->stop = (string) ($event->delta->stop_reason ?? $this->stop);
                $details = $event->delta->stop_details ?? null;
                if ($details instanceof \stdClass) {
                    $this->refusal = implode(': ', array_filter([(string) ($details->category ?? ''), (string) ($details->explanation ?? '')]));
                }
                $this->count($event->usage ?? null);
                return [];
            case 'message_stop':
                $this->ended = true;
                return [];
        }
        return []; // a ping, or one not known yet
    }

    /**
     * The calls it makes, in order.
     *
     * @return list<ToolCall>
     */
    public function calls(): array
    {
        $calls = [];
        foreach ($this->blocks as $index => $block) {
            if (($block->type ?? '') !== 'tool_use') {
                continue;
            }
            $json = trim($this->inputs[$index] ?? '');
            $arguments = $json === '' ? (array) json_decode((string) json_encode($block->input ?? []), true) : json_decode($json, true);
            $whole = isset($this->closed[$index]) && is_array($arguments) && ($arguments === [] || !array_is_list($arguments));
            $calls[] = $whole
                ? new ToolCall((string) $block->id, (string) $block->name, $arguments)
                : new ToolCall((string) $block->id, (string) $block->name, [], "The arguments for {$block->name} were not a valid JSON object; send the call again with complete arguments.");
        }
        return $calls;
    }

    /**
     * Its blocks, to be sent back as they are.
     *
     * @return list<\stdClass>
     */
    public function content(): array
    {
        return array_values($this->blocks);
    }

    /**
     * Its tokens as Bia counts them: `input` is all of the prompt, where the
     * API leaves out what its cache read or wrote. `context` is what the
     * conversation holds by its end, where that is less: the API adds the
     * prompt up again for each round of its own tools.
     *
     * @return array{input?: int, output?: int, cache_read?: int, cache_write?: int, total?: int, context?: int}
     */
    public function usage(): array
    {
        if (!isset($this->usage['input_tokens'])) {
            return [];
        }
        $read = $this->usage['cache_read_input_tokens'] ?? 0;
        $wrote = $this->usage['cache_creation_input_tokens'] ?? 0;
        $input = $this->input();
        $output = $this->usage['output_tokens'] ?? 0;
        $usage = ['input' => $input, 'output' => $output, 'cache_read' => $read, 'cache_write' => $wrote, 'total' => $input + $output];
        if ($this->rounds > 0) {
            // Only the first prompt and the sum of all are told: the last, had they grown evenly, which for one round it is.
            $first = $this->prompt ?? $input;
            $usage['context'] = min($input, max($first, intdiv(2 * $input, $this->rounds + 1) - $first)) + $output;
        }
        return $usage;
    }

    private function input(): int
    {
        return ($this->usage['input_tokens'] ?? 0) + ($this->usage['cache_read_input_tokens'] ?? 0) + ($this->usage['cache_creation_input_tokens'] ?? 0);
    }

    /**
     * Counts the rounds of the provider's own tools: those asked for at once
     * are one, and what a program of theirs calls is none.
     */
    private function round(\stdClass $block): void
    {
        $type = (string) ($block->type ?? '');
        if ($type === 'server_tool_use') {
            if (($block->caller->type ?? 'direct') !== 'direct') {
                return;
            }
            $this->rounds += $this->working === [] ? 1 : 0;
            $this->working[(string) ($block->id ?? '')] = true;
        } elseif (str_ends_with($type, '_tool_result')) {
            unset($this->working[(string) ($block->tool_use_id ?? '')]);
        }
    }

    /**
     * @return list<ModelEvent>
     */
    private function piece(int $index, \stdClass $delta): array
    {
        $block = $this->blocks[$index] ?? null;
        if ($block === null) {
            return [];
        }
        switch ($delta->type ?? '') {
            case 'text_delta':
                $block->text = ($block->text ?? '') . $delta->text;
                return $this->say('text', $delta->text);
            case 'thinking_delta':
                $block->thinking = ($block->thinking ?? '') . $delta->thinking;
                if ($this->notes || $delta->thinking === '') {
                    return []; // a note is a sentence or two: shown once it is whole
                }
                $this->reasoning .= $delta->thinking;
                return [ModelEvent::reasoning($delta->thinking)];
            case 'signature_delta':
                $block->signature = ($block->signature ?? '') . $delta->signature;
                return [];
            case 'input_json_delta':
                $this->inputs[$index] = ($this->inputs[$index] ?? '') . $delta->partial_json;
                return [];
            case 'citations_delta':
                $block->citations = [...(array) ($block->citations ?? []), $delta->citation];
                return [];
        }
        return [];
    }

    /**
     * @return list<ModelEvent>
     */
    private function close(int $index): array
    {
        $block = $this->blocks[$index] ?? null;
        $type = $block->type ?? '';
        if (in_array($type, ['tool_use', 'server_tool_use'], true)) {
            if (trim($this->inputs[$index] ?? '') !== '') {
                $input = json_decode($this->inputs[$index]);
                $block->input = $input instanceof \stdClass ? $input : new \stdClass(); // cut short: the call says so itself
            }
            $query = $block->input->query ?? null;
            $url = $block->input->url ?? null;
            return match (true) {
                $type === 'tool_use' => [],
                $block->name === 'web_search' && is_string($query) => [ModelEvent::web(['action' => 'search', 'query' => $query])],
                $block->name === 'web_fetch' && is_string($url) => [ModelEvent::web(['action' => 'open_page', 'url' => $url])],
                default => [],
            };
        }
        if ($type === 'thinking' && $this->notes) {
            $note = trim((string) ($block->thinking ?? ''));
            return $note === '' || $note === self::INTERRUPTED ? [] : $this->say('note', $note);
        }
        return [];
    }

    /**
     * @return list<ModelEvent>
     */
    private function say(string $kind, string $text): array
    {
        if ($text === '') {
            return [];
        }
        // An answer may come in several blocks, one going on where the last stopped; a note stands alone.
        if ($this->text !== '' && ($kind === 'note' || $this->shown === 'note')) {
            $text = "\n\n" . $text;
        }
        // What follows in the same block goes on from it.
        $this->shown = $kind === 'note' ? 'note' : 'text';
        $this->text .= $text;
        return [ModelEvent::text($text)];
    }

    private function count(mixed $usage): void
    {
        foreach (['input_tokens', 'output_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens'] as $field) {
            if (is_int($usage->{$field} ?? null)) {
                $this->usage[$field] = $usage->{$field}; // counted anew each time, not added to
            }
        }
    }
}
