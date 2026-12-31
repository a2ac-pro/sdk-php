<?php

declare(strict_types=1);

namespace A2ac\Http;

/**
 * Sends one HTTP request. Non-2xx statuses are responses, not exceptions.
 * Implement it to route through Guzzle, a PSR-18 client, or a test double.
 */
interface Transport
{
    public function send(HttpRequest $request): HttpResponse;
}
