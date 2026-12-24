<?php

declare(strict_types=1);

namespace Bia\Contracts;

/**
 * Keeps the system prompt a session was begun with. It leads every request,
 * so a new one, with today's date or a memory more, makes the provider read
 * the whole conversation again, and the model lose its reasoning so far:
 * the first one goes on, and what changed since is told after it.
 */
interface SystemPrompts
{
    /**
     * @return array{sent: string, told: string}|null What leads the session's requests, and what the model
     *         was last told of; null when none is kept.
     */
    public function prompt(string $sessionId): ?array;

    public function savePrompt(string $sessionId, string $sent, string $told): void;

    /** Forgets it: the next request is led by the prompt of its time. */
    public function forgetPrompt(string $sessionId): void;
}
