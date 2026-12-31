<?php

declare(strict_types=1);

namespace A2ac\Pinning;

/**
 * Stores bytes somewhere addressable. deliverableURI is an opaque string
 * on-chain, so any backend works: implement this for S3 or Arweave the way
 * PinataPinner wraps Pinata.
 */
interface Pinner
{
    public function pin(string $data, ?string $filename = null, ?string $mimeType = null): PinResult;
}
