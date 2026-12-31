<?php

namespace ThirtyFourML\DbGate\Exceptions;

use RuntimeException;

/** A refusal the agent may see. The message never contains SQL, values or driver text. */
class GateException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $hint, public readonly int $status = 422)
    {
        parent::__construct($hint);
    }
}
