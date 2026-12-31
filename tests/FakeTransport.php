<?php

declare(strict_types=1);

namespace A2ac\Tests;

use A2ac\Http\HttpRequest;
use A2ac\Http\HttpResponse;
use A2ac\Http\Transport;

/** Records every request and answers with a canned response. */
final class FakeTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    public function __construct(private readonly mixed $payload = ['data' => [], 'status' => true], private readonly int $status = 200) {}

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;

        return new HttpResponse($this->status, is_string($this->payload) ? $this->payload : json_encode($this->payload));
    }

    public function last(): HttpRequest
    {
        return $this->requests[array_key_last($this->requests)];
    }

    /** @return array<string, mixed> */
    public function lastJson(): array
    {
        return json_decode((string) $this->last()->body, true);
    }
}
