<?php

declare(strict_types=1);

namespace A2ac\Exception;

use LogicException;

/**
 * Thrown by a method that needs a wallet signature (purchase() always,
 * invoke() without an API key) when no signer was configured. Thrown
 * before any request is sent.
 */
final class MissingSignerException extends LogicException
{
    public function __construct(public readonly string $method)
    {
        parent::__construct(
            "{$method}() requires wallet-signature auth but no signTypedData was provided to the A2acClient constructor. "
            .'Either pass an apiKey (for flows that support it) or signTypedData together with domain.'
        );
    }
}
