<?php

declare(strict_types=1);

namespace Bia\Tests;

use Bia\Contracts\ToolContext;
use Bia\Contracts\ToolResult;
use Bia\Mcp\Connection;
use Bia\Mcp\McpTool;
use Bia\Mcp\Transport;
use Bia\Terminal\Loop;
use Crab\Engine\EventLoop;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a model gives an MCP tool: checked as JSON Schema means it, and sent
 * to the server as the model wrote it.
 */
final class McpArgumentsTest extends TestCase
{
    public function testLengthsAreCountedInCharactersNotBytes(): void
    {
        $schema = ['properties' => ['text' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 80]]];
        $text = 'Chơi game GBA cùng bạn bè ngay trên điện thoại, không cần cài đặt gì cả nhé';
        self::assertGreaterThan(80, strlen($text));

        self::assertTrue($this->call($schema, ['text' => $text])[0]->ok, 'Seventy-five characters fit in eighty.');
        self::assertStringContainsString('too long', $this->call($schema, ['text' => str_repeat('ế', 81)])[0]->text);
        self::assertStringContainsString('too short', $this->call($schema, ['text' => 'ếế'])[0]->text);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function patterns(): iterable
    {
        yield 'a tilde in it, taken' => ['^[\w~.-]+$', 'a-b~c', true];
        yield 'a tilde in it, refused' => ['^[\w~.-]+$', 'a b', false];
        yield 'an escaped tilde' => ['^\~/', '~/notes', true];
        yield 'a slash in it' => ['^https?://', 'https://x.test', true];
        yield 'characters beyond ASCII' => ['^.{3}$', 'ếếế', true];
        yield "JavaScript's \\u escape, taken" => ['^[\u00e0-\u1ef9]+$', 'ếế', true];
        yield "JavaScript's \\u escape, refused" => ['^[\u00e0-\u1ef9]+$', 'abc', false];
        yield "JavaScript's \\u{} escape" => ['^\u{1F600}$', '😀', true];
        yield 'a backslash before a u' => ['^\\\\u$', '\u', true];
        yield 'the end is the end' => ['^a$', "a\n", false];
        yield 'one PHP cannot read is left to the server' => ['^(?<a>x)(?<a>y)$', 'anything', true];
    }

    #[DataProvider('patterns')]
    public function testPatternsAreReadAsJsonSchemaHasThem(string $pattern, string $value, bool $taken): void
    {
        $result = $this->call(['properties' => ['value' => ['type' => 'string', 'pattern' => $pattern]]], ['value' => $value])[0];

        self::assertSame($taken, $result->ok, $result->text);
    }

    public function testAnEmptyObjectIsSentAsOne(): void
    {
        $schema = [
            'properties' => [
                'filter' => ['type' => 'object'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['meta' => ['type' => ['object', 'null']]]]],
                'maybe' => ['anyOf' => [['type' => 'object', 'properties' => ['deep' => ['type' => 'object']]], ['type' => 'null']]],
                'shared' => ['$ref' => '#/$defs/Options'],
                'extra' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']],
                'either' => ['type' => ['array', 'object']],
                'any' => [],
            ],
            '$defs' => ['Options' => ['type' => 'object', 'properties' => ['self' => ['$ref' => '#/$defs/Options']]]],
        ];
        $written = '{"filter":{},"tags":[],"rows":[{},{"meta":{}},{"meta":null}],"maybe":{"deep":{}},"shared":{"self":{"self":{}}},"extra":{"a":{}},"either":[],"any":[]}';

        [$result, $sent] = $this->call($schema, json_decode($written, true));

        self::assertTrue($result->ok, $result->text);
        self::assertSame($written, $sent, 'An empty list stays one, wherever the schema takes a list or does not say.');
    }

    public function testNoArgumentsAreAnEmptyObject(): void
    {
        self::assertSame('{}', $this->call(['properties' => []], [])[1]);
    }

    /**
     * Calls a tool of a server that takes anything.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $arguments
     * @return array{ToolResult, ?string} The result, and the arguments as they went to the server.
     */
    private function call(array $schema, array $arguments): array
    {
        $server = new class implements Transport {
            public ?string $sent = null;
            private ?\Closure $receive = null;

            public function open(\Closure $receive, \Closure $closed): void
            {
                $this->receive = $receive;
            }

            public function send(array $message): void
            {
                if (($message['method'] ?? '') === 'tools/call') {
                    $this->sent = json_encode($message['params']['arguments'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
                if (isset($message['id'])) {
                    EventLoop::current()->defer(fn () => ($this->receive)(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['content' => [['type' => 'text', 'text' => 'taken']]]]));
                }
            }

            public function close(): void {}
        };
        $result = Loop::run(static function () use ($server, $schema, $arguments): ToolResult {
            $connection = new Connection($server);
            $connection->start('test', static fn () => null, static fn () => null, 2.0);
            return (new McpTool('srv', ['name' => 'post', 'inputSchema' => $schema], $connection, 2.0))->execute($arguments, new ToolContext('/workspace', 'session'));
        });
        return [$result, $server->sent];
    }
}
