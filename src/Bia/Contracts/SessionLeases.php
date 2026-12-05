<?php

declare(strict_types=1);

namespace Bia\Contracts;

/**
 * One process at a time works on a session. Two Bias on one session at once,
 * a terminal and a gateway, would interleave their entries and take each
 * other's running tool calls for crashed ones.
 */
interface SessionLeases
{
    /**
     * Takes the session for this process; taken again by the same process,
     * it is counted, and given up at the last release.
     *
     * @throws \Bia\Session\SessionBusy When another process holds it.
     */
    public function lease(string $sessionId): void;

    public function release(string $sessionId): void;
}
