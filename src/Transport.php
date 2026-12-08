<?php

declare(strict_types=1);

namespace Indrava;

/** Sends one HTTP request. Swap it for your own, or for a PSR-18 client with Psr18Transport. */
interface Transport
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string} header names lower-cased
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array;
}
