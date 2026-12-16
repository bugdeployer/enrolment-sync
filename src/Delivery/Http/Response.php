<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Http;

final readonly class Response
{
    private const SECURITY_HEADERS = [
        'Content-Type' => 'application/json; charset=utf-8',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
    ];

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function json(int $status, array $data, array $headers = []): self
    {
        return new self(
            $status,
            $headers + self::SECURITY_HEADERS,
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * Standard error envelope: {"error":{"code":...,"message":...,...extra}}.
     *
     * @param array<string, scalar> $extra
     * @param array<string, string> $headers
     */
    public static function error(int $status, string $code, string $message, array $extra = [], array $headers = []): self
    {
        return self::json($status, ['error' => ['code' => $code, 'message' => $message] + $extra], $headers);
    }
}
