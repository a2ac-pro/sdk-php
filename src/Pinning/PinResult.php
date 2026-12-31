<?php

declare(strict_types=1);

namespace A2ac\Pinning;

final class PinResult
{
    public function __construct(
        public readonly string $cid,
        /** Ready to pass as the on-chain deliverableURI / acceptanceCriteriaURI. */
        public readonly string $uri,
    ) {}
}
