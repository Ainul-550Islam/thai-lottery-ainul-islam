<?php

declare(strict_types=1);

namespace App\Services\Payment\Nagad;

/** A Nagad checkout call that failed or whose answer could not be trusted. The reason is a short machine code, never a secret. */
final class NagadCheckoutException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : $reason, 0, $previous);
    }
}
