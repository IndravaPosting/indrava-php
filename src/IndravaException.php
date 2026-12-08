<?php

declare(strict_types=1);

namespace Indrava;

/** The API refused or failed. `code` is the API's own (`FORBIDDEN`, `PLAN_LIMIT_REACHED`, ...). */
final class IndravaException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly mixed $body = null,
        public readonly ?float $retryAfter = null,
    ) {
        $b = is_array($body) ? $body : [];
        parent::__construct(is_string($b['message'] ?? null) ? $b['message'] : "The API answered $status", $status);
    }

    /** The API's error code, when it sent one. */
    public function errorCode(): ?string
    {
        return is_array($this->body) && is_string($this->body['code'] ?? null) ? $this->body['code'] : null;
    }

    /** The API's extra detail of the error, when it sent any. */
    public function data(): mixed
    {
        return is_array($this->body) ? ($this->body['data'] ?? null) : null;
    }
}
