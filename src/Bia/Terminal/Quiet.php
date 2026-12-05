<?php

declare(strict_types=1);

namespace Bia\Terminal;

use Bia\Contracts\ModelEvent;
use Bia\Contracts\ModelResult;
use Bia\Contracts\Renderer;
use Bia\Contracts\ToolCall;
use Bia\Contracts\ToolResult;

/**
 * Shows nothing: for work whose result alone matters, as a subagent's
 * without a screen, where only its answer goes back to the main agent.
 */
final class Quiet implements Renderer
{
    public function event(ModelEvent $event): void {}

    public function running(ToolCall $call, string $output): void {}

    public function tool(ToolCall $call, ToolResult $result): void {}

    public function notice(string $message): void {}

    public function finish(ModelResult $result): void {}
}
