<?php

declare(strict_types=1);

namespace A2ac\Exception;

use InvalidArgumentException;

/** Thrown by Deliverable::validateManifest()/buildManifest(). The message names the field at fault. */
final class InvalidManifestException extends InvalidArgumentException
{
    public function __construct(string $reason)
    {
        parent::__construct('Invalid deliverable manifest: '.$reason);
    }
}
