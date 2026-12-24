<?php

declare(strict_types=1);

namespace Bia\Tests;

use Bia\Agent\Agent;
use Bia\Contracts\Message;
use Bia\Contracts\Model;
use Bia\Contracts\ModelEvent;
use Bia\Contracts\ModelRequest;
use Bia\Contracts\ModelResult;
use Bia\Contracts\Renderer;
use Bia\Contracts\Tool;
use Bia\Contracts\ToolCall;
use Bia\Contracts\ToolContext;
use Bia\Contracts\ToolDefinition;
use Bia\Contracts\ToolResult;
use Bia\Agent\Compactor;
use Bia\Agent\Context;
use Bia\Contracts\Entry;
use Bia\Model\ModelException;
use Bia\Session\SqliteStore;
use Bia\Tool\Registry;
use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\EventLoop;
use Crab\Http\Request;
use Crab\HttpClient\NetworkException;
use Crab\HttpClient\TimedOut;
use PHPUnit\Framework\TestCase;

final class AgentTest extends TestCase
{
    public function testATurnCanFinishBeyondOneHundredSteps(): void
    {
        foreach ([false, true] as $resume) {
            [$store, $session] = $this->session();
            $model = new ScriptedModel(array_map(
                static fn (int $step): array => [self::call("call-{$step}", 'echo', ['value' => (string) $step])],
                range(1, 105),
            ));
            $tool = new EchoTool();
            $agent = new Agent($model, 'fake', (new Registry())->add($tool), $store, new FakeRenderer(), '/workspace');

            if ($resume) {
                $store->append($session, Message::user('finish the task'));
                $result = $agent->resume($session);
            } else {
                $result = $agent->run($session, 'finish the task');
            }

            self::assertSame('done', $result->text);
            self::assertSame(106, $model->calls, 'Both fresh and resumed work continue until the model finishes.');
            self::assertSame(105, $tool->runs);
            $messages = self::messages($store, $session);
            self::assertCount(212, $messages, 'The prompt, every tool boundary and the final answer are kept.');
            self::assertSame('done', $messages[array_key_last($messages)]->text);
        }
    }

    public function testATurnCanStillBeCancelledBeyondOneHundredSteps(): void
    {
        [$store, $session] = $this->session();
        $cancellation = new Cancellation();
        $turns = array_map(
            static fn (int $step): array => [self::call("call-{$step}", 'echo', ['value' => (string) $step])],
            range(1, 105),
        );
        $turns[] = [self::call('cancel-after-progress', 'cancel', [])];
        $model = new ScriptedModel($turns);
        $tool = new EchoTool();
        $registry = (new Registry())->add($tool)->add(new CancellingTool($cancellation));
        $agent = new Agent($model, 'fake', $registry, $store, new FakeRenderer(), '/workspace');

        try {
            $agent->run($session, 'keep working', cancellation: $cancellation);
            self::fail('A cancelled run returned.');
        } catch (\Crab\Engine\Async\CancelledException) {
        }

        self::assertSame(106, $model->calls, 'Cancellation stops the loop before another model request.');
        self::assertSame(105, $tool->runs);
        $messages = self::messages($store, $session);
        self::assertSame('cancel-after-progress', $messages[array_key_last($messages)]->toolCallId);
        self::assertSame('done', $agent->resume($session)->text, 'Cancelled work can still be resumed.');
    }

    public function testTheUserSteersBetweenSteps(): void
    {
        [$store, $session] = $this->session();
        $model = new ScriptedModel([[self::call('call-1', 'echo', ['value' => 'wrong file'])]]);
        $asked = 0;
        $steer = static function () use (&$asked): array {
            return $asked++ === 0 ? ['no, the other file'] : [];
        };
        $agent = new Agent($model, 'fake', (new Registry())->add(new EchoTool()), $store, new FakeRenderer(), '/workspace');

        $agent->run($session, 'fix it', steer: $steer);

        self::assertSame(1, $asked, 'Asked once, after the one tool step, not before the first request.');
        $second = array_map(static fn (Message $m): string => $m->role . ':' . $m->text, $model->requests[1]->messages);
        self::assertSame(['user:fix it', 'assistant:', 'tool:echoed wrong file', 'user:no, the other file'], array_slice($second, -4), 'The message follows the tool results, before the next step.');
        self::assertContains('user:no, the other file', array_map(static fn (Message $m): string => $m->role . ':' . $m->text, self::messages($store, $session)), 'It is kept in the session.');
    }

    public function testAModelGoingRoundIsRemindedOnTheThirdSameResult(): void
    {
        [$store, $session] = $this->session();
        $same = static fn (string $id): ToolCall => self::call($id, 'echo', ['value' => 'x', 'n' => 1]);
        $reordered = self::call('c3', 'echo', ['n' => 1, 'value' => 'x']);
        $model = new ScriptedModel([[$same('c1')], [self::call('c-other', 'echo', ['value' => 'y'])], [$same('c2')], [$reordered], [$same('c4')]]);
        $renderer = new FakeRenderer();
        $agent = new Agent($model, 'fake', (new Registry())->add(new EchoTool()), $store, $renderer, '/workspace');

        $agent->run($session, 'go');

        $results = array_values(array_filter(self::messages($store, $session), static fn (Message $m): bool => $m->role === 'tool'));
        self::assertStringNotContainsString('[Bia:', $results[2]->text, 'Twice is not going round.');
        self::assertStringContainsString('given this exact result 3 times', $results[3]->text, 'Its keys in another order, it is the same call; another call between does not hide it.');
        self::assertStringNotContainsString('[Bia:', $results[4]->text, 'Reminded at 3, 5 and 8, not each time.');
        self::assertSame(['Same call, same result 3× · reminded the model'], $renderer->notices);
    }

    public function testAPassingFailureIsTriedAgain(): void
    {
        [$store, $session] = $this->session();
        $model = new FlakyModel([
            [new ModelException('busy', 503), ''],
            [new ModelException('slow down', 429, retryAfter: 0.0), ''],
        ]);
        $renderer = new FakeRenderer();
        $agent = new Agent($model, 'fake', new Registry(), $store, $renderer, '/workspace', retryDelays: [0.0, 0.0, 0.0]);

        self::assertSame('done', $agent->run($session, 'hi')->text);
        self::assertSame(3, $model->calls);
        self::assertSame(['503 · retry 1/3 in 0s', '429 · retry 2/3 in 0s'], $renderer->notices);
    }

    public function testARefusalIsNotTriedAgain(): void
    {
        [$store, $session] = $this->session();
        $model = new FlakyModel([[new ModelException('bad request', 400), '']]);
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', retryDelays: [0.0]);

        try {
            $agent->run($session, 'hi');
            self::fail('A 400 is not tried again.');
        } catch (ModelException $error) {
            self::assertSame(400, $error->status);
        }
        self::assertSame(1, $model->calls);
        self::assertFalse((new ModelException('not implemented', 501))->transient(), 'A server that does not do what was asked will not later.');
        self::assertTrue((new ModelException('overloaded', 529))->transient());
    }

    public function testARoleLostByAProxyIsTriedAgain(): void
    {
        [$store, $session] = $this->session();
        $garbled = ModelException::fromAnswer(400, '{"error":{"message":"Invalid value: \'\'. Supported values are: \'assistant\', \'system\', \'developer\', and \'user\'."}}');
        $model = new FlakyModel([[$garbled, '']]);
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', retryDelays: [0.0]);

        self::assertSame('done', $agent->run($session, 'hi')->text, 'The same request passes when sent again.');
        self::assertSame(2, $model->calls);
    }

    public function testAToolOutputLostByAProxyIsTriedAgain(): void
    {
        foreach ([
            '{"error":{"message":"No tool output found for function call call_7ae984399217425796c078cb8798de10.","type":"invalid_request_error","param":"input"}}',
            '{"detail":"Bad Request"}',
        ] as $body) {
            [$store, $session] = $this->session();
            $model = new FlakyModel([[ModelException::fromAnswer(400, $body), '']]);
            $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', retryDelays: [0.0]);

            self::assertSame('done', $agent->run($session, 'hi')->text, "Sent again after: {$body}");
            self::assertSame(2, $model->calls);
        }
        self::assertSame('The model provider answered 400: Bad Request', ModelException::fromAnswer(400, '{"detail":"Bad Request"}')->getMessage());
        self::assertFalse(ModelException::fromAnswer(400, '{"error":{"message":"Bad Request: unknown parameter foo"}}')->garbled(), 'A request that was wrong is not sent again.');
    }

    public function testTriesStopAfterTheLastWait(): void
    {
        [$store, $session] = $this->session();
        $model = new FlakyModel(array_fill(0, 4, [new ModelException('down', 502), '']));
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', retryDelays: [0.0, 0.0]);

        $this->expectException(ModelException::class);
        try {
            $agent->run($session, 'hi');
        } finally {
            self::assertSame(3, $model->calls, 'One try, then one for each wait.');
        }
    }

    public function testAnAnswerCutOffPartwayStartsOver(): void
    {
        [$store, $session] = $this->session();
        $model = new FlakyModel([[new ModelException('stream broke', 500), 'half an ans']]);
        $renderer = new FakeRenderer();
        $agent = new Agent($model, 'fake', new Registry(), $store, $renderer, '/workspace', retryDelays: [0.0]);

        self::assertSame('done', $agent->run($session, 'hi')->text);
        self::assertSame(2, $model->calls, 'A stream failing midway is tried again, not given up on.');
        self::assertSame(['500 · retry 1/1 in 0s · the answer starts over'], $renderer->notices, 'The notice closes the cut text before the new answer.');
        self::assertSame('half an ansdone', $renderer->text);
        $answers = array_values(array_filter(self::messages($store, $session), static fn (Message $m): bool => $m->role === 'assistant'));
        self::assertCount(1, $answers, 'The cut answer is never stored.');
        self::assertSame('done', $answers[0]->text);
    }

    public function testATurnWithWorkBehindItWaitsLonger(): void
    {
        [$store, $session] = $this->session();
        $model = new ToolThenFlakyModel(array_fill(0, 3, new ModelException('down', 502)));
        $registry = (new Registry())->add(new EchoTool());
        $agent = new Agent($model, 'fake', $registry, $store, new FakeRenderer(), '/workspace', retryDelays: [0.001], patience: 0.01);

        self::assertSame('done', $agent->run($session, 'run the tool')->text);
        self::assertSame(5, $model->calls, 'The tool results behind the request are worth more tries than one wait.');

        [$store, $session] = $this->session();
        $fresh = new FlakyModel(array_fill(0, 2, [new ModelException('down', 502), '']));
        $agent = new Agent($fresh, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', retryDelays: [0.001], patience: 0.01);
        try {
            $agent->run($session, 'hi');
            self::fail('A fresh prompt is not waited on past its delays.');
        } catch (ModelException) {
            self::assertSame(2, $fresh->calls, 'The patience is for work already done, not a prompt just asked.');
        }
    }

    public function testTimeoutsStopAfterTwoRetriesEvenOnInvestedTurnsAndReportTheRealReason(): void
    {
        $request = new Request('POST', 'https://secret.example.test/v1/chat/completions');
        $idleTimeout = new NetworkException(
            'POST https://secret.example.test/v1/chat/completions failed: nothing arrived for 120 seconds while reading the answer.',
            $request,
            new TimedOut('reading the answer'),
        );
        [$store, $session] = $this->session();
        $model = new ToolThenFlakyModel(array_fill(0, 10, $idleTimeout));
        $renderer = new FakeRenderer();
        $agent = new Agent($model, 'fake', (new Registry())->add(new EchoTool()), $store, $renderer, '/workspace', retryDelays: [0.001, 0.001, 0.001, 0.001, 0.001], patience: 1.0);
        try {
            $agent->run($session, 'run the tool');
            self::fail('A repeatedly timing-out request should stop after two retries.');
        } catch (NetworkException) {
            // 1 tool step + 1 initial attempt + 2 retries = 4 calls total (never 22 retries).
            self::assertSame(4, $model->calls);
        }
        self::assertSame([
            'timed out after 120s · retry 1/2 in 0.0s',
            'timed out after 120s · retry 2/2 in 0.0s',
        ], $renderer->notices);

        // HTTP 504 gateway timeouts are also capped at two retries on an invested turn.
        [$store, $session] = $this->session();
        $gateway = new ToolThenFlakyModel(array_fill(0, 10, new ModelException('gateway timeout', 504)));
        $renderer = new FakeRenderer();
        $agent = new Agent($gateway, 'fake', (new Registry())->add(new EchoTool()), $store, $renderer, '/workspace', retryDelays: [0.001, 0.001, 0.001, 0.001], patience: 1.0);
        try {
            $agent->run($session, 'run the tool');
            self::fail('504 timeouts should stop after two retries.');
        } catch (ModelException $error) {
            self::assertSame(504, $error->status);
            self::assertSame(4, $gateway->calls);
        }
        self::assertSame([
            '504 · retry 1/2 in 0.0s',
            '504 · retry 2/2 in 0.0s',
        ], $renderer->notices);
    }

    public function testPatienceCountsFailedRequestTimeNotJustBackoffSleeps(): void
    {
        [$store, $session] = $this->session();
        $model = new class implements Model {
            public int $calls = 0;

            public function stream(ModelRequest $request, callable $emit, ?Cancellation $cancellation = null): ModelResult
            {
                if (++$this->calls === 1) {
                    return new ModelResult('', 'tool_calls', toolCalls: [new ToolCall('call-1', 'echo', ['value' => 'hi'])]);
                }
                usleep(25_000); // Simulate a slow upstream failure (25ms each).
                throw new ModelException('bad gateway', 502);
            }
        };
        $renderer = new FakeRenderer();
        // With 0.001s backoff and 0.04s patience, sleep-only math would allow 40 retries; wall-time budget stops after 1 retry.
        $agent = new Agent($model, 'fake', (new Registry())->add(new EchoTool()), $store, $renderer, '/workspace', retryDelays: [0.001], patience: 0.04);
        try {
            $agent->run($session, 'run the tool');
            self::fail('Slow failures should exhaust patience quickly.');
        } catch (ModelException $error) {
            self::assertSame(502, $error->status);
            self::assertSame(3, $model->calls, '1 tool step + 1 initial slow fail (25ms) + 1 retry (25ms -> 51ms > 40ms patience).');
        }
    }

    public function testNetworkFailureNoticesShowSpecificReasonWithoutLeakingUrls(): void
    {
        $request = new Request('POST', 'https://private.proxy.example/v1/chat/completions');
        [$store, $session] = $this->session();
        $model = new FlakyModel([
            [new NetworkException('POST https://private.proxy.example/v1/chat/completions failed: the connection was lost in the middle of the answer.', $request), ''],
            [new NetworkException('timeout', $request, new TimedOut('connecting')), ''],
            [new NetworkException('', $request), ''],
        ]);
        $renderer = new FakeRenderer();
        $agent = new Agent($model, 'fake', new Registry(), $store, $renderer, '/workspace', retryDelays: [0.0, 0.0, 0.0]);

        self::assertSame('done', $agent->run($session, 'hi')->text);
        self::assertSame([
            'the connection was lost in the middle of the answer · retry 1/3 in 0s',
            'timed out while connecting · retry 2/3 in 0s',
            'connection failed · retry 3/3 in 0s',
        ], $renderer->notices);
        foreach ($renderer->notices as $notice) {
            self::assertStringNotContainsString('private.proxy.example', $notice);
        }
    }

    public function testAnUnansweredTurnIsPickedBackUp(): void
    {
        [$store, $session] = $this->session();
        $call = self::call('call-1', 'echo', ['value' => 'hello']);
        $store->append($session, Message::user('run the tool'));
        $store->append($session, new Message('assistant', '', [$call]));
        $store->append($session, Message::toolResult($call, 'echoed hello', true));

        $model = new ScriptedModel([]);
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace');

        self::assertSame('done', $agent->resume($session)->text);
        self::assertSame(1, $model->calls);
        self::assertSame(
            ['user', 'assistant', 'tool', 'assistant'],
            array_map(static fn (Message $m): string => $m->role, self::messages($store, $session)),
            'Nothing joins the conversation but the answer it waited for.',
        );
    }

    public function testAnInterruptedToolIsRecoveredWithoutBlindlyRepeatingIt(): void
    {
        [$store, $session] = $this->session();
        $call = self::call('call-unknown', 'shell', ['command' => 'deploy']);
        $store->append($session, Message::user('deploy it'));
        $store->append($session, new Message('assistant', '', [$call]));
        $store->start($session, $call); // The process dies while this call is running.

        $model = new ScriptedModel([]);
        $renderer = new FakeRenderer();
        $agent = new Agent($model, 'fake', new Registry(), $store, $renderer, '/workspace', executions: $store);

        self::assertSame('done', $agent->run($session, 'continue')->text);
        $tools = array_values(array_filter($model->requests[0]->messages, static fn (Message $message): bool => $message->role === 'tool'));
        self::assertCount(1, $tools);
        self::assertStringContainsString('side effects may have happened', $tools[0]->text);
        self::assertStringContainsString('inspect the current state', $tools[0]->text);
        self::assertStringContainsString('Recovered interrupted shell call', implode('\n', $renderer->notices));
        self::assertSame([], $store->recover($session), 'The uncertain boundary was recorded after recovery.');
    }

    public function testACompletedToolResultIsReplayedAfterTheSessionWriteWasInterrupted(): void
    {
        [$store, $session] = $this->session();
        $call = self::call('call-completed', 'write_file', ['path' => 'a.txt']);
        $store->append($session, Message::user('create it'));
        $store->append($session, new Message('assistant', '', [$call]));
        $execution = $store->start($session, $call);
        $store->finish($execution, new ToolResult('created a.txt', true, ['path' => 'a.txt']));

        $model = new ScriptedModel([]);
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', executions: $store);

        self::assertSame('done', $agent->run($session, 'continue')->text);
        $tools = array_values(array_filter($model->requests[0]->messages, static fn (Message $message): bool => $message->role === 'tool'));
        self::assertCount(1, $tools);
        self::assertSame('created a.txt', $tools[0]->text);
        self::assertSame([], $store->recover($session));
    }

    public function testRecoveryDoesNotDuplicateAResultAlreadyInTheSession(): void
    {
        [$store, $session] = $this->session();
        $call = self::call('call-recorded', 'write_file', ['path' => 'a.txt']);
        $store->append($session, Message::user('create it'));
        $store->append($session, new Message('assistant', '', [$call]));
        $store->append($session, Message::toolResult($call, 'created a.txt', true));
        $execution = $store->start($session, $call);
        $store->finish($execution, new ToolResult('created a.txt', true));

        $model = new ScriptedModel([]);
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', executions: $store);

        self::assertSame('done', $agent->run($session, 'continue')->text);
        $tools = array_values(array_filter($model->requests[0]->messages, static fn (Message $message): bool => $message->role === 'tool'));
        self::assertCount(1, $tools);
        self::assertSame('created a.txt', $tools[0]->text);
        self::assertSame([], $store->recover($session));
    }

    public function testToolTurnIsCheckpointedBeforeTheFinalTurn(): void
    {
        [$store, $session] = $this->session();
        $model = new ScriptedModel([[self::call('call-1', 'echo', ['value' => 'hello'])]]);
        $renderer = new FakeRenderer();
        $registry = (new Registry())->add(new EchoTool());
        $agent = new Agent($model, 'fake', $registry, $store, $renderer, '/workspace', executions: $store);

        $result = $agent->run($session, 'run the tool');
        $messages = self::messages($store, $session);

        self::assertSame('done', $result->text);
        self::assertSame(['user', 'assistant', 'tool', 'assistant'], array_map(static fn (Message $message): string => $message->role, $messages));
        self::assertSame('echoed hello', $messages[2]->text);
        self::assertSame(2, $model->calls);
        self::assertSame('done', $renderer->text);
        self::assertSame(['echo'], $renderer->tools, 'The renderer did not hear about the tool result.');
        self::assertSame([], $store->recover($session), 'A completed tool leaves no pending execution.');
    }

    public function testReadOnlyCallsRunConcurrently(): void
    {
        [$store, $session] = $this->session();
        $calls = [
            self::call('a', 'sleep', ['seconds' => 0.2]),
            self::call('b', 'sleep', ['seconds' => 0.2]),
            self::call('c', 'sleep', ['seconds' => 0.2]),
        ];
        $agent = new Agent(new ScriptedModel([$calls]), 'fake', (new Registry())->add(new SleepTool()), $store, new FakeRenderer(), '/workspace');

        $started = microtime(true);
        $agent->run($session, 'sleep three times');

        self::assertLessThan(0.5, microtime(true) - $started, 'Read-only tools ran one after another.');
        $tools = array_values(array_filter(self::messages($store, $session), static fn (Message $m): bool => $m->role === 'tool'));
        self::assertSame(['a', 'b', 'c'], array_map(static fn (Message $m): string => (string) $m->toolCallId, $tools), 'Results were stored out of call order.');
    }

    public function testEachCallRunTogetherIsShownAsItEnds(): void
    {
        [$store, $session] = $this->session();
        $calls = [
            self::call('slow', 'sleep', ['seconds' => 0.3]),
            self::call('quick', 'sleep', ['seconds' => 0.01]),
            self::call('middle', 'sleep', ['seconds' => 0.1]),
        ];
        $renderer = new FakeRenderer();
        $agent = new Agent(new ScriptedModel([$calls]), 'fake', (new Registry())->add(new SleepTool()), $store, $renderer, '/workspace');

        $agent->run($session, 'sleep three times');

        self::assertSame(['quick', 'middle', 'slow'], $renderer->ended, 'A call done waited on a slower one to be shown.');
        $tools = array_values(array_filter(self::messages($store, $session), static fn (Message $m): bool => $m->role === 'tool'));
        self::assertSame(['slow', 'quick', 'middle'], array_map(static fn (Message $m): string => (string) $m->toolCallId, $tools), 'Results are stored in call order.');
    }

    public function testUnreadableArgumentsAreAnsweredWithoutRunningTheTool(): void
    {
        [$store, $session] = $this->session();
        $broken = new ToolCall('x', 'echo', [], 'The arguments for echo were not a valid JSON object.');
        $tool = new EchoTool();
        $agent = new Agent(new ScriptedModel([[$broken]]), 'fake', (new Registry())->add($tool), $store, new FakeRenderer(), '/workspace');

        $agent->run($session, 'go');
        $messages = self::messages($store, $session);

        self::assertSame(0, $tool->runs);
        self::assertStringContainsString('not a valid JSON object', $messages[2]->text);
        self::assertSame('x', $messages[1]->toolCalls[0]->id);
    }

    public function testToolOutputIsMadeValidUtf8AndKeepsItsEnds(): void
    {
        [$store, $session] = $this->session();
        $agent = new Agent(
            new ScriptedModel([[self::call('big', 'big', [])]]),
            'fake',
            (new Registry())->add(new BigTool()),
            $store,
            new FakeRenderer(),
            '/workspace',
            maxOutputBytes: 2048,
            maxOutputLines: 40,
            outputs: $outputs = sys_get_temp_dir() . '/bia-outputs-' . bin2hex(random_bytes(4)),
        );

        $agent->run($session, 'go');
        $stored = self::messages($store, $session)[2]->text;

        self::assertTrue(mb_check_encoding($stored, 'UTF-8'));
        self::assertLessThan(2400, strlen($stored));
        self::assertStringStartsWith('START', $stored);
        self::assertStringEndsWith('END', $stored);
        self::assertMatchesRegularExpression('#saved at (\S+\.txt)#', $stored);
        preg_match('#saved at (\S+\.txt)#', $stored, $saved);
        self::assertStringStartsWith($outputs, $saved[1]);
        self::assertStringContainsString(str_repeat('x', 100), (string) file_get_contents($saved[1]), 'The full output was not saved.');
    }

    public function testAnInterruptedSessionIsRepairedWhenResumed(): void
    {
        [$store, $session] = $this->session();
        $store->append($session, Message::user('first'));
        $store->append($session, new Message('assistant', '', [new ToolCall('lost', 'echo')]));
        $model = new ScriptedModel([]);
        $agent = new Agent($model, 'fake', (new Registry())->add(new EchoTool()), $store, new FakeRenderer(), '/workspace');

        $agent->run($session, 'second');
        $sent = $model->requests[0]->messages;

        self::assertSame(['user', 'assistant', 'tool', 'user'], array_map(static fn (Message $m): string => $m->role, $sent));
        self::assertSame('lost', $sent[2]->toolCallId);
    }

    public function testACancelledTurnStillAnswersEveryCall(): void
    {
        [$store, $session] = $this->session();
        $cancellation = new Cancellation();
        $calls = [self::call('a', 'cancel', []), self::call('b', 'echo', ['value' => 'never'])];
        $registry = (new Registry())->add(new CancellingTool($cancellation))->add(new EchoTool());
        $agent = new Agent(new ScriptedModel([$calls]), 'fake', $registry, $store, new FakeRenderer(), '/workspace');

        try {
            $agent->run($session, 'go', cancellation: $cancellation);
            self::fail('A cancelled run returned.');
        } catch (\Crab\Engine\Async\CancelledException) {
        }
        $roles = array_map(static fn (Message $m): string => $m->role, self::messages($store, $session));

        self::assertSame(['user', 'assistant', 'tool', 'tool'], $roles);
    }

    public function testALongConversationIsCompactedAndKeepsItsRecentPart(): void
    {
        [$store, $session] = $this->session();
        for ($i = 1; $i <= 6; $i++) {
            $store->append($session, Message::user("question {$i} " . str_repeat('word ', 400)));
            $store->append($session, new Message('assistant', "answer {$i} " . str_repeat('word ', 400)));
        }
        $model = new ScriptedModel([]);
        $summarizer = new SummarizingModel();
        $renderer = new FakeRenderer();
        $agent = new Agent($model, 'fake', new Registry(), $store, $renderer, '/workspace', new Compactor($summarizer, 'fake', 4096, 1024, 1200));

        $agent->run($session, 'final question');
        $sent = $model->requests[0]->messages;

        self::assertSame(1, $summarizer->calls);
        self::assertStringContainsString('compacted', $sent[0]->text);
        self::assertStringContainsString('SUMMARY OF OLD WORK', $sent[0]->text);
        self::assertStringContainsString('question 1', $summarizer->transcript, 'The oldest part was not summarized.');
        self::assertSame('final question', $sent[count($sent) - 1]->text);
        self::assertLessThan(13, count($sent), 'Nothing was dropped from the context.');
        self::assertNotEmpty($renderer->notices);
        $types = array_map(static fn (Entry $entry): string => $entry->payload::class, $store->path($session));
        self::assertContains(\Bia\Contracts\Compaction::class, $types);
        self::assertCount(15, $types, 'Compaction rewrote the log instead of appending to it.');
    }

    public function testOldToolOutputIsPrunedBeforeAnythingIsSummarized(): void
    {
        [$store, $session] = $this->session();
        for ($i = 1; $i <= 8; $i++) {
            $call = self::call("old-{$i}", 'echo', ['value' => $i]);
            $store->append($session, Message::user("step {$i}"));
            $store->append($session, new Message('assistant', '', [$call]));
            $store->append($session, Message::toolResult($call, "START {$i}\n" . str_repeat("a line of output\n", 1400) . "END {$i}", true));
        }
        $model = new ScriptedModel([]);
        $summarizer = new SummarizingModel();
        $renderer = new FakeRenderer();
        $outputs = sys_get_temp_dir() . '/bia-prune-' . bin2hex(random_bytes(4));
        $agent = new Agent($model, 'fake', new Registry(), $store, $renderer, '/workspace', new Compactor($summarizer, 'fake', 40_000, 1024, 1200), outputs: $outputs);

        $agent->run($session, 'final question');

        self::assertSame(0, $summarizer->calls, 'Pruning was enough: no model was asked to summarize.');
        $sent = array_values(array_filter($model->requests[0]->messages, static fn (Message $m): bool => $m->role === 'tool'));
        self::assertCount(8, $sent, 'Nothing was dropped, only cut.');
        self::assertStringContainsString('lines cut later', $sent[0]->text, 'The oldest first.');
        self::assertStringStartsWith('START 1', $sent[0]->text);
        self::assertStringEndsWith('END 1', $sent[0]->text, 'Its start and its end are kept.');
        self::assertStringNotContainsString('lines cut later', $sent[7]->text, 'The recent part stays whole.');
        preg_match('/saved at (\S+):/', $sent[0]->text, $match);
        self::assertStringEndsWith('END 1', (string) file_get_contents($match[1]), 'The whole output can be read again.');
        self::assertMatchesRegularExpression('/^Pruned \d old tool outputs · \d+k → \d+k tokens$/', $renderer->notices[0]);

        $model->requests = [];
        $agent->run($session, 'and again');
        self::assertStringContainsString('lines cut later', $model->requests[0]->messages[2]->text, 'The pruning is kept with the session, so the same prefix is sent again.');
    }

    public function testARequestStillTooLongAfterCompactingEndsTheTurn(): void
    {
        [$store, $session] = $this->longSession();
        $model = new OverflowingModel(static fn (): bool => true);
        $summarizer = new SummarizingModel();
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', new Compactor($summarizer, 'fake'));

        try {
            $agent->run($session, 'final question');
            self::fail('A request refused every time was answered.');
        } catch (ModelException $error) {
            self::assertTrue($error->contextOverflow);
        }

        self::assertSame(1, $summarizer->calls, 'Compacted once, not again and again.');
        self::assertSame(2, $model->calls, 'Tried once more after it, then given up on.');
    }

    public function testEachStepOfATurnMayCompactOnceForARequestTooLong(): void
    {
        [$store, $session] = $this->longSession();
        // The first request and the one after the tool call are each refused once.
        $model = new OverflowingModel(static fn (int $call): bool => $call === 1 || $call === 3);
        $summarizer = new SummarizingModel();
        $agent = new Agent($model, 'fake', (new Registry())->add(new EchoTool()), $store, new FakeRenderer(), '/workspace', new Compactor($summarizer, 'fake'));

        self::assertSame('done', $agent->run($session, 'final question')->text);
        self::assertSame(2, $summarizer->calls);
        self::assertSame(4, $model->calls);
    }

    public function testASummaryIsTriedAgainAfterAPassingFailure(): void
    {
        [$store, $session] = $this->longSession();
        $summarizer = new FlakyModel([[new ModelException('bad gateway', 502), ''], [new NetworkException('gone', new Request('POST', '/')), '']]);
        $renderer = new FakeRenderer();
        $agent = new Agent(new ScriptedModel([]), 'fake', new Registry(), $store, $renderer, '/workspace', new Compactor($summarizer, 'fake', 4096, 1024, 1200), retryDelays: [0.001, 0.001]);

        self::assertSame('done', $agent->run($session, 'final question')->text, 'A summary that failed once did not end the turn.');
        self::assertSame(3, $summarizer->calls);
        self::assertCount(2, array_filter($renderer->notices, static fn (string $notice): bool => str_contains($notice, 'retry')), 'Each new try is said.');
        self::assertStringNotContainsString('starts over', implode("\n", $renderer->notices), 'Nothing of a summary is shown.');
    }

    public function testASummaryRefusedForGoodIsNotTriedAgain(): void
    {
        [$store, $session] = $this->longSession();
        $summarizer = new FlakyModel([[new ModelException('bad key', 401), '']]);
        $agent = new Agent(new ScriptedModel([]), 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', new Compactor($summarizer, 'fake', 4096, 1024, 1200), retryDelays: [0.001]);

        try {
            $agent->run($session, 'final question');
            self::fail('A summary with a bad key was written.');
        } catch (ModelException $error) {
            self::assertSame(401, $error->status);
        }
        self::assertSame(1, $summarizer->calls);
    }

    public function testTheSystemPromptASessionBeganWithGoesOnAndWhatChangedIsToldOnce(): void
    {
        [$store, $session] = $this->session();
        $model = new ScriptedModel([]);
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', prompts: $store);
        $prompt = static fn (string $date): string => "You are Bia.\n\n# Environment\n\n- Date: {$date}";
        $sent = static fn (int $request): array => array_map(static fn (Message $m): string => $m->text, $model->requests[$request]->messages);

        $agent->run($session, 'one', $prompt('Monday'));
        $agent->run($session, 'two', $prompt('Tuesday'));
        $agent->run($session, 'three', $prompt('Tuesday'));
        $agent->run($session, 'four', $prompt('Monday'));

        self::assertSame(['two', 'three'], [strtok($sent(1)[3], "\n"), $sent(2)[5]], 'Told once.');
        self::assertStringContainsString("changed since. These parts now read as follows, in place of what they said:]\n\n# Environment\n\n- Date: Tuesday", $sent(1)[3]);
        self::assertStringContainsString('- Date: Monday', $sent(3)[7], 'And told as it changes back.');
        foreach ([0, 1, 2] as $request) {
            self::assertSame($sent($request), array_slice($sent($request + 1), 0, count($sent($request))), 'Each request begins as the one before it: the provider has it cached.');
        }
        self::assertSame('two', self::messages($store, $session)[2]->text, 'What the user wrote is kept as they wrote it.');
    }

    public function testAfterACompactionThePromptOfNowLeads(): void
    {
        [$store, $session] = $this->longSession();
        $model = new ScriptedModel([]);
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', new Compactor(new SummarizingModel(), 'fake', 6000, 1024, 1200), prompts: $store);
        $store->savePrompt($session, 'the first prompt', 'the first prompt');

        $agent->run($session, 'go', 'the prompt of now');

        self::assertSame('the prompt of now', $model->requests[0]->messages[0]->text);
        self::assertSame(['sent' => 'the prompt of now', 'told' => 'the prompt of now'], $store->prompt($session));

        $agent->compact($session);
        self::assertNull($store->prompt($session));
    }

    public function testATurnPickedUpWaitsToTellWhatChanged(): void
    {
        [$store, $session] = $this->session();
        $store->append($session, Message::user('go'));
        $store->savePrompt($session, 'first', 'first');
        $model = new ScriptedModel([]);
        $agent = new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', prompts: $store);

        $agent->resume($session, 'now');
        self::assertSame('first', $model->requests[0]->messages[0]->text);
        $agent->run($session, 'next', 'now');
        $messages = $model->requests[1]->messages;
        self::assertStringContainsString('now', $messages[array_key_last($messages)]->text);
    }

    public function testOutputsSavedUnderOneIdAreAllKept(): void
    {
        [$store, $session] = $this->session();
        $outputs = sys_get_temp_dir() . '/bia-outputs-' . bin2hex(random_bytes(4));
        $lines = static fn (string $word): string => str_repeat("{$word}\n", 3000);
        // Some providers number the calls of each step from nought.
        $model = new ScriptedModel([[self::call('call_0', 'echo', ['value' => $lines('first')])], [self::call('call_0', 'echo', ['value' => $lines('second')])]]);
        $agent = new Agent($model, 'fake', (new Registry())->add(new EchoTool()), $store, new FakeRenderer(), '/workspace', outputs: $outputs);

        $agent->run($session, 'go');

        $saved = [];
        foreach (self::messages($store, $session) as $message) {
            if ($message->role === 'tool' && preg_match('/saved at (\S+):/', $message->text, $match) === 1) {
                $saved[] = [$match[1], substr((string) file_get_contents($match[1]), 0, 12)];
            }
        }
        self::assertSame(['echoed first', 'echoed secon'], array_column($saved, 1), 'Each note leads to its own output.');
        self::assertNotSame($saved[0][0], $saved[1][0]);
    }

    public function testAToolsDataThatIsNotUtf8DoesNotEndTheTurn(): void
    {
        $root = sys_get_temp_dir() . '/bia-latin1-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/latin1.txt', "caf\xe9\nbar\nend\n");
        [$store, $session] = $this->session();
        $model = new ScriptedModel([[self::call('call-1', 'edit', ['path' => 'latin1.txt', 'edits' => [['old_text' => 'bar', 'new_text' => 'baz']]])]]);
        $agent = new Agent($model, 'fake', (new Registry())->add(new \Bia\Tool\EditTool(new \Bia\Tool\Workspace($root))), $store, new FakeRenderer(), $root, executions: $store);

        self::assertSame('done', $agent->run($session, 'edit it')->text);
        self::assertSame("caf\xe9\nbaz\nend\n", file_get_contents($root . '/latin1.txt'), 'The file keeps its own bytes.');
        $result = self::messages($store, $session)[2];
        self::assertTrue($result->ok);
        self::assertContains('+baz', $result->meta['data']['diff']);
        self::assertContains(' caf?', $result->meta['data']['diff'], 'What is not UTF-8 is marked, in what is kept alone.');
        self::assertSame([], $store->recover($session), 'Nothing is left to recover.');
    }

    public function testCompactionComesAtTheSetTokensAndAfterTheCacheIsGone(): void
    {
        $compactor = new Compactor(new SummarizingModel(), 'fake', 1_000_000, 16_384, 20_000, atTokens: 400_000, idleSeconds: 3600, idleTokens: 64_000);
        self::assertFalse($compactor->needed(399_000));
        self::assertTrue($compactor->needed(401_000), 'A large window waits for atTokens, not the window.');
        self::assertTrue((new Compactor(new SummarizingModel(), 'fake', 200_000, 16_384, 20_000, atTokens: 400_000))->needed(190_000), 'A small window still comes first.');
        self::assertFalse($compactor->needed(100_000, 3599.0), 'The cache is still warm.');
        self::assertFalse($compactor->needed(60_000, 7200.0), 'Too small to be worth it.');
        self::assertTrue($compactor->needed(100_000, 3600.0));
        $replied = static fn (array $usage): int => $compactor->tokens(Context::build([new Entry(1, null, Message::user('hi')), new Entry(2, 1, new Message('assistant', 'done', meta: ['usage' => $usage]))]), '', []);
        self::assertSame(505_000, $replied(['input' => 500_000, 'output' => 5000]));
        self::assertSame(205_000, $replied(['input' => 500_000, 'output' => 5000, 'context' => 205_000]), 'What the conversation holds, not what its searches were billed.');

        // A conversation of about 6k tokens that rested two hours: compacted before the prompt.
        [$store, $session] = $this->session();
        for ($i = 1; $i <= 6; $i++) {
            $store->append($session, Message::user("question {$i} " . str_repeat('word ', 400)));
            $store->append($session, new Message('assistant', "answer {$i} " . str_repeat('word ', 400)));
        }
        $model = new ScriptedModel([]);
        $summarizer = new SummarizingModel();
        $later = static fn (): float => microtime(true) + 7200;
        $rested = new Compactor($summarizer, 'fake', 100_000, 1024, 1200, idleSeconds: 3600, idleTokens: 2000, clock: $later);
        (new Agent($model, 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', $rested))->run($session, 'back again');
        self::assertSame(1, $summarizer->calls);
        self::assertStringContainsString('SUMMARY OF OLD WORK', $model->requests[0]->messages[0]->text);

        // The same, answered a moment ago: left as it is.
        $summarizer = new SummarizingModel();
        $fresh = new Compactor($summarizer, 'fake', 100_000, 1024, 1200, idleSeconds: 3600, idleTokens: 2000);
        (new Agent(new ScriptedModel([]), 'fake', new Registry(), $store, new FakeRenderer(), '/workspace', $fresh))->run($session, 'and now');
        self::assertSame(0, $summarizer->calls);
    }

    public function testCompactionNeverPartsAToolCallFromItsResult(): void
    {
        [$store, $session] = $this->session();
        $store->append($session, Message::user('start ' . str_repeat('word ', 300)));
        for ($i = 1; $i <= 8; $i++) {
            $call = new ToolCall("c{$i}", 'echo', ['value' => str_repeat('v', 400)]);
            $store->append($session, new Message('assistant', '', [$call]));
            $store->append($session, Message::toolResult($call, str_repeat('result ', 200), true));
        }
        $model = new ScriptedModel([]);
        $agent = new Agent($model, 'fake', (new Registry())->add(new EchoTool()), $store, new FakeRenderer(), '/workspace', new Compactor(new SummarizingModel(), 'fake', 4096, 1024, 1000));

        $agent->run($session, 'go on');
        $sent = $model->requests[0]->messages;

        self::assertNotSame('tool', $sent[1]->role, 'The kept part starts with a result whose call was summarized away.');
        $open = [];
        foreach ($sent as $message) {
            foreach ($message->toolCalls as $call) {
                $open[$call->id] = true;
            }
            if ($message->role === 'tool') {
                self::assertArrayHasKey((string) $message->toolCallId, $open);
                unset($open[(string) $message->toolCallId]);
            }
        }
        self::assertSame([], $open);
    }

    /**
     * @return array{SqliteStore, string}
     */
    private function session(): array
    {
        $store = new SqliteStore(sys_get_temp_dir() . '/bia-agent-' . bin2hex(random_bytes(4)) . '.sqlite');
        return [$store, $store->create('/workspace', 'fake')];
    }

    /**
     * A session of about 5k tokens: enough for a small window to compact.
     *
     * @return array{SqliteStore, string}
     */
    private function longSession(): array
    {
        [$store, $session] = $this->session();
        for ($i = 1; $i <= 6; $i++) {
            $store->append($session, Message::user("question {$i} " . str_repeat('word ', 400)));
            $store->append($session, new Message('assistant', "answer {$i} " . str_repeat('word ', 400)));
        }
        return [$store, $session];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function call(string $id, string $name, array $arguments): ToolCall
    {
        return new ToolCall($id, $name, $arguments);
    }

    /**
     * @return list<Message>
     */
    private static function messages(SqliteStore $store, string $session): array
    {
        return array_values(array_filter(array_map(static fn (Entry $entry): ?Message => $entry->message(), $store->path($session))));
    }
}

/**
 * Answers with each scripted batch of tool calls in turn, then with "done".
 */
final class ScriptedModel implements Model
{
    public int $calls = 0;
    /**
     * @var list<ModelRequest>
     */
    public array $requests = [];

    /**
     * @param list<list<ToolCall>> $turns
     */
    public function __construct(private array $turns) {}

    public function stream(ModelRequest $request, callable $emit, ?Cancellation $cancellation = null): ModelResult
    {
        $this->calls++;
        $this->requests[] = $request;
        $calls = array_shift($this->turns);
        if ($calls !== null) {
            foreach ($calls as $call) {
                $emit(ModelEvent::toolCall($call->toArray()));
            }
            return new ModelResult('', 'tool_calls', toolCalls: $calls);
        }
        $emit(ModelEvent::text('done'));
        return new ModelResult('done');
    }
}

final class SummarizingModel implements Model
{
    public int $calls = 0;
    public string $transcript = '';

    public function stream(ModelRequest $request, callable $emit, ?Cancellation $cancellation = null): ModelResult
    {
        $this->calls++;
        $messages = $request->messages;
        $this->transcript = end($messages)->text;
        return new ModelResult('SUMMARY OF OLD WORK');
    }
}

final class EchoTool implements Tool
{
    public int $runs = 0;

    public function definition(): ToolDefinition
    {
        return new ToolDefinition('echo', 'Echo a value.', [
            'type' => 'object',
            'properties' => ['value' => ['type' => 'string']],
            'required' => ['value'],
        ]);
    }

    public function execute(array $arguments, ToolContext $context, ?Cancellation $cancellation = null): ToolResult
    {
        $this->runs++;
        return new ToolResult('echoed ' . ($arguments['value'] ?? ''));
    }
}

final class SleepTool implements Tool
{
    public function definition(): ToolDefinition
    {
        return new ToolDefinition('sleep', 'Sleep.', ['type' => 'object']);
    }

    public function execute(array $arguments, ToolContext $context, ?Cancellation $cancellation = null): ToolResult
    {
        Async::sleep(EventLoop::current(), (float) $arguments['seconds'], $cancellation);
        return new ToolResult('slept');
    }
}

final class BigTool implements Tool
{
    public function definition(): ToolDefinition
    {
        return new ToolDefinition('big', 'Big output.', ['type' => 'object']);
    }

    public function execute(array $arguments, ToolContext $context, ?Cancellation $cancellation = null): ToolResult
    {
        return new ToolResult("START\n" . str_repeat("é line\n", 500) . "\xff\xfe\n" . str_repeat('x', 3000) . "\nEND");
    }
}

final class CancellingTool implements Tool
{
    public function __construct(private Cancellation $cancellation) {}

    public function definition(): ToolDefinition
    {
        return new ToolDefinition('cancel', 'Cancels the turn.', ['type' => 'object'], 'shell');
    }

    public function execute(array $arguments, ToolContext $context, ?Cancellation $cancellation = null): ToolResult
    {
        $this->cancellation->cancel();
        $this->cancellation->throwIfCancelled();
        return new ToolResult('unreachable');
    }
}

/**
 * Fails with the given errors first, each after the text given with it, then answers.
 */
final class FlakyModel implements Model
{
    public int $calls = 0;

    /**
     * @param list<array{\Throwable, string}> $failures
     */
    public function __construct(private array $failures) {}

    public function stream(ModelRequest $request, callable $emit, ?Cancellation $cancellation = null): ModelResult
    {
        $this->calls++;
        $failure = array_shift($this->failures);
        if ($failure !== null) {
            if ($failure[1] !== '') {
                $emit(ModelEvent::text($failure[1]));
            }
            throw $failure[0];
        }
        $emit(ModelEvent::text('done'));
        return new ModelResult('done');
    }
}

/**
 * Refuses as too long the requests it is told to, by their number; the first
 * it takes calls a tool, the next answers.
 */
final class OverflowingModel implements Model
{
    public int $calls = 0;
    private int $taken = 0;

    /**
     * @param \Closure(int): bool $refuses
     */
    public function __construct(private readonly \Closure $refuses) {}

    public function stream(ModelRequest $request, callable $emit, ?Cancellation $cancellation = null): ModelResult
    {
        if (++$this->calls > 20) {
            throw new \LogicException('The turn goes on forever.');
        }
        if (($this->refuses)($this->calls)) {
            throw new ModelException('maximum context length exceeded', 400, true);
        }
        return ++$this->taken === 1
            ? new ModelResult('', 'tool_calls', toolCalls: [new ToolCall('call-1', 'echo', ['value' => 'hello'])])
            : new ModelResult('done');
    }
}

/**
 * Calls one tool first, then fails each given failure before answering "done".
 */
final class ToolThenFlakyModel implements Model
{
    public int $calls = 0;

    /**
     * @param list<\Throwable> $failures
     */
    public function __construct(private array $failures) {}

    public function stream(ModelRequest $request, callable $emit, ?Cancellation $cancellation = null): ModelResult
    {
        $this->calls++;
        if ($this->calls === 1) {
            $call = new ToolCall('call-1', 'echo', ['value' => 'hello']);
            $emit(ModelEvent::toolCall($call->toArray()));
            return new ModelResult('', 'tool_calls', toolCalls: [$call]);
        }
        $failure = array_shift($this->failures);
        if ($failure !== null) {
            throw $failure;
        }
        $emit(ModelEvent::text('done'));
        return new ModelResult('done');
    }
}

final class FakeRenderer implements Renderer
{
    public string $text = '';
    /**
     * @var list<string>
     */
    public array $tools = [];

    public function event(ModelEvent $event): void
    {
        $this->text .= $event->text;
    }

    /**
     * @var list<string>
     */
    public array $notices = [];

    public function tool(ToolCall $call, ToolResult $result): void
    {
        $this->tools[] = $call->name;
        $this->ended[] = $call->id;
    }

    /**
     * @var list<string> Each call's id, in the order its row was drawn.
     */
    public array $ended = [];

    public function notice(string $message): void
    {
        $this->notices[] = $message;
    }

    public function finish(ModelResult $result): void {}

    public function running(ToolCall $call, string $output): void {}
}
