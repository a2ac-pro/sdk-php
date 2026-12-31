<?php

declare(strict_types=1);

namespace A2ac\Pinning;

use A2ac\Http\CurlTransport;
use A2ac\Http\HttpRequest;
use A2ac\Http\Transport;
use RuntimeException;

/** Pins to IPFS through Pinata's REST API. */
final class PinataPinner implements Pinner
{
    public const ENDPOINT = 'https://api.pinata.cloud/pinning/pinFileToIPFS';

    private readonly Transport $transport;

    /** @param  string  $jwt  a Pinata API key, never a wallet key */
    public function __construct(private readonly string $jwt, ?Transport $transport = null)
    {
        $this->transport = $transport ?? new CurlTransport(120);
    }

    public function pin(string $data, ?string $filename = null, ?string $mimeType = null): PinResult
    {
        $boundary = 'a2ac-'.bin2hex(random_bytes(12));
        $filename = str_replace('"', '', $filename ?? 'artifact');
        $mimeType ??= 'application/octet-stream';

        $body = "--{$boundary}\r\n"
            ."Content-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n"
            ."Content-Type: {$mimeType}\r\n\r\n"
            .$data
            ."\r\n--{$boundary}--\r\n";

        $response = $this->transport->send(new HttpRequest('POST', self::ENDPOINT, [
            'Authorization' => 'Bearer '.$this->jwt,
            'Content-Type' => 'multipart/form-data; boundary='.$boundary,
        ], $body));

        if ($response->status < 200 || $response->status > 299) {
            throw new RuntimeException("Pinata pin failed with status {$response->status}: {$response->body}");
        }

        $cid = json_decode($response->body, true)['IpfsHash'] ?? null;
        if (! is_string($cid) || $cid === '') {
            throw new RuntimeException("Pinata returned no IpfsHash: {$response->body}");
        }

        return new PinResult($cid, 'ipfs://'.$cid);
    }
}
