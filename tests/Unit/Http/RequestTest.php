<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Http;

use EnrolmentSync\Delivery\Http\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function testBuildsMethodAndPathAndIgnoresTheQueryString(): void
    {
        $request = Request::fromServer(['REQUEST_METHOD' => 'get', 'REQUEST_URI' => '/api/health?x=1&token=secret']);

        self::assertSame('GET', $request->method);
        self::assertSame('/api/health', $request->path);
    }

    public function testFallsBackSafelyForMissingOrMalformedServerValues(): void
    {
        self::assertSame('/', Request::fromServer([])->path);
        self::assertSame('GET', Request::fromServer([])->method);
        self::assertSame('/', Request::fromServer(['REQUEST_URI' => 'http:///'])->path);
        self::assertSame('GET', Request::fromServer(['REQUEST_METHOD' => ['x']])->method);
    }
}
