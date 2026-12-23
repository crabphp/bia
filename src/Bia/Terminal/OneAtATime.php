<?php

declare(strict_types=1);

namespace Bia\Terminal;

use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\EventLoop;

/**
 * Questions to the user, asked one at a time: calls of one step run
 * together, and each may need an answer. One asked while another waits is
 * asked after it, in order, rather than taking its place and leaving it
 * without an answer for good.
 */
final class OneAtATime
{
    private bool $busy = false;
    /** @var array<int, \Closure(mixed=): void> Those waiting their turn, in order. */
    private array $waiting = [];
    private int $next = 0;

    /**
     * Runs $ask once nothing else is being asked; cancelled while it waits,
     * it is never asked.
     *
     * @template T
     * @param \Closure(): T $ask
     * @return T
     */
    public function run(\Closure $ask, ?Cancellation $cancellation = null): mixed
    {
        if ($this->busy) {
            Async::await(EventLoop::current(), function (\Closure $resume): \Closure {
                $id = $this->next++;
                $this->waiting[$id] = $resume;
                return function () use ($id): void {
                    unset($this->waiting[$id]);
                };
            }, $cancellation);
        }
        $this->busy = true;
        try {
            return $ask();
        } finally {
            $first = array_key_first($this->waiting);
            if ($first === null) {
                $this->busy = false;
            } else {
                ($this->waiting[$first])(); // handed straight on, still busy: nothing asked now gets in between
            }
        }
    }
}
