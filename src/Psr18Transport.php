<?php

declare(strict_types=1);

namespace Indrava;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/** Runs requests through any PSR-18 client (needs psr/http-client and psr/http-factory). The timeout is the client's own. */
final class Psr18Transport implements Transport
{
    public function __construct(
        private readonly ClientInterface $client,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $request = $this->requests->createRequest($method, $url);
        foreach ($headers as $k => $v) {
            $request = $request->withHeader($k, $v);
        }
        if ($body !== null) {
            $request = $request->withBody($this->streams->createStream($body));
        }
        $response = $this->client->sendRequest($request);
        $out = [];
        foreach ($response->getHeaders() as $k => $v) {
            $out[strtolower((string) $k)] = implode(', ', $v);
        }
        return ['status' => $response->getStatusCode(), 'headers' => $out, 'body' => (string) $response->getBody()];
    }
}
