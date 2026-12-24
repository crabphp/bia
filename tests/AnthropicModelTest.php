<?php

declare(strict_types=1);

namespace Bia\Tests;

use Bia\Contracts\Image;
use Bia\Contracts\Message;
use Bia\Contracts\ModelEvent;
use Bia\Contracts\ModelRequest;
use Bia\Contracts\ModelResult;
use Bia\Contracts\ToolCall;
use Bia\Contracts\ToolDefinition;
use Bia\Model\AnthropicModel;
use Bia\Model\ModelException;
use Bia\Model\ModelFacts;
use Bia\Model\OpenAiCompatibleModel;
use Bia\Terminal\Loop;
use Crab\HttpClient\FakeClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnthropicModelTest extends TestCase
{
    private const BASE = 'https://api.example.com/v1';

    /** @var list<ModelEvent> */
    private array $events = [];
    /** @var list<string> */
    private array $notices = [];
    private FakeClient $http;

    public function testAReplyBecomesBiasOwn(): void
    {
        $result = $this->ask([$this->reply([
            ['thinking', 'The config decides this. Reading it first.', 'sig-1'],
            ['tool_use', 'toolu_1', 'read_file', '{"path":"a.php"}'],
            ['tool_use', 'toolu_2', 'search', '{"pattern":"x","options":{}}'],
        ], 'tool_use', ['input_tokens' => 5, 'cache_read_input_tokens' => 900, 'cache_creation_input_tokens' => 95], 42)]);

        self::assertSame('The config decides this. Reading it first.', $result->text, 'A note on the work between calls is shown as words.');
        self::assertSame('tool_calls', $result->finishReason);
        self::assertSame(['toolu_1', 'toolu_2'], array_column($result->toolCalls, 'id'));
        self::assertSame(['path' => 'a.php'], $result->toolCalls[0]->arguments);
        self::assertSame(['input' => 1000, 'output' => 42, 'cache_read' => 900, 'cache_write' => 95, 'total' => 1042], $result->usage, 'Input is the whole prompt, the cached part too.');
        self::assertSame(['text_delta', 'tool_call', 'tool_call', 'usage', 'completed'], array_column($this->events, 'type'));
    }

    public function testTextComesAsItIsWrittenAndANoteStandsApart(): void
    {
        $result = $this->ask([$this->reply([
            ['text', ['Hel', 'lo.']],
            ['thinking', 'Next, the tests.', 'sig'],
            ['thinking', '', 'sig-2'],
            ['thinking', 'This part of the response was interrupted before it finished.', 'sig-3'],
            ['text', ['Done.', ' Bye.']],
        ])]);

        self::assertSame("Hello.\n\nNext, the tests.\n\nDone. Bye.", $result->text);
        self::assertSame(['Hel', 'lo.', "\n\nNext, the tests.", "\n\nDone.", ' Bye.'], array_values(array_filter(array_map(static fn (ModelEvent $event): string => $event->text, $this->events))));
        self::assertSame('stop', $result->finishReason);
    }

    public function testTheRequestIsCachedAndInTheApisOrder(): void
    {
        $image = sys_get_temp_dir() . '/bia-anthropic-' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents($image, "\x89PNG\r\n\x1a\n");
        $this->ask([$this->reply([['text', ['ok']]])], [
            Message::system('You are Bia.'),
            Message::user('look', [new Image($image, 'image/png'), new Image('/gone.png', 'image/png')]),
            new Message('assistant', 'Reading.', [new ToolCall('functions.read:0', 'read_file', ['path' => 'a']), new ToolCall('functions.read:0', 'read_file', [])]),
            Message::toolResult(new ToolCall('functions.read:0', 'read_file'), 'text of a', true),
            Message::toolResult(new ToolCall('functions.read:0', 'read_file'), '', false),
            Message::user('and be quick'),
        ], ['reasoning_effort' => 'high'], webSearch: true);

        [$request] = $this->http->sent('POST ' . self::BASE . '/messages');
        self::assertSame(['key', '2026-10-21'], [$request->getHeaderLine('x-api-key'), $request->getHeaderLine('anthropic-version')]);
        self::assertSame('', $request->getHeaderLine('Authorization'));
        foreach (['thinking-binding-controls', 'thinking-display-updates', 'server-side-fallback'] as $beta) {
            self::assertStringContainsString($beta, $request->getHeaderLine('anthropic-beta'));
        }
        $body = json_decode((string) $request->getBody(), true);
        $mark = ['type' => 'ephemeral'];
        self::assertSame([['type' => 'text', 'text' => 'You are Bia.', 'cache_control' => $mark]], $body['system'], 'The tools before it are cached with it.');
        self::assertSame($mark, $body['cache_control'], 'And the conversation as it grows.');
        self::assertSame(['type' => 'adaptive', 'display' => 'updates', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']], $body['thinking']);
        self::assertSame(['effort' => 'high'], $body['output_config']);
        self::assertSame('default', $body['fallbacks']);
        self::assertTrue($body['stream']);
        self::assertGreaterThan(8000, $body['max_tokens']);
        self::assertSame(['read_file', 'web_search'], array_column($body['tools'], 'name'));
        self::assertTrue($body['tools'][0]['eager_input_streaming']);
        self::assertSame(['type', 'properties'], array_keys($body['tools'][0]['input_schema']), 'No alternatives at the top of a schema, which the API refuses.');

        self::assertSame(['user', 'assistant', 'user'], array_column($body['messages'], 'role'));
        self::assertSame(['image', 'text', 'text'], array_column($body['messages'][0]['content'], 'type'));
        self::assertSame(['type' => 'base64', 'media_type' => 'image/png', 'data' => base64_encode("\x89PNG\r\n\x1a\n")], $body['messages'][0]['content'][0]['source']);
        self::assertSame(['Reading.', 'functions_read_0', 'functions_read_0_'], [$body['messages'][1]['content'][0]['text'], $body['messages'][1]['content'][1]['id'], $body['messages'][1]['content'][2]['id']], 'Ids the API takes, each its own.');
        self::assertStringContainsString('"input":{}', (string) $request->getBody(), 'No arguments are an object.');
        self::assertSame(['tool_result', 'tool_result', 'text'], array_column($body['messages'][2]['content'], 'type'), 'Results and what the user wrote meanwhile are one message.');
        self::assertTrue($body['messages'][2]['content'][1]['is_error']);
        self::assertArrayNotHasKey('content', $body['messages'][2]['content'][1]);
    }

    public function testARequestOfAKindIsNotCached(): void
    {
        $this->ask([$this->reply([['text', ['A title']]])], tools: []);

        self::assertStringNotContainsString('cache_control', (string) $this->http->requests[0]->getBody(), 'Nothing would read it: it only costs more to write.');
    }

    public function testAReplyGoesBackAsItCameToTheSameServerAlone(): void
    {
        $input = '{"path":"a","options":{},"list":[],"deep":{"x":{},"n":1.5}}';
        $first = $this->ask([$this->reply([['thinking', 'A note.', 'sig-1'], ['text', ['I see.']], ['tool_use', 'toolu_1', 'read_file', $input]], 'tool_use')]);
        $kept = Message::fromArray(json_decode((string) json_encode((new Message('assistant', $first->text, $first->toolCalls, meta: ['replay' => $first->raw['_bia_replay']]))->toArray()), true));
        $history = [Message::system('S'), Message::user('go'), $kept, Message::toolResult($first->toolCalls[0], 'its text', true)];

        $this->ask([$this->reply([['text', ['ok']]])], $history);
        self::assertStringContainsString('{"role":"assistant","content":[{"type":"thinking","thinking":"A note.","signature":"sig-1"},{"type":"text","text":"I see."},{"type":"tool_use","id":"toolu_1","name":"read_file","input":' . $input . '}]}', (string) $this->http->requests[0]->getBody(), 'Kept in the session and read again, each {} still one.');

        $elsewhere = json_encode(AnthropicModel::messages($history, 'https://other.example/v1'));
        self::assertStringNotContainsString('sig-1', $elsewhere);
        self::assertStringContainsString('A note.\n\nI see.', $elsewhere, 'Another server is sent its words and its call.');
        $openai = OpenAiCompatibleModel::messages($history);
        self::assertSame(['toolu_1', "A note.\n\nI see."], [$openai[2]['tool_calls'][0]['id'], $openai[2]['content']], 'As is another provider.');
    }

    public function testAStepsRequestBeginsAsTheOneBeforeIt(): void
    {
        $history = [Message::system('S'), Message::user('go')];
        $sent = [];
        foreach (['toolu_1', 'toolu_2', 'toolu_3'] as $id) {
            $result = $this->ask([$this->reply([['thinking', '', "sig-{$id}"], ['tool_use', $id, 'read_file', '{"o":{}}']], 'tool_use')], $history);
            $sent[] = json_encode(json_decode((string) $this->http->requests[0]->getBody())->messages);
            $history[] = new Message('assistant', $result->text, $result->toolCalls, meta: ['replay' => $result->raw['_bia_replay']]);
            $history[] = Message::toolResult($result->toolCalls[0], "text for {$id}", true);
        }

        self::assertStringStartsWith(substr($sent[0], 0, -1), $sent[1], 'Or nothing of it is read from the cache.');
        self::assertStringStartsWith(substr($sent[1], 0, -1), $sent[2]);
    }

    /**
     * @return iterable<string, array{string, \Closure(array<string, mixed>): mixed, mixed}>
     */
    public static function refusals(): iterable
    {
        yield 'no thinking' => ['adaptive thinking is not supported on this model', static fn (array $body): mixed => $body['thinking'] ?? null, null];
        yield 'a lower effort' => ["This model does not support effort level 'xhigh'. Supported levels: high, low, max, medium.", static fn (array $body): mixed => $body['output_config'], ['effort' => 'high']];
        yield 'no effort' => ['This model does not support the effort parameter.', static fn (array $body): mixed => $body['output_config'] ?? null, null];
        yield 'a shorter reply' => ['max_tokens: 32000 > 8192, which is the maximum allowed number of output tokens for m', static fn (array $body): mixed => $body['max_tokens'], 8192];
        yield 'no fallbacks' => ['fallbacks: Extra inputs are not permitted', static fn (array $body): mixed => $body['fallbacks'] ?? null, null];
        yield 'no binding' => ['Unexpected value(s) `thinking-binding-controls-2026-08-01` for the `anthropic-beta` header.', static fn (array $body): mixed => $body['thinking'], ['type' => 'adaptive', 'display' => 'updates']];
        yield 'no notes' => ["thinking.adaptive.display: Input should be 'summarized' or 'omitted'", static fn (array $body): mixed => $body['thinking']['display'], 'summarized'];
        yield 'no early input' => ['tools.0.custom.eager_input_streaming: Extra inputs are not permitted', static fn (array $body): mixed => $body['tools'][0]['eager_input_streaming'] ?? null, null];
    }

    /**
     * @param \Closure(array<string, mixed>): mixed $read
     */
    #[DataProvider('refusals')]
    public function testWhatAModelDoesNotTakeIsLeftOutAndRemembered(string $refusal, \Closure $read, mixed $sent): void
    {
        $file = sys_get_temp_dir() . '/bia-facts-' . bin2hex(random_bytes(4)) . '.json';
        $error = FakeClient::response(400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => $refusal]]);
        $ok = $this->reply([['text', ['ok']]]);

        self::assertSame('ok', $this->ask([$error, $ok, $ok], options: ['reasoning_effort' => 'xhigh'], facts: $file)->text);
        self::assertCount(2, $this->bodies(), 'Asked again, once.');
        self::assertSame($sent, $read($this->bodies()[1]));

        $this->ask([$ok], options: ['reasoning_effort' => 'xhigh'], facts: $file);
        self::assertCount(1, $this->bodies(), 'The next Bia knows.');
        self::assertSame($sent, $read($this->bodies()[0]));
    }

    public function testThinkingNoLongerGoodIsLeftOut(): void
    {
        $error = FakeClient::response(400, ['error' => ['type' => 'invalid_request_error', 'message' => 'messages.1.content.0: Invalid `signature` in `thinking` block. The block is bound to a different conversation.']]);
        $from = ['wire' => 'messages', 'from' => self::BASE];
        $this->ask([$error, $this->reply([['text', ['ok']]])], [
            Message::user('go'),
            new Message('assistant', 'Hi.', meta: ['replay' => $from + ['content' => '[[{"type":"thinking","thinking":"","signature":"old"},{"type":"text","text":"Hi."}]]']]),
            Message::user('on'),
            new Message('assistant', '', meta: ['replay' => $from + ['content' => '[[{"type":"thinking","thinking":"","signature":"alone"}]]']]),
            Message::user('and on'),
        ]);

        self::assertStringNotContainsString('alone', json_encode($this->bodies()[0]['messages']), 'Thinking that came to nothing is no reply.');
        self::assertSame(['user', 'assistant', 'user'], array_column($this->bodies()[1]['messages'], 'role'));
        self::assertSame([['type' => 'text', 'text' => 'Hi.']], $this->bodies()[1]['messages'][1]['content']);
    }

    /**
     * @return iterable<string, array{mixed, int, bool, bool, string}>
     */
    public static function failures(): iterable
    {
        $error = static fn (string $type, string $message): array => ['type' => 'error', 'error' => ['type' => $type, 'message' => $message]];
        $stream = static fn (string $body): mixed => FakeClient::response(200, $body, ['Content-Type' => 'text/event-stream']);
        yield 'a wrong request' => [FakeClient::response(400, $error('invalid_request_error', 'messages: at least one is required')), 400, false, false, 'at least one'];
        yield 'too long' => [FakeClient::response(400, $error('invalid_request_error', 'prompt is too long: 208000 tokens > 200000 maximum')), 400, false, true, 'too long'];
        yield 'too many bytes' => [FakeClient::response(413, $error('request_too_large', 'Request exceeds the maximum size')), 413, false, true, 'maximum size'];
        yield 'a bad key' => [FakeClient::response(401, $error('authentication_error', 'invalid x-api-key')), 401, false, false, 'invalid x-api-key'];
        yield 'overloaded in the middle' => [$stream("event: error\ndata: " . json_encode($error('overloaded_error', 'Overloaded')) . "\n\n"), 529, true, false, 'Overloaded'];
        yield 'a limit in the middle' => [$stream("event: error\ndata: " . json_encode($error('rate_limit_error', 'Slow down')) . "\n\n"), 429, true, false, 'Slow down'];
        yield 'cut off' => [$stream("data: {\"type\":\"message_start\",\"message\":{}}\n\n"), 502, true, false, 'before completion'];
        yield 'not a stream' => [FakeClient::response(200, ['type' => 'message']), 502, true, false, 'Messages API'];
    }

    #[DataProvider('failures')]
    public function testAFailureKeepsItsMeaning(mixed $answer, int $status, bool $passes, bool $overflow, string $says): void
    {
        try {
            $this->ask([$answer]);
            self::fail('It was taken for an answer.');
        } catch (ModelException $error) {
            self::assertSame([$status, $passes, $overflow], [$error->status, $error->transient(), $error->contextOverflow]);
            self::assertStringContainsString($says, $error->getMessage());
        }
        self::assertCount(1, $this->bodies());
    }

    public function testARefusalSaysWhy(): void
    {
        $this->expectException(ModelException::class);
        $this->expectExceptionMessage('test declined this request (cyber: It asks for malware)');
        $this->ask([$this->reply([], 'refusal', details: ['type' => 'refusal', 'category' => 'cyber', 'explanation' => 'It asks for malware'])]);
    }

    public function testAnotherModelAnsweringInItsPlaceIsSaid(): void
    {
        $result = $this->ask([$this->reply([['fallback', ['from' => ['model' => 'claude-opus-5-6'], 'to' => ['model' => 'claude-opus-4-8']]], ['text', ['Sure.']]])]);

        self::assertSame('claude-opus-4-8', $result->model);
        self::assertSame(['claude-opus-5-6 declined · claude-opus-4-8 answers'], $this->notices);
        self::assertSame('Sure.', $result->text);
    }

    public function testACallCutAtTheLimitIsNotRun(): void
    {
        $result = $this->ask([$this->reply([['tool_use', 't1', 'write_file', '{"path":"a","content":"half of']], 'max_tokens')]);

        self::assertSame('length', $result->finishReason);
        self::assertStringContainsString('send the call again', (string) $result->toolCalls[0]->error);
        self::assertStringContainsString('"input":{}', $result->raw['_bia_replay']['content'], 'What goes back is still an object.');
    }

    public function testAReplyPausedForAWebSearchGoesOn(): void
    {
        $result = $this->ask([
            $this->reply([['server_tool_use', 'srv_1', 'web_search', '{"query":"php 8.6"}'], ['web_search_tool_result', ['tool_use_id' => 'srv_1', 'content' => []]]], 'pause_turn'),
            $this->reply([['text', ['It is out.']]]),
        ], webSearch: true);

        self::assertSame('It is out.', $result->text);
        self::assertSame([['action' => 'search', 'query' => 'php 8.6']], array_values(array_map(static fn (ModelEvent $e): array => $e->data, array_filter($this->events, static fn (ModelEvent $e): bool => $e->type === 'web_search'))));
        self::assertSame('assistant', $this->bodies()[1]['messages'][1]['role'], 'It is sent what it has so far.');
        self::assertCount(2, json_decode($result->raw['_bia_replay']['content']), 'Both parts are kept.');
        self::assertSame(['context' => 15, 'input' => 20, 'output' => 10, 'cache_read' => 0, 'cache_write' => 0, 'total' => 30], $result->usage, 'Both are paid for; the conversation holds what the last did.');
    }

    /**
     * The API adds the prompt up for each round of its own tools: taken for
     * the conversation's size, it would be compacted long before it is full.
     */
    public function testAWebSearchDoesNotMakeTheConversationLookLarger(): void
    {
        $search = static fn (string $id): array => ['server_tool_use', $id, 'web_search', '{"query":"php"}'];
        $found = static fn (string $id, array $more = []): array => ['web_search_tool_result', ['tool_use_id' => $id, 'content' => [], ...$more]];
        $context = fn (array $blocks, array $end): array => array_intersect_key($this->ask([$this->reply($blocks, usage: ['input_tokens' => 4, 'cache_read_input_tokens' => 9_996], output: $end)], webSearch: true)->usage, ['input' => 0, 'context' => 0]);

        // Two searches at once are one round: asked with 10,000 tokens, gone on with 19,000.
        self::assertEquals(['input' => 29_000, 'context' => 19_500], $context([$search('a'), $search('b'), $found('a'), $found('b'), ['text', ['Found.']]], ['input_tokens' => 8, 'cache_read_input_tokens' => 28_992, 'output_tokens' => 500]));
        // One after the other: 10,000, then 15,000, then 20,000.
        self::assertEquals(['input' => 45_000, 'context' => 20_500], $context([$search('a'), $found('a'), $search('b'), $found('b'), ['text', ['Found.']]], ['input_tokens' => 12, 'cache_read_input_tokens' => 44_988, 'output_tokens' => 500]));
        // What a program of the provider's calls is no round of its own.
        $inner = ['caller' => ['type' => 'code_execution_20260120', 'tool_id' => 'run']];
        self::assertEquals(['input' => 22_000, 'context' => 12_500], $context([['server_tool_use', 'run', 'code_execution', '{"code":"1"}'], [...$search('a'), $inner], $found('a', $inner), ['code_execution_tool_result', ['tool_use_id' => 'run', 'content' => []]], ['text', ['Found.']]], ['input_tokens' => 8, 'cache_read_input_tokens' => 21_992, 'output_tokens' => 500]));
        // Without any, the input is the conversation's size.
        self::assertEquals(['input' => 10_000], $context([['text', ['Hi.']]], ['output_tokens' => 500]));
    }

    public function testTheServerSaysHowMuchAModelTakes(): void
    {
        $file = sys_get_temp_dir() . '/bia-facts-' . bin2hex(random_bytes(4)) . '.json';
        $now = 1_800_000_000;
        $says = ['id' => 'test', 'max_input_tokens' => 200_000, 'max_tokens' => 64_000];
        $http = new FakeClient(['GET ' . self::BASE . '/models/test' => static function () use (&$says): mixed { return $says; }]);
        $clock = static function () use (&$now): int { return $now; };
        $facts = static fn (): ModelFacts => new ModelFacts($http, $file, clock: $clock);
        $get = static fn (ModelFacts $facts): array => Loop::run(static fn (): array => $facts->get(self::BASE, 'test', []));

        self::assertSame([], $facts()->of(self::BASE, 'test'));
        self::assertSame(['window' => 200_000, 'output' => 64_000], array_diff_key($get($facts()), ['refuses' => 0]));
        $facts()->learn(self::BASE, 'test', ['thinking' => true]);
        self::assertSame(['thinking' => true], $get($facts())['refuses']);
        self::assertCount(1, $http->requests, 'Asked once a day.');

        $now += 90_000;
        $says['max_input_tokens'] = 1_000_000;
        $known = Loop::run(static function () use ($facts): array {
            $known = $facts()->get(self::BASE, 'test', []);
            \Crab\Engine\Async\Async::sleep(\Crab\Engine\EventLoop::current(), 0.02);
            return $known;
        });
        self::assertSame(200_000, $known['window'], 'What is known is not waited for.');
        self::assertSame(1_000_000, $facts()->of(self::BASE, 'test')['window']);
        self::assertSame([], $facts()->of(self::BASE, 'test')['refuses'], 'What it refused is tried again.');

        $silent = new ModelFacts(new FakeClient(['GET *' => new \RuntimeException('no route')]), $file . '.none');
        self::assertSame([], $get($silent), 'A server that does not say is no failure.');
    }

    /**
     * @param list<mixed> $answers Each request's, in turn.
     * @param list<Message>|null $messages
     * @param array<string, mixed> $options
     * @param list<ToolDefinition>|null $tools
     */
    private function ask(array $answers, ?array $messages = null, array $options = [], ?array $tools = null, bool $webSearch = false, ?string $facts = null): ModelResult
    {
        $this->events = $this->notices = [];
        $this->http = new FakeClient([
            'POST ' . self::BASE . '/messages' => static function () use (&$answers): mixed { return array_shift($answers) ?? new \LogicException('Asked once too often.'); },
            'GET ' . self::BASE . '/models/*' => 404,
        ]);
        if ($facts !== null && !is_file($facts)) {
            file_put_contents($facts, json_encode([self::BASE . ' test' => ['at' => time()]]));
        }
        $model = new AnthropicModel($this->http, self::BASE, 'key', 'test', webSearch: $webSearch, facts: $facts !== null ? new ModelFacts($this->http, $facts) : null, notice: function (string $notice): void { $this->notices[] = $notice; });
        $tools ??= [new ToolDefinition('read_file', 'Read a file.', ['type' => 'object', 'properties' => ['path' => ['type' => 'string']], 'anyOf' => [['required' => ['path']]]])];
        return Loop::run(fn ($cancellation): ModelResult => $model->stream(new ModelRequest('test', $messages ?? [Message::user('hi')], $tools, $options), function (ModelEvent $event): void { $this->events[] = $event; }, $cancellation));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bodies(): array
    {
        return array_map(static fn ($request): array => json_decode((string) $request->getBody(), true), $this->http->sent('POST ' . self::BASE . '/messages'));
    }

    /**
     * A streamed reply of these blocks, each in pieces as the API sends them.
     *
     * @param list<array<int, mixed>> $blocks
     * @param array<string, int> $usage
     * @param int|array<string, int> $output What was written, or all the tokens told at its end.
     * @param array<string, string>|null $details
     */
    private function reply(array $blocks, string $stop = 'end_turn', array $usage = ['input_tokens' => 10], int|array $output = 5, ?array $details = null): mixed
    {
        $events = [['type' => 'message_start', 'message' => ['usage' => $usage + ['output_tokens' => 1]]], ['type' => 'ping']];
        foreach ($blocks as $index => $block) {
            [$start, $deltas] = match ($block[0]) {
                'text' => [['type' => 'text', 'text' => ''], array_map(static fn (string $text): array => ['type' => 'text_delta', 'text' => $text], $block[1])],
                'thinking' => [['type' => 'thinking', 'thinking' => '', 'signature' => ''], [...array_map(static fn (string $text): array => ['type' => 'thinking_delta', 'thinking' => $text], $block[1] === '' ? [] : str_split($block[1], 9)), ['type' => 'signature_delta', 'signature' => $block[2]]]],
                'tool_use', 'server_tool_use' => [['type' => $block[0], 'id' => $block[1], 'name' => $block[2], 'input' => new \stdClass(), ...($block[4] ?? [])], array_map(static fn (string $json): array => ['type' => 'input_json_delta', 'partial_json' => $json], ['', ...str_split($block[3], 7)])],
                default => [['type' => $block[0], ...$block[1]], []],
            };
            $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => $start];
            foreach ($deltas as $delta) {
                $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta];
            }
            $events[] = ['type' => 'content_block_stop', 'index' => $index];
        }
        $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_details' => $details], 'usage' => is_array($output) ? $output : ['output_tokens' => $output]];
        $events[] = ['type' => 'message_stop'];
        return FakeClient::response(200, implode('', array_map(static fn (array $event): string => "event: {$event['type']}\ndata: " . json_encode($event) . "\n\n", $events)), ['Content-Type' => 'text/event-stream']);
    }
}
