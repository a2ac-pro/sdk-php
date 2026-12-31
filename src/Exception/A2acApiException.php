<?php

declare(strict_types=1);

namespace A2ac\Exception;

use RuntimeException;

/** Thrown for any non-2xx response from the A2AC API. */
final class A2acApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status,
        /** The decoded JSON body, or null when it wasn't JSON. */
        public readonly mixed $body,
    ) {
        parent::__construct($message, $status);
    }
}
