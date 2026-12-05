<?php

declare(strict_types=1);

namespace Bia\Session;

/**
 * Another Bia process is working on the session.
 */
final class SessionBusy extends \RuntimeException
{
    public function __construct(public readonly int $pid)
    {
        parent::__construct("This conversation is in use by another Bia (process {$pid}); try again once it is done.");
    }
}
