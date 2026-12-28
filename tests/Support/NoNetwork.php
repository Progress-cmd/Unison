<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

final class NoNetwork
{
    public function __invoke(): MockResponse
    {
        return new MockResponse('', ['http_code' => 404]);
    }
}
