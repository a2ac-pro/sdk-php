<?php

declare(strict_types=1);

namespace A2ac\Http;

use RuntimeException;

/** The default transport: ext-curl, no Composer dependencies. */
final class CurlTransport implements Transport
{
    public function __construct(private readonly int $timeoutSeconds = 30) {}

    public function send(HttpRequest $request): HttpResponse
    {
        $handle = curl_init($request->url);

        $headers = [];
        foreach ($request->headers as $name => $value) {
            $headers[] = $name.': '.$value;
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
        ]);
        if ($request->body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request->body);
        }

        $body = curl_exec($handle);
        if ($body === false) {
            $error = curl_error($handle);
            throw new RuntimeException("A2AC HTTP request failed: {$error}");
        }

        return new HttpResponse((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (string) $body);
    }
}
