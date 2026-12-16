<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

final readonly class HttpResponse
{
    /**
     * @param array<string, string> $headers lower-cased header name => value
     */
    public function __construct(public int $status, public array $headers, public string $body)
    {
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        return json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
    }
}
