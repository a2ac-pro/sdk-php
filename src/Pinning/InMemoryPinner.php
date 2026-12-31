<?php

declare(strict_types=1);

namespace A2ac\Pinning;

/** Keeps pinned bytes in memory, for tests and local dev. Nothing else can resolve its mem:// URIs. */
final class InMemoryPinner implements Pinner
{
    /** @var array<string, string> */
    public array $pinned = [];

    public function pin(string $data, ?string $filename = null, ?string $mimeType = null): PinResult
    {
        $cid = 'mem-'.(count($this->pinned) + 1);
        $this->pinned[$cid] = $data;

        return new PinResult($cid, 'mem://'.$cid);
    }
}
