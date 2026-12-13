<?php

namespace Leela\Ops\Auth;

/** Sign-in or token problem. $status is the HTTP status to answer with (401 unless the problem is a refusal). */
final class AuthenticationError extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 401, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
