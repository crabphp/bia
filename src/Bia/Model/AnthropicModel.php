<?php

declare(strict_types=1);

namespace Bia\Model;

use Bia\Contracts\Message;
use Bia\Contracts\Model;
use Bia\Contracts\ModelEvent;
use Bia\Contracts\ModelRequest;
use Bia\Contracts\ModelResult;
use Bia\Contracts\ToolDefinition;
use Crab\Contracts\HttpClient\Client;
use Crab\Engine\Async\Cancellation;

/**
 * Streams replies of Anthropic's Messages API.
 *
 * The prompt is cached: tools and system prompt under a mark of their own,
 * and the conversation under one that moves with it, so a step pays in full
 * only for what is new. Each reply's blocks go back as they came, its
 * thinking among them, which the model reads again at its next step.
 *
 * A thinking block counts only while all that came before it is unchanged,
 * and Bia does change it: old outputs are pruned, a conversation compacted,
 * tools come and go. The newest models refuse such a request, so each asks
 * for the blocks that no longer hold to be left out instead.
 *
 * What a model does not take (no thinking, a lower effort, a feature its
 * server does not know) is left out once it says so, and kept as a fact of
 * that model.
 */
final class AnthropicModel implements Model
{
    public const VERSION = '2026-10-21';

    /** How this wire format's replies are marked, to be sent back as they came. */
    private const WIRE = 'messages';

    /** The features still behind a header of their own. */
    private const BETAS = [
        'binding' => 'thinking-binding-controls-2026-08-01',
        'notes' => 'thinking-display-updates-2026-08-18',
        'fallbacks' => 'server-side-fallback-2026-07-01',
    ];

    private const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    /** The most tokens asked for, where the server does not say what the model gives. */
    private const OUTPUT = 32_000;

    /** Times a reply paused for the provider's own tools is gone on with. */
    private const PAUSES = 10;

    /** @var array<string, mixed>|null What this model refuses: a feature by name, `effort` as the highest taken, `output` as the most. */
    private ?array $refuses = null;

    /**
     * @param (\Closure(string): void)|null $notice Told when another model answers in this one's place.
     */
    public function __construct(
        private readonly Client $http,
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $defaultModel,
        private readonly string $endpoint = 'messages',
        private readonly float $timeout = 3600.0,
        private readonly ?float $idleTimeout = 120.0,
        private readonly bool $webSearch = false,
        private readonly ?ModelFacts $facts = null,
        private readonly ?\Closure $notice = null,
    ) {
        if ($this->apiKey === '') {
            throw new \InvalidArgumentException('An API key is required for the model provider.');
        }
        if (!filter_var($this->baseUrl, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('The model base URL must be an absolute URL.');
        }
    }

    public function stream(ModelRequest $request, callable $emit, ?Cancellation $cancellation = null): ModelResult
    {
        $model = $request->model !== '' ? $request->model : $this->defaultModel;
        $facts = $this->facts?->get($this->baseUrl, $model, $this->headers(), $cancellation) ?? [];
        $this->refuses ??= $facts['refuses'] ?? [];
        /** @var list<list<\stdClass>> $turns The reply, in more than one where it paused for the provider's own tools. */
        $turns = [];
        $text = $reasoning = '';
        $calls = [];
        $answered = '';
        $usage = [];
        for ($pauses = 0; ; $pauses++) {
            $reply = $this->ask($model, $request, $turns, $facts['output'] ?? self::OUTPUT, $emit, $cancellation);
            $text .= ($text !== '' && $reply->text !== '' ? "\n\n" : '') . $reply->text;
            $reasoning .= $reply->reasoning;
            array_push($calls, ...$reply->calls());
            if ($reply->fallback !== null) {
                $answered = $reply->fallback[1];
                if ($this->notice !== null) {
                    ($this->notice)("{$reply->fallback[0]} declined · {$answered} answers");
                }
            }
            if ($reply->stop === 'refusal') {
                throw new ModelException("{$model} declined this request" . ($reply->refusal !== '' ? " ({$reply->refusal})" : ''), 403);
            }
            $turns[] = $reply->content();
            $usage = self::sum($usage, $reply->usage());
            if ($reply->stop !== 'pause_turn' || $pauses >= self::PAUSES) {
                break;
            }
        }
        foreach ($calls as $call) {
            $emit(ModelEvent::toolCall($call->toArray()));
        }
        if ($usage !== []) {
            $emit(ModelEvent::usage($usage));
        }
        $finish = match ($reply->stop) {
            'tool_use' => 'tool_calls',
            'max_tokens', 'model_context_window_exceeded' => 'length',
            default => 'stop',
        };
        $emit(ModelEvent::completed(['finish_reason' => $finish, 'usage' => $usage]));
        return new ModelResult($text, $finish, $usage, $calls, [
            // As JSON and not as an array, which would send an empty object back as a list.
            '_bia_replay' => ['wire' => self::WIRE, 'from' => $this->origin(), 'content' => json_encode($turns, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
        ], $reasoning, $answered);
    }

    /**
     * The tokens of a reply that paused, all paid for; the conversation holds
     * what its last part does.
     *
     * @param array<string, int> $before
     * @param array<string, int> $last
     * @return array<string, int>
     */
    private static function sum(array $before, array $last): array
    {
        if ($before === [] || $last === []) {
            return $last !== [] ? $last : $before;
        }
        $sum = ['context' => $last['context'] ?? $last['total']];
        foreach (['input', 'output', 'cache_read', 'cache_write', 'total'] as $field) {
            $sum[$field] = $before[$field] + $last[$field];
        }
        return $sum;
    }

    /**
     * Sends one request and reads its reply; again without what the model
     * refuses, as long as it says something new.
     *
     * @param list<list<\stdClass>> $turns
     */
    private function ask(string $model, ModelRequest $request, array $turns, int $output, callable $emit, ?Cancellation $cancellation): AnthropicReply
    {
        while (true) {
            $response = $this->http->timeout($this->timeout)->stream(
                'POST',
                rtrim($this->baseUrl, '/') . '/' . ltrim($this->endpoint, '/'),
                headers: $this->headers($request),
                json: $this->payload($model, $request, $turns, $output),
                cancellation: $cancellation,
                idle: $this->idleTimeout,
            );
            $status = $response->getStatusCode();
            if ($status < 400) {
                break;
            }
            $error = ModelException::fromAnswer($status, (string) $response->getBody(), $response->getHeaderLine('retry-after'));
            if ($status === 413 && !$error->contextOverflow) {
                $error = new ModelException($error->getMessage(), 413, true); // too many bytes: a shorter conversation is fewer
            }
            if ($status !== 400 || $error->contextOverflow || !$this->relents($error->getMessage(), $request)) {
                throw $error;
            }
            $this->facts?->learn($this->baseUrl, $model, $this->refuses ?? []);
        }
        if (!str_contains(strtolower($response->getHeaderLine('content-type')), 'text/event-stream')) {
            throw new ModelException('The model provider did not answer as the Messages API streams.', 502);
        }
        $reply = new AnthropicReply($this->takes('notes'));
        foreach ($response->events() as $event) {
            $cancellation?->throwIfCancelled();
            $data = json_decode($event->data);
            if (!$data instanceof \stdClass) {
                continue;
            }
            if (($data->type ?? '') === 'error') {
                throw self::failure($data, $event->data);
            }
            foreach ($reply->take($data) as $told) {
                $emit($told);
            }
            if ($reply->ended) {
                return $reply;
            }
        }
        throw new ModelException('The model stream ended before completion.', 502);
    }

    /**
     * @param list<list<\stdClass>> $turns
     * @return array<string, mixed>
     */
    private function payload(string $model, ModelRequest $request, array $turns, int $output): array
    {
        $system = implode("\n\n", array_map(
            static fn (Message $message): string => $message->text,
            array_filter($request->messages, static fn (Message $message): bool => $message->role === 'system' && trim($message->text) !== ''),
        ));
        // A request with no tools is one of a kind, a title or a summary: nothing would read what it cached.
        $cached = $request->tools !== [] && $this->takes('cache') ? ['cache_control' => ['type' => 'ephemeral']] : [];
        $payload = [
            'model' => $model,
            'max_tokens' => min($output, $this->refuses['output'] ?? PHP_INT_MAX),
            'stream' => true,
        ];
        if ($system !== '') {
            $payload['system'] = [['type' => 'text', 'text' => $system, ...$cached]];
        }
        $tools = array_map($this->tool(...), $request->tools);
        if ($this->webSearch && $request->tools !== [] && $this->takes('web_search')) {
            $tools[] = ['type' => 'web_search_20260318', 'name' => 'web_search'];
        }
        if ($tools !== []) {
            $payload['tools'] = $tools;
        }
        $payload['messages'] = [
            ...self::messages($request->messages, $this->origin(), $this->takes('replay')),
            ...array_map(static fn (array $turn): array => ['role' => 'assistant', 'content' => $turn], $turns),
        ];
        if ($this->takes('thinking')) {
            $payload['thinking'] = [
                'type' => 'adaptive',
                'display' => $this->takes('notes') ? 'updates' : 'summarized',
                ...($this->takes('binding') ? ['block_binding' => ['prefix_mismatch_behavior' => 'drop_block']] : []),
            ];
        }
        foreach ($request->options as $name => $value) {
            if ($name !== 'reasoning_effort') {
                $payload[$name] = $value;
            } elseif (($effort = $this->effort($value)) !== null) {
                $payload['output_config'] = ['effort' => $effort];
            }
        }
        if ($this->takes('fallbacks')) {
            $payload['fallbacks'] = 'default';
        }
        return $payload + $cached;
    }

    /**
     * @return array<string, mixed>
     */
    private function tool(ToolDefinition $tool): array
    {
        $function = $tool->openAi()['function'];
        // The API takes no alternatives at a schema's top; the tool itself still checks them.
        $schema = array_diff_key($function['parameters'], ['anyOf' => 0, 'oneOf' => 0, 'allOf' => 0]);
        return [
            'name' => $function['name'],
            'description' => $function['description'],
            'input_schema' => $schema,
            // Sent on as it is written: a long file is not minutes of silence.
            ...($this->takes('eager') ? ['eager_input_streaming' => true] : []),
        ];
    }

    /**
     * The conversation in the API's format: what follows a reply, its tools'
     * results and the user's words, is one user message, the results first.
     *
     * @param list<Message> $messages
     * @param string $origin Where replies may be sent back to as they came; any other is made anew from its words and calls.
     * @param bool $thinking Whether their thinking goes back too.
     * @return list<array{role: string, content: list<mixed>}>
     */
    public static function messages(array $messages, string $origin, bool $thinking = true): array
    {
        $wire = [];
        $user = [];
        /** @var array<string, string> $ids Each call's id as it was sent, by the one Bia has. */
        $ids = [];
        $used = [];
        foreach ($messages as $message) {
            if ($message->role === 'tool') {
                $user[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $ids[(string) $message->toolCallId] ?? self::id((string) $message->toolCallId),
                    ...(trim($message->text) !== '' ? ['content' => $message->text] : []),
                    ...($message->ok ? [] : ['is_error' => true]),
                ];
                continue;
            }
            if ($message->role === 'user') {
                array_push($user, ...self::words($message));
                continue;
            }
            if ($message->role !== 'assistant') {
                continue;
            }
            $turns = self::replayed($message, $origin, $thinking);
            if ($turns === null) {
                $content = trim($message->text) !== '' ? [['type' => 'text', 'text' => $message->text]] : [];
                foreach ($message->toolCalls as $call) {
                    // Another provider's ids may hold characters refused here, or be used again at each step.
                    $id = self::id($call->id);
                    while (isset($used[$id])) {
                        $id .= '_';
                    }
                    $used[$id] = true;
                    $ids[$call->id] = $id;
                    $content[] = ['type' => 'tool_use', 'id' => $id, 'name' => $call->name, 'input' => $call->arguments === [] ? new \stdClass() : $call->arguments];
                }
                $turns = $content === [] ? [] : [$content];
            } else {
                foreach ($message->toolCalls as $call) {
                    $used[$call->id] = true;
                    $ids[$call->id] = $call->id;
                }
            }
            if ($turns === []) {
                continue; // an empty reply: the user's words around it are one message
            }
            if ($user !== []) {
                $wire[] = ['role' => 'user', 'content' => $user];
                $user = [];
            }
            foreach ($turns as $content) {
                $wire[] = ['role' => 'assistant', 'content' => $content];
            }
        }
        if ($user !== []) {
            $wire[] = ['role' => 'user', 'content' => $user];
        }
        return $wire;
    }

    /**
     * A reply's own blocks when they came from here, else null.
     *
     * @return list<list<mixed>>|null
     */
    private static function replayed(Message $message, string $origin, bool $thinking): ?array
    {
        $replay = $message->meta['replay'] ?? null;
        if (!is_array($replay) || ($replay['wire'] ?? '') !== self::WIRE || ($replay['from'] ?? '') !== $origin) {
            return null;
        }
        $turns = json_decode((string) ($replay['content'] ?? ''));
        if (!is_array($turns)) {
            return null;
        }
        $kept = [];
        foreach ($turns as $content) {
            $isThinking = static fn (mixed $block): bool => in_array($block->type ?? '', ['thinking', 'redacted_thinking'], true);
            $said = array_filter((array) $content, static fn (mixed $block): bool => !$isThinking($block));
            if ($said !== []) { // thinking that came to nothing is no reply
                $kept[] = $thinking ? $content : array_values($said);
            }
        }
        return $kept;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function words(Message $message): array
    {
        $content = [];
        foreach ($message->images as $image) {
            $data = $image->base64();
            $content[] = $data !== null
                ? ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image->mime, 'data' => $data]]
                : ['type' => 'text', 'text' => '[an image no longer kept]'];
        }
        if (trim($message->text) !== '') {
            $content[] = ['type' => 'text', 'text' => $message->text];
        }
        return $content !== [] ? $content : [['type' => 'text', 'text' => '(nothing written)']];
    }

    /** A call's id in the characters the API takes. */
    private static function id(string $id): string
    {
        return $id === '' ? 'call' : (string) preg_replace('/[^A-Za-z0-9_-]/', '_', $id);
    }

    /**
     * The effort to ask for, no higher than the model takes; null to leave it
     * to the model. The newest models always think: none is their least.
     */
    private function effort(mixed $effort): ?string
    {
        if (!$this->takes('effort') || !is_string($effort) || in_array($effort, ['', 'default'], true)) {
            return null;
        }
        $wanted = array_search($effort, self::EFFORTS, true);
        $most = array_search($this->refuses['effort'] ?? 'max', self::EFFORTS, true);
        return self::EFFORTS[min($wanted === false ? 0 : $wanted, $most === false ? 0 : $most)];
    }

    /** Whether the model still takes something, as far as it has said. */
    private function takes(string $feature): bool
    {
        return ($this->refuses[$feature] ?? null) !== true;
    }

    /**
     * Reads a refused request for what the model does not take, to be left
     * out from then on.
     *
     * @return bool Whether there is something new to leave out; else the refusal stands.
     */
    private function relents(string $error, ModelRequest $request): bool
    {
        $before = $this->refuses;
        $says = static fn (string ...$words): bool => array_filter($words, static fn (string $word): bool => stripos($error, $word) !== false) !== [];
        if ($says('anthropic-beta')) {
            foreach (self::BETAS as $feature => $beta) {
                if ($says($beta)) {
                    $this->refuses[$feature] = true;
                }
            }
        } elseif (preg_match('/max_tokens: \d+ > (\d+)/', $error, $most) === 1) {
            $this->refuses['output'] = (int) $most[1];
        } elseif ($says('effort')) {
            // "does not support effort level 'xhigh'. Supported levels: high, low, max, medium."
            preg_match('/supported levels: ([a-z, ]+)/i', $error, $levels);
            $taken = array_values(array_intersect(self::EFFORTS, preg_split('/[, ]+/', strtolower($levels[1] ?? '')) ?: []));
            $wanted = (int) array_search((string) ($request->options['reasoning_effort'] ?? ''), self::EFFORTS, true);
            $below = array_values(array_filter($taken, static fn (string $level): bool => array_search($level, self::EFFORTS, true) < $wanted));
            $this->refuses['effort'] = $below !== [] ? end($below) : true;
        } elseif ($says('signature', 'different conversation')) {
            $this->refuses['replay'] = true; // its own thinking, no longer good: its words and calls are enough
        } elseif ($says('block_binding', 'prefix_mismatch_behavior')) {
            $this->refuses['binding'] = true;
        } elseif ($says('fallbacks')) {
            $this->refuses['fallbacks'] = true;
        } elseif ($says('eager_input_streaming')) {
            $this->refuses['eager'] = true;
        } elseif ($says('web_search')) {
            $this->refuses['web_search'] = true;
        } elseif ($says('cache_control')) {
            $this->refuses['cache'] = true;
        } elseif ($says('display')) {
            $this->refuses['notes'] = true;
        } elseif ($says('thinking')) {
            $this->refuses['thinking'] = $this->refuses['notes'] = $this->refuses['binding'] = true;
        }
        return $this->refuses !== $before;
    }

    /**
     * @return array<string, string>
     */
    private function headers(?ModelRequest $request = null): array
    {
        $headers = ['x-api-key' => $this->apiKey, 'anthropic-version' => self::VERSION];
        if ($request === null) {
            return $headers;
        }
        $betas = array_filter(self::BETAS, $this->takes(...), ARRAY_FILTER_USE_KEY);
        return [...$headers, 'Accept' => 'text/event-stream', ...($betas !== [] ? ['anthropic-beta' => implode(',', $betas)] : [])];
    }

    /** Where a reply came from: its thinking is good for the same server alone. */
    private function origin(): string
    {
        return rtrim($this->baseUrl, '/');
    }

    /**
     * An error told in the middle of the stream, as the answer it would have been.
     */
    private static function failure(\stdClass $data, string $raw): ModelException
    {
        return ModelException::fromAnswer(match ($data->error->type ?? '') {
            'invalid_request_error' => 400,
            'authentication_error' => 401,
            'billing_error' => 402,
            'permission_error' => 403,
            'not_found_error' => 404,
            'request_too_large' => 413,
            'rate_limit_error' => 429,
            'timeout_error' => 504,
            'overloaded_error' => 529,
            default => 500,
        }, $raw);
    }
}
